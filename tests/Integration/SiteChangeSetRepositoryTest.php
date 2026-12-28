<?php
declare(strict_types=1);

namespace Tests\Integration;

use Mublo\Infrastructure\Database\SqlStatementSplitter;
use Mublo\Repository\SiteEditor\ChangeSetRepository;

/** 033 마이그레이션과 변경 묶음 저장소를 실제 MySQL/MariaDB 에서 확인한다. */
final class SiteChangeSetRepositoryTest extends DatabaseTestCase
{
    private const MIGRATION = __DIR__ . '/../../database/migrations/033_create_site_change_sets.sql';
    private const TABLES = ['site_edit_previews', 'site_change_set_resources', 'site_change_sets'];
    private const ID = '123e4567-e89b-42d3-a456-426614174000';

    private ChangeSetRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropMigrationTables();
        $this->createTable('domain_configs', 'domain_id BIGINT UNSIGNED PRIMARY KEY');
        $this->seed('domain_configs', [['domain_id' => 1], ['domain_id' => 2]]);

        $sql = file_get_contents(self::MIGRATION);
        $this->assertNotFalse($sql);
        foreach ((new SqlStatementSplitter())->split($sql) as $statement) {
            self::$pdo->exec($statement);
        }
        $this->repository = new ChangeSetRepository($this->db);
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null) {
            $this->dropMigrationTables();
        }
        parent::tearDown();
    }

    public function testChangeSetLifecycleUsesCompareAndSwap(): void
    {
        $this->repository->create(self::ID, 1, str_repeat('a', 64), ['operations' => [['op_id' => 'op_01']]], '요약', 'admin', 3);

        $found = $this->repository->find(1, self::ID);
        $this->assertSame('validated', $found['status']);
        $this->assertSame([['op_id' => 'op_01']], $found['plan']['operations']);
        $this->assertSame(3, $found['actor_member_id']);
        $this->assertNull($this->repository->find(2, self::ID), '다른 사이트의 묶음은 보이지 않는다');
        $this->assertSame(self::ID, $this->repository->findReusable(1, str_repeat('a', 64), '2000-01-01 00:00:00')['change_set_id']);

        $this->assertTrue($this->repository->transition(1, self::ID, 'validated', 'previewed', ['guard' => ['block_row:1' => 2]]));
        $this->assertFalse($this->repository->transition(1, self::ID, 'validated', 'previewed'), '상태가 이미 바뀌었으면 실패한다');
        $this->assertSame(['block_row:1' => 2], $this->repository->find(1, self::ID)['guard']);

        $this->repository->saveResources(self::ID, 1, [
            ['resource_id' => 'block_row:1', 'resource_type' => 'block', 'restore_phase' => 0, 'change' => ['before' => null], 'after_fingerprint' => str_repeat('b', 64)],
            ['resource_id' => 'block_order:screen:index', 'resource_type' => 'block_order', 'restore_phase' => 10, 'change' => ['before' => ['row_ids' => [1]]], 'after_fingerprint' => null],
        ]);
        $resources = $this->repository->findResources(1, self::ID);
        $this->assertSame(['block_row:1', 'block_order:screen:index'], array_column($resources, 'resource_id'));
        $this->assertSame(['before' => ['row_ids' => [1]]], $resources[1]['change']);
        $this->assertNull($resources[1]['after_fingerprint']);

        $this->repository->replaceAfterFingerprint(2, 'block_row:1', str_repeat('b', 64), str_repeat('c', 64));
        $this->repository->replaceAfterFingerprint(1, 'block_row:1', str_repeat('d', 64), str_repeat('c', 64));
        $this->assertSame(str_repeat('b', 64), $this->repository->findResources(1, self::ID)[0]['after_fingerprint'], '다른 사이트나 다른 지문이면 그대로다');
        $this->repository->replaceAfterFingerprint(1, 'block_row:1', str_repeat('b', 64), str_repeat('c', 64));
        $this->assertSame([str_repeat('c', 64), null], array_column($this->repository->findResources(1, self::ID), 'after_fingerprint'));
    }

    public function testPreviewsExpireAndOldAppliedSetsAreArchived(): void
    {
        $this->repository->create(self::ID, 1, str_repeat('a', 64), [], '', 'admin', null);
        $this->repository->savePreview(str_repeat('c', 64), self::ID, 1, ['resources' => []], '2999-01-01 00:00:00');
        $this->assertSame(['resources' => []], $this->repository->findPreview(str_repeat('c', 64))['state']);

        $this->repository->transition(1, self::ID, 'validated', 'previewed');
        $this->repository->transition(1, self::ID, 'previewed', 'applied', ['applied_at' => '2001-01-01 00:00:00']);
        $this->repository->saveResources(self::ID, 1, [
            ['resource_id' => 'block_row:1', 'resource_type' => 'block', 'restore_phase' => 0, 'change' => ['before' => null], 'after_fingerprint' => null],
        ]);
        self::$pdo->exec("UPDATE site_edit_previews SET expires_at = '2001-01-01 00:00:00'");

        $purged = $this->repository->purge('2000-01-01 00:00:00', '2002-01-01 00:00:00');

        $this->assertSame(['previews' => 1, 'pending' => 0, 'archived' => 1], $purged);
        $this->assertSame('archived', $this->repository->find(1, self::ID)['status']);
        $this->assertSame([], $this->repository->findResources(1, self::ID), '보관 기간이 지나면 되돌리기용 상태를 지운다');
    }

    public function testDeletingDomainCascades(): void
    {
        $this->repository->create(self::ID, 2, str_repeat('a', 64), [], '', 'api', null);
        $this->repository->savePreview(str_repeat('d', 64), self::ID, 2, [], '2999-01-01 00:00:00');

        self::$pdo->exec('DELETE FROM domain_configs WHERE domain_id = 2');

        $this->assertSame([], $this->fetchAll('SELECT change_set_id FROM site_change_sets'));
        $this->assertSame([], $this->fetchAll('SELECT token_hash FROM site_edit_previews'));
    }

    private function dropMigrationTables(): void
    {
        foreach (self::TABLES as $table) {
            self::$pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
    }
}
