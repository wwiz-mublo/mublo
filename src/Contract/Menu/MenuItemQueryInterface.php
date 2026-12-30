<?php
declare(strict_types=1);

namespace Mublo\Contract\Menu;

/** 메인 메뉴 트리에 놓지 않은 것까지 사이트의 메뉴 항목 전부를 읽는 계약. 쓰기는 MenuManagementInterface 가 맡는다. */
interface MenuItemQueryInterface
{
    /** @return list<MenuItemDescriptor> */
    public function listItems(int $domainId): array;
}
