<?php
declare(strict_types=1);

namespace Tests\Unit\Controller\Api;

use Mublo\Contract\Block\BlockPageQueryInterface;
use Mublo\Contract\SiteEditor\SiteEditorAuthenticationException;
use Mublo\Contract\SiteEditor\SiteEditorClientAuthenticatorInterface;
use Mublo\Contract\SiteEditor\SiteEditorClientIdentity;
use Mublo\Controller\Api\SiteEditorController;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Core\Response\JsonResponse;
use Mublo\Entity\Block\BlockPage;
use Mublo\Entity\Domain\Domain;
use Mublo\Service\AI\AiAssetService;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Preview\SitePreviewSubscriber;
use Mublo\Service\SiteEditor\SiteEditProtocol;
use Mublo\Service\SiteEditor\SiteSnapshotBuilder;
use Mublo\Contract\SiteEditor\ListItemsContentSchema;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Core\Block\BlockRegistry;
use Mublo\Enum\Block\BlockContentKind;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** 외부 편집 앱 HTTP 경계 — 인증 seam·권한 범위·오류 상태와 묶음 수명주기. */
final class SiteEditorControllerTest extends TestCase
{
    private const DOMAIN = 7;
    private const ALL = [SiteEditProtocol::SCOPE_READ, SiteEditProtocol::SCOPE_PLAN, SiteEditProtocol::SCOPE_APPLY];

    private SiteEditHarness $site;
    private ContractRegistry $contracts;
    private int $purges = 0;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->site->settings->seed(self::DOMAIN, 'site', ['site_title' => '옛 이름']);
        $this->site->settings->seed(self::DOMAIN, 'theme', ['frame' => 'basic']);
        $this->site->blocks->seed(self::DOMAIN, ['position' => 'index'], '상단 소개');
        $this->contracts = new ContractRegistry();
    }

    public function testWithoutAnAuthenticatorTheApiIsUnavailable(): void
    {
        $response = $this->controller()->capabilities(...$this->request('GET'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('SITE_EDITOR_UNAVAILABLE', self::data($response)['error_code']);
    }

    public function testAuthenticatorFailureKeepsItsOwnCodeAndStatus(): void
    {
        $this->contracts->bind(SiteEditorClientAuthenticatorInterface::class, new class implements SiteEditorClientAuthenticatorInterface {
            public function authenticate(Request $request, Context $context): SiteEditorClientIdentity
            {
                throw new SiteEditorAuthenticationException('SIGNATURE_INVALID', '서명이 맞지 않습니다.', 401);
            }
        });

        $response = $this->controller()->snapshot(...$this->request('GET'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('SIGNATURE_INVALID', self::data($response)['error_code']);
    }

    public function testIdentityMustBelongToTheRequestedSiteAndCarryTheScope(): void
    {
        $this->authenticate(99, self::ALL);
        self::assertSame('CLIENT_DOMAIN_MISMATCH', self::data($this->controller()->snapshot(...$this->request('GET')))['error_code']);

        $this->contracts = new ContractRegistry();
        $this->authenticate(self::DOMAIN, [SiteEditProtocol::SCOPE_READ]);
        $denied = $this->controller()->validate(...$this->request('POST', $this->plan()));
        self::assertSame(403, $denied->getStatusCode());
        self::assertSame('SCOPE_REQUIRED', self::data($denied)['error_code']);
        self::assertSame([], $this->site->engine->history(self::DOMAIN), '권한 없는 요청은 묶음을 남기지 않습니다.');
    }

    public function testCapabilitiesAndSnapshotDescribeWhatTheClientMayDo(): void
    {
        $this->authenticate(self::DOMAIN, [SiteEditProtocol::SCOPE_READ]);

        $capabilities = $this->controller()->capabilities(...$this->request('GET'));
        self::assertSame('no-store', $capabilities->getHeaders()['Cache-Control']);
        $caps = self::data($capabilities);
        self::assertSame(SiteEditProtocol::VERSION, $caps['protocol_version']);
        self::assertSame(\Mublo\Core\App\Application::VERSION, $caps['mublo_version']);
        self::assertSame([SiteEditProtocol::SCOPE_READ], $caps['scopes']);
        $tools = array_column($caps['tools'], null, 'tool');
        self::assertArrayHasKey('block.add', $tools);
        self::assertArrayHasKey('site.update', $tools);
        self::assertArrayNotHasKey('board.add', $tools, 'Board 가 없으면 게시판 도구도 없습니다.');
        self::assertArrayHasKey('options', $tools['site.update']);

        $snapshot = self::data($this->controller()->snapshot(...$this->request('GET')));
        self::assertSame('옛 이름', $snapshot['site']['config']['site_title']);
        self::assertArrayHasKey('business_number', $snapshot['site']['company']);
        self::assertSame(['meta_title', 'meta_description', 'meta_keywords', 'sns_channels'], array_keys($snapshot['site']['seo']));
        self::assertNull($snapshot['boards']);
        self::assertEquals(new \stdClass(), $snapshot['extensions'], '확장 요약이 없으면 빈 객체(JSON {})');
        $top = array_values(array_filter($snapshot['blocks']['slots'], static fn (array $s): bool => $s['slot'] === ['position' => 'index']));
        self::assertSame('상단 소개', $top[0]['rows'][0]['admin_title']);
        self::assertSame('html', $top[0]['rows'][0]['columns'][0]['content_type']);
        self::assertTrue($top[0]['rows'][0]['columns'][0]['editable']);
    }

    public function testExtensionSnapshotSectionsAreKeyedSortedAndIsolated(): void
    {
        $this->authenticate(self::DOMAIN, [SiteEditProtocol::SCOPE_READ]);
        $section = static fn (string $key, \Closure $data): SiteEditorSnapshotSectionInterface => new class ($key, $data) implements SiteEditorSnapshotSectionInterface {
            public function __construct(private string $key, private \Closure $data)
            {
            }

            public function key(): string
            {
                return $this->key;
            }

            public function snapshot(int $domainId): array
            {
                return ($this->data)($domainId);
            }
        };
        $this->contracts->register(SiteEditorSnapshotSectionInterface::class, 'z', $section('popup', static fn (int $d): array => ['domain' => $d]));
        $this->contracts->register(SiteEditorSnapshotSectionInterface::class, 'a', $section('faq', static fn (): array => ['categories' => []]));
        $this->contracts->register(SiteEditorSnapshotSectionInterface::class, 'broken', $section('broken', static fn (): array => throw new \RuntimeException('db down')));
        $this->contracts->register(SiteEditorSnapshotSectionInterface::class, 'bad', $section('Bad Key', static fn (): array => []));

        $snapshot = self::data($this->controller()->snapshot(...$this->request('GET')));

        self::assertSame(['faq' => ['categories' => []], 'popup' => ['domain' => self::DOMAIN]], $snapshot['extensions'], '한 확장의 실패는 요약 전체를 막지 않는다');
    }

    public function testFullLifecycleThroughTheHttpBoundary(): void
    {
        $this->authenticate(self::DOMAIN, self::ALL);
        $api = $this->controller();

        $validated = $api->validate(...$this->request('POST', $this->plan()));
        self::assertTrue($validated->isSuccess(), (string) $validated->getMessage());
        $id = self::data($validated)['change_set_id'];
        self::assertSame(1, $this->purges, 'validate 는 만료 정리를 확률로 돌립니다.');

        $preview = self::data($api->preview(...$this->request('POST', null, $id)));
        self::assertSame('/?' . SitePreviewSubscriber::QUERY . '=' . $preview['preview_token'], $preview['preview_url']);
        self::assertSame('옛 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title']);

        self::assertTrue($api->apply(...$this->request('POST', null, $id))->isSuccess());
        self::assertSame('새 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title']);

        $again = $api->apply(...$this->request('POST', null, $id));
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('CHANGE_SET_STATE_INVALID', self::data($again)['error_code']);

        self::assertTrue($api->restore(...$this->request('POST', null, $id))->isSuccess());
        self::assertSame('옛 이름', $this->site->settings->getSiteConfig(self::DOMAIN)['site_title']);

        $history = self::data($api->history(...$this->request('GET')))['change_sets'];
        self::assertSame('restored', $history[0]['status']);
        self::assertSame('api', $history[0]['source']);
        self::assertSame('restored', self::data($api->changeSet(...$this->request('GET', null, $id)))['status']);
    }

    public function testRejectionsMapToHttpStatuses(): void
    {
        $this->authenticate(self::DOMAIN, self::ALL);
        $api = $this->controller();

        $missing = $api->changeSet(...$this->request('GET', null, '00000000-0000-4000-8000-0000000000ff'));
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('CHANGE_SET_NOT_FOUND', self::data($missing)['error_code']);

        $notJson = $api->validate(...$this->request('POST'));
        self::assertSame(422, $notJson->getStatusCode());
        self::assertSame('PLAN_SCHEMA_INVALID', self::data($notJson)['error_code']);

        $unknown = $api->validate(...$this->request('POST', SiteEditHarness::plan([SiteEditHarness::op('op_01', 'page.publish', [])])));
        self::assertSame(422, $unknown->getStatusCode());
        self::assertSame('TOOL_NOT_SUPPORTED', self::data($unknown)['error_code']);
    }

    public function testSearchesItemsOfALookupContentType(): void
    {
        BlockRegistry::registerContentType('api_lookup_test', BlockContentKind::PACKAGE->value, '검색형', 'Mublo\\Core\\Block\\Renderer\\MenuRenderer', null, [
            'capabilities' => BlockRegistry::capabilities(skin: false, items: true, count: false, style: false, aos: false, customConfig: false),
        ]);
        $this->contracts->register(SiteEditorContentSchemaInterface::class, 'lookup', fn () => new ListItemsContentSchema(
            ['api_lookup_test'],
            static fn (int $domainId): array => $domainId === self::DOMAIN
                ? [['id' => '1', 'label' => '여름 티셔츠'], ['id' => '2', 'label' => '겨울 코트'], ['id' => '3', 'label' => '여름 모자']]
                : []
        ));
        $this->authenticate(self::DOMAIN, [SiteEditProtocol::SCOPE_READ]);
        try {
            $found = self::data($this->controller()->contentItems(...$this->query(['type' => 'api_lookup_test', 'q' => '여름', 'limit' => '1'])));
            self::assertSame(['content_type' => 'api_lookup_test', 'query' => '여름', 'items' => [['id' => '1', 'label' => '여름 티셔츠']]], $found);

            $html = $this->controller()->contentItems(...$this->query(['type' => 'html']));
            self::assertSame(422, $html->getStatusCode());
            self::assertSame('OPERATION_INVALID', self::data($html)['error_code']);
        } finally {
            BlockRegistry::unregisterContentType('api_lookup_test');
        }
    }

    public function testImageAssetsAreListedInTheSnapshotAndUploadedAsRawBytes(): void
    {
        $image = ['asset_id' => 5, 'title' => '로고', 'name' => '로고.png', 'mime_type' => 'image/png', 'width' => 400, 'height' => 100, 'size' => 900, 'created_at' => null];
        $assets = $this->createMock(AiAssetService::class);
        $assets->method('listImages')->willReturn([$image]);
        $imports = [];
        $assets->method('importImage')->willReturnCallback(function (string $bytes, string $name, int $domainId) use (&$imports, $image): array {
            $imports[] = [$bytes, $name, $domainId];
            if ($name === 'bad.png') {
                throw new \InvalidArgumentException('실제 형식이 확장자와 맞지 않거나 올바르지 않은 이미지입니다: png');
            }
            return $image + ['duplicate' => false];
        });
        $limits = [];
        $body = function (int $max) use (&$limits): string {
            $limits[] = $max;
            return 'PNG-BYTES';
        };
        $this->site->settings->seed(self::DOMAIN, 'seo', ['favicon' => '/storage/D7/site/old.ico']);

        $this->authenticate(self::DOMAIN, [SiteEditProtocol::SCOPE_READ]);
        $snapshot = self::data($this->controller($assets)->snapshot(...$this->request('GET')));
        self::assertSame([$image], $snapshot['assets']);
        self::assertSame('/storage/D7/site/old.ico', $snapshot['site']['images']['favicon']);
        self::assertNull($snapshot['site']['images']['logo_pc'], '비어 있는 이미지는 null');
        self::assertSame(['assets' => [$image]], self::data($this->controller($assets)->assets(...$this->request('GET'))));
        $denied = $this->controller($assets, $body)->uploadAsset(...$this->query(['name' => 'logo.png'], 'POST'));
        self::assertSame('SCOPE_REQUIRED', self::data($denied)['error_code'], '올리기는 plan 권한이 필요합니다.');
        self::assertSame([], $imports);

        $this->contracts = new ContractRegistry();
        $this->authenticate(self::DOMAIN, self::ALL);
        $uploaded = $this->controller($assets, $body)->uploadAsset(...$this->query(['name' => 'logo.png'], 'POST'));
        self::assertSame(200, $uploaded->getStatusCode());
        self::assertSame(['asset' => $image + ['duplicate' => false]], self::data($uploaded));
        self::assertSame([['PNG-BYTES', 'logo.png', self::DOMAIN]], $imports);
        self::assertSame([20 * 1024 * 1024 + 1], $limits, '상한보다 1바이트만 더 읽어 넘침을 알아챈다');

        $bad = $this->controller($assets, $body)->uploadAsset(...$this->query(['name' => 'bad.png'], 'POST'));
        self::assertSame(422, $bad->getStatusCode());
        self::assertSame('OPERATION_INVALID', self::data($bad)['error_code']);

        $none = $this->controller()->uploadAsset(...$this->query(['name' => 'logo.png'], 'POST'));
        self::assertSame('OPERATION_FAILED', self::data($none)['error_code']);
        self::assertSame(['assets' => []], self::data($this->controller()->assets(...$this->request('GET'))));
    }

    /**
     * @param array<string,string> $query
     * @return array{0:Request,1:Context}
     */
    private function query(array $query, string $method = 'GET'): array
    {
        $request = new Request($method, '/api/v1/site-editor/content-items', $query);
        $context = new Context($request);
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));
        return [$request, $context];
    }

    /** @return array<string,mixed> */
    private static function data(JsonResponse $response): array
    {
        return $response->getData()['data'] ?? [];
    }

    /** @param list<string> $scopes */
    private function authenticate(int $domainId, array $scopes): void
    {
        $this->contracts->bind(SiteEditorClientAuthenticatorInterface::class, new class ($domainId, $scopes) implements SiteEditorClientAuthenticatorInterface {
            /** @param list<string> $scopes */
            public function __construct(private readonly int $domainId, private readonly array $scopes)
            {
            }

            public function authenticate(Request $request, Context $context): SiteEditorClientIdentity
            {
                return new SiteEditorClientIdentity($this->domainId, 'desktop-test', $this->scopes);
            }
        });
    }

    /** @return array<string,mixed> */
    private function plan(): array
    {
        return SiteEditHarness::plan([SiteEditHarness::op('op_01', 'site.update', [], ['site_title' => '새 이름'])]);
    }

    /**
     * @param array<string,mixed>|null $json
     * @return array{0:Request,1:Context,2?:array<string,string>}
     */
    private function request(string $method, ?array $json = null, ?string $id = null): array
    {
        $request = new Request($method, '/api/v1/site-editor/test');
        $request->setJsonInput($json);
        $context = new Context($request);
        $context->setDomainInfo(Domain::fromArray(['domain_id' => self::DOMAIN, 'domain' => 'example.test']));
        return $id === null ? [$request, $context] : [$request, $context, ['id' => $id]];
    }

    private function controller(?AiAssetService $assets = null, ?callable $readBody = null): SiteEditorController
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
        $snapshots = new SiteSnapshotBuilder(
            $this->site->engine,
            $this->site->settings,
            $this->site->blocks,
            $pages,
            $this->site->menus,
            new BlockColumnBuilder(SiteEditHarness::skins([]), SiteEditHarness::passThroughHtml(), $this->contracts),
            $this->contracts,
            $assets
        );
        return new SiteEditorController($this->contracts, $this->site->engine, $snapshots, function (): int {
            $this->purges++;
            return 1;
        }, $assets, $readBody);
    }
}
