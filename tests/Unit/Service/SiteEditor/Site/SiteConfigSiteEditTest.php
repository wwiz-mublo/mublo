<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Site;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** site.update·theme.apply 를 엔진과 실제 트랜잭션(SQLite)으로 확인한다. */
final class SiteConfigSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    private SiteEditActor $operator;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->operator = SiteEditActor::admin(3, false);
        $this->site->settings->seed(self::DOMAIN, 'site', ['site_title' => '옛 이름', 'admin_email' => 'ops@example.com']);
        $this->site->settings->seed(self::DOMAIN, 'theme', ['admin' => 'basic', 'frame' => 'retro']);
    }

    public function testToolOptionsListChoicesAndMarkTheCurrentSkin(): void
    {
        $tools = $this->site->engine->availableTools(self::DOMAIN, SiteEditActor::api());

        $this->assertContains('left-sidebar', array_column($tools['site.update']['layout_type'], 'value'));
        $this->assertSame(['auto', 'light', 'dark'], array_column($tools['site.update']['front_theme_default'], 'value'));
        $frames = array_column($tools['theme.apply']['frame'], null, 'value');
        $this->assertArrayHasKey('basic', $frames, '설치된 프레임 스킨을 고를 수 있습니다.');
        $this->assertFalse($frames['basic']['current'] ?? false, '현재 값(retro)이 아닌 스킨은 current 가 아닙니다.');
        foreach ($tools['theme.apply'] as $choices) {
            foreach ($choices as $choice) {
                $this->assertStringStartsNotWith('super_', $choice['value'], '최고관리자 전용 스킨은 외부 앱에 보이지 않습니다.');
            }
        }
    }

    public function testPreviewKeepsSettingsAndApplyThenRestoreReturnsTheSameScreen(): void
    {
        $siteBefore = $this->site->settings->getSiteConfig(self::DOMAIN);
        $themeBefore = $this->site->settings->getThemeConfig(self::DOMAIN);
        $plan = SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'site.update', [], ['site_title' => '새 이름', 'primary_color' => '#1E40AF', 'layout_type' => 'left-sidebar']),
            SiteEditHarness::op('op_02', 'theme.apply', [], ['frame' => 'basic']),
            SiteEditHarness::op('op_03', 'site.update', [], ['site_subtitle' => '부제']),
        ]);

        $id = $this->site->engine->validate(self::DOMAIN, $plan, $this->operator)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->operator);
        $this->assertSame('옛 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title']);
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $this->assertSame('새 이름', $state['config:site']['after']['values']['site_title']);
        $this->assertSame('부제', $state['config:site']['after']['values']['site_subtitle']);
        $this->assertSame('basic', $state['config:theme']['after']['values']['frame']);

        $this->site->engine->apply(self::DOMAIN, $id, $this->operator);
        $site = $this->site->settings->getSiteConfig(self::DOMAIN);
        $this->assertSame(['새 이름', '부제', '#1E40AF', 'left-sidebar'], [$site['site_title'], $site['site_subtitle'], $site['primary_color'], $site['layout_type']]);
        $this->assertSame('basic', $this->site->settings->getThemeConfig(self::DOMAIN)['frame']);

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertEquals($siteBefore + ['primary_color' => null], $this->site->settings->getSiteConfig(self::DOMAIN));
        $this->assertSame($themeBefore, $this->site->settings->getThemeConfig(self::DOMAIN));
        $this->assertSame('ops@example.com', $this->site->settings->stored(self::DOMAIN, 'site')['admin_email'], '도구가 열지 않은 키는 그대로다');
    }

    public function testOnlyAppearanceKeysAndSafeValuesAreAccepted(): void
    {
        $reject = fn (string $code, string $tool, array $input) => SiteEditHarness::assertRejected($code, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', $tool, [], $input)]),
            $this->operator
        ));

        $reject(SiteEditErrorCode::OPERATION_INVALID, 'site.update', ['admin_email' => 'x@example.com']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'site.update', ['primary_color' => 'red;}body{display:none']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'site.update', ['layout_type' => 'grid']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'theme.apply', ['admin' => 'basic']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, 'theme.apply', ['frame' => '../basic']);
        $reject(SiteEditErrorCode::TARGET_NOT_FOUND, 'theme.apply', ['frame' => 'no-such-skin']);
        $reject(SiteEditErrorCode::PERMISSION_DENIED, 'theme.apply', ['frame' => 'super_basic']);
    }

    public function testCompanyInfoIsPreviewedAppliedAndRestored(): void
    {
        $this->site->settings->seed(self::DOMAIN, 'company', ['name' => '옛 상호', 'tel' => '02-0000-0000', 'memo' => '그대로']);
        $before = $this->site->settings->getCompanyConfig(self::DOMAIN);
        $plan = SiteEditHarness::plan([SiteEditHarness::op('op_01', 'company.update', [], [
            'name' => ' 새 상호 ', 'tel' => '', 'email' => 'cs@example.com', 'cs_time' => "평일: 09:00 ~ 18:00\r\n주말 휴무",
        ])]);

        $id = $this->site->engine->validate(self::DOMAIN, $plan, SiteEditActor::api())['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertSame($before, $this->site->settings->getCompanyConfig(self::DOMAIN));
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $this->assertSame('새 상호', $state['config:company']['after']['values']['name']);

        $this->site->engine->apply(self::DOMAIN, $id, SiteEditActor::api());
        $company = $this->site->settings->getCompanyConfig(self::DOMAIN);
        $this->assertSame(['새 상호', '', 'cs@example.com', "평일: 09:00 ~ 18:00\n주말 휴무"], [$company['name'], $company['tel'], $company['email'], $company['cs_time']]);

        $this->site->engine->restore(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertEquals($before, $this->site->settings->getCompanyConfig(self::DOMAIN));
    }

    public function testCompanyInfoAcceptsOnlyKnownPlainValues(): void
    {
        foreach ([
            ['seo' => 'x'],
            ['name' => '<b>상호</b>'],
            ['name' => "두\n줄"],
            ['cs_time' => "탭\t"  . '문자'],
            ['tel' => 21234567],
            ['email' => 'not-an-email'],
            ['address' => str_repeat('가', 201)],
        ] as $input) {
            SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->site->engine->validate(
                self::DOMAIN,
                SiteEditHarness::plan([SiteEditHarness::op('op_01', 'company.update', [], $input)]),
                $this->operator
            ));
        }
    }

    public function testRestoreIsRejectedWhenTheSettingsChangedAfterApply(): void
    {
        $id = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'site.update', [], ['site_title' => '새 이름'])], $this->operator);
        $this->site->db->transaction(function (): void {
            $context = SiteMutationContext::create(self::DOMAIN, SiteMutationContext::SOURCE_ADMIN);
            $this->site->settings->updateSiteConfig(self::DOMAIN, ['admin_email' => 'new@example.com'], $context);
            $this->site->recorder->record($context);
        });

        SiteEditHarness::assertRejected(
            SiteEditErrorCode::RESTORE_RESOURCE_CHANGED,
            fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->operator)
        );
        $this->assertSame('새 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title']);
    }

    public function testUnchangedValuesAreNotRestored(): void
    {
        $id = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'site.update', [], ['site_title' => '옛 이름'])], $this->operator);
        // 다른 경로가 고친 값 — 이 묶음은 실제로 바꾼 것이 없으므로 되돌리기가 이것을 덮지 않는다.
        $this->site->settings->seed(self::DOMAIN, 'site', ['site_title' => '운영자 이름']);

        $this->site->engine->restore(self::DOMAIN, $id, $this->operator);

        $this->assertSame('운영자 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title']);
    }
}
