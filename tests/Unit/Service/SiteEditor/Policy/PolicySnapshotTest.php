<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Policy;

use Mublo\Contract\Block\BlockPageQueryInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Block\BlockPage;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Planner\SiteEditPromptBuilder;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteSnapshotBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** 스냅샷 policies·policy_facts — 본문 없이 목록과 비어 있는 회사 정보. 화면 편집 프롬프트에도 싣는다. */
final class PolicySnapshotTest extends TestCase
{
    private const DOMAIN = 3;

    private SiteEditHarness $site;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->site->settings->seed(self::DOMAIN, 'company', ['name' => '예시상점', 'email' => 'help@example.test']);
        $this->site->settings->seed(self::DOMAIN, 'site', ['site_title' => '예시몰']);
    }

    public function testPoliciesListWithoutBodyAndMissingFacts(): void
    {
        $this->site->policies->service->seedDefaultPolicies(self::DOMAIN);
        $snapshot = $this->snapshot();

        $this->assertSame(['terms', 'privacy'], array_column($snapshot['policies'], 'type'));
        $terms = $snapshot['policies'][0];
        $this->assertTrue($terms['is_placeholder'], '도메인 생성 기본 껍데기');
        $this->assertTrue($terms['standard_draft']);
        $this->assertArrayNotHasKey('content', $terms);
        $this->assertGreaterThan(0, $terms['chars']);
        $this->assertArrayHasKey('policy.update', $snapshot['tools']);

        $missing = array_column($snapshot['policy_facts']['missing'], 'field');
        $this->assertContains('privacy_officer', $missing);
        $this->assertNotContains('name', $missing);

        $prompt = (new SiteEditPromptBuilder())->build($snapshot, '개인정보처리방침 만들어 줘', 'screen:main');
        $this->assertStringContainsString('policy.update', $prompt['system']);
        $this->assertStringContainsString('standard_draft', $prompt['system']);
        $this->assertStringContainsString('"is_placeholder":true', $prompt['user']);
        $this->assertStringContainsString('privacy_officer', $prompt['user']);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        $pages = new class implements BlockPageQueryInterface {
            public function listByDomain(int $domainId): array
            {
                return [];
            }

            public function findActiveByCode(int $domainId, string $pageCode): ?BlockPage
            {
                return null;
            }
        };
        return (new SiteSnapshotBuilder(
            $this->site->engine,
            $this->site->settings,
            $this->site->blocks,
            $pages,
            $this->site->menus,
            new BlockColumnBuilder(SiteEditHarness::skins([]), SiteEditHarness::passThroughHtml()),
            new ContractRegistry(),
            null,
            $this->site->frames,
            null,
            $this->site->policies->service,
            $this->site->policies->drafts
        ))->build(self::DOMAIN, SiteEditActor::api());
    }
}
