<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

/**
 * 구조 검증을 통과한 변경안.
 *
 *     {
 *       "schema_version": 1,
 *       "summary": "메인에 신상품 블록 추가",
 *       "observed_site_revision": 1234,
 *       "operations": [
 *         {"op_id": "op_01", "tool": "block.add", "target": {...}, "input": {...}},
 *         {"op_id": "op_02", "tool": "block.move", "target": {"row": {"$ref": "op_01.result.row_id"}}, "input": {...}}
 *       ]
 *     }
 *
 * 도구별 target·input 검증은 각 handler 가 한다. 여기서는 모양과 `$ref` 방향만 본다.
 */
final readonly class ChangePlan
{
    public const SCHEMA_VERSION = 1;
    public const MAX_OPERATIONS = 20;
    public const MAX_SUMMARY_LENGTH = 500;

    private const TOP_KEYS = ['schema_version', 'summary', 'observed_site_revision', 'operations'];
    private const OPERATION_KEYS = ['op_id', 'tool', 'target', 'input'];

    /** @param list<array{op_id:string,tool:string,target:array<string,mixed>,input:array<string,mixed>}> $operations */
    private function __construct(
        public string $summary,
        public ?int $observedSiteRevision,
        public array $operations
    ) {
    }

    /**
     * @param array<mixed> $plan
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public static function fromArray(array $plan): self
    {
        if (array_diff(array_keys($plan), self::TOP_KEYS) !== []) {
            throw self::invalid('변경안에 알 수 없는 항목이 있습니다.');
        }
        if (($plan['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw self::invalid('지원하지 않는 변경안 형식 버전입니다.');
        }
        $summary = $plan['summary'] ?? '';
        if (!is_string($summary) || mb_strlen($summary) > self::MAX_SUMMARY_LENGTH) {
            throw self::invalid('summary 는 500자 이하 문자열이어야 합니다.');
        }
        $observed = $plan['observed_site_revision'] ?? null;
        if ($observed !== null && (!is_int($observed) || $observed < 0)) {
            throw self::invalid('observed_site_revision 은 0 이상의 정수여야 합니다.');
        }
        $operations = $plan['operations'] ?? null;
        if (!is_array($operations) || !array_is_list($operations)
            || $operations === [] || count($operations) > self::MAX_OPERATIONS) {
            throw self::invalid('operations 는 1개 이상 20개 이하의 목록이어야 합니다.');
        }

        $seen = [];
        $normalized = [];
        foreach ($operations as $index => $operation) {
            if (!is_array($operation) || array_diff(array_keys($operation), self::OPERATION_KEYS) !== []) {
                throw self::invalid("operations[{$index}] 의 모양이 올바르지 않습니다.");
            }
            $opId = $operation['op_id'] ?? null;
            if (!is_string($opId) || preg_match('/^op_\d{2}$/D', $opId) !== 1 || isset($seen[$opId])) {
                throw self::invalid("operations[{$index}].op_id 는 겹치지 않는 op_NN 형식이어야 합니다.");
            }
            $tool = $operation['tool'] ?? null;
            if (!is_string($tool) || preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $tool) !== 1) {
                throw self::invalid("operations[{$index}].tool 형식이 올바르지 않습니다.");
            }
            $target = $operation['target'] ?? [];
            $input = $operation['input'] ?? [];
            if (!is_array($target) || !is_array($input)
                || ($target !== [] && array_is_list($target)) || ($input !== [] && array_is_list($input))) {
                throw self::invalid("operations[{$index}] 의 target·input 은 객체여야 합니다.");
            }
            ReferenceResolver::assertReferences([$target, $input], $seen, $opId);
            $seen[$opId] = true;
            $normalized[] = ['op_id' => $opId, 'tool' => $tool, 'target' => $target, 'input' => $input];
        }

        return new self($summary, $observed, $normalized);
    }

    /** @return array<string, mixed> 해시·저장용 정규 형태 */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'summary' => $this->summary,
            'observed_site_revision' => $this->observedSiteRevision,
            'operations' => $this->operations,
        ];
    }

    /** 같은 변경안을 다시 보냈는지 가리는 해시. observed_site_revision 은 결과에 영향을 주지 않으므로 뺀다. */
    public function hash(): string
    {
        return \Mublo\Contract\Site\SiteMutationFingerprint::hash([
            'schema_version' => self::SCHEMA_VERSION,
            'summary' => $this->summary,
            'operations' => $this->operations,
        ]);
    }

    private static function invalid(string $message): \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::PLAN_SCHEMA_INVALID, $message);
    }
}
