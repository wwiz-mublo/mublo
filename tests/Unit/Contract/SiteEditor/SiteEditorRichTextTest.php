<?php
declare(strict_types=1);

namespace Tests\Unit\Contract\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorRichText;
use PHPUnit\Framework\TestCase;

final class SiteEditorRichTextTest extends TestCase
{
    public function testPlainTextBecomesParagraphs(): void
    {
        $warnings = [];
        $html = SiteEditorRichText::clean("첫 줄 & <둘>\n둘째 줄\n\n새 문단", 'content', 100, $warnings);

        // '<' 가 있으면 HTML 로 읽는다 — '<둘>' 은 모르는 태그라 정화에서 빠진다.
        $this->assertStringNotContainsString('<둘>', $html);
        $this->assertSame('<p>a<br>' . "\n" . 'b</p><p>c</p>', SiteEditorRichText::clean("a\nb\n\nc", 'content', 100, $warnings));
    }

    public function testHtmlIsSanitizedAndForeignEmbedsDropped(): void
    {
        $warnings = [];
        $html = SiteEditorRichText::clean(
            '<p onclick="x()">안내<script>alert(1)</script></p><iframe src="https://v.test"></iframe>'
            . '<img src="https://evil.test/a.png"><img src="//evil.test/b.png"><img src="/storage/ok.png"><a href="/event">보기</a>',
            'content',
            1000,
            $warnings
        );

        foreach (['onclick', '<script', 'alert', 'iframe', 'evil.test'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertStringContainsString('/storage/ok.png', $html);
        $this->assertStringContainsString('<a href="/event">보기</a>', $html);
        $this->assertSame(['content 에서 스크립트·이벤트 속성·iframe·외부 이미지를 뺐습니다.'], $warnings);
    }

    public function testCleanHtmlHasNoWarning(): void
    {
        $warnings = [];
        SiteEditorRichText::clean('<p><strong>공지</strong></p><img src="/storage/a.png">', 'content', 1000, $warnings);

        $this->assertSame([], $warnings);
    }

    public function testStrayTagOnlyTextStillBecomesParagraphs(): void
    {
        $warnings = [];
        $this->assertSame('<p>A &amp; B<br>' . "\n" . 'C</p>', SiteEditorRichText::clean("A & B\nC<script>x()</script>", 'answer', 100, $warnings));
        $this->assertNotSame([], $warnings);
    }

    /** @return iterable<string, array{mixed}> */
    public static function rejected(): iterable
    {
        yield 'empty' => ['  '];
        yield 'not string' => [12];
        yield 'too long' => [str_repeat('가', 101)];
        yield 'nothing left' => ['<script>x()</script><iframe src="/a"></iframe>'];
    }

    /** @dataProvider rejected */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejected')]
    public function testRejects(mixed $value): void
    {
        $warnings = [];
        try {
            SiteEditorRichText::clean($value, 'content', 100, $warnings);
            $this->fail('거절되어야 합니다.');
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame('OPERATION_INVALID', $e->errorCode);
        }
    }
}
