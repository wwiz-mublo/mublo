<?php
declare(strict_types=1);

namespace Mublo\Service\Block;

use Mublo\Entity\Block\BlockPage;

/**
 * 이번 요청에서 블록 페이지를 운영 DB 대신 미리보기 값으로 읽게 한다(사이트 편집 미리보기).
 *
 * 새 페이지는 음수 임시 ID 로 둔다 — 롤백된 ID 는 운영 페이지가 아니다. 그 페이지의 블록 행은
 * BlockReadOverlay 에 같은 음수 ID 로 등록한다. 요청이 끝나면 사라진다.
 */
final class BlockPageReadOverlay
{
    /** @var array<int, array<int, BlockPage>> domain → page_id → 페이지 */
    private array $pages = [];

    /** @param list<BlockPage> $pages 바뀌었거나 새로 만든 페이지의 최종 모습 */
    public function replacePages(int $domainId, array $pages): void
    {
        $this->pages[$domainId] = [];
        foreach ($pages as $page) {
            $this->pages[$domainId][$page->getPageId()] = $page;
        }
    }

    public function clear(): void
    {
        $this->pages = [];
    }

    public function page(int $pageId): ?BlockPage
    {
        foreach ($this->pages as $pages) {
            if (isset($pages[$pageId])) {
                return $pages[$pageId];
            }
        }
        return null;
    }

    public function pageByCode(int $domainId, string $pageCode): ?BlockPage
    {
        foreach ($this->pages[$domainId] ?? [] as $page) {
            if ($page->getPageCode() === $pageCode) {
                return $page;
            }
        }
        return null;
    }

    /**
     * 운영 목록에 미리보기 값을 덧씌운다. 덧씌울 것이 없으면 null.
     *
     * @param list<BlockPage> $live
     * @return list<BlockPage>|null
     */
    public function pages(int $domainId, array $live): ?array
    {
        $overlay = $this->pages[$domainId] ?? [];
        if ($overlay === []) {
            return null;
        }
        $merged = [];
        foreach ($live as $page) {
            $merged[] = $overlay[$page->getPageId()] ?? $page;
        }
        foreach ($overlay as $pageId => $page) {
            if ($pageId < 0) {
                $merged[] = $page;
            }
        }
        return $merged;
    }
}
