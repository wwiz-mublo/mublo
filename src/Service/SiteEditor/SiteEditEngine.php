<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Contract\Site\SiteMutationScope;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Infrastructure\Database\Database;
use Mublo\Infrastructure\Database\DatabaseException;
use Mublo\Repository\SiteEditor\ChangeSetRepository;

/**
 * 사이트 편집 엔진 — 변경안을 검증·미리보기·적용·되돌리기한다.
 *
 * 엔진은 AI 를 부르지 않는다. 변경안은 외부 앱이나 관리자 AI 입력창이 만들어 넣는다.
 * 실제 저장은 각 도구 handler 가 기존 저장 계약으로 하고, 엔진은 그 호출을 하나의 트랜잭션과
 * 하나의 사이트 변경 기록(correlation_id = change set id)으로 묶는다.
 *
 *     validate → validated ─preview→ previewed ─apply→ applied ─restore→ restored
 *
 * 미리보기는 같은 handler 를 롤백되는 트랜잭션 안에서 돌려 최종 상태를 읽는다. 그래서 미리보기와
 * 실제 적용이 같은 코드를 지난다. 이 트랜잭션은 엔진이 직접 열어야 하므로 바깥 트랜잭션 안에서
 * 부르면 거절한다.
 *
 * @internal 외부 앱의 계약은 HTTP 프로토콜이고, 패키지의 계약은 SiteEditor handler 인터페이스다.
 */
final class SiteEditEngine
{
    public const PENDING_RETENTION_DAYS = 30;
    public const RESTORE_RETENTION_DAYS = 90;
    public const PREVIEW_TTL_MINUTES = 30;

    public function __construct(
        private readonly Database $db,
        private readonly ChangeSetRepository $changeSets,
        private readonly SiteEditHandlerRegistry $handlers,
        private readonly SiteMutationRecorderInterface $recorder
    ) {
    }

    /**
     * 변경안을 검증하고 변경 묶음을 만든다. 같은 변경안이 아직 적용 전이면 그 묶음을 돌려준다.
     *
     * @param array<mixed> $plan
     * @return array{change_set_id:string,status:string,reused:bool}
     * @throws SiteEditorOperationRejectedException
     */
    public function validate(int $domainId, array $plan, SiteEditActor $actor): array
    {
        $changePlan = ChangePlan::fromArray($plan);
        $hash = $changePlan->hash();
        $existing = $this->changeSets->findReusable($domainId, $hash, $this->daysAgo(self::PENDING_RETENTION_DAYS));
        if ($existing !== null) {
            return ['change_set_id' => (string) $existing['change_set_id'], 'status' => (string) $existing['status'], 'reused' => true];
        }

        $changeSetId = $this->uuid();
        $context = new SiteEditContext($domainId, $changeSetId, $this->contextSnapshot($domainId, $actor));
        $operations = [];
        foreach ($changePlan->operations as $operation) {
            $handler = $this->handlers->handlerFor($operation['tool'], $operation, $context);
            $normalized = $handler->validate($operation, $context);
            // handler 는 target·input 만 정규화한다. op_id·tool 은 엔진이 지킨다.
            $operations[] = [
                'op_id' => $operation['op_id'],
                'tool' => $operation['tool'],
                'target' => is_array($normalized['target'] ?? null) ? $normalized['target'] : $operation['target'],
                'input' => is_array($normalized['input'] ?? null) ? $normalized['input'] : $operation['input'],
            ];
        }

        $stored = $changePlan->toArray();
        $stored['operations'] = $operations;
        $this->changeSets->create($changeSetId, $domainId, $hash, $stored, $changePlan->summary, $actor->source, $actor->memberId);

        return ['change_set_id' => $changeSetId, 'status' => ChangeSetRepository::STATUS_VALIDATED, 'reused' => false];
    }

    /**
     * 변경 묶음을 롤백되는 트랜잭션에서 시험 적용해 최종 상태를 저장하고 미리보기 토큰을 준다.
     *
     * @return array{change_set_id:string,preview_token:string,expires_at:string,results:array<string,array<string,mixed>>,warnings:list<string>,resources:list<string>}
     * @throws SiteEditorOperationRejectedException
     */
    public function preview(int $domainId, string $changeSetId, SiteEditActor $actor): array
    {
        $changeSet = $this->load($domainId, $changeSetId);
        $status = (string) $changeSet['status'];
        if (!in_array($status, [ChangeSetRepository::STATUS_VALIDATED, ChangeSetRepository::STATUS_PREVIEWED], true)) {
            throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, '적용 전 변경 묶음만 미리볼 수 있습니다.');
        }
        $this->assertOwnsTransaction();

        $run = $this->dryRun($domainId, $changeSetId, $this->operationsOf($changeSet), $actor);

        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + self::PREVIEW_TTL_MINUTES * 60);
        $this->unwrap(fn () => $this->db->transaction(function () use ($domainId, $changeSetId, $status, $run, $token, $expiresAt): void {
            if (!$this->changeSets->transition($domainId, $changeSetId, $status, ChangeSetRepository::STATUS_PREVIEWED, [
                'guard' => $run['guard'],
                'result' => $run['results'],
                'previewed_at' => date('Y-m-d H:i:s'),
            ])) {
                throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, '변경 묶음 상태가 그사이 바뀌었습니다.');
            }
            $this->changeSets->savePreview(hash('sha256', $token), $changeSetId, $domainId, $run['state'], $expiresAt);
        }));

        return [
            'change_set_id' => $changeSetId,
            'preview_token' => $token,
            'expires_at' => $expiresAt,
            'results' => $run['results'],
            'warnings' => $run['warnings'],
            'resources' => array_keys($run['guard']),
        ];
    }

    /**
     * 미리본 변경 묶음을 적용한다. 미리보기 뒤 대상 자원이 바뀌었으면 거절한다.
     *
     * @return array{change_set_id:string,site_revision:int,results:array<string,array<string,mixed>>,warnings:list<string>}
     * @throws SiteEditorOperationRejectedException
     */
    public function apply(int $domainId, string $changeSetId, SiteEditActor $actor): array
    {
        $changeSet = $this->load($domainId, $changeSetId);
        if ($changeSet['status'] !== ChangeSetRepository::STATUS_PREVIEWED) {
            throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, '미리보기를 마친 변경 묶음만 적용할 수 있습니다.');
        }
        $this->assertOwnsTransaction();
        $guard = is_array($changeSet['guard']) ? $changeSet['guard'] : [];
        $operations = $this->operationsOf($changeSet);

        return $this->unwrap(fn (): array => $this->db->transaction(function () use (
            $domainId,
            $changeSetId,
            $actor,
            $guard,
            $operations
        ): array {
            $this->assertGuard($domainId, $guard);

            $mutation = SiteMutationContext::create($domainId, $actor->source, $changeSetId);
            $context = (new SiteEditContext($domainId, $changeSetId, $this->contextSnapshot($domainId, $actor)))
                ->forApply($mutation);
            $run = SiteMutationScope::run(
                $actor->source,
                $changeSetId,
                fn (): array => $this->runOperations($operations, $context, false)
            );
            // 아직 record 전이라 이 묶음이 바꾸기 직전의 지문이다. 되돌린 뒤 앞선 묶음을 잇는 데 쓴다.
            $before = $this->recorder->resourceRevisions($domainId, array_map('strval', array_keys($run['changes'])));
            $receipt = $this->recorder->record($mutation);

            $fingerprints = [];
            foreach ($mutation->resources() as $resource) {
                $fingerprints[$resource->resourceId] = $resource->fingerprint;
            }
            $this->changeSets->saveResources($changeSetId, $domainId, $this->resourceRecords($run['changes'], $before, $fingerprints));

            if (!$this->changeSets->transition($domainId, $changeSetId, ChangeSetRepository::STATUS_PREVIEWED, ChangeSetRepository::STATUS_APPLIED, [
                'result' => $run['results'],
                'applied_at' => date('Y-m-d H:i:s'),
                'applied_site_revision' => $receipt->siteRevision > 0 ? $receipt->siteRevision : null,
            ])) {
                throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, '변경 묶음 상태가 그사이 바뀌었습니다.');
            }

            return [
                'change_set_id' => $changeSetId,
                'site_revision' => $receipt->siteRevision,
                'results' => $run['results'],
                'warnings' => $run['warnings'],
            ];
        }));
    }

    /**
     * 적용한 변경 묶음 전체를 적용 전으로 되돌린다. 그 뒤 누가 같은 자원을 고쳤으면 전부 거절한다.
     * 겹치는 묶음은 나중 것부터 차례로 되돌릴 수 있다.
     *
     * @return array{change_set_id:string,site_revision:int,warnings:list<string>}
     * @throws SiteEditorOperationRejectedException
     */
    public function restore(int $domainId, string $changeSetId, SiteEditActor $actor): array
    {
        $changeSet = $this->load($domainId, $changeSetId);
        if ($changeSet['status'] === ChangeSetRepository::STATUS_ARCHIVED) {
            throw SiteEditRejection::of(SiteEditErrorCode::RESTORE_EXPIRED, '되돌리기 보관 기간이 지났습니다.');
        }
        if ($changeSet['status'] !== ChangeSetRepository::STATUS_APPLIED) {
            throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, '적용한 변경 묶음만 되돌릴 수 있습니다.');
        }
        if ((string) $changeSet['applied_at'] < $this->daysAgo(self::RESTORE_RETENTION_DAYS)) {
            throw SiteEditRejection::of(SiteEditErrorCode::RESTORE_EXPIRED, '되돌리기 보관 기간이 지났습니다.');
        }
        $this->assertOwnsTransaction();
        $resources = $this->changeSets->findResources($domainId, $changeSetId);

        return $this->unwrap(fn (): array => $this->db->transaction(function () use (
            $domainId,
            $changeSetId,
            $actor,
            $resources
        ): array {
            $this->assertUnchangedSinceApply($domainId, $resources);

            $mutation = SiteMutationContext::create($domainId, $actor->source, $changeSetId);
            $context = (new SiteEditContext($domainId, $changeSetId, $this->contextSnapshot($domainId, $actor)))
                ->forApply($mutation);

            // 같은 단계 안에서는 나중에 바뀐 자원부터, 단계는 낮은 것부터(예: 블록 행 → 행 순서).
            usort($resources, static fn (array $a, array $b): int =>
                [$a['restore_phase'], -$a['seq']] <=> [$b['restore_phase'], -$b['seq']]);

            $warnings = [];
            SiteMutationScope::run($actor->source, $changeSetId, function () use ($resources, $context, &$warnings): void {
                $prior = [];
                foreach ($resources as $resource) {
                    // after_fingerprint 가 null 이면 저장 경로가 이 자원을 실제로 바꾸지 않았다는 뜻이다
                    // (예: 이미 숨겨진 행 숨기기). handler 는 그런 자원을 건드리지 않는다.
                    $snapshot = [
                        'resource_id' => $resource['resource_id'],
                        'resource_type' => $resource['resource_type'],
                        'after_fingerprint' => $resource['after_fingerprint'],
                    ] + $resource['change'];
                    $handler = $this->handlers->restoreHandlerFor($resource['resource_type'], $resource['resource_id']);
                    $stepContext = $context->withPriorResults($prior);
                    $snapshot = $handler->validateRestore($snapshot, $stepContext);
                    $result = $handler->restore($snapshot, $stepContext);
                    $prior[$resource['resource_id']] = $result->result;
                    array_push($warnings, ...$result->warnings);
                }
            });
            $receipt = $this->recorder->record($mutation);
            $this->reopenEarlierChangeSets($domainId, $resources, $mutation);

            if (!$this->changeSets->transition($domainId, $changeSetId, ChangeSetRepository::STATUS_APPLIED, ChangeSetRepository::STATUS_RESTORED, [
                'restored_at' => date('Y-m-d H:i:s'),
            ])) {
                throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_STATE_INVALID, '변경 묶음 상태가 그사이 바뀌었습니다.');
            }

            return ['change_set_id' => $changeSetId, 'site_revision' => $receipt->siteRevision, 'warnings' => $warnings];
        }));
    }

    /**
     * 미리보기 토큰으로 저장된 최종 상태를 읽는다. 만료됐거나 다른 사이트 토큰이면 null.
     * 묶음이 이미 적용·되돌려졌으면 null — 그 뒤에는 운영 화면이 곧 결과다.
     *
     * @return array{change_set_id:string,state:array<string,mixed>,expires_at:string}|null
     */
    public function previewState(int $domainId, string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        $preview = $this->changeSets->findPreview(hash('sha256', $token));
        if ($preview === null || $preview['domain_id'] !== $domainId) {
            return null;
        }
        $changeSet = $this->changeSets->find($domainId, $preview['change_set_id']);
        if (($changeSet['status'] ?? null) !== ChangeSetRepository::STATUS_PREVIEWED) {
            return null;
        }
        return ['change_set_id' => $preview['change_set_id'], 'state' => $preview['state'], 'expires_at' => $preview['expires_at']];
    }

    /**
     * 변경 묶음 한 개의 공개 정보 — 상태·요약·operation·결과·시각.
     *
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    public function changeSet(int $domainId, string $changeSetId): array
    {
        return $this->describe($this->load($domainId, $changeSetId), true);
    }

    /**
     * 최근 변경 묶음 목록(operation 은 빼고 개수만).
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $domainId, int $limit = 20): array
    {
        return array_map(fn (array $row): array => $this->describe($row, false), $this->changeSets->listRecent($domainId, $limit));
    }

    /**
     * 이 사이트에서 쓸 수 있는 카탈로그 도구와 선택지(theme.apply 스킨 등).
     *
     * @return array<string, array<string, list<array<string, mixed>>>>
     */
    public function availableTools(int $domainId, SiteEditActor $actor): array
    {
        $context = new SiteEditContext($domainId, '00000000-0000-4000-8000-000000000000', $this->contextSnapshot($domainId, $actor));
        return $this->handlers->availableTools(array_keys($this->handlers->catalog()), $context);
    }

    /**
     * 프로토콜이 아는 도구 설명 — 코어 카탈로그 + 패키지·플러그인이 알린 도구.
     *
     * @return array<string, array{group:string,target:string,input:string,summary:string}>
     */
    public function toolCatalog(): array
    {
        return $this->handlers->catalog();
    }

    public function currentSiteRevision(int $domainId): int
    {
        return $this->recorder->currentSiteRevision($domainId);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function describe(array $row, bool $withOperations): array
    {
        $operations = $this->operationsOf($row);
        $view = [
            'change_set_id' => (string) $row['change_set_id'],
            'status' => (string) $row['status'],
            'summary' => (string) ($row['summary'] ?? ''),
            'source' => (string) $row['source'],
            'operation_count' => count($operations),
            'results' => $row['result'],
            'applied_site_revision' => $row['applied_site_revision'],
            'created_at' => $row['created_at'],
            'previewed_at' => $row['previewed_at'] ?? null,
            'applied_at' => $row['applied_at'] ?? null,
            'restored_at' => $row['restored_at'] ?? null,
        ];
        if ($withOperations) {
            $view['operations'] = $operations;
        }
        return $view;
    }

    /** @return array{previews:int,pending:int,archived:int} */
    public function purgeExpired(): array
    {
        return $this->changeSets->purge(
            $this->daysAgo(self::PENDING_RETENTION_DAYS),
            $this->daysAgo(self::RESTORE_RETENTION_DAYS)
        );
    }

    /**
     * @param list<array{op_id:string,tool:string,target:array<string,mixed>,input:array<string,mixed>}> $operations
     * @return array{results:array<string,array<string,mixed>>,warnings:list<string>,guard:array<string,int>,state:array<string,mixed>}
     */
    private function dryRun(int $domainId, string $changeSetId, array $operations, SiteEditActor $actor): array
    {
        try {
            $this->db->transaction(function () use ($domainId, $changeSetId, $operations, $actor): void {
                $mutation = SiteMutationContext::create($domainId, $actor->source, $changeSetId);
                $context = (new SiteEditContext($domainId, $changeSetId, $this->contextSnapshot($domainId, $actor)))
                    ->forApply($mutation);
                $run = SiteMutationScope::run(
                    $actor->source,
                    $changeSetId,
                    fn (): array => $this->runOperations($operations, $context, true)
                );

                $ids = array_keys($run['changes']);
                foreach ($mutation->resources() as $resource) {
                    $ids[] = $resource->resourceId;
                }
                $ids = array_values(array_unique($ids));
                // 기록(record)을 하지 않았으므로 site_resource_revisions 는 아직 변경 전 값이다.
                $revisions = $ids === [] ? [] : $this->recorder->resourceRevisions($domainId, $ids);
                $guard = [];
                foreach ($ids as $id) {
                    $guard[$id] = (int) ($revisions[$id]['revision'] ?? 0);
                }
                ksort($guard, SORT_STRING);

                throw new SiteEditDryRunComplete([
                    'results' => $run['results'],
                    'warnings' => $run['warnings'],
                    'guard' => $guard,
                    'state' => $this->previewStateOf($run['changes']),
                ]);
            });
        } catch (SiteEditDryRunComplete $complete) {
            return $complete->payload;
        } catch (DatabaseException $e) {
            $previous = $e->getPrevious();
            if ($previous instanceof SiteEditDryRunComplete) {
                return $previous->payload;
            }
            throw $this->rejectionFrom($e);
        }
        throw new \LogicException('Site edit dry run did not complete.');
    }

    /**
     * @param list<array{op_id:string,tool:string,target:array<string,mixed>,input:array<string,mixed>}> $operations
     * @return array{results:array<string,array<string,mixed>>,warnings:list<string>,changes:array<string,array<string,mixed>>}
     */
    private function runOperations(array $operations, SiteEditContext $context, bool $dryRun): array
    {
        $results = [];
        $warnings = [];
        $changes = [];
        foreach ($operations as $operation) {
            $resolved = $operation;
            $resolved['target'] = ReferenceResolver::resolve($operation['target'], $results);
            $resolved['input'] = ReferenceResolver::resolve($operation['input'], $results);
            $stepContext = $context->withPriorResults($results);
            $handler = $this->handlers->handlerFor($resolved['tool'], $resolved, $stepContext);
            $result = $dryRun ? $handler->preview($resolved, $stepContext) : $handler->apply($resolved, $stepContext);
            $results[$operation['op_id']] = $result->result;
            foreach ($result->warnings as $warning) {
                $warnings[] = $operation['op_id'] . ': ' . $warning;
            }
            $this->mergeChanges($changes, $result, $operation['op_id']);
        }
        return ['results' => $results, 'warnings' => $warnings, 'changes' => $changes];
    }

    /**
     * 같은 자원을 여러 operation 이 바꾸면 처음 before 와 마지막 after 를 남긴다.
     *
     * @param array<string, array<string, mixed>> $changes
     */
    private function mergeChanges(array &$changes, SiteEditorOperationResult $result, string $opId): void
    {
        foreach ($result->resourceChanges as $change) {
            $id = (string) $change['resource_id'];
            if (!array_key_exists('before', $change)) {
                throw new \LogicException("Site editor resource change {$id} from {$opId} has no before state.");
            }
            if (!isset($changes[$id])) {
                $changes[$id] = $change;
                continue;
            }
            $merged = $change;
            $merged['before'] = $changes[$id]['before'];
            $changes[$id] = $merged + $changes[$id];
        }
    }

    /**
     * @param array<string, array<string, mixed>> $changes
     * @param array<string, array{fingerprint:string}> $before resource_id → 적용 직전 revision 기록
     * @param array<string, string> $fingerprints resource_id → 적용 직후 fingerprint
     * @return list<array{resource_id:string,resource_type:string,restore_phase:int,change:array<string,mixed>,after_fingerprint:?string}>
     */
    private function resourceRecords(array $changes, array $before, array $fingerprints): array
    {
        $records = [];
        foreach ($changes as $id => $change) {
            $type = (string) $change['resource_type'];
            $phase = (int) ($change['restore_phase'] ?? 0);
            // 되돌리기에 쓰지 않는 값(after·식별자)은 저장하지 않는다.
            unset($change['after'], $change['resource_id'], $change['resource_type'], $change['restore_phase']);
            if (isset($before[$id])) {
                $change['before_fingerprint'] = $before[$id]['fingerprint'];
            }
            $records[] = [
                'resource_id' => (string) $id,
                'resource_type' => $type,
                'restore_phase' => $phase,
                'change' => $change,
                'after_fingerprint' => $fingerprints[$id] ?? null,
            ];
        }
        return $records;
    }

    /**
     * @param array<string, array<string, mixed>> $changes
     * @return array{resources:array<string,array{resource_type:string,created:bool,after:mixed}>}
     */
    private function previewStateOf(array $changes): array
    {
        $resources = [];
        foreach ($changes as $id => $change) {
            $resources[$id] = [
                'resource_type' => (string) $change['resource_type'],
                'created' => $change['before'] === null,
                'after' => $change['after'] ?? null,
            ];
        }
        return ['resources' => $resources];
    }

    /**
     * @param array<string, int> $guard
     * @throws SiteEditorOperationRejectedException
     */
    private function assertGuard(int $domainId, array $guard): void
    {
        if ($guard === []) {
            return;
        }
        $current = $this->recorder->resourceRevisions($domainId, array_keys($guard));
        foreach ($guard as $id => $revision) {
            if ((int) ($current[$id]['revision'] ?? 0) !== (int) $revision) {
                throw SiteEditRejection::of(
                    SiteEditErrorCode::RESOURCE_REVISION_CONFLICT,
                    '미리보기 뒤 사이트가 바뀌었습니다. 변경안을 다시 만들어 주세요.',
                    (string) $id
                );
            }
        }
    }

    /**
     * @param list<array{resource_id:string,after_fingerprint:?string}> $resources
     * @throws SiteEditorOperationRejectedException
     */
    private function assertUnchangedSinceApply(int $domainId, array $resources): void
    {
        $expected = [];
        foreach ($resources as $resource) {
            if ($resource['after_fingerprint'] !== null) {
                $expected[$resource['resource_id']] = $resource['after_fingerprint'];
            }
        }
        if ($expected === []) {
            return;
        }
        $current = $this->recorder->resourceRevisions($domainId, array_keys($expected));
        foreach ($expected as $id => $fingerprint) {
            if (($current[$id]['fingerprint'] ?? null) !== $fingerprint) {
                throw SiteEditRejection::of(
                    SiteEditErrorCode::RESTORE_RESOURCE_CHANGED,
                    '적용 뒤 이 변경과 겹치는 수정이 있어 되돌릴 수 없습니다.',
                    (string) $id
                );
            }
        }
    }

    /**
     * 되돌린 자원은 이 묶음을 적용하기 직전 내용이지만, 저장하면서 revision·수정 시각이 바뀌어 지문은 다르다.
     * 바로 그 직전 상태를 만든 묶음의 지문을 지금 값으로 옮겨, 나중 묶음부터 차례로 되돌릴 수 있게 한다.
     * 두 묶음 사이에 다른 수정이 있었으면 직전 지문이 맞지 않아 아무것도 옮기지 않는다.
     *
     * @param list<array{resource_id:string,change:array<string,mixed>,after_fingerprint:?string}> $resources
     */
    private function reopenEarlierChangeSets(int $domainId, array $resources, SiteMutationContext $mutation): void
    {
        $current = [];
        foreach ($mutation->resources() as $resource) {
            $current[$resource->resourceId] = $resource->fingerprint;
        }
        $changed = array_filter($resources, static fn (array $resource): bool => $resource['after_fingerprint'] !== null);
        foreach ($changed as $resource) {
            if (!isset($current[$resource['resource_id']])) {
                // 지웠던 자원이 새 ID 로 되살아났다. 앞선 묶음은 옛 ID 를 가리키므로 계속 막아 둔다.
                return;
            }
        }
        foreach ($changed as $resource) {
            $before = $resource['change']['before_fingerprint'] ?? null;
            if (is_string($before)) {
                $this->changeSets->replaceAfterFingerprint($domainId, $resource['resource_id'], $before, $current[$resource['resource_id']]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    private function load(int $domainId, string $changeSetId): array
    {
        $changeSet = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $changeSetId) === 1
            ? $this->changeSets->find($domainId, $changeSetId)
            : null;
        if ($changeSet === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::CHANGE_SET_NOT_FOUND, '변경 묶음을 찾을 수 없습니다.');
        }
        return $changeSet;
    }

    /**
     * @param array<string, mixed> $changeSet
     * @return list<array{op_id:string,tool:string,target:array<string,mixed>,input:array<string,mixed>}>
     */
    private function operationsOf(array $changeSet): array
    {
        $operations = is_array($changeSet['plan']) ? ($changeSet['plan']['operations'] ?? []) : [];
        return is_array($operations) ? array_values($operations) : [];
    }

    /** @return array{actor:array{source:string,member_id:?int,is_super:bool},site_revision:int} */
    private function contextSnapshot(int $domainId, SiteEditActor $actor): array
    {
        return ['actor' => $actor->toArray(), 'site_revision' => $this->recorder->currentSiteRevision($domainId)];
    }

    /** @throws SiteEditorOperationRejectedException */
    private function assertOwnsTransaction(): void
    {
        if ($this->db->inTransaction()) {
            // 미리보기 롤백·적용 커밋은 엔진이 소유해야 한다. 바깥 트랜잭션에 섞이면 둘 다 보장되지 않는다.
            throw new \LogicException('Site edit engine must not run inside an outer transaction.');
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws SiteEditorOperationRejectedException
     */
    private function unwrap(callable $work): mixed
    {
        try {
            return $work();
        } catch (DatabaseException $e) {
            throw $this->rejectionFrom($e);
        }
    }

    private function rejectionFrom(DatabaseException $e): \Throwable
    {
        $previous = $e->getPrevious();
        return $previous instanceof SiteEditorOperationRejectedException ? $previous : $e;
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
