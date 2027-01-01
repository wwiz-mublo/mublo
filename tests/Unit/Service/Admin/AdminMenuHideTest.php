<?php
declare(strict_types=1);

namespace Tests\Unit\Service\Admin;

use Mublo\Service\Admin\Event\AdminMenuBuildingEvent;
use PHPUnit\Framework\TestCase;

/**
 * AdminMenuBuildingEvent::hideMenu() — 1차 메뉴·서브메뉴를 코드로 숨긴다
 */
final class AdminMenuHideTest extends TestCase
{
    public function testHidesTopMenuAndSubmenu(): void
    {
        $event = $this->event();
        $event->hideMenu('002_003')->hideMenu('009');
        $event->processDeferredOperations();

        $items = $event->getGroup('core');
        self::assertSame(['002'], array_column($items, 'code'));
        self::assertSame(['002_001'], array_column($items[0]['submenu'], 'code'));
    }

    public function testHidesMenuInsertedAfterTheCall(): void
    {
        $event = $this->event();
        $event->hideMenu('010');
        $event->insertAfter('009', 'core', ['label' => '나중 메뉴', 'code' => '010', 'url' => '/admin/later']);
        $event->processDeferredOperations();

        self::assertSame(['002', '009'], array_column($event->getGroup('core'), 'code'));
    }

    public function testNothingChangesWithoutHide(): void
    {
        $event = $this->event();
        $event->processDeferredOperations();

        self::assertSame(['002', '009'], array_column($event->getGroup('core'), 'code'));
    }

    private function event(): AdminMenuBuildingEvent
    {
        $event = new AdminMenuBuildingEvent();
        $event->setSource('core');
        $event->addGroup('core', '코어');
        $event->addMenu('core', ['label' => '설정', 'code' => '002', 'submenu' => [
            ['label' => '기본 설정', 'url' => '/admin/settings', 'code' => '002_001'],
            ['label' => '도메인 관리', 'url' => '/admin/domains', 'code' => '002_003'],
        ]]);
        $event->addMenu('core', ['label' => '통계', 'code' => '009', 'url' => '/admin/stats']);

        return $event;
    }
}
