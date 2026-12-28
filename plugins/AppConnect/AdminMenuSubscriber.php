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
        $event->addPluginMenu('앱 연결', null, [[
            'label' => '연결된 앱',
            'url' => '/admin/app-connect/clients',
            'code' => '001',  // → P_AppConnect_001
        ]]);
    }
}
