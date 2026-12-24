<?php
declare(strict_types=1);

namespace Mublo\Packages\Board\SiteEditor;

use Mublo\Contract\Board\BoardGroupManagementInterface;
use Mublo\Contract\Board\BoardGroupQueryInterface;
use Mublo\Contract\Board\BoardManagementInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;

/**
 * board·board_group 자원을 되돌린다.
 *
 * - 만든 게시판은 지운다. 그 사이 글이 생겼으면 거절한다(글을 지우는 되돌리기는 하지 않는다).
 * - 고친 게시판은 도구가 다루는 설정을 이전 값으로 다시 쓴다.
 * - 만든 그룹은 지운다. 그 사이 다른 게시판이 들어왔으면 거절한다.
 */
final class BoardSiteEditRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(
        private readonly BoardManagementInterface $boards,
        private readonly BoardGroupQueryInterface $groups,
        private readonly BoardGroupManagementInterface $groupManagement
    ) {
    }

    public function supportsResource(string $resourceType): bool
    {
        return in_array($resourceType, ['board', 'board_group'], true);
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $before = $snapshot['before'] ?? null;
        $valid = match ($snapshot['resource_type'] ?? null) {
            'board' => is_int($snapshot['board_id'] ?? null) && array_key_exists('before', $snapshot)
                && ($before === null || (is_array($before['values'] ?? null)
                    && array_diff(array_keys($before['values']), BoardSiteEditHandler::FIELDS) === [])),
            'board_group' => is_int($snapshot['group_id'] ?? null) && array_key_exists('before', $snapshot) && $before === null,
            default => false,
        };
        if (!$valid) {
            throw new SiteEditorOperationRejectedException('OPERATION_INVALID', '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Board restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $domainId = $context->domainId;
        $resourceId = (string) $snapshot['resource_id'];

        if ($snapshot['resource_type'] === 'board_group') {
            $groupId = (int) $snapshot['group_id'];
            if ($this->groups->getGroup($domainId, $groupId) === null) {
                return new SiteEditorOperationResult(['skipped' => true]);
            }
            $removed = $this->groupManagement->removeGroup($domainId, $groupId, $mutation);
            if ($removed->isFailure()) {
                throw new SiteEditorOperationRejectedException(
                    'RESTORE_RESOURCE_CHANGED',
                    '만든 게시판 그룹에 그 뒤 다른 게시판이 들어와 지울 수 없습니다: ' . $removed->getMessage(),
                    $resourceId
                );
            }
            return new SiteEditorOperationResult(['restored' => true]);
        }

        $boardId = (int) $snapshot['board_id'];
        $board = $this->boards->getBoard($domainId, $boardId);
        if ($snapshot['before'] === null) {
            if ($board === null) {
                return new SiteEditorOperationResult(['skipped' => true]);
            }
            if ($board->isInUse()) {
                throw new SiteEditorOperationRejectedException('RESTORE_RESOURCE_CHANGED', "만든 게시판에 그 뒤 글이 올라와 지울 수 없습니다: {$board->slug}", $resourceId);
            }
            $result = $this->boards->removeBoard($domainId, $boardId, $mutation);
        } else {
            $result = $this->boards->updateBoard($domainId, $boardId, $snapshot['before']['values'], $mutation);
        }
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage(), $resourceId);
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
