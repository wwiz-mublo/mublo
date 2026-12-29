<?php
declare(strict_types=1);

namespace Mublo\Plugin\Popup\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Plugin\Popup\Repository\PopupRepository;
use Mublo\Plugin\Popup\Service\PopupService;

/**
 * popup:ID 되돌리기 — 만든 팝업은 지우고, 고친 팝업은 이전 값으로 저장한다.
 *
 * 그 뒤 누가 같은 팝업을 고쳤는지는 엔진이 지문으로 먼저 거른다. 만든 팝업이 이미 지워졌으면 건너뛰고,
 * 고친 팝업이 지워졌으면 되살리지 않고 거절한다.
 */
final class PopupSiteEditRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(
        private readonly PopupService $popups,
        private readonly PopupRepository $repository
    ) {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === PopupService::RESOURCE;
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $before = $snapshot['before'] ?? null;
        $valid = is_int($snapshot['popup_id'] ?? null) && array_key_exists('before', $snapshot)
            && ($before === null || (is_array($before['values'] ?? null) && array_diff(array_keys($before['values']), PopupSiteEditHandler::FIELDS) === []));
        if (!$valid) {
            throw new SiteEditorOperationRejectedException('OPERATION_INVALID', '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Popup restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $domainId = $context->domainId;
        $popupId = (int) $snapshot['popup_id'];
        $resourceId = (string) $snapshot['resource_id'];
        $exists = $this->repository->findById($domainId, $popupId) !== null;
        $before = $snapshot['before'];

        if ($before === null && !$exists) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        if (!$exists) {
            throw new SiteEditorOperationRejectedException('RESTORE_RESOURCE_CHANGED', '고친 팝업이 그 뒤 지워졌습니다.', $resourceId);
        }
        $result = $before === null
            ? $this->popups->delete($domainId, $popupId, $mutation)
            : $this->popups->update($domainId, $popupId, $before['values'], $mutation);
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage(), $resourceId);
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
