<?php
declare(strict_types=1);

namespace Mublo\Repository\SiteEditor;

use Mublo\Infrastructure\Database\Database;
use Mublo\Infrastructure\Database\DatabaseManager;

/**
 * 사이트 편집 변경 묶음 저장소(site_change_sets·site_change_set_resources·site_edit_previews).
 *
 * 상태 전이는 항상 "지금 상태가 X 일 때만" 바꾸는 비교 후 교체로 한다. 같은 묶음을 두 요청이 동시에
 * 적용·되돌리려 할 때 한쪽만 이기게 하기 위함이다.
 */
final class ChangeSetRepository
{
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_PREVIEWED = 'previewed';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_RESTORED = 'restored';
    public const STATUS_ARCHIVED = 'archived';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? DatabaseManager::getInstance()->connect();
    }

    /** @param array<string, mixed> $plan */
    public function create(
        string $changeSetId,
        int $domainId,
        string $planHash,
        array $plan,
        string $summary,
        string $source,
        ?int $actorMemberId
    ): void {
        $this->db->table('site_change_sets')->insert([
            'change_set_id' => $changeSetId,
            'domain_id' => $domainId,
            'status' => self::STATUS_VALIDATED,
            'plan_hash' => $planHash,
            'plan_json' => json_encode($plan, self::JSON_FLAGS),
            'summary' => mb_substr($summary, 0, 500),
            'source' => $source,
            'actor_member_id' => $actorMemberId,
            'created_at' => $this->now(),
        ]);
    }

    /** @return array<string, mixed>|null JSON 열은 plan·guard·result 로 풀어 돌려준다 */
    public function find(int $domainId, string $changeSetId): ?array
    {
        $row = $this->db->table('site_change_sets')
            ->where('change_set_id', '=', $changeSetId)
            ->where('domain_id', '=', $domainId)
            ->first();
        return $row ? $this->decodeChangeSet($row) : null;
    }

    /**
     * 최근 변경 묶음(만든 시각 역순).
     *
     * @return list<array<string, mixed>>
     */
    public function listRecent(int $domainId, int $limit): array
    {
        $rows = $this->db->table('site_change_sets')
            ->where('domain_id', '=', $domainId)
            ->orderBy('created_at', 'DESC')
            ->limit(max(1, min(100, $limit)))
            ->get();
        return array_map(fn (array $row): array => $this->decodeChangeSet($row), $rows);
    }

    /**
     * 같은 변경안으로 이미 만든, 아직 적용하지 않은 묶음.
     *
     * @return array<string, mixed>|null
     */
    public function findReusable(int $domainId, string $planHash, string $notBefore): ?array
    {
        $row = $this->db->table('site_change_sets')
            ->where('domain_id', '=', $domainId)
            ->where('plan_hash', '=', $planHash)
            ->whereIn('status', [self::STATUS_VALIDATED, self::STATUS_PREVIEWED])
            ->where('created_at', '>=', $notBefore)
            ->orderBy('created_at', 'DESC')
            ->first();
        return $row ? $this->decodeChangeSet($row) : null;
    }

    /**
     * 상태가 $fromStatus 일 때만 $toStatus 로 바꾼다.
     *
     * @param array<string, mixed> $fields 함께 바꿀 열(guard·result 는 배열로 받는다)
     */
    public function transition(int $domainId, string $changeSetId, string $fromStatus, string $toStatus, array $fields = []): bool
    {
        foreach (['guard' => 'guard_json', 'result' => 'result_json'] as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $fields[$column] = $fields[$key] === null ? null : json_encode($fields[$key], self::JSON_FLAGS);
                unset($fields[$key]);
            }
        }
        $fields['status'] = $toStatus;
        return $this->db->table('site_change_sets')
            ->where('change_set_id', '=', $changeSetId)
            ->where('domain_id', '=', $domainId)
            ->where('status', '=', $fromStatus)
            ->update($fields) === 1;
    }

    /**
     * @param list<array{resource_id:string,resource_type:string,restore_phase:int,change:array<string,mixed>,after_fingerprint:?string}> $resources
     */
    public function saveResources(string $changeSetId, int $domainId, array $resources): void
    {
        foreach (array_values($resources) as $seq => $resource) {
            $this->db->table('site_change_set_resources')->insert([
                'change_set_id' => $changeSetId,
                'domain_id' => $domainId,
                'seq' => $seq,
                'resource_id' => $resource['resource_id'],
                'resource_type' => $resource['resource_type'],
                'restore_phase' => $resource['restore_phase'],
                'change_json' => json_encode($resource['change'], self::JSON_FLAGS),
                'after_fingerprint' => $resource['after_fingerprint'],
            ]);
        }
    }

    /** @return list<array{resource_id:string,resource_type:string,restore_phase:int,seq:int,change:array<string,mixed>,after_fingerprint:?string}> */
    public function findResources(int $domainId, string $changeSetId): array
    {
        $rows = $this->db->table('site_change_set_resources')
            ->where('change_set_id', '=', $changeSetId)
            ->where('domain_id', '=', $domainId)
            ->orderBy('seq', 'ASC')
            ->get();
        $resources = [];
        foreach ($rows as $row) {
            $change = json_decode((string) $row['change_json'], true);
            $resources[] = [
                'resource_id' => (string) $row['resource_id'],
                'resource_type' => (string) $row['resource_type'],
                'restore_phase' => (int) $row['restore_phase'],
                'seq' => (int) $row['seq'],
                'change' => is_array($change) ? $change : [],
                'after_fingerprint' => $row['after_fingerprint'] !== null ? (string) $row['after_fingerprint'] : null,
            ];
        }
        return $resources;
    }

    /** 같은 상태를 다시 저장해 지문만 바뀐 자원을, 그 상태를 기준으로 삼던 묶음들에 반영한다. */
    public function replaceAfterFingerprint(int $domainId, string $resourceId, string $from, string $to): void
    {
        $this->db->table('site_change_set_resources')
            ->where('domain_id', '=', $domainId)
            ->where('resource_id', '=', $resourceId)
            ->where('after_fingerprint', '=', $from)
            ->update(['after_fingerprint' => $to]);
    }

    /** @param array<string, mixed> $state */
    public function savePreview(string $tokenHash, string $changeSetId, int $domainId, array $state, string $expiresAt): void
    {
        $this->db->table('site_edit_previews')->insert([
            'token_hash' => $tokenHash,
            'change_set_id' => $changeSetId,
            'domain_id' => $domainId,
            'state_json' => json_encode($state, self::JSON_FLAGS),
            'expires_at' => $expiresAt,
            'created_at' => $this->now(),
        ]);
    }

    /** @return array{change_set_id:string,domain_id:int,state:array<string,mixed>,expires_at:string}|null 만료되지 않은 미리보기 */
    public function findPreview(string $tokenHash): ?array
    {
        $row = $this->db->table('site_edit_previews')
            ->where('token_hash', '=', $tokenHash)
            ->where('expires_at', '>', $this->now())
            ->first();
        if (!$row) {
            return null;
        }
        $state = json_decode((string) $row['state_json'], true);
        return [
            'change_set_id' => (string) $row['change_set_id'],
            'domain_id' => (int) $row['domain_id'],
            'state' => is_array($state) ? $state : [],
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    /**
     * 보관 기간이 지난 기록을 정리한다.
     *
     * - 미리보기: 만료 즉시 삭제
     * - 적용하지 않은 묶음: $pendingBefore 이전 생성분 삭제
     * - 적용한 묶음: $appliedBefore 이전 적용분은 archived 로 바꾸고 되돌리기용 상태를 지운다
     *
     * @return array{previews:int,pending:int,archived:int}
     */
    public function purge(string $pendingBefore, string $appliedBefore): array
    {
        $previews = $this->db->table('site_edit_previews')
            ->where('expires_at', '<=', $this->now())
            ->delete();
        $pending = $this->db->table('site_change_sets')
            ->whereIn('status', [self::STATUS_VALIDATED, self::STATUS_PREVIEWED])
            ->where('created_at', '<', $pendingBefore)
            ->delete();
        $archived = 0;
        $expired = $this->db->table('site_change_sets')
            ->select(['change_set_id'])
            ->where('status', '=', self::STATUS_APPLIED)
            ->where('applied_at', '<', $appliedBefore)
            ->limit(500)
            ->get();
        foreach ($expired as $row) {
            $id = (string) $row['change_set_id'];
            $this->db->transaction(function () use ($id, &$archived): void {
                $changed = $this->db->table('site_change_sets')
                    ->where('change_set_id', '=', $id)
                    ->where('status', '=', self::STATUS_APPLIED)
                    ->update(['status' => self::STATUS_ARCHIVED]);
                if ($changed === 1) {
                    $this->db->table('site_change_set_resources')->where('change_set_id', '=', $id)->delete();
                    $archived++;
                }
            });
        }
        return ['previews' => $previews, 'pending' => $pending, 'archived' => $archived];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeChangeSet(array $row): array
    {
        foreach (['plan_json' => 'plan', 'guard_json' => 'guard', 'result_json' => 'result'] as $column => $key) {
            $decoded = $row[$column] !== null ? json_decode((string) $row[$column], true) : null;
            $row[$key] = is_array($decoded) ? $decoded : null;
            unset($row[$column]);
        }
        $row['domain_id'] = (int) $row['domain_id'];
        $row['actor_member_id'] = $row['actor_member_id'] !== null ? (int) $row['actor_member_id'] : null;
        $row['applied_site_revision'] = $row['applied_site_revision'] !== null ? (int) $row['applied_site_revision'] : null;
        return $row;
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
