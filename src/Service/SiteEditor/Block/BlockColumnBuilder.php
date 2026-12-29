<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Block;

use Mublo\Contract\Block\HtmlBlockDraftInterface;
use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Core\Block\BlockDisplayOptions;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * 변경안의 칸 명세를 블록 저장 payload 로 바꾼다.
 *
 *     {"content_type": "html", "html_draft": {"request": "...", "html": "...", "css": "...", "notes": "..."}, "width": 50}
 *     {"content_type": "board", "skin": "basic", "items": ["notice"], "title": {"show": true, "text": "공지"},
 *      "display": {"pc_count": 5, "pc_style": "slide"}, "config": {...}}
 *
 * - html: AI 가 만든 결과를 {@see HtmlBlockDraftInterface::finalize()} 로 정화·스코프 처리한다(정적 HTML·CSS만).
 * - 공통부(skin·title·display)는 코어가 BlockRegistry 의 capabilities 로 검증한다.
 * - 고유부(items·config)는 콘텐츠 타입 소유자가 등록한 {@see SiteEditorContentSchemaInterface} 가 검증한다.
 *   규격이 없는 타입은 추가·내용 변경을 할 수 없고, 기존 칸은 그대로 보존된다.
 * - 같은 타입을 고칠 때는 준 것만 바꾼다. 타입이 바뀔 때만 이전 스킨·아이템·설정을 버린다.
 */
final class BlockColumnBuilder
{
    public const MAX_COLUMNS = 4;
    private const SPEC_KEYS = ['index', 'content_type', 'html_draft', 'config', 'width', 'skin', 'items', 'images', 'title', 'display'];
    /** 내용을 바꾸는 키 — 여러 콘텐츠를 쌓은 칸에서는 쓸 수 없다 */
    private const CONTENT_KEYS = ['html_draft', 'config', 'skin', 'items', 'images', 'title', 'display'];
    /** 이미지 블록 — 이미지를 AI 자료로 고르는 코어 타입(규격 대신 ImageColumnSpec) */
    private const IMAGE = 'image';
    /** 아이템 하나 칸에 고를 수 있는 상한(타입의 maxItems 가 더 작으면 그것) */
    private const MAX_ITEMS = 50;
    /** snapshot 에 싣는 아이템 후보 상한 — 프롬프트 길이 때문 */
    public const MAX_CANDIDATES = 100;
    /** 검색해서 고르는(lookup) 타입은 snapshot 에 이만큼만 싣고 나머지는 검색 API 로 찾는다 */
    public const LOOKUP_CANDIDATES = 20;
    /** 아이템 검색 API 한 번의 상한 */
    public const MAX_SEARCH = 50;

    /** 제목에서 AI 가 고칠 수 있는 키. 색·글자 크기·제목 이미지는 디자인을 깨기 쉬워 뺀다. */
    private const TITLE_TEXT_LIMITS = ['text' => 100, 'copytext' => 100, 'more_text' => 30];
    private const TITLE_POSITIONS = ['left', 'center', 'right'];
    private const TITLE_URL_LIMIT = 255;
    private const SKIN_PATTERN = '/^[A-Za-z0-9_-]{1,50}$/';

    public function __construct(
        private readonly BlockSkinService $skins,
        private readonly ?HtmlBlockDraftInterface $htmlDraft = null,
        private readonly ?ContractRegistry $registry = null,
        ?SiteImagePublisherInterface $images = null
    ) {
        $this->images = $images === null ? null : new ImageColumnSpec($images);
    }

    /** 없으면 이미지 블록을 만들거나 고칠 수 없다(공개 사본을 만들 수 없다). */
    private readonly ?ImageColumnSpec $images;

    /**
     * 변경안 검증 단계: 모양만 본다(AI 결과 정화·존재 확인은 실행 단계).
     *
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function assertSpec(int $domainId, mixed $spec, bool $patch): void
    {
        if (!is_array($spec) || array_is_list($spec) || array_diff(array_keys($spec), self::SPEC_KEYS) !== []) {
            throw $this->invalid('칸 명세의 모양이 올바르지 않습니다. 쓸 수 있는 키: ' . implode(', ', self::SPEC_KEYS));
        }
        if ($patch) {
            if (!is_int($spec['index'] ?? null) || $spec['index'] < 0 || $spec['index'] >= self::MAX_COLUMNS) {
                throw $this->invalid('칸 수정에는 0부터 시작하는 index 가 필요합니다.');
            }
        } elseif (array_key_exists('index', $spec)) {
            throw $this->invalid('새 칸에는 index 를 쓰지 않습니다. 목록 순서가 칸 순서입니다.');
        }
        if (array_key_exists('width', $spec) && (!is_int($spec['width']) || $spec['width'] < 1 || $spec['width'] > 100)) {
            throw $this->invalid('width 는 1~100 정수여야 합니다.');
        }
        $type = $spec['content_type'] ?? null;
        if (!$patch && !is_string($type)) {
            throw $this->invalid('새 칸에는 content_type 이 필요합니다.');
        }
        if ($type !== null) {
            $this->assertTypeAllowed($domainId, $type);
        }
        if (array_key_exists('html_draft', $spec)) {
            $draft = $spec['html_draft'];
            if (($type ?? 'html') !== 'html' || !is_array($draft)
                || !is_string($draft['request'] ?? null) || !is_string($draft['html'] ?? null) || !is_string($draft['css'] ?? null)) {
                throw $this->invalid('html_draft 는 html 칸에서 request·html·css 문자열로 줍니다.');
            }
        }
        if (array_key_exists('config', $spec) && (!is_array($spec['config']) || ($type ?? null) === 'html')) {
            throw $this->invalid('config 는 규격이 등록된 콘텐츠 타입에서 객체로 줍니다.');
        }
        if (array_key_exists('skin', $spec) && (!is_string($spec['skin']) || preg_match(self::SKIN_PATTERN, $spec['skin']) !== 1 || $type === 'html')) {
            throw $this->invalid('skin 은 스킨을 고르는 콘텐츠 타입에서 스킨 이름 문자열로 줍니다.');
        }
        if (array_key_exists('items', $spec)) {
            $items = $spec['items'];
            if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ITEMS || $type === 'html') {
                throw $this->invalid('items 는 아이템을 고르는 콘텐츠 타입에서 id 목록으로 줍니다(최대 ' . self::MAX_ITEMS . '개).');
            }
            foreach ($items as $id) {
                // 같은 변경안에서 앞 작업이 만든 것(새 배너 등)은 {"$ref": "op_01.result.banner_id"} 로 가리킨다.
                if ((!is_string($id) || $id === '') && !is_int($id) && !(is_array($id) && ReferenceResolver::isReference($id))) {
                    throw $this->invalid('items 의 각 값은 아이템 id(문자열)입니다.');
                }
            }
        }
        if (array_key_exists('images', $spec)) {
            if (($type ?? self::IMAGE) !== self::IMAGE || $this->images === null) {
                throw $this->invalid('images 는 이미지 칸(content_type: image)에서만 씁니다.');
            }
            $this->images->assert($domainId, $spec['images'], $patch);
        } elseif (!$patch && $type === self::IMAGE) {
            throw $this->invalid('새 이미지 칸에는 images 가 필요합니다.');
        }
        foreach (['title', 'display'] as $key) {
            if (array_key_exists($key, $spec) && (!is_array($spec[$key]) || ($spec[$key] !== [] && array_is_list($spec[$key])))) {
                throw $this->invalid("{$key} 는 객체로 줍니다.");
            }
        }
    }

    /**
     * 새 칸 payload.
     *
     * @param array<string, mixed> $spec
     * @param list<string> $warnings 저장하면서 버린 내용 (누적)
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function build(int $domainId, string $scopeKey, array $spec, int $index, array &$warnings = []): array
    {
        $type = (string) $spec['content_type'];
        $column = [
            'column_index' => $index,
            'sort_order' => $index,
            'width' => isset($spec['width']) ? self::percent($spec['width']) : null, // 없으면 렌더러가 균등하게 나눈다
            'is_active' => 1,
            'content_type' => $type,
        ] + $this->content($domainId, $scopeKey, $type, null, $spec, $warnings);
        if (array_key_exists('title', $spec)) {
            $column['title_config'] = $this->title(null, $spec['title']);
        }
        return $column;
    }

    /**
     * 기존 칸에 수정을 합친 payload. 내용 수정이 없으면 기존 내용을 그대로 둔다.
     *
     * @param array<string, mixed> $current 기존 칸(portable 형식)
     * @param array<string, mixed> $spec
     * @param list<string> $warnings 저장하면서 버린 내용 (누적)
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function patch(int $domainId, string $scopeKey, array $current, array $spec, array &$warnings = []): array
    {
        $currentType = (string) ($current['content_type'] ?? '');
        $type = is_string($spec['content_type'] ?? null) ? $spec['content_type'] : $currentType;
        $changesContent = $type !== $currentType || array_intersect(self::CONTENT_KEYS, array_keys($spec)) !== [];
        if ($changesContent && ($current['content_mode'] ?? 'single') === 'stack') {
            throw $this->invalid('여러 콘텐츠를 쌓은 칸의 내용은 바꿀 수 없습니다.');
        }
        if (array_key_exists('width', $spec)) {
            $current['width'] = self::percent($spec['width']);
        }
        if (!$changesContent) {
            return $current;
        }
        if ($type !== $currentType) {
            // 다른 타입의 스킨·아이템·설정은 새 타입에서 뜻이 없다. 제목 줄은 칸에 속하므로 둔다.
            unset($current['content_kind'], $current['content_skin'], $current['content_items'], $current['content_config']);
            $current['content_type'] = $type;
            $current = array_replace($current, $this->content($domainId, $scopeKey, $type, null, $spec, $warnings));
        } else {
            $current = array_replace($current, $this->content($domainId, $scopeKey, $type, $current, $spec, $warnings));
        }
        if (array_key_exists('title', $spec)) {
            $current['title_config'] = $this->title(self::decoded($current['title_config'] ?? null), $spec['title']);
        }
        return $current;
    }

    /** 변경안의 너비(1~100 정수)를 저장 형식으로. 저장된 값은 CSS 에 그대로 쓰여 단위가 있어야 한다. */
    private static function percent(int $width): string
    {
        return $width . '%';
    }

    /** @param array<string, mixed> $column */
    public static function isInclude(array $column): bool
    {
        if (($column['content_type'] ?? null) === 'include') {
            return true;
        }
        foreach (is_array($column['contents'] ?? null) ? $column['contents'] : [] as $content) {
            if (is_array($content) && ($content['content_type'] ?? null) === 'include') {
                return true;
            }
        }
        return false;
    }

    /**
     * 칸의 콘텐츠 필드(content_config, 그리고 타입에 따라 content_skin·content_items).
     *
     * @param array<string, mixed>|null $current 같은 타입의 기존 칸. 새 칸·타입 변경이면 null
     * @param array<string, mixed> $spec
     * @param list<string> $warnings
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function content(int $domainId, string $scopeKey, string $type, ?array $current, array $spec, array &$warnings): array
    {
        $capabilities = $this->capabilities($type);
        $currentConfig = $current === null ? null : (self::decoded($current['content_config'] ?? null) ?? []);
        [$common, $own] = self::splitConfig($currentConfig ?? []);
        try {
            $display = BlockDisplayOptions::normalize($capabilities, is_array($spec['display'] ?? null) ? $spec['display'] : []);
        } catch (\InvalidArgumentException $e) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $e->getMessage());
        }

        if ($type === 'html') {
            return ['content_config' => array_replace($common, $display, $this->html($domainId, $scopeKey, $currentConfig, $spec, $warnings))];
        }
        if ($type === self::IMAGE) {
            return $this->image($domainId, $current, $currentConfig, $common, $display, $spec, $warnings);
        }

        $schema = $this->schemaFor($type);
        if ($schema === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 사이트 편집으로 만들거나 고칠 수 없습니다.");
        }
        try {
            $own = $schema->normalizeConfig($domainId, $type, $currentConfig === null ? null : $own, is_array($spec['config'] ?? null) ? $spec['config'] : []);
        } catch (SiteEditorContentRejectedException $e) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $e->getMessage());
        }
        // 고유 설정이 공통 키를 덮어쓰지 못하게 한다. 공통 키는 코어 소관이다.
        $own = array_diff_key($own, array_flip(BlockDisplayOptions::allKeys()));
        $base = $currentConfig === null ? BlockDisplayOptions::DEFAULTS : $common;

        $fields = ['content_config' => array_replace($base, $display, $own)];
        $skin = $this->skin($type, $capabilities, $current, $spec);
        if ($skin !== null) {
            $fields['content_skin'] = $skin;
        }
        $items = $this->items($domainId, $type, $capabilities, $schema, $current, $spec);
        if ($items !== null) {
            $fields['content_items'] = $items;
        }
        return $fields;
    }

    /**
     * 이미지 칸 — 표시 설정은 공통부, 이미지 목록은 content_items(관리자 이미지 편집과 같은 모양).
     *
     * @param array<string, mixed>|null $current
     * @param array<string, mixed>|null $currentConfig
     * @param array<string, mixed> $common
     * @param array<string, mixed> $display
     * @param array<string, mixed> $spec
     * @param list<string> $warnings
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function image(int $domainId, ?array $current, ?array $currentConfig, array $common, array $display, array $spec, array &$warnings): array
    {
        if ($this->images === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, '이 사이트에서는 이미지 칸을 사이트 편집으로 만들 수 없습니다.');
        }
        foreach (['config', 'skin', 'items'] as $key) {
            if (array_key_exists($key, $spec)) {
                throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "이미지 칸은 {$key} 를 쓰지 않습니다. 이미지는 images 로 줍니다.");
            }
        }
        $fields = ['content_config' => array_replace($currentConfig === null ? BlockDisplayOptions::DEFAULTS : $common, $display)];
        if (array_key_exists('images', $spec)) {
            // 타입을 바꾸는 고치기는 검증 단계에서 images 를 보지 못했을 수 있어 다시 본다.
            $this->images->assert($domainId, $spec['images'], $current !== null);
            $existing = $current === null ? [] : array_values(self::decoded($current['content_items'] ?? null) ?? []);
            $fields['content_items'] = $this->images->build($domainId, $spec['images'], $existing, $warnings);
        } elseif ($current === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, '새 이미지 칸에는 images 가 필요합니다.');
        }
        return $fields;
    }

    /**
     * @param array<string, mixed>|null $currentConfig
     * @param array<string, mixed> $spec
     * @param list<string> $warnings
     * @return array{html: string, css: string}
     */
    private function html(int $domainId, string $scopeKey, ?array $currentConfig, array $spec, array &$warnings): array
    {
        $draft = $spec['html_draft'] ?? null;
        if (!is_array($draft)) {
            if ($currentConfig !== null) {
                // 제목·표시 설정만 고치는 수정 — 본문은 그대로 둔다.
                return ['html' => (string) ($currentConfig['html'] ?? ''), 'css' => (string) ($currentConfig['css'] ?? '')];
            }
            throw $this->invalid('html 칸 내용은 html_draft 로 줍니다.');
        }
        if ($this->htmlDraft === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::TOOL_NOT_SUPPORTED, 'HTML 블록 생성 규칙을 쓸 수 없습니다.');
        }
        try {
            $final = $this->htmlDraft->finalize(
                $domainId,
                $scopeKey,
                (string) $draft['request'],
                ['html' => (string) $draft['html'], 'css' => (string) $draft['css'], 'notes' => (string) ($draft['notes'] ?? '')],
                $currentConfig !== null
                    ? ['html' => (string) ($currentConfig['html'] ?? ''), 'css' => (string) ($currentConfig['css'] ?? '')]
                    : null
            );
        } catch (\InvalidArgumentException $e) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $e->getMessage());
        }
        foreach ($final['warnings'] as $warning) {
            // 관리자 편집 화면의 진단을 보라는 요약이다. 아래에서 오류를 그대로 전한다.
            if (!str_starts_with($warning, '[반응형 검사]')) {
                $warnings[] = $warning;
            }
        }
        foreach ((array) ($final['audit']['errors'] ?? []) as $error) {
            if (is_string($error['message'] ?? null)) {
                $warnings[] = $error['message'];
            }
        }
        return ['html' => $final['html'], 'css' => $final['css']];
    }

    /**
     * @param array<string, bool> $capabilities
     * @param array<string, mixed>|null $current
     * @param array<string, mixed> $spec
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function skin(string $type, array $capabilities, ?array $current, array $spec): ?string
    {
        $wanted = $spec['skin'] ?? null;
        if (!($capabilities['skin'] ?? false)) {
            if ($wanted !== null) {
                throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 스킨을 고르지 않습니다.");
            }
            return null;
        }
        if ($wanted === null && $current !== null && is_string($current['content_skin'] ?? null) && $current['content_skin'] !== '') {
            return $current['content_skin'];
        }
        // 최고관리자 전용 스킨(super_)은 고를 수 없다. 이미 쓰고 있는 것은 위에서 그대로 둔다.
        $installed = $this->installedSkins($type);
        if ($wanted === null) {
            $default = $this->skins->getDefaultSkinName($type);
            $wanted = in_array($default, $installed, true) ? $default : ($installed[0] ?? null);
            if ($wanted === null) {
                throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 에 설치된 스킨이 없습니다.");
            }
            return $wanted;
        }
        if (!in_array($wanted, $installed, true)) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::CONTENT_REJECTED,
                "콘텐츠 타입 {$type} 에 없는 스킨입니다: {$wanted}. 쓸 수 있는 스킨: " . implode(', ', $installed)
            );
        }
        return $wanted;
    }

    /**
     * @param array<string, bool> $capabilities
     * @param array<string, mixed>|null $current
     * @param array<string, mixed> $spec
     * @return list<mixed>|null
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function items(int $domainId, string $type, array $capabilities, SiteEditorContentSchemaInterface $schema, ?array $current, array $spec): ?array
    {
        $wanted = $spec['items'] ?? null;
        if (!($capabilities['items'] ?? false)) {
            if ($wanted !== null) {
                throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 아이템을 고르지 않습니다.");
            }
            return null;
        }
        if ($wanted === null) {
            if ($current !== null) {
                return null; // 그대로 둔다
            }
            $wanted = [];
        }
        $describe = $schema->describe($domainId, $type);
        $min = (int) ($describe['items']['min'] ?? 0);
        $max = $this->maxItems($type);
        if (count($wanted) < $min) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 에는 아이템을 {$min}개 이상 골라야 합니다(items).");
        }
        if (count($wanted) > $max) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 아이템을 {$max}개까지 고를 수 있습니다.");
        }
        if ($wanted === []) {
            return [];
        }
        try {
            return $schema->normalizeItems($domainId, $type, array_map('strval', $wanted));
        } catch (SiteEditorContentRejectedException $e) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $e->getMessage());
        }
    }

    /**
     * 제목 줄. 준 키만 기존 값에 합친다.
     *
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function title(?array $current, mixed $patch): array
    {
        $title = $current ?? [];
        foreach (is_array($patch) ? $patch : [] as $key => $value) {
            $title[$key] = match ($key) {
                'show' => is_bool($value) ? $value : throw $this->rejected('title.show 는 true/false 입니다.'),
                'text', 'copytext', 'more_text' => is_string($value) && mb_strlen($value) <= self::TITLE_TEXT_LIMITS[$key]
                    ? trim(strip_tags($value))
                    : throw $this->rejected("title.{$key} 는 " . self::TITLE_TEXT_LIMITS[$key] . '자 이하 문자열입니다.'),
                'position' => in_array($value, self::TITLE_POSITIONS, true)
                    ? $value
                    : throw $this->rejected('title.position 은 ' . implode('/', self::TITLE_POSITIONS) . ' 중 하나입니다.'),
                'more_url' => self::isSafeUrl($value)
                    ? $value
                    : throw $this->rejected('title.more_url 은 / 로 시작하는 사이트 경로나 http(s) 주소입니다(빈 문자열이면 더보기 없음).'),
                default => throw $this->rejected("title 에서 고칠 수 없는 키입니다: {$key}. 쓸 수 있는 키: show, text, copytext, position, more_url, more_text"),
            };
        }
        return $title;
    }

    private static function isSafeUrl(mixed $value): bool
    {
        if (!is_string($value) || strlen($value) > self::TITLE_URL_LIMIT || preg_match('/[\s"<>\\\\]/', $value) === 1) {
            return false;
        }
        return $value === ''
            || (str_starts_with($value, '/') && !str_starts_with($value, '//'))
            || preg_match('#^https?://[^/]#i', $value) === 1;
    }

    // ------------------------------------------------------------------
    // snapshot — 앱의 AI 가 고를 수 있는 것과 지금 칸의 모습
    // ------------------------------------------------------------------

    /**
     * 콘텐츠 타입 설명. 규격이 없으면 null.
     *
     * @return array<string, mixed>|null
     */
    public function describeType(int $domainId, string $type): ?array
    {
        if ($type === self::IMAGE && $this->images !== null) {
            return [
                'content_type' => $type,
                'title' => (string) (BlockRegistry::getContentType($type)['title'] ?? $type),
                'editable' => true,
                'images' => ImageColumnSpec::DESCRIPTION,
                'display' => BlockDisplayOptions::keysFor($this->capabilities($type)),
                'note' => ImageColumnSpec::NOTE,
            ];
        }
        $schema = $this->schemaFor($type);
        if ($type === 'html' || $schema === null) {
            return null;
        }
        $capabilities = $this->capabilities($type);
        $own = $schema->describe($domainId, $type);
        $entry = [
            'content_type' => $type,
            'title' => (string) (BlockRegistry::getContentType($type)['title'] ?? $type),
            'editable' => true,
        ];
        if ($capabilities['skin'] ?? false) {
            $entry['skins'] = $this->installedSkins($type);
        }
        if ($capabilities['items'] ?? false) {
            $items = array_replace(['mode' => 'none'], is_array($own['items'] ?? null) ? $own['items'] : []);
            $items['max'] = $this->maxItems($type);
            if ($items['mode'] !== 'none') {
                $limit = $items['mode'] === 'lookup' ? self::LOOKUP_CANDIDATES : self::MAX_CANDIDATES;
                $candidates = $schema->itemCandidates($domainId, $type, null, $limit + 1);
                $items['candidates'] = array_slice($candidates, 0, $limit);
                if (count($candidates) > $limit) {
                    $items['more'] = true; // 후보 밖의 id 도 쓸 수 있다(데스크톱 앱은 검색 API 로 찾는다)
                }
            }
            $entry['items'] = $items;
        }
        // 키 이름만 싣는다. 값의 범위는 snapshot 의 display_fields 에 한 번만 있다(타입마다 되풀이하면 프롬프트가 넘친다).
        $display = BlockDisplayOptions::keysFor($capabilities);
        if ($display !== []) {
            $entry['display'] = $display;
        }
        if (is_array($own['config'] ?? null) && $own['config'] !== []) {
            $entry['config'] = $own['config'];
        }
        if (is_string($own['note'] ?? null) && $own['note'] !== '') {
            $entry['note'] = $own['note'];
        }
        return $entry;
    }

    /**
     * 아이템 검색 — snapshot 후보 밖의 아이템(상품 등)을 찾는다.
     *
     * @return list<array{id: string, label: string}>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException 아이템을 고르지 않거나 규격이 없는 타입
     */
    public function searchItems(int $domainId, string $type, ?string $query, int $limit): array
    {
        $schema = $type === 'html' ? null : $this->schemaFor($type);
        if ($schema === null || !($this->capabilities($type)['items'] ?? false)
            || ($schema->describe($domainId, $type)['items']['mode'] ?? 'none') === 'none') {
            throw $this->invalid("콘텐츠 타입 {$type} 은 사이트 편집에서 아이템을 고르지 않습니다.");
        }
        return array_slice($schema->itemCandidates($domainId, $type, $query, max(1, min($limit, self::MAX_SEARCH))), 0, self::MAX_SEARCH);
    }

    /**
     * 칸의 지금 모습을 칸 명세와 같은 키로.
     *
     * @param array<string, mixed> $column 저장된 칸(portable 형식)
     * @return array<string, mixed>
     */
    public function describeColumn(int $domainId, array $column): array
    {
        $type = (string) ($column['content_type'] ?? '');
        $capabilities = $this->capabilities($type);
        $config = self::decoded($column['content_config'] ?? null) ?? [];
        [$common, $own] = self::splitConfig($config);
        $view = [];
        $title = self::decoded($column['title_config'] ?? null);
        if ($title !== null) {
            $view['title'] = array_intersect_key($title, array_flip(['show', 'text', 'copytext', 'position', 'more_url', 'more_text']));
        }
        if ($type === 'html') {
            $view['html'] = (string) ($config['html'] ?? '');
            $view['css'] = (string) ($config['css'] ?? '');
        } elseif ($type === self::IMAGE) {
            $view['images'] = ImageColumnSpec::describe(array_values(self::decoded($column['content_items'] ?? null) ?? []));
        } else {
            if (($capabilities['skin'] ?? false) && is_string($column['content_skin'] ?? null)) {
                $view['skin'] = $column['content_skin'];
            }
            if ($capabilities['items'] ?? false) {
                $view['items'] = $this->itemLabels($domainId, $type, self::decoded($column['content_items'] ?? null) ?? []);
            }
            if ($own !== []) {
                $view['config'] = $own;
            }
        }
        $display = array_intersect_key($common, array_flip(BlockDisplayOptions::keysFor($capabilities)));
        if ($display !== []) {
            $view['display'] = $display;
        }
        return $view;
    }

    /**
     * @param array<mixed> $stored
     * @return list<array{id: string, label?: string}>
     */
    private function itemLabels(int $domainId, string $type, array $stored): array
    {
        $schema = $this->schemaFor($type);
        $labels = [];
        if ($schema !== null && ($schema->describe($domainId, $type)['items']['mode'] ?? 'none') === 'list') {
            $labels = array_column($schema->itemCandidates($domainId, $type, null, self::MAX_CANDIDATES), 'label', 'id');
        }
        $items = [];
        foreach ($stored as $item) {
            $id = is_array($item) ? (string) ($item['id'] ?? '') : (string) $item;
            if ($id === '') {
                continue;
            }
            // 검색형 타입은 저장할 때 이름을 함께 담는다(관리자 화면과 같은 모양).
            $label = $labels[$id] ?? (is_array($item) && is_string($item['label'] ?? null) ? $item['label'] : null);
            $items[] = $label !== null ? ['id' => $id, 'label' => (string) $label] : ['id' => $id];
        }
        return $items;
    }

    /** @return array<string, bool> */
    private function capabilities(string $type): array
    {
        $capabilities = BlockRegistry::getContentType($type)['options']['capabilities'] ?? null;
        return is_array($capabilities) ? $capabilities : [];
    }

    private function maxItems(string $type): int
    {
        $max = (int) (BlockRegistry::getContentType($type)['options']['maxItems'] ?? 0);
        return $max > 0 ? min($max, self::MAX_ITEMS) : self::MAX_ITEMS;
    }

    /** @return list<string> */
    private function installedSkins(string $type): array
    {
        return array_values(array_map(static fn (array $skin): string => (string) $skin['value'], $this->skins->getSkinList($type)));
    }

    /**
     * content_config 를 공통 키와 고유 키로 나눈다.
     *
     * @param array<string, mixed> $config
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function splitConfig(array $config): array
    {
        $commonKeys = array_flip(BlockDisplayOptions::allKeys());
        return [array_intersect_key($config, $commonKeys), array_diff_key($config, $commonKeys)];
    }

    /** @return array<mixed>|null 저장 형식에 따라 배열이거나 JSON 문자열이다 */
    private static function decoded(mixed $value): ?array
    {
        if (is_string($value) && $value !== '') {
            $value = json_decode($value, true);
        }
        return is_array($value) ? $value : null;
    }

    private function rejected(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $message);
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function assertTypeAllowed(int $domainId, mixed $type): void
    {
        if (!is_string($type) || $type === '') {
            throw $this->invalid('content_type 이 올바르지 않습니다.');
        }
        if (!$this->isEditable($type)) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 사이트 편집으로 만들거나 고칠 수 없습니다.");
        }
    }

    /** 사이트 편집으로 만들고 내용을 고칠 수 있는 타입인가(html·이미지·규격이 등록된 타입). */
    public function isEditable(string $type): bool
    {
        return $type === 'html' || ($type === self::IMAGE ? $this->images !== null : $this->schemaFor($type) !== null);
    }

    public function schemaFor(string $type): ?SiteEditorContentSchemaInterface
    {
        if ($this->registry === null) {
            return null;
        }
        foreach ($this->registry->keys(SiteEditorContentSchemaInterface::class) as $key) {
            $schema = $this->registry->get(SiteEditorContentSchemaInterface::class, $key);
            if ($schema instanceof SiteEditorContentSchemaInterface && $schema->supports($type)) {
                return $schema;
            }
        }
        return null;
    }

    private function invalid(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
