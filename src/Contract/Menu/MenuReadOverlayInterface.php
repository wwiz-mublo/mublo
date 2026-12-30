<?php
declare(strict_types=1);

namespace Mublo\Contract\Menu;

use Mublo\Core\Result\Result;

/**
 * 운영 DB를 바꾸지 않고 한 요청의 최종 메뉴 트리와 푸터·유틸리티 목록을 덧씌우는 계약.
 *
 * null은 overlay 미등록, 빈 배열은 메뉴가 없는 미리보기를 뜻한다.
 * 장기 실행 프로세스에서는 응답이 끝날 때 clear()를 반드시 호출해야 한다.
 */
interface MenuReadOverlayInterface
{
    /** @param list<MenuTreeEntry> $entries */
    public function replaceTree(int $domainId, array $entries): Result;

    /** @return list<MenuTreeEntry>|null */
    public function tree(int $domainId, bool $activeOnly = true): ?array;

    /**
     * 푸터·유틸리티 메뉴 목록을 덧씌운다.
     *
     * @param 'footer'|'utility' $list
     * @param list<array<string, mixed>> $items 메뉴 항목 행, 보이는 순서대로
     */
    public function replaceList(int $domainId, string $list, array $items): Result;

    /**
     * @param 'footer'|'utility' $list
     * @return list<array<string, mixed>>|null 켜 둔 항목만
     */
    public function listItems(int $domainId, string $list): ?array;

    public function clear(): void;
}
