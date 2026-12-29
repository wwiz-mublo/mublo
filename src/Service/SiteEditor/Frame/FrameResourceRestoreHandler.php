<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Frame;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Service\Frame\DomainFrameService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * frame 자원(frame:header·frame:footer)을 되돌린다 — 헤더·푸터 행을 적용 전 그대로 되써 넣고 게시 플래그를 맞춘다.
 *
 * 적용 뒤 운영자가 편집기에서 초안만 저장했으면(게시본은 그대로) 그 초안은 남기고 게시 상태만 되돌린다.
 */
final class FrameResourceRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(private readonly DomainFrameService $frames)
    {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === 'frame';
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $part = $snapshot['part'] ?? null;
        $before = $snapshot['before'] ?? null;
        $valid = is_string($part)
            && in_array($part, DomainFrameService::PARTS, true)
            && ($snapshot['resource_id'] ?? null) === 'frame:' . $part
            && array_key_exists('before', $snapshot)
            && is_string($snapshot['after_draft'] ?? null)
            && ($before === null || (is_array($before) && self::validRow($before)));
        if (!$valid) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Frame restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $part = (string) $snapshot['part'];
        /** @var array{status:string,html:?string,css:?string,js:?string,draft_html:?string,draft_css:?string,draft_js:?string,seeded_from_skin:?string,updated_by:?int}|null $row */
        $row = $snapshot['before'];
        $warnings = [];

        $current = FrameOperationHandler::row($this->frames->get($context->domainId, $part));
        if ($current !== null && FrameOperationHandler::draftHash($current) !== $snapshot['after_draft']) {
            // 적용 뒤 편집기에서 저장한 초안 — 버리지 않는다.
            $row ??= [
                'status' => 'draft', 'html' => null, 'css' => null, 'js' => null,
                'draft_html' => null, 'draft_css' => null, 'draft_js' => null,
                'seeded_from_skin' => $current['seeded_from_skin'], 'updated_by' => $current['updated_by'],
            ];
            $row['draft_html'] = $current['draft_html'];
            $row['draft_css'] = $current['draft_css'];
            $row['draft_js'] = $current['draft_js'];
            $warnings[] = '적용 뒤 편집기에 저장한 ' . FrameOperationHandler::label($part) . ' 초안은 그대로 두었습니다.';
        }

        $result = $this->frames->restoreRow($context->domainId, $part, $row, $mutation);
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage(), (string) $snapshot['resource_id']);
        }
        return new SiteEditorOperationResult(['restored' => true], [], $warnings);
    }

    /** @param array<mixed> $row */
    private static function validRow(array $row): bool
    {
        if (array_keys($row) !== FrameOperationHandler::ROW_FIELDS || !in_array($row['status'], ['draft', 'published'], true)) {
            return false;
        }
        foreach ($row as $field => $value) {
            if ($field === 'status') {
                continue;
            }
            $ok = $field === 'updated_by' ? ($value === null || is_int($value)) : ($value === null || is_string($value));
            if (!$ok) {
                return false;
            }
        }
        return true;
    }
}
