<?php
declare(strict_types=1);

namespace Mublo\Plugin\Banner\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorLink;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolCatalogInterface;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\Service\BannerService;

/**
 * 사이트 편집 도구 banner.add·banner.update — 배너를 만들고, 제목·링크·순서·사용 여부·기간을 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | banner.add | {} | {title, asset_id, mobile_asset_id?, link_url?, link_target?, sort_order?, is_active?, start_date?, end_date?} |
 * | banner.update | {banner: 배너ID} | {title?, link_url?, link_target?, sort_order?, is_active?, start_date?, end_date?} |
 *
 * - banner.add 의 이미지는 AI 자료(asset_id)를 코어 SiteImagePublisherInterface 로 공개 사본(본문용)으로 만들어 쓴다.
 *   게시기가 없으면 banner.add 는 없다.
 * - banner.update 는 이미지와 패키지 extras 를 고치지 않는다(BannerService::updateFields).
 * - 삭제 도구는 없다. 끄기는 is_active: false 또는 end_date.
 */
final class BannerSiteEditHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolCatalogInterface
{
    public const TOOL = 'banner.update';
    public const ADD = 'banner.add';
    /** 새 배너 기본값 — 관리자 등록 폼과 같다 */
    private const DEFAULTS = ['link_url' => null, 'link_target' => '_self', 'sort_order' => 0, 'is_active' => 1, 'start_date' => null, 'end_date' => null];

    public function __construct(
        private readonly BannerService $banners,
        private readonly BannerRepository $repository,
        private readonly ?SiteImagePublisherInterface $images = null
    ) {
    }

    public function toolCatalog(): array
    {
        return [
            self::ADD => [
                'group' => 'banner',
                'target' => '{}',
                'input' => '{title, asset_id, mobile_asset_id?, link_url?, link_target?, sort_order?, is_active?, start_date?, end_date?}',
                'summary' => '배너를 만든다. 이미지는 assets 의 asset_id(모바일 이미지는 mobile_asset_id, 없으면 PC 이미지). 배너 블록에 보이게 하려면 그 칸의 items 에 {"$ref":"op_NN.result.banner_id"} 를 더한다.',
            ],
            self::TOOL => [
                'group' => 'banner',
                'target' => '{banner: 배너ID}',
                'input' => '{title?, link_url?: 주소|null, link_target?: _self|_blank, sort_order?: 0~9999, is_active?, start_date?, end_date?: YYYY-MM-DD|null}',
                'summary' => '배너의 제목(대체 글)·링크·순서·사용 여부·노출 기간을 고친다. 이미지는 바꾸지 않고 새 배너·삭제는 없다.',
            ],
        ];
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return $tool === self::TOOL || ($tool === self::ADD && $this->images !== null);
    }

    public function priority(): int
    {
        return 0;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $operation['tool'] === self::ADD ? $this->cleanAdd($operation, $context) : $this->clean($operation, $context);
        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지난다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Banner site edit operations must run inside a site mutation context.');
        }
        if ($operation['tool'] === self::ADD) {
            return $this->add($operation, $context, $mutation);
        }
        [$values, $banner] = $this->clean($operation, $context);
        $bannerId = (int) $banner['banner_id'];
        $before = self::pick($banner);
        $result = $this->banners->updateFields($context->domainId, $bannerId, $values, $mutation);
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage());
        }
        return new SiteEditorOperationResult(['banner_id' => $bannerId, 'updated' => array_keys($values)], [[
            'resource_id' => BannerService::RESOURCE . ':' . $bannerId,
            'resource_type' => BannerService::RESOURCE,
            'restore_phase' => 0,
            'banner_id' => $bannerId,
            'before' => ['values' => $before],
            'after' => self::pick($this->banner($context->domainId, $bannerId)),
        ]]);
    }

    /** @throws SiteEditorOperationRejectedException */
    private function add(array $operation, SiteEditContext $context, \Mublo\Contract\Site\SiteMutationContext $mutation): SiteEditorOperationResult
    {
        [$values, $images] = $this->cleanAdd($operation, $context);
        $warnings = [];
        foreach ($images as $column => $assetId) {
            $image = $this->images?->publish($context->domainId, $assetId, SiteImagePublisherInterface::PROFILE_CONTENT)
                ?? throw new \LogicException('banner.add needs an image publisher.');
            $values[$column] = $image['url'];
            array_push($warnings, ...$image['warnings']);
        }
        $result = $this->banners->create($context->domainId, $values + self::DEFAULTS, $mutation);
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage());
        }
        $banner = $this->banner($context->domainId, (int) $result->get('banner_id'));
        $bannerId = (int) $banner['banner_id'];
        return new SiteEditorOperationResult(['banner_id' => $bannerId], [[
            'resource_id' => BannerService::RESOURCE . ':' . $bannerId,
            'resource_type' => BannerService::RESOURCE,
            'restore_phase' => 0,
            'banner_id' => $bannerId,
            'before' => null,
            // 미리보기가 새 배너를 그리려면 이미지 주소도 있어야 한다.
            'after' => self::pick($banner) + ['pc_image_url' => (string) $banner['pc_image_url'], 'mo_image_url' => $banner['mo_image_url'] ?? null],
        ]], array_values(array_unique($warnings)));
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, int>} 저장할 값, 이미지 열 → 자료 ID
     * @throws SiteEditorOperationRejectedException
     */
    private function cleanAdd(array $operation, SiteEditContext $context): array
    {
        $input = (array) $operation['input'];
        if ((array) $operation['target'] !== []) {
            throw $this->invalid('banner.add 의 target 은 {} 입니다.');
        }
        $unknown = array_diff(array_keys($input), [...BannerService::BASIC_FIELDS, 'asset_id', 'mobile_asset_id']);
        if ($unknown !== []) {
            throw $this->invalid('banner.add 에 쓸 수 없는 값입니다: ' . implode(', ', $unknown));
        }
        if (!array_key_exists('title', $input)) {
            throw $this->invalid('banner.add 에는 title 이 필요합니다.');
        }
        $images = [];
        foreach (['asset_id' => 'pc_image_url', 'mobile_asset_id' => 'mo_image_url'] as $key => $column) {
            if (!array_key_exists($key, $input) || ($key === 'mobile_asset_id' && $input[$key] === null)) {
                if ($key === 'asset_id') {
                    throw $this->invalid('banner.add 에는 이미지 asset_id(assets 의 이미지)가 필요합니다.');
                }
                continue;
            }
            if (!is_int($input[$key]) || $input[$key] < 1) {
                throw $this->invalid("{$key} 는 assets 의 asset_id(정수)입니다.");
            }
            $this->images?->assertPublishable($context->domainId, $input[$key]);
            $images[$column] = $input[$key];
            unset($input[$key]);
        }
        unset($input['mobile_asset_id']);
        $values = $this->values($input, self::DEFAULTS);
        return [$values, $images];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function pick(array $row): array
    {
        $picked = [];
        foreach (BannerService::BASIC_FIELDS as $field) {
            $value = $row[$field] ?? null;
            $picked[$field] = match ($field) {
                'sort_order', 'is_active' => (int) $value,
                'link_url', 'start_date', 'end_date' => $value === null || $value === '' ? null : (string) $value,
                default => (string) $value,
            };
        }
        return $picked;
    }

    /**
     * @param array<string, mixed> $operation
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} 저장할 값, 지금 배너 행
     * @throws SiteEditorOperationRejectedException
     */
    private function clean(array $operation, SiteEditContext $context): array
    {
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        if (array_keys($target) !== ['banner']) {
            throw $this->invalid('banner.update 의 target 은 {banner} 입니다.');
        }
        $banner = $this->banner($context->domainId, $target['banner']);
        $unknown = array_diff(array_keys($input), BannerService::BASIC_FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('banner.update 로 바꿀 수 없는 값입니다: ' . implode(', ', $unknown) . ' (이미지는 관리자 배너 화면에서 바꿉니다)');
        }
        if ($input === []) {
            throw $this->invalid('banner.update 에는 고칠 값이 필요합니다.');
        }
        return [$this->values($input, self::pick($banner)), $banner];
    }

    /**
     * @param array<string, mixed> $input 기본 값 중 바꿀 것
     * @param array<string, mixed> $current 기간 확인에 합칠 지금(또는 기본) 값
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    private function values(array $input, array $current): array
    {
        $values = [];
        foreach ($input as $field => $value) {
            $values[$field] = match ($field) {
                'title' => $this->title($value),
                'link_url' => $this->link($value),
                'link_target' => is_string($value) && in_array($value, ['_self', '_blank'], true) ? $value : throw $this->invalid('link_target 은 _self·_blank 중 하나입니다.'),
                'sort_order' => is_int($value) && $value >= 0 && $value <= 9999 ? $value : throw $this->invalid('sort_order 는 0~9999 정수입니다.'),
                'is_active' => is_bool($value) ? ($value ? 1 : 0) : throw $this->invalid('is_active 는 true/false 입니다.'),
                default => $this->date($field, $value),
            };
        }
        $period = $values + $current;
        if ($period['start_date'] !== null && $period['end_date'] !== null && $period['start_date'] > $period['end_date']) {
            throw $this->invalid("start_date({$period['start_date']}) 가 end_date({$period['end_date']}) 보다 늦습니다.");
        }
        return $values;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function title(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > 200 || preg_match('/[<>\x00-\x1F\x7F]/', $text) === 1) {
            throw $this->invalid('title 은 태그·줄바꿈 없는 1~200자 글입니다(이미지 대체 글로도 쓰인다).');
        }
        return $text;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function link(mixed $value): ?string
    {
        try {
            return SiteEditorLink::normalize($value);
        } catch (\InvalidArgumentException $e) {
            throw $this->invalid('link_url: ' . $e->getMessage());
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function date(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw $this->invalid("{$field} 는 YYYY-MM-DD 날짜이거나 null(기한 없음)입니다.");
        }
        return $value;
    }

    /**
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    private function banner(int $domainId, mixed $bannerId): array
    {
        $row = is_int($bannerId) && $bannerId > 0 ? $this->repository->findRow($bannerId, $domainId) : null;
        if ($row === null) {
            throw new SiteEditorOperationRejectedException('TARGET_NOT_FOUND', '배너를 찾을 수 없습니다: ' . json_encode($bannerId), is_int($bannerId) ? BannerService::RESOURCE . ':' . $bannerId : '');
        }
        return $row;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException('OPERATION_INVALID', $message);
    }
}
