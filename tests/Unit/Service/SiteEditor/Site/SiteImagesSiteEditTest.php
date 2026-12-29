<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Site;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** site.images — AI 자산을 공개 사본으로 바꿔 seo_config 이미지 경로에 넣고, 묶음으로 되돌린다. */
final class SiteImagesSiteEditTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    /** @var list<array{int,int,string}> publish 호출 기록 */
    private array $published = [];

    protected function setUp(): void
    {
        $test = $this;
        $publisher = new class ($test) implements SiteImagePublisherInterface {
            public function __construct(private readonly SiteImagesSiteEditTest $test)
            {
            }

            public function publish(int $domainId, int $assetId, string $profile): array
            {
                $this->assertPublishable($domainId, $assetId);
                $this->test->record($domainId, $assetId, $profile);
                return [
                    'url' => "/storage/D{$domainId}/site/ai/ai-{$assetId}-" . str_replace('_', '-', $profile) . '.png',
                    'width' => 64,
                    'height' => 64,
                    'warnings' => $profile === self::PROFILE_FAVICON ? ['favicon: 정사각형이 아니어서 가운데를 잘랐습니다.'] : [],
                ];
            }

            public function assertPublishable(int $domainId, int $assetId): void
            {
                if ($assetId === 404) {
                    throw new SiteEditorOperationRejectedException(SiteEditErrorCode::TARGET_NOT_FOUND, '없음', 'asset:404');
                }
            }
        };
        $this->site = new SiteEditHarness(images: $publisher);
        $this->site->settings->seed(self::DOMAIN, 'seo', [
            'meta_title' => '옛 제목',
            'logo_pc' => '/storage/D7/site/old-logo.png',
            'favicon' => '/storage/D7/site/old.ico',
        ]);
    }

    public function record(int $domainId, int $assetId, string $profile): void
    {
        $this->published[] = [$domainId, $assetId, $profile];
    }

    public function testImagesArePublishedPerProfileAppliedAndRestored(): void
    {
        $before = $this->site->settings->getSeoConfig(self::DOMAIN);
        $plan = SiteEditHarness::plan([SiteEditHarness::op('op_01', 'site.images', [], [
            'logo_pc' => ['asset_id' => 11],
            'logo_mobile' => ['asset_id' => 11],
            'favicon' => ['asset_id' => 12],
            'og_image' => ['asset_id' => 13],
        ])]);

        $id = $this->site->engine->validate(self::DOMAIN, $plan, SiteEditActor::api())['change_set_id'];
        $this->assertSame([], $this->published, '검증 단계에서는 사본을 만들지 않는다');

        $preview = $this->site->engine->preview(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertSame($before, $this->site->settings->getSeoConfig(self::DOMAIN));
        $this->assertSame(['op_01: favicon: 정사각형이 아니어서 가운데를 잘랐습니다.'], $preview['warnings']);
        $this->assertSame('/storage/D7/site/ai/ai-11-logo.png', $preview['results']['op_01']['images']['logo_pc']);
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $this->assertSame('/storage/D7/site/ai/ai-12-favicon.png', $state['config:seo']['after']['values']['favicon']);

        $this->published = [];
        $this->site->engine->apply(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertSame([[7, 11, 'logo'], [7, 11, 'logo'], [7, 12, 'favicon'], [7, 13, 'og_image']], $this->published);
        $seo = $this->site->settings->getSeoConfig(self::DOMAIN);
        $this->assertSame('/storage/D7/site/ai/ai-11-logo.png', $seo['logo_pc']);
        $this->assertSame('/storage/D7/site/ai/ai-11-logo.png', $seo['logo_mobile']);
        $this->assertSame('/storage/D7/site/ai/ai-13-og-image.png', $seo['og_image']);
        $this->assertSame('옛 제목', $seo['meta_title']);

        $this->site->engine->restore(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertEquals($before, $this->site->settings->getSeoConfig(self::DOMAIN));
    }

    public function testSeoTextAndImagesInOneChangeSetRestoreTogether(): void
    {
        $before = $this->site->settings->getSeoConfig(self::DOMAIN);
        $plan = SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'seo.update', [], ['meta_title' => '새 제목']),
            SiteEditHarness::op('op_02', 'site.images', [], ['favicon' => ['asset_id' => 12]]),
            SiteEditHarness::op('op_03', 'seo.update', [], ['meta_description' => '설명']),
        ]);

        $id = $this->site->engine->validate(self::DOMAIN, $plan, SiteEditActor::api())['change_set_id'];
        $this->site->engine->preview(self::DOMAIN, $id, SiteEditActor::api());
        $this->site->engine->apply(self::DOMAIN, $id, SiteEditActor::api());
        $seo = $this->site->settings->getSeoConfig(self::DOMAIN);
        $this->assertSame(['새 제목', '설명', '/storage/D7/site/ai/ai-12-favicon.png'], [$seo['meta_title'], $seo['meta_description'], $seo['favicon']]);

        $this->site->engine->restore(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertEquals($before, $this->site->settings->getSeoConfig(self::DOMAIN));
    }

    public function testNullClearsAnImage(): void
    {
        $id = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'site.images', [], ['logo_pc' => null])], SiteEditActor::api());

        $this->assertSame('', $this->site->settings->getSeoConfig(self::DOMAIN)['logo_pc']);
        $this->assertSame([], $this->published);
        $this->site->engine->restore(self::DOMAIN, $id, SiteEditActor::api());
        $this->assertSame('/storage/D7/site/old-logo.png', $this->site->settings->getSeoConfig(self::DOMAIN)['logo_pc']);
    }

    public function testOnlyKnownImagesAndAssetReferencesAreAccepted(): void
    {
        $reject = fn (string $code, array $input) => SiteEditHarness::assertRejected($code, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', 'site.images', [], $input)]),
            SiteEditActor::api()
        ));

        $reject(SiteEditErrorCode::OPERATION_INVALID, []);
        $reject(SiteEditErrorCode::OPERATION_INVALID, ['banner' => ['asset_id' => 1]]);
        $reject(SiteEditErrorCode::OPERATION_INVALID, ['logo_pc' => '/storage/D7/site/x.png']);
        $reject(SiteEditErrorCode::OPERATION_INVALID, ['logo_pc' => ['asset_id' => '11']]);
        $reject(SiteEditErrorCode::OPERATION_INVALID, ['logo_pc' => ['asset_id' => 0]]);
        $reject(SiteEditErrorCode::OPERATION_INVALID, ['logo_pc' => ['asset_id' => 11, 'url' => 'https://x.test/a.png']]);
        $reject(SiteEditErrorCode::TARGET_NOT_FOUND, ['favicon' => ['asset_id' => 404]]);
    }

    public function testToolIsHiddenWithoutAPublisher(): void
    {
        $plain = new SiteEditHarness();
        $this->assertArrayNotHasKey('site.images', $plain->engine->availableTools(self::DOMAIN, SiteEditActor::api()));
        $this->assertArrayHasKey('site.images', $this->site->engine->availableTools(self::DOMAIN, SiteEditActor::api()));
    }
}
