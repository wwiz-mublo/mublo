<?php
declare(strict_types=1);

namespace Mublo\Service\Block;

use Mublo\Contract\Block\BlockPageMutationInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Core\Result\Result;
use Mublo\Entity\Block\BlockPage;
use Mublo\Repository\Block\BlockPageRepository;

/**
 * 저장 경로(BlockPageService)는 관리자 폼을 받으므로 빠진 사용 여부 키를 0 으로 저장한다.
 * 계약은 "넘긴 키만 바꾼다"이므로, 빠진 키는 만들 때 DB 기본값으로, 고칠 때 지금 값으로 채워 넘긴다.
 */
final class BlockPageMutationGateway implements BlockPageMutationInterface
{
    /** 폼 정규화가 빠지면 0 으로 저장하는 키와 그 DB 기본값. */
    private const FLAG_DEFAULTS = [
        'use_header' => 1,
        'use_footer' => 1,
        'is_active' => 1,
        'sidebar_left_mobile' => 0,
        'sidebar_right_mobile' => 0,
    ];

    public function __construct(
        private readonly BlockPageService $pages,
        private readonly BlockPageRepository $repository
    ) {
    }

    public function getPage(int $domainId, int $pageId): ?BlockPage
    {
        $page = $pageId > 0 ? $this->repository->find($pageId) : null;
        return $page !== null && $page->getDomainId() === $domainId && !$page->isDeleted() ? $page : null;
    }

    public function pageCodeProblem(int $domainId, string $pageCode): ?string
    {
        $validation = $this->pages->validateCode($pageCode);
        if (!$validation['valid']) {
            return (string) $validation['message'];
        }
        // uk_domain_code 는 지운 페이지까지 막는다.
        return $this->repository->findByCodeIncludingDeleted($domainId, $pageCode) !== null ? '이미 사용중인 코드입니다.' : null;
    }

    public function createPage(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        return $this->pages->createPage($domainId, $values + self::FLAG_DEFAULTS, $mutationContext);
    }

    public function updatePage(int $domainId, int $pageId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        unset($values['page_code']);
        $page = $this->getPage($domainId, $pageId);
        if ($page === null) {
            return Result::failure('페이지를 찾을 수 없습니다.');
        }
        $current = array_map(static fn (mixed $v): int => $v ? 1 : 0, array_intersect_key($page->toArray(), self::FLAG_DEFAULTS));
        return $this->pages->updatePage($pageId, $values + $current, $domainId, $mutationContext);
    }

    public function removePage(int $domainId, int $pageId, ?SiteMutationContext $mutationContext = null): Result
    {
        return $this->pages->deletePage($pageId, $domainId, $mutationContext);
    }
}
