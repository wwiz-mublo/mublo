<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Infrastructure\Database\Database;
use PDO;

/** 사이트 편집 엔진 테스트용 SQLite 메모리 DB — 롤백·커밋을 실제 트랜잭션으로 확인한다. */
final class SiteEditSqlite
{
    public static function create(): Database
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE site_change_sets (
            change_set_id TEXT PRIMARY KEY, domain_id INTEGER NOT NULL, status TEXT NOT NULL, plan_hash TEXT NOT NULL,
            plan_json TEXT NOT NULL, summary TEXT NOT NULL DEFAULT \'\', source TEXT NOT NULL, actor_member_id INTEGER NULL,
            guard_json TEXT NULL, result_json TEXT NULL, applied_site_revision INTEGER NULL,
            created_at TEXT NOT NULL, previewed_at TEXT NULL, applied_at TEXT NULL, restored_at TEXT NULL)');
        $pdo->exec('CREATE TABLE site_change_set_resources (
            id INTEGER PRIMARY KEY AUTOINCREMENT, change_set_id TEXT NOT NULL, domain_id INTEGER NOT NULL, seq INTEGER NOT NULL,
            resource_id TEXT NOT NULL, resource_type TEXT NOT NULL, restore_phase INTEGER NOT NULL DEFAULT 0,
            change_json TEXT NOT NULL, after_fingerprint TEXT NULL, UNIQUE (change_set_id, resource_id))');
        $pdo->exec('CREATE TABLE site_edit_previews (
            token_hash TEXT PRIMARY KEY, change_set_id TEXT NOT NULL, domain_id INTEGER NOT NULL,
            state_json TEXT NOT NULL, expires_at TEXT NOT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE test_blocks (
            row_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, page_id INTEGER NULL,
            position TEXT NULL, position_menu TEXT NULL, sort_order INTEGER NOT NULL, revision INTEGER NOT NULL,
            row_json TEXT NOT NULL, columns_json TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE test_resource_revisions (
            domain_id INTEGER NOT NULL, resource_id TEXT NOT NULL, resource_type TEXT NOT NULL,
            revision INTEGER NOT NULL, fingerprint TEXT NOT NULL, PRIMARY KEY (domain_id, resource_id))');
        $pdo->exec('CREATE TABLE test_site_revisions (domain_id INTEGER PRIMARY KEY, revision INTEGER NOT NULL)');
        return new Database($pdo);
    }
}
