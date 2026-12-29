<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Page;

use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** page.add·page.update 를 엔진과 실제 트랜잭션(SQLite)으로 확인한다. */
final class PageSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    private SiteEditActor $operator;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->operator = SiteEditActor::admin(3, false);
    }

    public function testNewPageWithBlocksAndMenuIsPreviewedAppliedAndRestoredTogether(): void
    {
        $home = $this->site->menus->seed(self::DOMAIN, 'Home');
        $plan = SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'page.add', [], [
                'page_code' => 'about',
                'page_title' => '회사 소개',
                'seo_description' => '우리 회사를 소개합니다',
                'use_header' => true,
                'menu' => ['parent' => null, 'place' => ['after' => $home['node_id']]],
            ]),
            SiteEditHarness::op('op_02', 'block.add', ['slot' => ['page_id' => ['$ref' => 'op_01.result.page_id']]], [
                'row' => ['admin_title' => '소개 본문'],
                'columns' => [SiteEditHarness::htmlColumn('<p>안녕하세요</p>')],
            ]),
        ]);

        $id = $this->site->engine->validate(self::DOMAIN, $plan, $this->operator)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->assertSame('[]', json_encode($this->pageIds()), '미리보기는 저장하지 않는다');
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $pageResource = array_values(array_filter($state, static fn (array $r): bool => ($r['resource_type'] ?? null) === 'block_page'));
        $this->assertCount(1, $pageResource);
        $this->assertSame('about', $pageResource[0]['after']['page_code']);
        $this->assertSame('회사 소개', $pageResource[0]['after']['values']['page_title']);

        $applied = $this->site->engine->apply(self::DOMAIN, $id, $this->operator);
        $pageId = $applied['results']['op_01']['page_id'];
        $this->assertSame('/p/about', $applied['results']['op_01']['url']);
        $page = $this->site->pages->getPage(self::DOMAIN, $pageId);
        $this->assertSame('회사 소개', $page?->getPageTitle());
        $this->assertSame('우리 회사를 소개합니다', $page?->getSeoDescription());
        $this->assertSame(['소개 본문'], array_map(static fn ($r): string => $r->row['admin_title'], $this->site->blocks->listPageRows(self::DOMAIN, $pageId)));
        $menu = $this->placement('/p/about');
        $this->assertNotNull($menu);
        $this->assertSame('회사 소개', $menu->label);
        $this->assertSame(['core', 'blockpage'], [$menu->itemValues['provider_type'], $menu->itemValues['provider_name']], '자동 등록 메뉴와 같은 모양');
        $this->assertSame(['Home', '회사 소개'], array_map(static fn ($p): string => $p->label, $this->site->menus->listPlacements(self::DOMAIN)));

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);
        $this->assertNull($this->site->pages->getPage(self::DOMAIN, $pageId));
        $this->assertSame([], $this->site->blocks->listPageRows(self::DOMAIN, $pageId));
        $this->assertNull($this->placement('/p/about'));
    }

    public function testPageSettingsAreUpdatedAndRestored(): void
    {
        $pageId = $this->site->pages->seed(self::DOMAIN, 'event', '이벤트', ['page_description' => '옛 설명', 'layout_type' => 1, 'is_active' => 1]);
        $before = $this->site->pages->getPage(self::DOMAIN, $pageId)?->toArray();

        $id = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'page.update', ['page' => $pageId], [
            'page_title' => '여름 이벤트',
            'page_description' => null,
            'layout_type' => 2,
            'sidebar_left_width' => 240,
            'is_active' => false,
        ])], $this->operator);

        $page = $this->site->pages->getPage(self::DOMAIN, $pageId);
        $this->assertSame('여름 이벤트', $page?->getPageTitle());
        $this->assertNull($page?->getPageDescription());
        $this->assertSame(2, $page?->getLayoutType()->value);
        $this->assertFalse($page?->isActive());

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);
        $restored = $this->site->pages->getPage(self::DOMAIN, $pageId)?->toArray();
        unset($before['created_at'], $before['updated_at'], $restored['created_at'], $restored['updated_at']);
        $this->assertEquals($before, $restored);
    }

    public function testOnlyKnownSafeValuesAreAccepted(): void
    {
        $existing = $this->site->pages->seed(self::DOMAIN, 'taken', '있는 페이지');
        foreach ([
            ['page.add', [], ['page_title' => '코드 없음']],
            ['page.add', [], ['page_code' => 'admin', 'page_title' => '예약어']],
            ['page.add', [], ['page_code' => 'About', 'page_title' => '대문자']],
            ['page.add', [], ['page_code' => 'taken', 'page_title' => '중복']],
            ['page.add', [], ['page_code' => 'new-page']],
            ['page.add', [], ['page_code' => 'new-page', 'page_title' => '<b>태그</b>']],
            ['page.add', [], ['page_code' => 'new-page', 'page_title' => '설정', 'page_config' => ['cta' => 1]]],
            ['page.add', [], ['page_code' => 'new-page', 'page_title' => '메뉴', 'menu' => ['parent' => null, 'label' => '다른 이름']]],
            ['page.add', ['page' => $existing], ['page_code' => 'new-page', 'page_title' => 'target']],
            ['page.update', ['page' => $existing], []],
            ['page.update', ['page' => $existing], ['page_code' => 'renamed']],
            ['page.update', ['page' => $existing], ['seo_title' => "두\n줄"]],
            ['page.update', ['page' => $existing], ['page_title' => '']],
            ['page.update', ['page' => $existing], ['layout_type' => 5]],
            ['page.update', ['page' => $existing], ['custom_width' => 100]],
            ['page.update', ['page' => $existing], ['use_header' => 1]],
            ['page.update', ['page' => $existing], ['page_description' => str_repeat('가', 501)]],
        ] as [$tool, $target, $input]) {
            SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->site->engine->validate(
                self::DOMAIN,
                SiteEditHarness::plan([SiteEditHarness::op('op_01', $tool, $target, $input)]),
                $this->operator
            ));
        }
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', 'page.update', ['page' => 999], ['page_title' => '없음'])]),
            $this->operator
        ));
    }

    public function testCreatedPageIsNotRemovedWhenBlocksWereAddedAfterApply(): void
    {
        $id = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'page.add', [], ['page_code' => 'notice', 'page_title' => '공지'])], $this->operator);
        $pageId = $this->pageIds()[0];
        $this->site->blocks->seed(self::DOMAIN, ['page_id' => $pageId], '나중에 넣은 행');

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator));
        $this->assertNotNull($this->site->pages->getPage(self::DOMAIN, $pageId));
    }

    /** @return list<int> */
    private function pageIds(): array
    {
        return array_map(static fn (array $r): int => (int) $r['page_id'], $this->site->db->select('SELECT page_id FROM test_pages ORDER BY page_id'));
    }

    private function placement(string $url): ?\Mublo\Contract\Menu\MenuPlacementDescriptor
    {
        foreach ($this->site->menus->listPlacements(self::DOMAIN) as $placement) {
            if ($placement->url === $url) {
                return $placement;
            }
        }
        return null;
    }
}
