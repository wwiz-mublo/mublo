<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Frame;

use Mublo\Contract\Block\BlockPageQueryInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Block\BlockPage;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Planner\SiteEditPromptBuilder;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteSnapshotBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteFrameStore;

/** 스냅샷 frames — 외부 앱이 고칠 헤더·푸터 원문과 토큰. 화면 편집 프롬프트에는 싣지 않는다(헤더·푸터를 고를 때만). */
final class FrameSnapshotTest extends TestCase
{
    private const DOMAIN = 3;

    private SiteEditHarness $site;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
    }

    public function testFramesCarryPublishedOverrideOrSkinSeedWithoutScriptBody(): void
    {
        $this->site->frameStore->restoreRow(self::DOMAIN, 'header', [
            'status' => 'published', 'html' => '<header>게시본</header>', 'css' => '.h{}', 'js' => 'secret()',
            'draft_html' => '<header>작업 중</header>', 'draft_css' => '.h{}', 'draft_js' => 'secret()',
            'seeded_from_skin' => 'basic', 'updated_by' => null,
        ]);

        $frames = $this->snapshot()['frames'];

        $this->assertSame('override', $frames['header']['source']);
        $this->assertSame('<header>게시본</header>', $frames['header']['html']);
        $this->assertSame('.h{}', $frames['header']['css']);
        $this->assertTrue($frames['header']['has_js']);
        $this->assertTrue($frames['header']['has_unpublished_draft']);
        $this->assertStringNotContainsString('secret', json_encode($frames, JSON_THROW_ON_ERROR));

        $this->assertSame('skin', $frames['footer']['source']);
        $this->assertSame('basic', $frames['footer']['skin']);
        $this->assertStringContainsString('{{theme_switch}}', $frames['footer']['html'], '스킨이면 시드가 출발점');
        $this->assertSame('', $frames['footer']['css']);
        $this->assertFalse($frames['footer']['has_js']);
        $this->assertSame(['site_name'], array_column($frames['tokens'], 'name'));
    }

    public function testScreenPromptDoesNotOfferFrameTools(): void
    {
        $snapshot = $this->snapshot();
        $this->assertArrayHasKey('frame.update', $snapshot['tools'], '외부 앱에는 도구가 열려 있다');

        $prompt = (new SiteEditPromptBuilder())->build($snapshot, '헤더를 바꿔 줘', 'screen:main');
        $this->assertStringNotContainsString('frame.update', $prompt['system']);
        $this->assertStringNotContainsString('frame.revert', $prompt['system']);
        $this->assertStringNotContainsString('{{theme_switch}}', $prompt['user'], '프레임 원문은 프롬프트에 싣지 않는다');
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
            SqliteFrameStore::passThroughDraft()
        ))->build(self::DOMAIN, SiteEditActor::api());
    }
}
