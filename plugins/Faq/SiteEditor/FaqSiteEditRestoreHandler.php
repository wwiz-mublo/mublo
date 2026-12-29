<?php
declare(strict_types=1);

namespace Mublo\Plugin\Faq\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Plugin\Faq\Repository\FaqRepository;
use Mublo\Plugin\Faq\Service\FaqService;

/**
 * faq_category·faq_item 자원을 되돌린다.
 *
 * - 만든 항목은 지운다. 고친 항목은 도구가 다루는 값을 이전 값으로 다시 쓴다.
 * - 만든 분류는 그 안의 항목을 먼저 되돌린 뒤 지운다. 그 사이 다른 항목이 들어왔으면 거절한다
 *   (분류를 지우면 항목도 함께 지워지므로).
 */
final class FaqSiteEditRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    private const CATEGORY_FIELDS = ['category_name', 'sort_order', 'is_active'];

    public function __construct(
        private readonly FaqService $faq,
        private readonly FaqRepository $repository
    ) {
    }

    public function supportsResource(string $resourceType): bool
    {
        return in_array($resourceType, [FaqService::CATEGORY_RESOURCE, FaqService::ITEM_RESOURCE], true);
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $before = $snapshot['before'] ?? null;
        [$idKey, $fields] = ($snapshot['resource_type'] ?? null) === FaqService::CATEGORY_RESOURCE
            ? ['category_id', self::CATEGORY_FIELDS]
            : ['faq_id', FaqSiteEditHandler::ITEM_FIELDS];
        $valid = is_int($snapshot[$idKey] ?? null) && array_key_exists('before', $snapshot)
            && ($before === null || (is_array($before['values'] ?? null) && array_diff(array_keys($before['values']), $fields) === []));
        if (!$valid) {
            throw new SiteEditorOperationRejectedException('OPERATION_INVALID', '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('FAQ restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $domainId = $context->domainId;
        $resourceId = (string) $snapshot['resource_id'];
        $before = $snapshot['before'];

        if ($snapshot['resource_type'] === FaqService::CATEGORY_RESOURCE) {
            $categoryId = (int) $snapshot['category_id'];
            if ($this->repository->findCategory($categoryId, $domainId) === null) {
                return new SiteEditorOperationResult(['skipped' => true]);
            }
            if ($before === null) {
                if ($this->repository->findItems($domainId, $categoryId) !== []) {
                    throw new SiteEditorOperationRejectedException('RESTORE_RESOURCE_CHANGED', '만든 FAQ 분류에 그 뒤 다른 질문이 들어와 지울 수 없습니다.', $resourceId);
                }
                $result = $this->faq->deleteCategory($domainId, $categoryId, $mutation);
            } else {
                $result = $this->faq->updateCategory($domainId, $categoryId, $before['values'], $mutation);
            }
        } else {
            $faqId = (int) $snapshot['faq_id'];
            $exists = $this->repository->findItem($faqId, $domainId) !== null;
            if ($before === null && !$exists) {
                return new SiteEditorOperationResult(['skipped' => true]);
            }
            if (!$exists) {
                throw new SiteEditorOperationRejectedException('RESTORE_RESOURCE_CHANGED', '고친 FAQ 항목이 그 뒤 지워졌습니다.', $resourceId);
            }
            $result = $before === null
                ? $this->faq->deleteItem($domainId, $faqId, $mutation)
                : $this->faq->updateItem($domainId, $faqId, $before['values'], $mutation);
        }
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage(), $resourceId);
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
