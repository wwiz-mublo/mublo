<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Repository;

use Mublo\Infrastructure\Database\Database;

class AppClientRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null 폐기한 앱도 돌려준다 */
    public function find(int $domainId, string $clientId): ?array
    {
        return $this->db->selectOne(
            'SELECT client_id, scopes, secret_ciphertext, revoked_at
             FROM plugin_app_connect_clients WHERE domain_id = ? AND client_id = ?',
            [$domainId, $clientId]
        );
    }

    /** @return list<array<string, mixed>> 비밀값은 빼고 돌려준다 */
    public function listByDomain(int $domainId): array
    {
        return array_values($this->db->select(
            'SELECT client_id, name, scopes, created_at, last_used_at, revoked_at
             FROM plugin_app_connect_clients WHERE domain_id = ?
             ORDER BY (revoked_at IS NOT NULL), id DESC',
            [$domainId]
        ));
    }

    public function create(
        int $domainId,
        string $clientId,
        string $name,
        string $scopesJson,
        string $secretCiphertext,
        ?int $createdBy,
        string $now
    ): void {
        $this->db->execute(
            'INSERT INTO plugin_app_connect_clients
                (domain_id, client_id, name, scopes, secret_ciphertext, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$domainId, $clientId, $name, $scopesJson, $secretCiphertext, $createdBy, $now]
        );
    }

    public function revoke(int $domainId, string $clientId, string $now): bool
    {
        return $this->db->execute(
            'UPDATE plugin_app_connect_clients SET revoked_at = ?
             WHERE domain_id = ? AND client_id = ? AND revoked_at IS NULL',
            [$now, $domainId, $clientId]
        ) === 1;
    }

    /** 요청마다 쓰지 않도록 $before 이후 기록이 있으면 건너뛴다. */
    public function touch(int $domainId, string $clientId, string $now, string $before): void
    {
        $this->db->execute(
            'UPDATE plugin_app_connect_clients SET last_used_at = ?
             WHERE domain_id = ? AND client_id = ? AND (last_used_at IS NULL OR last_used_at < ?)',
            [$now, $domainId, $clientId, $before]
        );
    }

    /** nonce 를 쓴 것으로 표시한다. 이미 쓴 값이면 false. 동시 요청은 기본 키가 하나만 통과시킨다. */
    public function useNonce(int $domainId, string $clientId, string $nonce, int $expiresAt, int $now): bool
    {
        $this->db->execute(
            'DELETE FROM plugin_app_connect_nonces WHERE domain_id = ? AND expires_at < ?',
            [$domainId, $now]
        );
        return $this->db->execute(
            'INSERT IGNORE INTO plugin_app_connect_nonces (domain_id, client_id, nonce, expires_at) VALUES (?, ?, ?, ?)',
            [$domainId, $clientId, $nonce, $expiresAt]
        ) === 1;
    }

    /** @return int 비운 테이블 수 */
    public function deleteByDomain(int $domainId): int
    {
        $cleared = 0;
        foreach (['plugin_app_connect_nonces', 'plugin_app_connect_clients'] as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->execute("DELETE FROM {$table} WHERE domain_id = ?", [$domainId]);
                $cleared++;
            }
        }
        return $cleared;
    }
}
