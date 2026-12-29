<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Page;

use Mublo\Contract\Block\BlockPageMutationInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * block_page 자원을 되돌린다.
 *
 * - 만든 페이지는 지운다. 그 안의 블록 행과 메뉴는 앞 단계에서 이미 되돌렸다. 그 뒤 다른 행이 들어왔으면 거절한다
 *   (행을 지우는 되돌리기는 하지 않는다). 페이지를 지우면 코어가 자동 등록한 메뉴 항목도 지운다.
 * - 고친 페이지는 도구가 다루는 설정을 이전 값으로 다시 쓴다.
 */
final class PageResourceRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(private readonly BlockPageMutationInterface $pages)
    {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === 'block_page';
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $before = $snapshot['before'] ?? null;
        $valid = is_int($snapshot['page_id'] ?? null) && array_key_exists('before', $snapshot)
            && ($before === null || (is_array($before['values'] ?? null)
                && array_diff(array_keys($before['values']), PageOperationHandler::FIELDS) === []));
        if (!$valid) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Page restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $domainId = $context->domainId;
        $pageId = (int) $snapshot['page_id'];
        $resourceId = (string) $snapshot['resource_id'];
        $page = $this->pages->getPage($domainId, $pageId);

        if ($snapshot['before'] === null) {
            if ($page === null) {
                return new SiteEditorOperationResult(['skipped' => true]);
            }
            $removed = $this->pages->removePage($domainId, $pageId, $mutation);
            if ($removed->isFailure()) {
                throw SiteEditRejection::of(
                    SiteEditErrorCode::RESTORE_RESOURCE_CHANGED,
                    "만든 페이지 {$page->getPageCode()} 에 그 뒤 블록이 들어와 지울 수 없습니다: " . $removed->getMessage(),
                    $resourceId
                );
            }
            return new SiteEditorOperationResult(['restored' => true]);
        }

        if ($page === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, '고친 페이지가 그 뒤 지워졌습니다.', $resourceId);
        }
        $result = $this->pages->updatePage($domainId, $pageId, PageOperationHandler::storage($snapshot['before']['values']), $mutation);
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage(), $resourceId);
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
