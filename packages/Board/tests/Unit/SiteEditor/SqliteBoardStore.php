<?php
declare(strict_types=1);

namespace Tests\Board\Unit\SiteEditor;

use Mublo\Contract\Board\BoardDescriptor;
use Mublo\Contract\Board\BoardGroupDescriptor;
use Mublo\Contract\Board\BoardGroupManagementInterface;
use Mublo\Contract\Board\BoardGroupQueryInterface;
use Mublo\Contract\Board\BoardManagementInterface;
use Mublo\Contract\Board\BoardProvisioningInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Core\Result\Result;
use Mublo\Infrastructure\Database\Database;

/**
 * Board 계약의 SQLite 구현 — Board 게이트웨이의 관찰 가능한 규칙만 흉내 낸다.
 *
 * - ensure* 는 슬러그가 있으면 그대로 돌려준다(created=false). 첫 글 지시값은 저장하지 않는다
 * - 글이 있는 게시판, 게시판이 든 그룹은 지울 수 없다
 * - 바뀐 게시판(board:ID)·그룹(board_group:ID)을 변경 문맥에 기록한다. 값이 그대로면 기록하지 않는다
 */
final class SqliteBoardStore implements BoardProvisioningInterface, BoardManagementInterface, BoardGroupQueryInterface, BoardGroupManagementInterface
{
    private const MUTABLE = [
        'group_id', 'board_name', 'board_description',
        'list_level', 'read_level', 'write_level', 'comment_level', 'download_level',
        'board_skin', 'notice_count', 'per_page',
        'use_secret', 'is_secret_board', 'use_comment', 'use_reaction', 'use_link', 'use_file', 'is_active',
    ];
    private const DEFAULTS = [
        'board_description' => null, 'list_level' => 0, 'read_level' => 0, 'write_level' => 1, 'comment_level' => 1,
        'download_level' => 0, 'board_skin' => 'basic', 'notice_count' => 5, 'per_page' => 20,
        'use_secret' => false, 'is_secret_board' => false, 'use_comment' => true, 'use_reaction' => true,
        'use_link' => false, 'use_file' => true, 'is_active' => true,
    ];

    /** @var list<array{domain_id:int,board_id:int,preset:array<string,mixed>}> */
    public array $seededPosts = [];

    public function __construct(private readonly Database $db)
    {
        $db->execute('CREATE TABLE test_board_groups (group_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, group_slug TEXT NOT NULL, group_name TEXT NOT NULL)');
        $db->execute('CREATE TABLE test_boards (board_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, board_slug TEXT NOT NULL, group_id INTEGER NOT NULL, articles INTEGER NOT NULL DEFAULT 0, values_json TEXT NOT NULL)');
    }

    /** 테스트 준비 — 그 뒤 올라온 글. */
    public function addArticle(int $boardId): void
    {
        $this->db->execute('UPDATE test_boards SET articles = articles + 1 WHERE board_id = ?', [$boardId]);
    }

    public function ensureGroup(int $domainId, string $provisioningKey, array $preset = [], ?SiteMutationContext $mutationContext = null): Result
    {
        $existing = $this->findGroupBySlug($domainId, $provisioningKey);
        if ($existing !== null) {
            return Result::success('', ['group_id' => $existing->groupId, 'group_slug' => $provisioningKey, 'created' => false]);
        }
        $this->db->execute('INSERT INTO test_board_groups (domain_id, group_slug, group_name) VALUES (?, ?, ?)', [$domainId, $provisioningKey, (string) ($preset['group_name'] ?? $provisioningKey)]);
        $groupId = (int) $this->db->lastInsertId();
        $this->recordGroup($domainId, $groupId, $mutationContext);
        return Result::success('', ['group_id' => $groupId, 'group_slug' => $provisioningKey, 'created' => true]);
    }

    public function ensureBoard(int $domainId, string $provisioningKey, array $preset = [], ?SiteMutationContext $mutationContext = null): Result
    {
        $existing = $this->findBoardBySlug($domainId, $provisioningKey);
        if ($existing !== null) {
            return Result::success('', ['board_id' => $existing->boardId, 'board_slug' => $provisioningKey, 'created' => false]);
        }
        $group = $this->findGroupBySlug($domainId, (string) ($preset['group_slug'] ?? ''));
        if ($group === null) {
            return Result::failure('게시판 그룹이 없습니다.');
        }
        $values = array_intersect_key($preset, array_flip(self::MUTABLE)) + ['board_name' => $provisioningKey] + self::DEFAULTS;
        $values['group_id'] = $group->groupId;
        $this->db->execute(
            'INSERT INTO test_boards (domain_id, board_slug, group_id, values_json) VALUES (?, ?, ?, ?)',
            [$domainId, $provisioningKey, $group->groupId, json_encode($values, JSON_UNESCAPED_UNICODE)]
        );
        $boardId = (int) $this->db->lastInsertId();
        if (($preset['placeholder_posts'] ?? null) !== []) {
            $this->seededPosts[] = ['domain_id' => $domainId, 'board_id' => $boardId, 'preset' => $preset];
            $this->addArticle($boardId);
        }
        $this->recordBoard($domainId, $boardId, $mutationContext);
        return Result::success('', ['board_id' => $boardId, 'board_slug' => $provisioningKey, 'created' => true]);
    }

    public function listBoards(int $domainId): array
    {
        return array_map(fn (array $row): BoardDescriptor => $this->describeBoard($row), $this->db->select('SELECT * FROM test_boards WHERE domain_id = ? ORDER BY board_id', [$domainId]));
    }

    public function getBoard(int $domainId, int $boardId): ?BoardDescriptor
    {
        $row = $this->db->selectOne('SELECT * FROM test_boards WHERE domain_id = ? AND board_id = ?', [$domainId, $boardId]);
        return $row === null ? null : $this->describeBoard($row);
    }

    public function findBoardBySlug(int $domainId, string $slug): ?BoardDescriptor
    {
        $row = $this->db->selectOne('SELECT * FROM test_boards WHERE domain_id = ? AND board_slug = ?', [$domainId, $slug]);
        return $row === null ? null : $this->describeBoard($row);
    }

    public function updateBoard(int $domainId, int $boardId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        $board = $this->getBoard($domainId, $boardId);
        if ($board === null) {
            return Result::failure('게시판을 찾을 수 없습니다.');
        }
        $allowed = array_intersect_key($values, array_flip(self::MUTABLE));
        if (isset($allowed['group_id']) && $this->getGroup($domainId, (int) $allowed['group_id']) === null) {
            return Result::failure('선택한 그룹이 존재하지 않습니다.');
        }
        $merged = array_merge($board->values, $allowed);
        if ($merged == $board->values) {
            return Result::success('게시판이 수정되었습니다.');
        }
        $this->db->execute('UPDATE test_boards SET group_id = ?, values_json = ? WHERE board_id = ?', [(int) $merged['group_id'], json_encode($merged, JSON_UNESCAPED_UNICODE), $boardId]);
        $this->recordBoard($domainId, $boardId, $mutationContext);
        return Result::success('게시판이 수정되었습니다.');
    }

    public function removeBoard(int $domainId, int $boardId, ?SiteMutationContext $mutationContext = null): Result
    {
        $board = $this->getBoard($domainId, $boardId);
        if ($board === null) {
            return Result::failure('게시판을 찾을 수 없습니다.');
        }
        if ($board->isInUse()) {
            return Result::failure('게시글이 있어 삭제할 수 없습니다.');
        }
        $this->db->execute('DELETE FROM test_boards WHERE board_id = ?', [$boardId]);
        $mutationContext?->changed('board:' . $boardId, 'board', SiteMutationFingerprint::hash(['deleted' => true, 'board_id' => $boardId]));
        return Result::success('게시판이 삭제되었습니다.');
    }

    public function listGroups(int $domainId): array
    {
        return array_map(fn (array $row): BoardGroupDescriptor => $this->describeGroup($row), $this->db->select('SELECT * FROM test_board_groups WHERE domain_id = ? ORDER BY group_id', [$domainId]));
    }

    public function getGroup(int $domainId, int $groupId): ?BoardGroupDescriptor
    {
        $row = $this->db->selectOne('SELECT * FROM test_board_groups WHERE domain_id = ? AND group_id = ?', [$domainId, $groupId]);
        return $row === null ? null : $this->describeGroup($row);
    }

    public function findGroupBySlug(int $domainId, string $slug): ?BoardGroupDescriptor
    {
        $row = $this->db->selectOne('SELECT * FROM test_board_groups WHERE domain_id = ? AND group_slug = ?', [$domainId, $slug]);
        return $row === null ? null : $this->describeGroup($row);
    }

    public function removeGroup(int $domainId, int $groupId, ?SiteMutationContext $mutationContext = null): Result
    {
        if ($this->getGroup($domainId, $groupId) === null) {
            return Result::failure('게시판 그룹을 찾을 수 없습니다.');
        }
        if ($this->db->selectOne('SELECT board_id FROM test_boards WHERE group_id = ?', [$groupId]) !== null) {
            return Result::failure('소속 게시판이 있어 삭제할 수 없습니다.');
        }
        $this->db->execute('DELETE FROM test_board_groups WHERE group_id = ?', [$groupId]);
        $mutationContext?->changed('board_group:' . $groupId, 'board_group', SiteMutationFingerprint::hash(['deleted' => true, 'group_id' => $groupId]));
        return Result::success('게시판 그룹이 삭제되었습니다.');
    }

    /** @param array<string, mixed> $row */
    private function describeBoard(array $row): BoardDescriptor
    {
        $values = (array) json_decode((string) $row['values_json'], true);
        return new BoardDescriptor((int) $row['board_id'], (string) $row['board_slug'], (string) $values['board_name'], (int) $row['group_id'], (bool) $values['is_active'], (int) $row['articles'], $values, []);
    }

    /** @param array<string, mixed> $row */
    private function describeGroup(array $row): BoardGroupDescriptor
    {
        return new BoardGroupDescriptor((int) $row['group_id'], (string) $row['group_slug'], (string) $row['group_name'], true, $row);
    }

    private function recordBoard(int $domainId, int $boardId, ?SiteMutationContext $context): void
    {
        $context?->changed('board:' . $boardId, 'board', SiteMutationFingerprint::hash($this->getBoard($domainId, $boardId)?->values ?? []));
    }

    private function recordGroup(int $domainId, int $groupId, ?SiteMutationContext $context): void
    {
        $context?->changed('board_group:' . $groupId, 'board_group', SiteMutationFingerprint::hash($this->getGroup($domainId, $groupId)?->values ?? []));
    }
}
