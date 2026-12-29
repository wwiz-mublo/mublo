<?php
declare(strict_types=1);

namespace Tests\Unit\Service\AI;

use Mublo\Core\Event\EventDispatcher;
use Mublo\Repository\AI\AiUsageRepository;
use Mublo\Service\AI\DomainAiConfigService;
use Mublo\Service\AI\FrameAiPromptBuilder;
use Mublo\Service\AI\FrameAiService;
use Mublo\Service\AI\FrameDraftGateway;
use Mublo\Service\AI\FrameTemplateContractValidator;
use Mublo\Service\AI\Provider\AiProviderFactory;
use Mublo\Service\AI\ResponsiveCssAuditor;
use Mublo\Service\AI\ScopedCssSanitizer;
use Mublo\Service\Frame\FrameTemplatePalette;
use PHPUnit\Framework\TestCase;

/** 외부 AI 가 만든 헤더·푸터 마무리 — 관리자 프레임 AI 와 같은 정화·범위 CSS·계약 검증. AI 는 부르지 않는다. */
final class FrameDraftGatewayTest extends TestCase
{
    private const VALID_HEADER = '<header class="h"><h1>{{site_name}}</h1><nav>{{menu_main}}</nav>'
        . '<button id="mubloPanelToggle" class="t"></button><script>alert(1)</script></header>{{mobile_panel}}';

    private FrameDraftGateway $gateway;

    protected function setUp(): void
    {
        $providers = $this->createMock(AiProviderFactory::class);
        $providers->expects($this->never())->method('make');
        $usage = $this->createMock(AiUsageRepository::class);
        $usage->expects($this->never())->method('consume');
        $service = new FrameAiService(
            $this->createMock(DomainAiConfigService::class),
            $usage,
            $providers,
            new ScopedCssSanitizer(),
            new FrameAiPromptBuilder(),
            new FrameTemplateContractValidator(),
            new ResponsiveCssAuditor()
        );
        $this->gateway = new FrameDraftGateway($service, new FrameTemplatePalette(new EventDispatcher()));
    }

    public function testTokensAreCorePalette(): void
    {
        $names = array_column($this->gateway->tokens(1), 'name');
        $this->assertContains('site_name', $names);
        $this->assertContains('mobile_panel', $names);
        $this->assertContains('theme_switch', $names);
    }

    public function testValidHeaderIsSanitizedAndCssScoped(): void
    {
        $final = $this->gateway->finalize(1, 'header', self::VALID_HEADER, '.h { padding: 8px; } body { margin: 0; }');
        $this->assertStringContainsString('{{mobile_panel}}', $final['html']);
        $this->assertStringNotContainsString('<script', $final['html']);
        $this->assertStringContainsString('.mublo-frame-header', $final['css']);
        $this->assertStringNotContainsString('margin: 0', $final['css'], '범위 밖 선택자는 뺀다');
        $this->assertContains('허용되지 않는 CSS 선택자 1개를 제외했습니다.', $final['warnings']);
        $this->assertContains('.mublo-header 클래스가 없습니다 — 스킨의 sticky·모바일 브레이크포인트가 적용되지 않습니다.', $final['warnings']);
    }

    public function testMissingRequiredPartsAreRejectedWithReason(): void
    {
        try {
            $this->gateway->finalize(1, 'footer', '<footer>{{site_name}}</footer>', '');
            $this->fail('푸터에 {{theme_switch}} 가 없으면 거절해야 합니다.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('theme_switch', $e->getMessage());
        }
    }

    public function testUnknownTokenIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->gateway->finalize(1, 'header', self::VALID_HEADER . '<p>{{made.up}}</p>', '');
    }

    public function testEmptyHtmlIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->gateway->finalize(1, 'header', '  ', '');
    }
}
