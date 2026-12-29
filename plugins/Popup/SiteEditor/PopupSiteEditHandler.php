<?php
declare(strict_types=1);

namespace Mublo\Plugin\Popup\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorRichText;
use Mublo\Contract\SiteEditor\SiteEditorToolCatalogInterface;
use Mublo\Core\Result\Result;
use Mublo\Plugin\Popup\Repository\PopupRepository;
use Mublo\Plugin\Popup\Service\PopupService;

/**
 * 사이트 편집 도구 popup.add·popup.update — 메인 화면 팝업을 만들고 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | popup.add | {} | {title, content, link_url?, link_target?, position?, width?, height?, display_device?, start_date?, end_date?, hide_duration?, sort_order?, is_active?} |
 * | popup.update | {popup: 팝업ID} | popup.add 와 같은 값 중 고칠 것 |
 *
 * - 저장은 관리자 화면과 같은 PopupService 로 한다(링크 주소 규칙도 같다).
 * - content 는 SiteEditorRichText 로 정화한다(스크립트·iframe·외부 이미지 제거 후 warnings, 태그 없는 글은 문단으로).
 * - 삭제 도구는 없다. 끄기는 is_active: false 또는 end_date. 만든 것은 묶음 되돌리기로만 지운다.
 */
final class PopupSiteEditHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolCatalogInterface
{
    public const TOOLS = ['popup.add', 'popup.update'];

    /** 저장 열(되돌리기 before·미리보기 after 에 이 값만 남긴다) */
    public const FIELDS = [
        'title', 'html_content', 'link_url', 'link_target', 'position', 'width', 'height', 'display_device',
        'start_date', 'end_date', 'hide_duration', 'sort_order', 'is_active',
    ];
    private const INPUT = [
        'title', 'content', 'link_url', 'link_target', 'position', 'width', 'height', 'display_device',
        'start_date', 'end_date', 'hide_duration', 'sort_order', 'is_active',
    ];
    private const INTEGERS = ['width', 'height', 'hide_duration', 'sort_order', 'is_active'];
    private const POSITIONS = ['center', 'top-left', 'top-right', 'bottom-left', 'bottom-right'];
    private const DEVICES = ['all', 'pc', 'mo'];
    private const TARGETS = ['_self', '_blank'];
    private const MAX_CONTENT = 20000;

    /** 관리자 새 팝업 폼과 같은 기본값 */
    private const DEFAULTS = [
        'link_url' => null, 'link_target' => '_self', 'position' => 'center', 'width' => 500, 'height' => 0,
        'display_device' => 'all', 'start_date' => null, 'end_date' => null, 'hide_duration' => 24, 'sort_order' => 0, 'is_active' => 1,
    ];

    public function __construct(
        private readonly PopupService $popups,
        private readonly PopupRepository $repository
    ) {
    }

    public function toolCatalog(): array
    {
        return [
            'popup.add' => [
                'group' => 'popup',
                'target' => '{}',
                'input' => '{title, content, link_url?, link_target?: _self|_blank, position?: center|top-left|top-right|bottom-left|bottom-right, width?: 100~2000, height?: 0(자동)~2000, display_device?: all|pc|mo, start_date?, end_date?: YYYY-MM-DD|null, hide_duration?: 안 보기 시간 0~8760, sort_order?, is_active?}',
                'summary' => '메인 화면(/)에 뜨는 팝업을 만든다. content 는 글 또는 간단한 HTML(스크립트·iframe·외부 이미지는 빠진다). 결과 popup_id.',
            ],
            'popup.update' => [
                'group' => 'popup',
                'target' => '{popup: 팝업ID}',
                'input' => 'popup.add 값 중 고칠 것',
                'summary' => '팝업을 고친다. content 를 고칠 때는 새 내용 전체를 준다. 지우기 대신 is_active:false 나 end_date.',
            ],
        ];
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true);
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
            throw new \LogicException('Popup site edit operations must run inside a site mutation context.');
        }
        [$values, $warnings] = $this->clean($operation, $context);
        $domainId = $context->domainId;

        if ($operation['tool'] === 'popup.add') {
            $created = $this->ensure($this->popups->create($domainId, $values + self::DEFAULTS, $mutation));
            $popup = $this->popup($domainId, (int) $created->get('popup_id'));
            return new SiteEditorOperationResult(['popup_id' => (int) $popup['popup_id']], [self::change($popup, null)], $warnings);
        }

        $popup = $this->popup($domainId, ((array) $operation['target'])['popup']);
        $before = self::pick($popup);
        $merged = $values + $before;
        $this->ensure($this->popups->update($domainId, (int) $popup['popup_id'], $merged, $mutation));
        return new SiteEditorOperationResult(
            ['popup_id' => (int) $popup['popup_id'], 'updated' => array_keys($values)],
            [self::change($this->popup($domainId, (int) $popup['popup_id']), $before)],
            $warnings
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function pick(array $row): array
    {
        $picked = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            $picked[$field] = match (true) {
                in_array($field, self::INTEGERS, true) => (int) $value,
                in_array($field, ['link_url', 'start_date', 'end_date'], true) => $value === null || $value === '' ? null : (string) $value,
                default => (string) $value,
            };
        }
        return $picked;
    }

    /**
     * @param array<string, mixed> $operation
     * @return array{0: array<string, mixed>, 1: list<string>} 저장할 값(저장 열 이름), 경고
     * @throws SiteEditorOperationRejectedException
     */
    private function clean(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];

        if ($tool === 'popup.add' ? $target !== [] : array_keys($target) !== ['popup']) {
            throw $this->invalid($tool . ' 의 target 은 ' . ($tool === 'popup.add' ? '{}' : '{popup}') . ' 입니다.');
        }
        $current = $tool === 'popup.update' && !self::isReference($target['popup'])
            ? self::pick($this->popup($context->domainId, $target['popup']))
            : self::DEFAULTS;
        $unknown = array_diff(array_keys($input), self::INPUT);
        if ($unknown !== []) {
            throw $this->invalid("{$tool} 로 바꿀 수 없는 값입니다: " . implode(', ', $unknown));
        }
        if ($tool === 'popup.add') {
            foreach (['title', 'content'] as $field) {
                if (!array_key_exists($field, $input)) {
                    throw $this->invalid("popup.add 에는 {$field} 가 필요합니다.");
                }
            }
        } elseif ($input === []) {
            throw $this->invalid('popup.update 에는 고칠 값이 필요합니다.');
        }

        $values = [];
        $warnings = [];
        foreach ($input as $field => $value) {
            match ($field) {
                'title' => $values['title'] = $this->plain($value),
                'content' => $values['html_content'] = SiteEditorRichText::clean($value, 'content', self::MAX_CONTENT, $warnings),
                'link_url' => $values['link_url'] = $this->link($value),
                'link_target' => $values['link_target'] = $this->choice($field, $value, self::TARGETS),
                'position' => $values['position'] = $this->choice($field, $value, self::POSITIONS),
                'display_device' => $values['display_device'] = $this->choice($field, $value, self::DEVICES),
                'width' => $values['width'] = $this->integer($field, $value, 100, 2000),
                'height' => $values['height'] = $this->integer($field, $value, 0, 2000),
                'hide_duration' => $values['hide_duration'] = $this->integer($field, $value, 0, 8760),
                'sort_order' => $values['sort_order'] = $this->integer($field, $value, 0, 9999),
                'start_date', 'end_date' => $values[$field] = $this->date($field, $value),
                default => $values['is_active'] = is_bool($value) ? ($value ? 1 : 0) : throw $this->invalid('is_active 는 true/false 입니다.'),
            };
        }
        self::assertPeriod($values + $current);
        return [$values, $warnings];
    }

    /** @throws SiteEditorOperationRejectedException */
    private function plain(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > 200 || preg_match('/[<>\x00-\x1F\x7F]/', $text) === 1) {
            throw $this->invalid('title 은 태그·줄바꿈 없는 1~200자 글입니다.');
        }
        return $text;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function link(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $link = is_string($value) && mb_strlen($value) <= 500 && preg_match('/[\s<>"\x00-\x1F\x7F]/', trim($value)) !== 1
            ? $this->popups->normalizeLinkUrl($value)
            : false;
        if ($link === false) {
            throw $this->invalid('link_url 은 http(s)·mailto·tel 주소나 / 로 시작하는 경로(500자 이하)입니다. 지우려면 null.');
        }
        return $link;
    }

    /**
     * @param list<string> $allowed
     * @throws SiteEditorOperationRejectedException
     */
    private function choice(string $field, mixed $value, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw $this->invalid("{$field} 는 " . implode('·', $allowed) . ' 중 하나입니다.');
        }
        return $value;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function integer(string $field, mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw $this->invalid("{$field} 는 {$min}~{$max} 정수입니다.");
        }
        return $value;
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
     * @param array<string, mixed> $values
     * @throws SiteEditorOperationRejectedException
     */
    private static function assertPeriod(array $values): void
    {
        $start = $values['start_date'] ?? null;
        $end = $values['end_date'] ?? null;
        if ($start !== null && $end !== null && $start > $end) {
            throw new SiteEditorOperationRejectedException('OPERATION_INVALID', "start_date({$start}) 가 end_date({$end}) 보다 늦습니다.");
        }
    }

    /**
     * @param array<string, mixed> $popup
     * @param array<string, mixed>|null $before 새로 만든 팝업이면 null
     * @return array<string, mixed>
     */
    private static function change(array $popup, ?array $before): array
    {
        return [
            'resource_id' => PopupService::RESOURCE . ':' . (int) $popup['popup_id'],
            'resource_type' => PopupService::RESOURCE,
            'restore_phase' => 0,
            'popup_id' => (int) $popup['popup_id'],
            'before' => $before === null ? null : ['values' => $before],
            // 미리보기 overlay 가 팝업 전체를 그린다.
            'after' => self::pick($popup),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    private function popup(int $domainId, mixed $popupId): array
    {
        $row = is_int($popupId) && $popupId > 0 ? $this->repository->findById($domainId, $popupId) : null;
        if ($row === null) {
            throw new SiteEditorOperationRejectedException('TARGET_NOT_FOUND', '팝업을 찾을 수 없습니다: ' . json_encode($popupId), is_int($popupId) ? PopupService::RESOURCE . ':' . $popupId : '');
        }
        return $row;
    }

    /** 앞 operation 결과 참조({"$ref": "op_01.result.popup_id"}) — 엔진이 적용 직전에 값으로 바꾼다. */
    private static function isReference(mixed $value): bool
    {
        return is_array($value) && array_keys($value) === ['$ref'];
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException('OPERATION_INVALID', $message);
    }
}
