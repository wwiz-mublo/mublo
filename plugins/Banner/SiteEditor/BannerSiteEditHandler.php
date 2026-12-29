<?php
declare(strict_types=1);

namespace Mublo\Plugin\Banner\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolCatalogInterface;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\Service\BannerService;

/**
 * 사이트 편집 도구 banner.update — 배너의 제목·링크·순서·사용 여부·기간을 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | banner.update | {banner: 배너ID} | {title?, link_url?, link_target?, sort_order?, is_active?, start_date?, end_date?} |
 *
 * - 이미지와 패키지 extras 는 고치지 않는다(BannerService::updateFields). 새 배너는 이미지가 있어야 해 이 도구에 없다.
 * - 삭제 도구는 없다. 끄기는 is_active: false 또는 end_date.
 */
final class BannerSiteEditHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolCatalogInterface
{
    public const TOOL = 'banner.update';

    public function __construct(
        private readonly BannerService $banners,
        private readonly BannerRepository $repository
    ) {
    }

    public function toolCatalog(): array
    {
        return [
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
        return $tool === self::TOOL;
    }

    public function priority(): int
    {
        return 0;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $this->clean($operation, $context);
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
        $period = $values + self::pick($banner);
        if ($period['start_date'] !== null && $period['end_date'] !== null && $period['start_date'] > $period['end_date']) {
            throw $this->invalid("start_date({$period['start_date']}) 가 end_date({$period['end_date']}) 보다 늦습니다.");
        }
        return [$values, $banner];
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

    /**
     * http(s)·mailto·tel 주소나 / # ./ 로 시작하는 경로. 스킴 없는 주소(example.com)는 https 를 붙인다.
     *
     * @throws SiteEditorOperationRejectedException
     */
    private function link(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || mb_strlen($url) > 500 || preg_match('/[\s<>"\x00-\x1F\x7F]/', $url) === 1) {
            throw $this->invalid('link_url 은 공백·따옴표 없는 500자 이하 주소입니다. 지우려면 null.');
        }
        if (preg_match('#^([/\#]|\.{1,2}/)#', $url) === 1) {
            return $url;
        }
        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $m) === 1) {
            if (!in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true)) {
                throw $this->invalid('link_url 은 http(s)·mailto·tel 주소나 / 로 시작하는 경로만 쓸 수 있습니다.');
            }
            return $url;
        }
        return 'https://' . $url;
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
