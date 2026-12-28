<?php
declare(strict_types=1);

use Mublo\Core\App\PrefixedRouteCollector;
use Mublo\Core\Middleware\AdminMiddleware;
use Mublo\Plugin\AppConnect\Controller\Admin\ClientsController;

/** 관리자 주소: /admin/app-connect/... */
return function (PrefixedRouteCollector $r): void {
    foreach ([
        ['GET', '/admin/clients', 'index'],
        ['POST', '/admin/clients', 'create'],
        ['POST', '/admin/clients/update', 'update'],
        ['POST', '/admin/clients/revoke', 'revoke'],
        ['POST', '/admin/clients/delete', 'delete'],
    ] as [$httpMethod, $path, $action]) {
        $r->addRoute($httpMethod, $path, [
            'controller' => ClientsController::class,
            'method' => $action,
            'middleware' => [AdminMiddleware::class],
        ]);
    }
};
