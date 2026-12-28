<?php
namespace Tests\Unit\Service\AI;

use Mublo\Service\AI\ScopedCssSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScopedCssSanitizerTest extends TestCase
{
    public function testContainerRelativeTypographyUnitsArePreserved(): void
    {
        $css = (new ScopedCssSanitizer())->sanitize(
            '.display { font-size: clamp(2rem, 6cqi, 4.75rem); padding: clamp(1rem, 4cqi, 4rem); }',
            'mublo-block-test'
        );

        $this->assertStringContainsString('font-size: clamp(2rem, 6cqi, 4.75rem)', $css);
        $this->assertStringContainsString('padding: clamp(1rem, 4cqi, 4rem)', $css);
    }

    public function testPrefixesEverySelectorWithBlockScope(): void
    {
        $css = (new ScopedCssSanitizer())->sanitize('.card, .title:hover { color: red; }', 'mublo-block-test');
        $this->assertStringContainsString('.mublo-block-test .card, .mublo-block-test .title:hover {', $css);
    }

    #[DataProvider('dangerousCss')]
    public function testRejectsDangerousOrGlobalCss(string $css): void
    {
        $this->assertSame('', (new ScopedCssSanitizer())->sanitize($css, 'scope'));
    }

    public function testKeepsSafeDeclarationsAndReportsDroppedProperties(): void
    {
        $result = (new ScopedCssSanitizer())->sanitizeWithReport(
            '.card { color:red; position:fixed; padding:10px; } unexpected',
            'scope'
        );
        $this->assertStringContainsString('color: red', $result['css']);
        $this->assertStringContainsString('padding: 10px', $result['css']);
        $this->assertStringNotContainsString('position', $result['css']);
        $this->assertNotEmpty($result['warnings']);
    }

    public function testKeyframesAreScopedSoBlocksDoNotShareNames(): void
    {
        $result = (new ScopedCssSanitizer())->sanitizeWithReport(
            '/* 지도 */ .map { animation: flow 9s linear infinite, fade 2s; } @keyframes flow { from { opacity: 0; } 50.5%, to { opacity: 1; position: fixed; } }'
            . '@keyframes fade { 0% { background: url(//evil.test/x); } 100% { color: red; } }',
            'mublo-block-0123456789ab'
        );

        $this->assertStringContainsString('@keyframes mublo-block-0123456789ab-flow {', $result['css']);
        $this->assertStringContainsString('50.5%, to { opacity: 1; }', $result['css']);
        $this->assertStringContainsString(
            '.mublo-block-0123456789ab .map { animation: mublo-block-0123456789ab-flow 9s linear infinite, mublo-block-0123456789ab-fade 2s; }',
            $result['css'],
            '주석이 앞에 있어도 규칙이 남는다'
        );
        $this->assertStringContainsString("@media (prefers-reduced-motion: reduce) {\n.mublo-block-0123456789ab .map { animation: none; }", $result['css']);
        $this->assertStringNotContainsString('url', $result['css']);
        $this->assertStringNotContainsString('fixed', $result['css']);
        $this->assertSame(['@keyframes 에서 허용되지 않는 CSS 속성을 제외했습니다: position, background'], $result['warnings']);
    }

    public function testSiteDarkModeSelectorsStayInsideTheBlockScope(): void
    {
        $sanitizer = new ScopedCssSanitizer();
        $first = $sanitizer->sanitize('.x { color: #111; } [data-theme="dark"] .x:hover, html[data-theme=dark] .y { color: #eee; }', 's');
        $this->assertStringContainsString('html[data-theme="dark"] .s .x:hover, html[data-theme="dark"] .s .y { color: #eee; }', $first);

        // 저장한 블록을 다시 고칠 때도 남는다.
        $again = $sanitizer->sanitizeWithReport(str_replace('.s ', '', $first), 't');
        $this->assertStringContainsString('html[data-theme="dark"] .t .x:hover', $again['css']);
        $this->assertSame([], $again['warnings']);

        foreach (['[data-theme="dark"] body', '[data-theme="dark"] h1', '[data-theme="dark"]', '[data-theme="dark"] .x::before', '[data-other="dark"] .x', 'html.dark .x', '[data-theme="dark"] #id .x'] as $selector) {
            $this->assertSame('', $sanitizer->sanitize($selector . ' { color: red; }', 's'), $selector);
        }
    }

    public function testRewritingASavedBlockDoesNotStackScopes(): void
    {
        $sanitizer = new ScopedCssSanitizer();
        $first = $sanitizer->sanitize('.a { animation-name: spin; } @keyframes spin { to { opacity: 0; } }', 'mublo-block-0123456789ab');
        $again = $sanitizer->sanitizeWithReport(str_replace('.mublo-block-0123456789ab ', '', $first), 'mublo-block-ba9876543210');

        $this->assertStringContainsString('@keyframes mublo-block-ba9876543210-spin {', $again['css']);
        $this->assertStringContainsString('animation-name: mublo-block-ba9876543210-spin', $again['css']);
        $this->assertSame(1, substr_count($again['css'], '@media'));
        $this->assertStringNotContainsString('0123456789ab', $again['css']);
        $this->assertSame([], $again['warnings']);
    }

    public function testAnimationsInsideSeveralMediaBlocksAreScoped(): void
    {
        $css = (new ScopedCssSanitizer())->sanitize(
            '@keyframes glow { to { opacity: 0; } } @media (max-width: 700px) { .x { top: 0; color: red; } } @media (min-width: 701px) { .x { animation: glow 1s; } }',
            's'
        );

        $this->assertStringContainsString('.s .x { animation: s-glow 1s; }', $css);
        $this->assertStringEndsWith("(prefers-reduced-motion: reduce) {\n.s .x { animation: none; }\n}", $css);
    }

    #[DataProvider('brokenKeyframes')]
    public function testKeyframesCannotSmuggleOtherRules(string $css): void
    {
        $result = (new ScopedCssSanitizer())->sanitize($css, 'scope');
        $this->assertStringNotContainsString('evil', $result);
        $this->assertStringNotContainsString('body', $result);
    }

    public static function brokenKeyframes(): array
    {
        return [
            ['@keyframes a { from { color: red; } } body { color: red; } } .x { color: red; }'],
            ['@keyframes a { body { color: red; } }'],
            ['@keyframes a { @import "evil"; from { color: red; } }'],
            ['@keyframes evil"x { from { color: red; } }'],
            ['@keyframes infinite { from { width: 1px; } } .x { animation: infinite; } .evil::before { color: red; }'],
            ['@keyframes a { from { color: red; background: u/**/rl(evil); } }'],
            ['.x { color: red; @keyframes evil { from { color: red; } } }'],
        ];
    }

    public static function dangerousCss(): array
    {
        return [
            ['body { display:none; }'],
            [':root { --x:red; }'],
            ['.x { background:url(https://example.com/a.png); }'],
            ['@import "https://example.com/a.css";'],
            ['.x { width:expression(alert(1)); }'],
            ['h2 { color:red; }'],
            ['.x::before { content:"x"; }'],
            ['.x { position:fixed; }'],
            ['.x { color:red !important; }'],
            ['.x { color:red; '],
        ];
    }
}
