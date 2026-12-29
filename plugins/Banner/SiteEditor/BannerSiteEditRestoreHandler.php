<?php
declare(strict_types=1);

namespace Mublo\Plugin\Banner\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\Service\BannerService;

/**
 * banner:ID 되돌리기 — 고친 기본 값을 이전 값으로 저장한다(이미지·extras 는 처음부터 바꾸지 않았다).
 *
 * 그 뒤 누가 같은 배너를 고쳤는지는 엔진이 지문으로 먼저 거른다. 배너가 지워졌으면 되살리지 않고 거절한다.
 */
final class BannerSiteEditRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(
        private readonly BannerService $banners,
        private readonly BannerRepository $repository
    ) {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === BannerService::RESOURCE;
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $values = $snapshot['before']['values'] ?? null;
        if (!is_int($snapshot['banner_id'] ?? null) || !is_array($values) || array_diff(array_keys($values), BannerService::BASIC_FIELDS) !== []) {
            throw new SiteEditorOperationRejectedException('OPERATION_INVALID', '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Banner restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $bannerId = (int) $snapshot['banner_id'];
        $resourceId = (string) $snapshot['resource_id'];
        if ($this->repository->findRow($bannerId, $context->domainId) === null) {
            throw new SiteEditorOperationRejectedException('RESTORE_RESOURCE_CHANGED', '고친 배너가 그 뒤 지워졌습니다.', $resourceId);
        }
        $result = $this->banners->updateFields($context->domainId, $bannerId, $snapshot['before']['values'], $mutation);
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage(), $resourceId);
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
