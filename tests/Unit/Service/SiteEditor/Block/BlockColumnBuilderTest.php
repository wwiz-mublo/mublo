<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Block;

use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/**
 * 칸 너비는 화면에 `width: {값}` 으로 그대로 나간다. 단위가 없으면 브라우저가 버려 칸이 내용만큼 줄어든다.
 */
final class BlockColumnBuilderTest extends TestCase
{
    private BlockColumnBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new BlockColumnBuilder(SiteEditHarness::passThroughHtml());
    }

    public function testNewColumnStoresWidthAsPercent(): void
    {
        $column = $this->builder->build(7, 'scope', ['width' => 40] + SiteEditHarness::htmlColumn('<p>글</p>'), 0);

        self::assertSame('40%', $column['width']);
    }

    public function testNewColumnWithoutWidthLeavesEqualSplitToTheRenderer(): void
    {
        $column = $this->builder->build(7, 'scope', SiteEditHarness::htmlColumn('<p>글</p>'), 0);

        self::assertNull($column['width']);
    }

    public function testPatchStoresWidthAsPercentAndKeepsItWhenOmitted(): void
    {
        $current = ['content_type' => 'html', 'content_config' => ['html' => '<p>글</p>', 'css' => ''], 'width' => '33.33%'];

        self::assertSame('60%', $this->builder->patch(7, 'scope', $current, ['index' => 0, 'width' => 60])['width']);
        self::assertSame('33.33%', $this->builder->patch(7, 'scope', $current, ['index' => 0] + SiteEditHarness::htmlColumn('<p>새 글</p>'))['width']);
    }
}
