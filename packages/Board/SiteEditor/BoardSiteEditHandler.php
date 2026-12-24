<?php
declare(strict_types=1);

namespace Mublo\Packages\Board\SiteEditor;

use Mublo\Contract\Board\BoardDescriptor;
use Mublo\Contract\Board\BoardGroupQueryInterface;
use Mublo\Contract\Board\BoardManagementInterface;
use Mublo\Contract\Board\BoardProvisioningInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolOptionsInterface;
use Mublo\Core\Result\Result;

/**
 * 사이트 편집 도구 board_group.add·board.add·board.update — 게시판 그룹과 게시판을 만들고 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | board_group.add | {} | {group_slug, group_name} |
 * | board.add | {group: 그룹ID} | {board_slug, board_name, + FIELDS 중 group_id 를 뺀 것} |
 * | board.update | {board: 게시판ID} | FIELDS 중 고칠 것 |
 *
 * - 게시판 삭제는 v1 에 없다(글이 딸린 자원). 만든 게시판은 묶음 되돌리기로만 지우며, 그 사이 글이 생겼으면 거절한다.
 * - 편집기로 만든 게시판에는 첫 안내 글을 넣지 않는다 — 미리보기에 없던 글이 생기거나 되돌리기가 막히지 않게.
 * - 게시판을 만들면 Board 가 커밋 뒤에 메뉴 항목을 자동 등록한다(트리에는 놓지 않는다). 미리보기에는 보이지 않는다.
 *
 * 저장은 Board 계약(BoardProvisioningInterface·BoardManagementInterface)으로 한다.
 */
final class BoardSiteEditHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolOptionsInterface
{
    public const TOOLS = ['board_group.add', 'board.add', 'board.update'];

    /** 변경안이 바꿀 수 있는 게시판 설정. 파일 제한·반응 설정·비밀게시판 전환·관리자 지정은 열지 않는다. */
    public const FIELDS = [
        'board_name', 'board_description', 'group_id',
        'list_level', 'read_level', 'write_level', 'comment_level', 'download_level',
        'board_skin', 'per_page', 'notice_count',
        'use_secret', 'use_comment', 'use_reaction', 'use_link', 'use_file', 'is_active',
    ];

    private const SLUG = '/^[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])$/D';

    /** @param list<string> $skins 고를 수 있는 게시판 스킨 */
    public function __construct(
        private readonly BoardProvisioningInterface $provisioning,
        private readonly BoardManagementInterface $boards,
        private readonly BoardGroupQueryInterface $groups,
        private readonly array $skins
    ) {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true);
    }

    public function priority(): int
    {
        return 0;
    }

    public function toolOptions(string $tool, int $domainId): array
    {
        if (!in_array($tool, ['board.add', 'board.update'], true)) {
            return [];
        }
        return [
            'board_skin' => array_map(static fn (string $skin): array => ['value' => $skin, 'label' => $skin], $this->skins),
            // board.add 의 target.group, board.update 의 group_id 에 쓰는 그룹 ID
            'group' => array_map(
                static fn (\Mublo\Contract\Board\BoardGroupDescriptor $g): array => ['value' => (string) $g->groupId, 'label' => $g->name, 'description' => $g->slug],
                $this->groups->listGroups($domainId)
            ),
        ];
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        $domainId = $context->domainId;

        if ($tool === 'board_group.add') {
            $keys = array_keys($input);
            sort($keys);
            if ($target !== [] || $keys !== ['group_name', 'group_slug']) {
                throw $this->invalid('board_group.add 는 target {} 와 input {group_slug, group_name} 입니다.');
            }
            $this->assertSlug($input['group_slug'], 'group_slug');
            $this->assertName($input['group_name'], 'group_name');
            if ($this->groups->findGroupBySlug($domainId, $input['group_slug']) !== null) {
                throw $this->invalid("이미 있는 게시판 그룹 주소입니다: {$input['group_slug']}");
            }
        } elseif ($tool === 'board.add') {
            if (array_keys($target) !== ['group']) {
                throw $this->invalid('board.add 의 target 은 {group} 입니다.');
            }
            if (!self::isReference($target['group'])) {
                $this->group($domainId, $target['group']);
            }
            $values = $input;
            unset($values['board_slug']);
            if (array_key_exists('group_id', $values)) {
                throw $this->invalid('board.add 의 그룹은 target.group 으로 정합니다.');
            }
            $this->assertSlug($input['board_slug'] ?? null, 'board_slug');
            if (!array_key_exists('board_name', $values)) {
                throw $this->invalid('board.add 에는 board_name 이 필요합니다.');
            }
            $this->assertValues($domainId, $values);
            if ($this->boards->findBoardBySlug($domainId, $input['board_slug']) !== null) {
                throw $this->invalid("이미 있는 게시판 주소입니다: {$input['board_slug']}");
            }
        } else {
            if (array_keys($target) !== ['board']) {
                throw $this->invalid('board.update 의 target 은 {board} 입니다.');
            }
            if (!self::isReference($target['board'])) {
                $this->board($domainId, $target['board']);
            }
            if ($input === []) {
                throw $this->invalid('board.update 에는 고칠 설정이 필요합니다.');
            }
            $this->assertValues($domainId, $input);
        }
        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지난다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Board site edit operations must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $domainId = $context->domainId;
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];

        if ($operation['tool'] === 'board_group.add') {
            $created = $this->ensure($this->provisioning->ensureGroup($domainId, $input['group_slug'], ['group_name' => $input['group_name']], $mutation));
            if ($created->get('created') !== true) {
                throw $this->rejected('OPERATION_FAILED', "게시판 그룹 주소 {$input['group_slug']} 를 이미 다른 곳에서 만들었습니다.");
            }
            $groupId = (int) $created->get('group_id');
            $group = $this->groups->getGroup($domainId, $groupId);
            if ($group === null) {
                throw $this->rejected('OPERATION_FAILED', '만든 게시판 그룹을 다시 읽지 못했습니다.');
            }
            return new SiteEditorOperationResult(['group_id' => $groupId, 'group_slug' => $input['group_slug']], [[
                'resource_id' => 'board_group:' . $groupId,
                'resource_type' => 'board_group',
                // 게시판을 먼저 되돌린 뒤 빈 그룹을 지운다.
                'restore_phase' => 10,
                'group_id' => $groupId,
                'before' => null,
                // 미리보기 overlay 가 그룹 전체를 그린다.
                'after' => ['group_id' => $groupId, 'group_slug' => $group->slug, 'group_name' => $group->name, 'is_active' => $group->active, 'values' => $group->values],
            ]]);
        }

        if ($operation['tool'] === 'board.add') {
            $group = $this->group($domainId, $target['group']);
            $preset = $input;
            unset($preset['board_slug']);
            $preset['group_slug'] = $group->slug;
            $preset['placeholder_posts'] = [];
            $created = $this->ensure($this->provisioning->ensureBoard($domainId, $input['board_slug'], $preset, $mutation));
            if ($created->get('created') !== true) {
                throw $this->rejected('OPERATION_FAILED', "게시판 주소 {$input['board_slug']} 를 이미 다른 곳에서 만들었습니다.");
            }
            $board = $this->board($domainId, (int) $created->get('board_id'));
            return new SiteEditorOperationResult(
                ['board_id' => $board->boardId, 'board_slug' => $board->slug, 'url' => '/board/' . $board->slug],
                [$this->boardChange($board, null)]
            );
        }

        $board = $this->board($domainId, $target['board']);
        $before = self::pick($board);
        $this->ensure($this->boards->updateBoard($domainId, $board->boardId, $input, $mutation));
        return new SiteEditorOperationResult(
            ['board_id' => $board->boardId, 'updated' => array_keys($input)],
            [$this->boardChange($this->board($domainId, $board->boardId), $before)]
        );
    }

    /**
     * 되돌리기용 이전 값 — 도구가 다룰 수 있는 설정 전부.
     *
     * @return array<string, mixed>
     */
    public static function pick(BoardDescriptor $board): array
    {
        $picked = [];
        foreach (self::FIELDS as $field) {
            $picked[$field] = $board->values[$field] ?? null;
        }
        return $picked;
    }

    /**
     * @param array<string, mixed>|null $before 새로 만든 게시판이면 null
     * @return array<string, mixed>
     */
    private function boardChange(BoardDescriptor $board, ?array $before): array
    {
        return [
            'resource_id' => 'board:' . $board->boardId,
            'resource_type' => 'board',
            'restore_phase' => 0,
            'board_id' => $board->boardId,
            'before' => $before === null ? null : ['values' => $before],
            // 미리보기 overlay 가 게시판 전체 설정으로 그린다.
            'after' => [
                'board_id' => $board->boardId,
                'board_slug' => $board->slug,
                'board_name' => $board->name,
                'group_id' => $board->groupId,
                'is_active' => $board->active,
                'category_ids' => $board->categoryIds,
                'values' => $board->values,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @throws SiteEditorOperationRejectedException
     */
    private function assertValues(int $domainId, array $values): void
    {
        $unknown = array_diff(array_keys($values), self::FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('바꿀 수 없는 게시판 설정입니다: ' . implode(', ', $unknown));
        }
        foreach ($values as $field => $value) {
            if ($field === 'group_id') {
                if (!self::isReference($value)) {
                    $this->group($domainId, $value);
                }
                continue;
            }
            if ($field === 'board_name') {
                $this->assertName($value, $field);
                continue;
            }
            $valid = match ($field) {
                'board_description' => $value === null || (is_string($value) && mb_strlen($value) <= 500),
                'list_level', 'read_level', 'write_level', 'comment_level', 'download_level' => is_int($value) && $value >= 0 && $value <= 255,
                'board_skin' => in_array($value, $this->skins, true),
                'per_page' => is_int($value) && $value >= 1 && $value <= 100,
                'notice_count' => is_int($value) && $value >= 0 && $value <= 20,
                'use_secret', 'use_comment', 'use_reaction', 'use_link', 'use_file', 'is_active' => is_bool($value),
                default => false,
            };
            if (!$valid) {
                throw $this->invalid("게시판 설정 {$field} 값이 올바르지 않습니다."
                    . ($field === 'board_skin' ? ' 고를 수 있는 스킨: ' . implode(', ', $this->skins) : ''));
            }
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function assertSlug(mixed $slug, string $field): void
    {
        if (!is_string($slug) || preg_match(self::SLUG, $slug) !== 1) {
            throw $this->invalid("{$field} 는 영문 소문자·숫자·하이픈 2~50자입니다(하이픈으로 시작·끝 불가).");
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function assertName(mixed $name, string $field): void
    {
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 100) {
            throw $this->invalid("{$field} 는 1~100자입니다.");
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function group(int $domainId, mixed $groupId): \Mublo\Contract\Board\BoardGroupDescriptor
    {
        $group = is_int($groupId) && $groupId > 0 ? $this->groups->getGroup($domainId, $groupId) : null;
        if ($group === null) {
            throw $this->rejected('TARGET_NOT_FOUND', '게시판 그룹을 찾을 수 없습니다: ' . json_encode($groupId), 'board_group:' . (is_int($groupId) ? $groupId : ''));
        }
        return $group;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function board(int $domainId, mixed $boardId): BoardDescriptor
    {
        $board = is_int($boardId) && $boardId > 0 ? $this->boards->getBoard($domainId, $boardId) : null;
        if ($board === null) {
            throw $this->rejected('TARGET_NOT_FOUND', '게시판을 찾을 수 없습니다: ' . json_encode($boardId), 'board:' . (is_int($boardId) ? $boardId : ''));
        }
        return $board;
    }

    /** 앞 operation 결과 참조({"$ref": "op_01.result.group_id"}) — 엔진이 적용 직전에 값으로 바꾼다. */
    private static function isReference(mixed $value): bool
    {
        return is_array($value) && array_keys($value) === ['$ref'];
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw $this->rejected('OPERATION_FAILED', $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return $this->rejected('OPERATION_INVALID', $message);
    }

    private function rejected(string $code, string $message, string $resourceId = ''): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException($code, $message, $resourceId);
    }
}
