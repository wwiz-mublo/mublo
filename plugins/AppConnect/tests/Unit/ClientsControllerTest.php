<?php
declare(strict_types=1);

namespace Tests\AppConnect\Unit;

use Mublo\Contract\Auth\AuthContextInterface;
use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Plugin\AppConnect\Controller\Admin\ClientsController;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;
use Mublo\Plugin\AppConnect\Service\AppClientService;
use PHPUnit\Framework\TestCase;

final class ClientsControllerTest extends TestCase
{
    public function testOperatorGetsSecretOnceAndOnlyCiphertextIsStored(): void
    {
        $stored = [];
        $repository = $this->createMock(AppClientRepository::class);
        $repository->expects($this->once())->method('create')->willReturnCallback(function (mixed ...$args) use (&$stored): void {
            $stored = $args;
        });

        $response = $this->controller($repository, true)->create([], $this->context(['name' => ' 사무실 PC ', 'permissions' => ['site_editor' => 'preview']]));
        $data = $response->getData()['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store', $response->getHeaders()['Cache-Control']);
        $this->assertMatchesRegularExpression('/^app_[0-9a-f]{24}$/D', $data['client_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $data['secret']);
        $this->assertSame([7, $data['client_id'], '사무실 PC', '["site_editor.read","site_editor.plan"]', 'enc:' . $data['secret'], 3], array_slice($stored, 0, 6));
    }

    public function testNonOperatorCannotChangeClients(): void
    {
        $repository = $this->createMock(AppClientRepository::class);
        $repository->expects($this->never())->method('create');
        $repository->expects($this->never())->method('update');
        $repository->expects($this->never())->method('revoke');
        $repository->expects($this->never())->method('deleteRevoked');
        $controller = $this->controller($repository, false);

        $this->assertSame(403, $controller->create([], $this->context(['name' => 'PC', 'permissions' => ['site_editor' => 'apply']]))->getStatusCode());
        $this->assertSame(403, $controller->update([], $this->context(['client_id' => 'app_app', 'name' => 'PC', 'permissions' => ['site_editor' => 'apply']]))->getStatusCode());
        $this->assertSame(403, $controller->revoke([], $this->context(['client_id' => 'app_app']))->getStatusCode());
        $this->assertSame(403, $controller->delete([], $this->context(['client_id' => 'app_app']))->getStatusCode());
    }

    public function testInvalidInputIsRejected(): void
    {
        $repository = $this->createMock(AppClientRepository::class);
        $repository->expects($this->never())->method('create');
        $repository->expects($this->never())->method('update');
        $repository->method('find')->willReturn(['revoked_at' => null]);
        $controller = $this->controller($repository, true);

        foreach ([
            ['name' => '  ', 'permissions' => ['site_editor' => 'read']],
            ['name' => str_repeat('가', 101), 'permissions' => ['site_editor' => 'read']],
            ['name' => 'PC', 'permissions' => ['site_editor' => 'admin']],
            ['name' => 'PC', 'permissions' => ['shop' => 'read']],
            ['name' => 'PC', 'permissions' => ['site_editor' => ['apply']]],
            ['name' => 'PC', 'permissions' => ['site_editor' => '']],
            ['name' => 'PC', 'permissions' => 'apply'],
        ] as $input) {
            $this->assertSame(400, $controller->create([], $this->context($input))->getStatusCode());
            $this->assertSame(400, $controller->update([], $this->context($input + ['client_id' => 'app_app']))->getStatusCode());
        }
    }

    public function testUpdateChangesNameAndPermissionsOfConnectedClientsOnly(): void
    {
        $repository = $this->createMock(AppClientRepository::class);
        $repository->method('find')->willReturnCallback(static fn (int $domainId, string $id): ?array => match ([$domainId, $id]) {
            [7, 'app_app'] => ['revoked_at' => null],
            [7, 'app_revoked'] => ['revoked_at' => '2027-01-15 10:00:00'],
            default => null,
        });
        $repository->expects($this->once())->method('update')->with(7, 'app_app', '가게 PC', '["site_editor.read"]');
        $controller = $this->controller($repository, true);
        $input = ['name' => ' 가게 PC ', 'permissions' => ['site_editor' => 'read']];

        $response = $controller->update([], $this->context($input + ['client_id' => 'app_app']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('data', $response->getData(), '비밀값을 다시 내보내지 않는다');
        $this->assertSame(400, $controller->update([], $this->context($input + ['client_id' => 'app_revoked']))->getStatusCode());
        $this->assertSame(400, $controller->update([], $this->context($input + ['client_id' => 'app_other']))->getStatusCode());
    }

    public function testListPassesFiltersAndHidesClientsFromNonOperators(): void
    {
        $repository = $this->createMock(AppClientRepository::class);
        $repository->expects($this->once())->method('search')
            ->with(7, $this->callback(static fn (array $f): bool => $f['status'] === 'active' && $f['without'] === ['site_editor.plan', 'site_editor.apply']), 2, 20, 'name', 'ASC')
            ->willReturn(['items' => [['client_id' => 'app_app', 'scopes' => '["site_editor.read"]']], 'total' => 21, 'page' => 2]);
        $context = $this->context([], ['status' => 'active', 'permission' => 'site_editor:read', 'page' => '2', 'sort' => 'name', 'order' => 'asc', 'search_keyword' => ['배열']]);

        $data = $this->controller($repository, true)->index([], $context)->getViewData();
        $this->assertSame(['totalItems' => 21, 'currentPage' => 2, 'totalPages' => 2, 'perPage' => 20], $data['pagination']);
        $this->assertSame(['사이트 편집: 보기만'], $data['clients'][0]['permissions']);
        $this->assertSame(['site_editor' => 'read'], $data['clients'][0]['levels']);
        $this->assertSame('', $data['filters']['search_keyword']);

        $this->assertSame([], $this->controller($repository, false)->index([], $context)->getViewData()['clients']);
    }

    private function controller(AppClientRepository $repository, bool $operator): ClientsController
    {
        $auth = $this->createStub(AuthContextInterface::class);
        $auth->method('canOperateDomain')->willReturn($operator);
        $auth->method('id')->willReturn(3);
        $codec = $this->createStub(SensitiveValueCodecInterface::class);
        $codec->method('encrypt')->willReturnCallback(static fn (string $v): string => 'enc:' . $v);
        return new ClientsController(new AppClientService($repository, $codec), $auth);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, mixed> $query
     */
    private function context(array $json, array $query = []): Context
    {
        $request = new Request($query === [] ? 'POST' : 'GET', '/admin/app-connect/clients', $query);
        $request->setJsonInput($json);
        $context = $this->createStub(Context::class);
        $context->method('getDomainId')->willReturn(7);
        $context->method('getRequest')->willReturn($request);
        return $context;
    }
}
