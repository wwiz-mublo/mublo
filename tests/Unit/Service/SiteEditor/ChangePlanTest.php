<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Service\SiteEditor\ChangePlan;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangePlanTest extends TestCase
{
    public function testAcceptsPlanAndHashIgnoresObservedRevision(): void
    {
        $plan = $this->plan();
        $a = ChangePlan::fromArray($plan);
        $b = ChangePlan::fromArray(['observed_site_revision' => 9] + $plan);

        $this->assertCount(2, $a->operations);
        $this->assertSame($a->hash(), $b->hash());
        $this->assertSame(9, $b->observedSiteRevision);
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function invalidPlans(): iterable
    {
        $op = ['op_id' => 'op_01', 'tool' => 'block.toggle', 'target' => ['row' => 1], 'input' => ['active' => true]];
        yield 'unknown top key' => [['schema_version' => 1, 'operations' => [$op], 'guard_set' => []], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'wrong version' => [['schema_version' => 2, 'operations' => [$op]], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'empty operations' => [['schema_version' => 1, 'operations' => []], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'too many operations' => [['schema_version' => 1, 'operations' => array_map(
            static fn (int $i): array => ['op_id' => sprintf('op_%02d', $i)] + $op,
            range(1, 21)
        )], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'duplicate op id' => [['schema_version' => 1, 'operations' => [$op, $op]], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'bad tool' => [['schema_version' => 1, 'operations' => [['tool' => 'Block'] + $op]], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'list target' => [['schema_version' => 1, 'operations' => [['target' => [1]] + $op]], SiteEditErrorCode::PLAN_SCHEMA_INVALID];
        yield 'forward reference' => [['schema_version' => 1, 'operations' => [
            ['target' => ['row' => ['$ref' => 'op_02.result.row_id']]] + $op,
            ['op_id' => 'op_02'] + $op,
        ]], SiteEditErrorCode::REFERENCE_INVALID];
        yield 'self reference' => [['schema_version' => 1, 'operations' => [
            ['target' => ['row' => ['$ref' => 'op_01.result.row_id']]] + $op,
        ]], SiteEditErrorCode::REFERENCE_INVALID];
    }

    /** @param array<string,mixed> $plan */
    #[DataProvider('invalidPlans')]
    public function testRejectsMalformedPlans(array $plan, string $code): void
    {
        try {
            ChangePlan::fromArray($plan);
            $this->fail('거절되어야 합니다.');
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function testResolverReplacesNestedReferencesAndRejectsMissingValues(): void
    {
        $resolved = ReferenceResolver::resolve(
            ['row' => ['$ref' => 'op_01.result.row_id'], 'place' => ['after' => ['$ref' => 'op_01.result.row_id']], 'keep' => ['$ref' => 1, 'x' => 2]],
            ['op_01' => ['row_id' => 42]]
        );
        $this->assertSame(['row' => 42, 'place' => ['after' => 42], 'keep' => ['$ref' => 1, 'x' => 2]], $resolved);

        $this->expectException(SiteEditorOperationRejectedException::class);
        ReferenceResolver::resolve(['row' => ['$ref' => 'op_01.result.missing']], ['op_01' => ['row_id' => 42]]);
    }

    /** @return array<string,mixed> */
    private function plan(): array
    {
        return ['schema_version' => 1, 'summary' => '요약', 'operations' => [
            ['op_id' => 'op_01', 'tool' => 'block.add', 'target' => ['slot' => ['position' => 'index']], 'input' => ['columns' => []]],
            ['op_id' => 'op_02', 'tool' => 'block.toggle', 'target' => ['row' => ['$ref' => 'op_01.result.row_id']], 'input' => ['active' => false]],
        ]];
    }
}
