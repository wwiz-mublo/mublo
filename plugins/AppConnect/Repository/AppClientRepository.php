<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Repository;

use Mublo\Infrastructure\Database\Database;

class AppClientRepository
{
    private const SORT_FIELDS = ['name', 'created_at', 'last_used_at'];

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

    /**
     * 정렬을 고르지 않으면 연결된 앱을 먼저, 최근 등록 순으로 돌려준다.
     *
     * @param array{status?:string,with?:list<string>,without?:list<string>,search_field?:string,search_keyword?:string} $filters
     * @return array{items:list<array<string, mixed>>,total:int,page:int} 비밀값은 빼고 돌려준다. page 는 있는 쪽으로 맞춘 값
     */
    public function search(int $domainId, array $filters, int $page, int $perPage, string $sort = '', string $order = 'DESC'): array
    {
        $where = 'domain_id = ?';
        $bindings = [$domainId];
        $where .= match ($filters['status'] ?? '') {
            'active' => ' AND revoked_at IS NULL',
            'revoked' => ' AND revoked_at IS NOT NULL',
            default => '',
        };
        foreach (['with' => 'LIKE', 'without' => 'NOT LIKE'] as $key => $operator) {
            foreach ($filters[$key] ?? [] as $scope) {
                $where .= " AND scopes {$operator} ?";
                $bindings[] = '%"' . addcslashes($scope, '%_\\') . '"%';
            }
        }
        $keyword = $filters['search_keyword'] ?? '';
        if ($keyword !== '') {
            // client_id 는 ascii 라 한글 검색어와 비교하려면 문자셋을 맞춰야 한다
            $columns = ['name' => 'name', 'client_id' => 'CONVERT(client_id USING utf8mb4)'];
            $targets = isset($columns[$filters['search_field'] ?? '']) ? [$columns[$filters['search_field']]] : array_values($columns);
            $where .= ' AND (' . implode(' OR ', array_map(static fn (string $column): string => "{$column} LIKE ?", $targets)) . ')';
            array_push($bindings, ...array_fill(0, count($targets), '%' . addcslashes($keyword, '%_\\') . '%'));
        }

        $total = (int) ($this->db->selectOne("SELECT COUNT(*) AS cnt FROM plugin_app_connect_clients WHERE {$where}", $bindings)['cnt'] ?? 0);
        $page = max(1, min($page, (int) ceil($total / $perPage)));
        $orderBy = in_array($sort, self::SORT_FIELDS, true)
            ? $sort . ($order === 'ASC' ? ' ASC' : ' DESC') . ', id DESC'
            : '(revoked_at IS NOT NULL), id DESC';
        $offset = ($page - 1) * $perPage;
        $items = $this->db->select(
            "SELECT client_id, name, scopes, created_at, last_used_at, revoked_at
             FROM plugin_app_connect_clients WHERE {$where}
             ORDER BY {$orderBy} LIMIT {$perPage} OFFSET {$offset}",
            $bindings
        );
        return ['items' => array_values($items), 'total' => $total, 'page' => $page];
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

    public function update(int $domainId, string $clientId, string $name, string $scopesJson): void
    {
        $this->db->execute(
            'UPDATE plugin_app_connect_clients SET name = ?, scopes = ?
             WHERE domain_id = ? AND client_id = ? AND revoked_at IS NULL',
            [$name, $scopesJson, $domainId, $clientId]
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

    public function deleteRevoked(int $domainId, string $clientId): bool
    {
        return $this->db->execute(
            'DELETE FROM plugin_app_connect_clients
             WHERE domain_id = ? AND client_id = ? AND revoked_at IS NOT NULL',
            [$domainId, $clientId]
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
