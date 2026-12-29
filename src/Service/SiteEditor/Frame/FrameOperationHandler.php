<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Frame;

use Mublo\Contract\Frame\FrameDraftInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Core\Result\Result;
use Mublo\Core\Theme\FrameOverride;
use Mublo\Service\Domain\DomainSettingsService;
use Mublo\Service\Frame\DomainFrameService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * frame.update·frame.revert 도구 — 사이트 헤더·푸터를 바꿔 게시하거나 파일 스킨으로 되돌린다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | frame.update | {part: header\|footer} | {html_draft: {request, html, css}} |
 * | frame.revert | {part: header\|footer} | {} |
 *
 * 저장은 프레임 편집기와 같은 서비스(DomainFrameService)로 하고, 자원은 그 경로가 기록하는 `frame:<part>` 다.
 * HTML·CSS 는 관리자 프레임 AI 와 같은 마무리(정화·범위 CSS·템플릿 계약 검증)를 거친다. 스크립트는 다루지 않는다 —
 * 게시본에 운영자가 넣은 JS 가 있으면 그대로 둔다.
 */
final class FrameOperationHandler implements SiteEditorOperationHandlerInterface
{
    public const TOOLS = ['frame.update', 'frame.revert'];

    /** 되돌리기 기록에 남기는 행의 열 */
    public const ROW_FIELDS = ['status', 'html', 'css', 'js', 'draft_html', 'draft_css', 'draft_js', 'seeded_from_skin', 'updated_by'];

    public function __construct(
        private readonly DomainFrameService $frames,
        private readonly DomainSettingsService $settings,
        // 없으면 frame.update 를 쓸 수 없다(마무리 규칙 없이 HTML 을 게시하지 않는다).
        private readonly ?FrameDraftInterface $drafts = null
    ) {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true) && ($tool !== 'frame.update' || $this->drafts !== null);
    }

    public function priority(): int
    {
        return 0;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $part = $this->part($operation);
        $input = (array) $operation['input'];
        if ($tool === 'frame.revert') {
            if ($input !== []) {
                throw $this->invalid('frame.revert 의 input 은 빈 객체 {} 입니다.');
            }
            return $operation;
        }
        $this->finalize($context->domainId, $part, $input);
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
            throw new \LogicException('frame tools must run inside a site mutation context.');
        }
        $part = $this->part($operation);
        $domainId = $context->domainId;
        $before = self::row($this->frames->get($domainId, $part));
        $warnings = [];

        if ($operation['tool'] === 'frame.revert') {
            if (($before['status'] ?? null) !== 'published') {
                $warnings[] = self::label($part) . '는 이미 파일 스킨을 쓰고 있습니다.';
            }
            $this->ensure($this->frames->revertToSkin($domainId, $part, $mutation), $part);
        } else {
            $final = $this->finalize($domainId, $part, (array) $operation['input']);
            $warnings = $final['warnings'];
            if ($this->hasUnpublishedDraft($before)) {
                $warnings[] = '게시하지 않은 ' . self::label($part) . ' 초안이 있습니다. 적용하면 초안이 이 내용으로 바뀝니다(되돌리기로 복구할 수 있습니다).';
            }
            if (($before['status'] ?? null) === 'published' && trim((string) $before['js']) !== '') {
                $warnings[] = '운영자가 넣은 ' . self::label($part) . ' 스크립트는 그대로 둡니다. 바뀐 HTML 에서도 동작하는지 확인하세요.';
            }
            $memberId = $context->snapshot['actor']['member_id'] ?? null;
            $this->ensure($this->frames->replacePublished(
                $domainId,
                $part,
                $final['html'],
                $final['css'],
                is_int($memberId) ? $memberId : null,
                $mutation
            ), $part);
        }

        $packages = array_keys(array_filter(
            (array) ($this->settings->getThemeConfig($domainId)[FrameOverride::BUCKET]['packages'] ?? []),
            static fn (mixed $skin): bool => is_string($skin) && $skin !== ''
        ));
        if ($packages !== []) {
            $warnings[] = implode(', ', $packages) . ' 화면은 자체 프레임을 써서 이 변경이 보이지 않을 수 있습니다.';
        }

        $after = self::row($this->frames->get($domainId, $part));
        $published = ($after['status'] ?? null) === 'published';
        return new SiteEditorOperationResult(
            ['part' => $part, 'source' => $published ? 'override' : 'skin'],
            [[
                'resource_id' => 'frame:' . $part,
                'resource_type' => 'frame',
                'restore_phase' => 0,
                'part' => $part,
                'before' => $before,
                'after' => $after,
                // 되돌릴 때 그사이 편집기에서 저장한 초안을 알아보는 데 쓴다(after 는 기록에 남지 않는다).
                'after_draft' => self::draftHash($after),
            ]],
            array_values(array_unique($warnings))
        );
    }

    /**
     * 되돌리기 기록용 행 — 다루는 열만, 없으면 null.
     *
     * @param array<string, mixed>|null $row
     * @return array{status:string,html:?string,css:?string,js:?string,draft_html:?string,draft_css:?string,draft_js:?string,seeded_from_skin:?string,updated_by:?int}|null
     */
    public static function row(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $picked = [];
        foreach (self::ROW_FIELDS as $field) {
            $value = $row[$field] ?? null;
            $picked[$field] = match ($field) {
                'status' => $value === 'published' ? 'published' : 'draft',
                'updated_by' => $value === null ? null : (int) $value,
                default => $value === null ? null : (string) $value,
            };
        }
        /** @var array{status:string,html:?string,css:?string,js:?string,draft_html:?string,draft_css:?string,draft_js:?string,seeded_from_skin:?string,updated_by:?int} $picked */
        return $picked;
    }

    /** @param array<string, mixed>|null $row */
    public static function draftHash(?array $row): string
    {
        return hash('sha256', json_encode([
            $row['draft_html'] ?? null,
            $row['draft_css'] ?? null,
            $row['draft_js'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function label(string $part): string
    {
        return $part === 'header' ? '헤더' : '푸터';
    }

    /** @param array<string, mixed>|null $row 편집기에 저장만 하고 게시하지 않은 작업이 있는가 */
    private function hasUnpublishedDraft(?array $row): bool
    {
        if ($row === null || trim((string) $row['draft_html']) === '') {
            return false;
        }
        return $row['status'] !== 'published'
            || $row['draft_html'] !== $row['html']
            || $row['draft_css'] !== $row['css']
            || $row['draft_js'] !== $row['js'];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{html:string,css:string,warnings:list<string>}
     * @throws SiteEditorOperationRejectedException
     */
    private function finalize(int $domainId, string $part, array $input): array
    {
        $unknown = array_diff(array_keys($input), ['html_draft']);
        $draft = $input['html_draft'] ?? null;
        if ($unknown !== [] || !is_array($draft)
            || !is_string($draft['request'] ?? null) || !is_string($draft['html'] ?? null) || !is_string($draft['css'] ?? null)) {
            throw $this->invalid('frame.update 의 input 은 {html_draft: {request, html, css}} 입니다(문자열).');
        }
        if ($this->drafts === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::TOOL_NOT_SUPPORTED, '헤더·푸터 생성 규칙을 쓸 수 없습니다.');
        }
        try {
            $final = $this->drafts->finalize($domainId, $part, $draft['html'], $draft['css']);
        } catch (\InvalidArgumentException $e) {
            throw SiteEditRejection::of(SiteEditErrorCode::CONTENT_REJECTED, $e->getMessage(), 'frame:' . $part);
        }
        $warnings = [];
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
        return ['html' => $final['html'], 'css' => $final['css'], 'warnings' => $warnings];
    }

    /**
     * @param array<string, mixed> $operation
     * @throws SiteEditorOperationRejectedException
     */
    private function part(array $operation): string
    {
        $target = (array) $operation['target'];
        $part = $target['part'] ?? null;
        if (array_keys($target) !== ['part'] || !is_string($part) || !in_array($part, DomainFrameService::PARTS, true)) {
            throw $this->invalid($operation['tool'] . ' 의 target 은 {part: "header"|"footer"} 입니다.');
        }
        return $part;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result, string $part): void
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage(), 'frame:' . $part);
        }
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
