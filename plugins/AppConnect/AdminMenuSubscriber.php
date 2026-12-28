<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect;

use Mublo\Core\Event\EventSubscriberInterface;
use Mublo\Service\Admin\Event\AdminMenuBuildingEvent;

class AdminMenuSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [AdminMenuBuildingEvent::class => 'onAdminMenuBuilding'];
    }

    public function onAdminMenuBuilding(AdminMenuBuildingEvent $event): void
    {
        $event->setSource('plugin', 'AppConnect');
        // 사이트 설정(002) 하위
        $event->addSubmenusTo('002', [[
            'label' => '앱 연결',
            'url' => '/admin/app-connect/clients',
            'code' => '001',
        ]]);
    }
}
