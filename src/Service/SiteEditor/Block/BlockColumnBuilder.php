<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Block;

use Mublo\Contract\Block\HtmlBlockDraftInterface;
use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * 변경안의 칸 명세를 블록 저장 payload 로 바꾼다.
 *
 *     {"content_type": "html", "html_draft": {"request": "...", "html": "...", "css": "...", "notes": "..."}, "width": 50}
 *     {"content_type": "<규격이 등록된 타입>", "config": {...}}
 *
 * - html: AI 가 만든 결과를 {@see HtmlBlockDraftInterface::finalize()} 로 정화·스코프 처리한다(정적 HTML·CSS만).
 * - 그 밖의 타입: 콘텐츠 타입 소유자가 등록한 {@see SiteEditorContentSchemaInterface} 로 검증한다.
 *   규격이 없는 타입은 추가·내용 변경을 할 수 없고, 기존 칸은 그대로 보존된다.
 */
final class BlockColumnBuilder
{
    public const MAX_COLUMNS = 4;
    private const SPEC_KEYS = ['index', 'content_type', 'html_draft', 'config', 'width'];

    public function __construct(
        private readonly ?HtmlBlockDraftInterface $htmlDraft = null,
        private readonly ?ContractRegistry $registry = null
    ) {
    }

    /**
     * 변경안 검증 단계: 모양만 본다(AI 결과 정화는 실행 단계).
     *
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function assertSpec(int $domainId, mixed $spec, bool $patch): void
    {
        if (!is_array($spec) || array_is_list($spec) || array_diff(array_keys($spec), self::SPEC_KEYS) !== []) {
            throw $this->invalid('칸 명세의 모양이 올바르지 않습니다.');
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
        return [
            'column_index' => $index,
            'sort_order' => $index,
            'width' => isset($spec['width']) ? self::percent($spec['width']) : null, // 없으면 렌더러가 균등하게 나눈다
            'is_active' => 1,
            'content_type' => $type,
            'content_config' => $this->contentConfig($domainId, $scopeKey, $type, null, $spec, $warnings),
        ];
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
        $changesContent = array_key_exists('html_draft', $spec) || array_key_exists('config', $spec) || $type !== $currentType;
        if ($changesContent && ($current['content_mode'] ?? 'single') === 'stack') {
            throw $this->invalid('여러 콘텐츠를 쌓은 칸의 내용은 바꿀 수 없습니다.');
        }
        if (array_key_exists('width', $spec)) {
            $current['width'] = self::percent($spec['width']);
        }
        if (!$changesContent) {
            return $current;
        }
        $currentConfig = $type === $currentType && is_array($current['content_config'] ?? null) ? $current['content_config'] : null;
        $current['content_type'] = $type;
        unset($current['content_kind'], $current['content_skin'], $current['content_items']);
        $current['content_config'] = $this->contentConfig($domainId, $scopeKey, $type, $currentConfig, $spec, $warnings);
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
     * @param array<string, mixed>|null $currentConfig
     * @param array<string, mixed> $spec
     * @param list<string> $warnings 저장하면서 버린 내용 (누적)
     * @return array<string, mixed>
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    private function contentConfig(int $domainId, string $scopeKey, string $type, ?array $currentConfig, array $spec, array &$warnings): array
    {
        if ($type === 'html') {
            $draft = $spec['html_draft'] ?? null;
            if (!is_array($draft)) {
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

        $schema = $this->schemaFor($type);
        if ($schema === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 사이트 편집으로 만들거나 고칠 수 없습니다.");
        }
        try {
            return $schema->normalize($domainId, $type, $currentConfig, is_array($spec['config'] ?? null) ? $spec['config'] : []);
        } catch (SiteEditorContentRejectedException $e) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $e->getMessage());
        }
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    private function assertTypeAllowed(int $domainId, mixed $type): void
    {
        if (!is_string($type) || $type === '') {
            throw $this->invalid('content_type 이 올바르지 않습니다.');
        }
        if ($type !== 'html' && $this->schemaFor($type) === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, "콘텐츠 타입 {$type} 은 사이트 편집으로 만들거나 고칠 수 없습니다.");
        }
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
