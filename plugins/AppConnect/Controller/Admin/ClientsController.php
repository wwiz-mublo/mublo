<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Controller\Admin;

use Mublo\Contract\Auth\AuthContextInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Response\JsonResponse;
use Mublo\Core\Response\ViewResponse;
use Mublo\Plugin\AppConnect\PermissionCatalog;
use Mublo\Plugin\AppConnect\Service\AppClientService;

/**
 * 외부 앱 등록 화면.
 *
 * 앱에 사이트를 고칠 권한을 줄 수 있으므로 도메인 운영자만 다룬다.
 */
class ClientsController
{
    private const DENIED = '앱 연결은 도메인 운영자 이상만 관리할 수 있습니다.';

    public function __construct(
        private readonly AppClientService $clients,
        private readonly AuthContextInterface $auth
    ) {
    }

    public function index(array $params, Context $context): ViewResponse
    {
        $allowed = $this->auth->canOperateDomain();
        $request = $context->getRequest();
        $query = static function (string $key) use ($request): string {
            $value = $request->query($key, '');
            return is_string($value) ? trim($value) : '';
        };
        $filters = [];
        foreach (['status', 'permission', 'search_field', 'search_keyword'] as $key) {
            $filters[$key] = $query($key);
        }
        $sort = ['field' => $query('sort'), 'order' => strtoupper($query('order')) === 'ASC' ? 'ASC' : 'DESC'];
        $perPage = (int) ($context->getDomainInfo()?->getSiteConfig()['per_page'] ?? 20);
        $list = $allowed
            ? $this->clients->list($this->domainId($context), $filters, (int) $query('page'), $perPage, $sort['field'], $sort['order'])
            : ['items' => [], 'pagination' => ['totalItems' => 0, 'currentPage' => 1, 'totalPages' => 1, 'perPage' => $perPage]];

        return ViewResponse::absoluteView(MUBLO_PLUGIN_PATH . '/AppConnect/views/Admin/Clients')
            ->withData([
                'pageTitle' => '앱 연결',
                'allowed' => $allowed,
                'deniedMessage' => self::DENIED,
                'clients' => $list['items'],
                'pagination' => $list['pagination'],
                'filters' => $filters,
                'currentSort' => $sort,
                'features' => PermissionCatalog::FEATURES,
                'siteUrl' => $request->getSchemeAndHost(),
            ]);
    }

    public function create(array $params, Context $context): JsonResponse
    {
        if (!$this->auth->canOperateDomain()) {
            return JsonResponse::forbidden(self::DENIED);
        }
        $request = $context->getRequest();
        $permissions = $request->json('permissions', []);
        try {
            $issued = $this->clients->register(
                $this->domainId($context),
                (string) $request->json('name', ''),
                is_array($permissions) ? $permissions : [],
                $this->auth->id()
            );
        } catch (\InvalidArgumentException $e) {
            return JsonResponse::error($e->getMessage());
        }
        // 비밀값이 든 유일한 응답이다.
        $response = JsonResponse::success($issued);
        $response->withHeader('Cache-Control', 'no-store');
        return $response;
    }

    public function update(array $params, Context $context): JsonResponse
    {
        if (!$this->auth->canOperateDomain()) {
            return JsonResponse::forbidden(self::DENIED);
        }
        $request = $context->getRequest();
        $permissions = $request->json('permissions', []);
        try {
            $updated = $this->clients->update(
                $this->domainId($context),
                (string) $request->json('client_id', ''),
                (string) $request->json('name', ''),
                is_array($permissions) ? $permissions : []
            );
        } catch (\InvalidArgumentException $e) {
            return JsonResponse::error($e->getMessage());
        }
        return $updated
            ? JsonResponse::success(null, '저장했습니다.')
            : JsonResponse::error('연결이 끊겼거나 이 사이트에 없는 앱입니다.');
    }

    public function revoke(array $params, Context $context): JsonResponse
    {
        if (!$this->auth->canOperateDomain()) {
            return JsonResponse::forbidden(self::DENIED);
        }
        $clientId = (string) $context->getRequest()->json('client_id', '');
        return $this->clients->revoke($this->domainId($context), $clientId)
            ? JsonResponse::success(null, '연결을 끊었습니다.')
            : JsonResponse::error('이미 끊었거나 이 사이트에 없는 앱입니다.');
    }

    public function delete(array $params, Context $context): JsonResponse
    {
        if (!$this->auth->canOperateDomain()) {
            return JsonResponse::forbidden(self::DENIED);
        }
        $clientId = (string) $context->getRequest()->json('client_id', '');
        return $this->clients->delete($this->domainId($context), $clientId)
            ? JsonResponse::success(null, '삭제했습니다.')
            : JsonResponse::error('연결을 끊은 앱만 삭제할 수 있습니다.');
    }

    private function domainId(Context $context): int
    {
        return $context->getDomainId() ?? throw new \RuntimeException('사이트를 확인할 수 없습니다.');
    }
}
