<?php
declare(strict_types=1);

namespace Mublo\Contract\Block;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Core\Result\Result;
use Mublo\Entity\Block\BlockPage;

/**
 * 블록 페이지 저장 계약 — 관리자 페이지 화면과 같은 저장 경로(BlockPageService)로 페이지를 만들고 고친다.
 *
 * 바뀐 페이지는 사이트 변경 기록에 `block_page:{page_id}` 자원으로 남는다. 문맥을 넘기면 거기에 담기만 하고,
 * 넘기지 않으면 지금 범위의 주체로 기록한다. 페이지를 만들면 코어가 커밋 뒤에 메뉴 항목을 자동 등록한다.
 *
 * values 키: page_code(만들 때만), page_title, page_description, seo_title, seo_description, seo_keywords,
 * layout_type, use_fullpage, custom_width, sidebar_left_width, sidebar_left_mobile, sidebar_right_width,
 * sidebar_right_mobile, use_header, use_footer, allow_level, is_active.
 */
interface BlockPageMutationInterface
{
    /** 지우지 않은 페이지(비활성 포함). 미리보기 overlay 는 보지 않는다. */
    public function getPage(int $domainId, int $pageId): ?BlockPage;

    /** 새 페이지 코드로 쓸 수 없으면 그 사유, 쓸 수 있으면 null. 지운 페이지가 쓰던 코드도 쓸 수 없다. */
    public function pageCodeProblem(int $domainId, string $pageCode): ?string;

    /** @return Result 성공 data: {page_id: int} */
    public function createPage(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result;

    /** 넘긴 키만 바꾼다. page_code 는 바꾸지 않는다. */
    public function updatePage(int $domainId, int $pageId, array $values, ?SiteMutationContext $mutationContext = null): Result;

    /** 페이지를 지운다. 블록 행이 남아 있으면 실패한다. */
    public function removePage(int $domainId, int $pageId, ?SiteMutationContext $mutationContext = null): Result;
}
