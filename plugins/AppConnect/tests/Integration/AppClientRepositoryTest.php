<?php
declare(strict_types=1);

namespace Tests\AppConnect\Integration;

use Mublo\Infrastructure\Database\SqlStatementSplitter;
use Mublo\Plugin\AppConnect\PermissionCatalog;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;
use Tests\Integration\DatabaseTestCase;

/** 마이그레이션과 저장소를 실제 MySQL/MariaDB 에서 확인한다. */
final class AppClientRepositoryTest extends DatabaseTestCase
{
    private const TABLES = ['plugin_app_connect_nonces', 'plugin_app_connect_clients'];
    private const NOW = '2027-01-15 10:00:00';

    private AppClientRepository $clients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        $this->createTable('domain_configs', 'domain_id BIGINT UNSIGNED PRIMARY KEY');
        $this->seed('domain_configs', [['domain_id' => 1], ['domain_id' => 2]]);
        $sql = (string) file_get_contents(__DIR__ . '/../../database/migrations/001_create_app_connect_clients.sql');
        foreach ((new SqlStatementSplitter())->split($sql) as $statement) {
            self::$pdo->exec($statement);
        }
        $this->clients = new AppClientRepository($this->db);
        $this->clients->create(1, 'app_app', '사무실 PC', '["site_editor.read"]', 'cipher', 3, self::NOW);
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null) {
            $this->dropTables();
        }
        parent::tearDown();
    }

    public function testClientsAreIsolatedByDomain(): void
    {
        $this->assertSame('cipher', $this->clients->find(1, 'app_app')['secret_ciphertext']);
        $this->assertNull($this->clients->find(2, 'app_app'));
        $this->assertNull($this->clients->find(1, 'MSE_APP'), '대소문자를 구분한다');
        $this->assertSame([], $this->items(2));
        $this->assertFalse($this->clients->revoke(2, 'app_app', self::NOW));

        $listed = $this->items(1);
        $this->assertSame('사무실 PC', $listed[0]['name']);
        $this->assertArrayNotHasKey('secret_ciphertext', $listed[0]);
    }

    public function testUpdateKeepsTheSecretAndSkipsOtherDomainsAndRevokedClients(): void
    {
        $this->clients->update(2, 'app_app', '남의 사이트', '[]');
        $this->assertSame('사무실 PC', $this->items(1)[0]['name']);

        $this->clients->update(1, 'app_app', '가게 PC', '["site_editor.read","site_editor.plan"]');
        $client = $this->clients->find(1, 'app_app');
        $this->assertSame(['가게 PC', '["site_editor.read","site_editor.plan"]', 'cipher'], [$this->items(1)[0]['name'], $client['scopes'], $client['secret_ciphertext']]);

        $this->clients->revoke(1, 'app_app', self::NOW);
        $this->clients->update(1, 'app_app', '끊긴 앱', '[]');
        $this->assertSame('가게 PC', $this->items(1)[0]['name']);
    }

    public function testRevokeWorksOnce(): void
    {
        $this->assertTrue($this->clients->revoke(1, 'app_app', self::NOW));
        $this->assertFalse($this->clients->revoke(1, 'app_app', self::NOW));
        $this->assertSame(self::NOW, $this->clients->find(1, 'app_app')['revoked_at']);
    }

    public function testOnlyRevokedClientsOfTheSameDomainAreDeleted(): void
    {
        $this->assertFalse($this->clients->deleteRevoked(1, 'app_app'), '연결된 앱은 지우지 않는다');
        $this->clients->revoke(1, 'app_app', self::NOW);
        $this->assertFalse($this->clients->deleteRevoked(2, 'app_app'));
        $this->assertNotNull($this->clients->find(1, 'app_app'));
        $this->assertTrue($this->clients->deleteRevoked(1, 'app_app'));
        $this->assertNull($this->clients->find(1, 'app_app'));
    }

    public function testNonceIsAcceptedOncePerClientUntilExpiry(): void
    {
        $this->assertTrue($this->clients->useNonce(1, 'app_app', 'nonce-000000000001', 1300, 1000));
        $this->assertFalse($this->clients->useNonce(1, 'app_app', 'nonce-000000000001', 1300, 1300), '만료 시각까지는 거절한다');
        $this->assertTrue($this->clients->useNonce(1, 'app_app', 'NONCE-000000000001', 1300, 1000));
        $this->assertTrue($this->clients->useNonce(2, 'app_app', 'nonce-000000000001', 1300, 1000));

        $this->clients->useNonce(1, 'app_app', 'nonce-000000000002', 1700, 1400);
        $this->assertCount(1, $this->fetchAll('SELECT nonce FROM plugin_app_connect_nonces WHERE domain_id = 1'), '지난 nonce 는 정리한다');
    }

    public function testTouchSkipsRecentUse(): void
    {
        $this->clients->touch(1, 'app_app', '2027-01-15 10:00:00', '2027-01-15 09:59:00');
        $this->clients->touch(1, 'app_app', '2027-01-15 10:00:30', '2027-01-15 09:59:30');
        $this->assertSame('2027-01-15 10:00:00', $this->items(1)[0]['last_used_at']);
        $this->clients->touch(1, 'app_app', '2027-01-15 10:02:00', '2027-01-15 10:01:00');
        $this->assertSame('2027-01-15 10:02:00', $this->items(1)[0]['last_used_at']);
    }

    public function testResetClearsOnlyOneDomain(): void
    {
        $this->clients->create(2, 'app_other', '다른 사이트', '[]', 'cipher', null, self::NOW);
        $this->assertSame(2, $this->clients->deleteByDomain(1));
        $this->assertSame([], $this->items(1));
        $this->assertCount(1, $this->items(2));
    }

    public function testSearchFiltersSortsAndPages(): void
    {
        $this->clients->create(1, 'app_two', '노트북 100%', '["site_editor.read","site_editor.plan"]', 'cipher', 3, '2027-01-15 11:00:00');
        $this->clients->create(1, 'app_three', '가게 PC', '["site_editor.read"]', 'cipher', 3, '2027-01-15 12:00:00');
        $this->clients->create(2, 'app_other', '다른 사이트 PC', '["site_editor.read"]', 'cipher', 3, self::NOW);
        $this->clients->revoke(1, 'app_three', self::NOW);
        $ids = fn (array $filters, string $sort = '', string $order = 'DESC'): array => array_column($this->items(1, $filters, $sort, $order), 'client_id');

        $this->assertSame(['app_two', 'app_app', 'app_three'], $ids([]), '연결된 앱이 먼저다');
        $this->assertSame(['app_two', 'app_app'], $ids(['status' => 'active']));
        $this->assertSame(['app_three'], $ids(['status' => 'revoked']));
        $this->assertSame(['app_app', 'app_three'], $ids((array) PermissionCatalog::levelScopes('site_editor:read')), '더 높은 단계는 빠진다');
        $this->assertSame(['app_two'], $ids((array) PermissionCatalog::levelScopes('site_editor:preview')));
        $this->assertSame(['app_app', 'app_three'], $ids(['search_keyword' => 'pc']));
        $this->assertSame(['app_two'], $ids(['search_keyword' => '%']), '와일드카드가 아니라 글자로 찾는다');
        $this->assertSame(['app_two'], $ids(['search_keyword' => 'APP_T', 'status' => 'active']));
        $this->assertSame([], $ids(['search_field' => 'client_id', 'search_keyword' => '가게']));
        $this->assertSame(['app_three', 'app_two', 'app_app'], $ids([], 'created_at'));
        $this->assertSame(['app_app', 'app_two', 'app_three'], $ids([], 'created_at', 'ASC'));
        $this->assertSame(['app_two', 'app_app', 'app_three'], $ids([], 'secret_ciphertext'), '정하지 않은 열로는 정렬하지 않는다');

        $last = $this->clients->search(1, [], 9, 2);
        $this->assertSame([3, 2, 'app_three'], [$last['total'], $last['page'], $last['items'][0]['client_id']], '없는 쪽은 마지막 쪽으로 맞춘다');
        $this->assertSame(1, $this->clients->search(1, ['search_keyword' => '없음'], 3, 20)['page']);
    }

    /** @return list<array<string, mixed>> */
    private function items(int $domainId, array $filters = [], string $sort = '', string $order = 'DESC'): array
    {
        return $this->clients->search($domainId, $filters, 1, 20, $sort, $order)['items'];
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            self::$pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
    }
}
