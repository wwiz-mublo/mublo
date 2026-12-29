<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Preview;

use Mublo\Core\Context\Context;
use Mublo\Core\Event\Rendering\SiteContextReadyEvent;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Service\Block\BlockColumnPayloadNormalizer;
use Mublo\Service\Block\BlockContentSanitizer;
use Mublo\Service\Block\BlockReadOverlay;
use Mublo\Service\Block\BlockSkinService;
use Mublo\Service\Board\BoardGroupReadOverlay;
use Mublo\Service\Board\BoardReadOverlay;
use Mublo\Service\Menu\MenuReadOverlay;
use Mublo\Service\Site\ThemeReadOverlay;
use Mublo\Service\SiteEditor\Preview\SitePreviewOverlayLoader;
use Mublo\Service\SiteEditor\Preview\SitePreviewSubscriber;
use Mublo\Service\SiteEditor\SiteEditActor;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** 미리보기 토큰을 언제 받고, 언제 무시하고, 어떤 응답 머리를 붙이는지 확인한다. */
final class SitePreviewSubscriberTest extends TestCase
{
    private const DOMAIN = 7;

    private SiteEditHarness $site;
    private ThemeReadOverlay $theme;
    private SitePreviewSubscriber $subscriber;
    private string $changeSetId;
    private string $token;
    /** @var list<array{string,string,int}> */
    private array $cookies = [];
    /** @var list<string> */
    private array $headers = [];
    private int $engineBuilt = 0;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $operator = SiteEditActor::admin(3, false);
        $this->changeSetId = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'site.update', [], ['site_title' => '미리보기 이름']),
        ]), $operator)['change_set_id'];
        $this->token = $this->site->engine->preview(self::DOMAIN, $this->changeSetId, $operator)['preview_token'];

        $this->theme = new ThemeReadOverlay();
        $loader = new SitePreviewOverlayLoader(
            new BlockReadOverlay(new BlockColumnPayloadNormalizer(new BlockContentSanitizer(), new BlockSkinService())),
            new MenuReadOverlay(),
            $this->theme,
            new BoardReadOverlay(),
            new BoardGroupReadOverlay(),
            $this->site->blocks,
            $this->site->menus,
            new ContractRegistry(),
            static function (): void {
            },
            new \Mublo\Service\Block\BlockPageReadOverlay(),
            $this->site->pages
        );
        $this->subscriber = new SitePreviewSubscriber(
            function () {
                $this->engineBuilt++;
                return $this->site->engine;
            },
            static fn () => $loader,
            function (string $name, string $value, int $seconds): void {
                $this->cookies[] = [$name, $value, $seconds];
            },
            function (string $line): void {
                $this->headers[] = $line;
            }
        );
    }

    public function testQueryTokenStartsPreviewAndKeepsItInACookie(): void
    {
        $this->dispatch(new Request('GET', '/', [SitePreviewSubscriber::QUERY => $this->token]));

        $this->assertSame('미리보기 이름', $this->theme->snapshot(self::DOMAIN)?->siteConfig['site_title']);
        $this->assertSame(SitePreviewSubscriber::COOKIE, $this->cookies[0][0]);
        $this->assertSame($this->token, $this->cookies[0][1]);
        $this->assertGreaterThan(0, $this->cookies[0][2]);
        $this->assertContains('X-Robots-Tag: noindex, nofollow', $this->headers);
        $this->assertContains('Cache-Control: private, no-store', $this->headers);
    }

    public function testCookieContinuesPreviewOnOtherPages(): void
    {
        $this->dispatch(new Request('GET', '/about', [], [], [], [], [SitePreviewSubscriber::COOKIE => $this->token]));

        $this->assertNotNull($this->theme->snapshot(self::DOMAIN));
        $this->assertSame([], $this->cookies, '쿠키로 이어 볼 때는 쿠키를 다시 쓰지 않는다');
    }

    public function testWritesAdminAndRequestsWithoutTokenAreLeftAlone(): void
    {
        $this->dispatch(new Request('POST', '/board/free/write', [SitePreviewSubscriber::QUERY => $this->token]));
        $this->dispatch(new Request('GET', '/admin', [SitePreviewSubscriber::QUERY => $this->token]), true);
        $this->dispatch(new Request('GET', '/'));

        $this->assertNull($this->theme->snapshot(self::DOMAIN));
        $this->assertSame(0, $this->engineBuilt, '토큰을 쓰지 않는 요청은 엔진을 만들지 않는다');
        $this->assertSame([], $this->headers);
    }

    public function testOffAndEndedPreviewsClearTheCookie(): void
    {
        $this->dispatch(new Request('GET', '/', [SitePreviewSubscriber::QUERY => 'off']));
        $this->assertSame([[SitePreviewSubscriber::COOKIE, '', 0]], $this->cookies);

        $this->cookies = [];
        $this->site->engine->apply(self::DOMAIN, $this->changeSetId, SiteEditActor::admin(3, false));
        $this->dispatch(new Request('GET', '/', [], [], [], [], [SitePreviewSubscriber::COOKIE => $this->token]));

        $this->assertNull($this->theme->snapshot(self::DOMAIN), '적용한 묶음의 미리보기는 끝났다');
        $this->assertSame([[SitePreviewSubscriber::COOKIE, '', 0]], $this->cookies);
        $this->assertSame([], $this->headers);
    }

    private function dispatch(Request $request, bool $admin = false): void
    {
        $context = new Context($request);
        $context->setAdmin($admin);
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));
        $this->subscriber->onSiteContextReady(new SiteContextReadyEvent($context, $request));
    }
}
