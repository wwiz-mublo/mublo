<?php
declare(strict_types=1);

namespace Mublo\Repository\Member;

use Mublo\Infrastructure\Database\Database;

class PolicyRevisionRepository
{
    private const TABLE = 'policy_revisions';

    public function __construct(private readonly Database $db)
    {
    }

    public function create(array $data): int
    {
        return (int) $this->db->table(self::TABLE)->insert($data);
    }

    public function findById(int $revisionId): ?array
    {
        $row = $this->db->table(self::TABLE)
            ->where('revision_id', '=', $revisionId)
            ->first();

        return $row ?: null;
    }

    public function findCurrentForPolicy(int $policyId): ?array
    {
        return $this->db->selectOne(
            'SELECT r.* FROM policies p'
            . ' INNER JOIN ' . self::TABLE . ' r ON r.revision_id = p.current_revision_id'
            . ' WHERE p.policy_id = ?',
            [$policyId]
        );
    }

    /** @return array<int, array<string, mixed>> policy_id keyed */
    public function findCurrentForPolicies(array $policyIds): array
    {
        $policyIds = array_values(array_unique(array_filter(array_map('intval', $policyIds))));
        if ($policyIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($policyIds), '?'));
        $rows = $this->db->select(
            'SELECT r.* FROM policies p'
            . ' INNER JOIN ' . self::TABLE . ' r ON r.revision_id = p.current_revision_id'
            . " WHERE p.policy_id IN ({$placeholders})",
            $policyIds
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['policy_id']] = $row;
        }

        return $result;
    }

    /**
     * 이 정책의 개정본 중 $afterRevisionId 보다 뒤에 만든 것에 남은 회원 동의 수.
     * $afterRevisionId 가 0 이면 정책의 모든 개정본.
     */
    public function agreementCountAfter(int $policyId, int $afterRevisionId): int
    {
        $row = $this->db->selectOne(
            'SELECT COUNT(*) AS cnt FROM member_policy_agreements a'
            . ' INNER JOIN ' . self::TABLE . ' r ON r.revision_id = a.revision_id'
            . ' WHERE r.policy_id = ? AND r.revision_id > ?',
            [$policyId, $afterRevisionId]
        );

        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * 이 정책의 개정본 중 $afterRevisionId 보다 뒤에 만든 것을 지운다 — 사이트 편집 되돌리기 전용.
     * 동의가 걸린 개정본은 FK(RESTRICT)로 막히므로 호출 전에 agreementCountAfter() 로 확인한다.
     */
    public function deleteAfter(int $policyId, int $afterRevisionId): int
    {
        return $this->db->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE policy_id = ? AND revision_id > ?',
            [$policyId, $afterRevisionId]
        );
    }

    public function getDb(): Database
    {
        return $this->db;
    }
}
