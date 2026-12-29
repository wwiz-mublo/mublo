<?php
declare(strict_types=1);

namespace Tests\Unit\Service\Member;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationReceipt;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Entity\Member\Policy;
use Mublo\Infrastructure\Database\Database;
use Mublo\Repository\Member\PolicyRepository;
use Mublo\Repository\Member\PolicyRevisionRepository;
use Mublo\Service\Member\PolicyService;
use PHPUnit\Framework\TestCase;

/** 정책 저장이 사이트 변경 기록(policy:{id})에 남는지. */
final class PolicyMutationRecordingTest extends TestCase
{
    /** @var list<SiteMutationContext> */
    private array $recorded = [];
    private array $row;
    private PolicyService $service;

    protected function setUp(): void
    {
        $this->row = [
            'policy_id' => 10, 'domain_id' => 7, 'slug' => 'terms', 'policy_type' => 'terms',
            'title' => '이용약관', 'content' => '본문', 'version' => '1.0', 'current_revision_id' => 100,
            'is_required' => 1, 'is_active' => 1, 'show_in_register' => 1, 'sort_order' => 1,
        ];

        $db = $this->createMock(Database::class);
        $db->method('transaction')->willReturnCallback(fn (callable $cb) => $cb());
        $policies = $this->createMock(PolicyRepository::class);
        $policies->method('getDb')->willReturn($db);
        $policies->method('findById')->willReturnCallback(fn (int $id) => $id === 10 ? Policy::fromArray($this->row) : null);
        $policies->method('update')->willReturnCallback(function (int $id, array $data): int {
            $this->row = array_merge($this->row, $data);
            return 1;
        });
        $revisions = $this->createMock(PolicyRevisionRepository::class);
        $revisions->method('create')->willReturn(101);

        $recorder = $this->createMock(SiteMutationRecorderInterface::class);
        $recorder->method('record')->willReturnCallback(function (SiteMutationContext $context): SiteMutationReceipt {
            $this->recorded[] = $context;
            return new SiteMutationReceipt(1, $context->domainId, 1, $context->source, null, []);
        });

        $this->service = new PolicyService($policies, $revisions, $recorder);
    }

    public function testUpdateRecordsPolicyResource(): void
    {
        $result = $this->service->update(10, ['title' => '이용약관', 'content' => '새 본문', 'version' => '1.1', 'policy_type' => 'terms']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $this->recorded);
        $resources = $this->recorded[0]->resources();
        self::assertSame('policy:10', $resources[0]->resourceId);
        self::assertSame('policy', $resources[0]->resourceType);
        self::assertSame(PolicyService::fingerprint(Policy::fromArray($this->row)), $resources[0]->fingerprint);
    }

    public function testFailedUpdateRecordsNothing(): void
    {
        $result = $this->service->update(10, ['title' => '이용약관', 'content' => '새 본문', 'version' => '1.0', 'policy_type' => 'terms']);

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->recorded);
    }

    public function testCallerContextCollectsWithoutRecording(): void
    {
        $context = SiteMutationContext::create(7, SiteMutationContext::SOURCE_API, 'cs-1');

        $this->service->updateField(10, 'is_active', 0, $context);

        self::assertSame([], $this->recorded, '문맥을 넘긴 호출자가 기록한다');
        self::assertSame('policy:10', $context->resources()[0]->resourceId);
    }

    public function testArchiveAndSortAreRecorded(): void
    {
        $this->row['is_active'] = 0;
        $this->service->delete(10);
        $this->service->updateSortOrders([10 => 3]);

        self::assertCount(2, $this->recorded);
    }

    public function testFingerprintIgnoresTimestamps(): void
    {
        $a = Policy::fromArray($this->row + ['updated_at' => '2026-01-01 00:00:00']);
        $b = Policy::fromArray($this->row + ['updated_at' => '2026-12-29 00:00:00']);

        self::assertSame(PolicyService::fingerprint($a), PolicyService::fingerprint($b));
    }

    public function testNewCompanyVariablesAreReplaced(): void
    {
        $html = $this->service->replaceVariables(
            '{#주소}|{#사업자등록번호}|{#통신판매업신고번호}|{#책임자이메일}',
            ['company_config' => [
                'address' => '서울시', 'address_detail' => '1층', 'business_number' => '000-00-00000',
                'tongsin_number' => '제1호', 'privacy_email' => 'p@example.test',
            ]]
        );

        self::assertSame('서울시 1층|000-00-00000|제1호|p@example.test', $html);
    }
}
