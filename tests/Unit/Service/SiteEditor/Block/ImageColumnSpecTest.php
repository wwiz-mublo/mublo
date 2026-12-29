<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Block;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Block\ImageColumnSpec;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\FakeImagePublisher;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** 이미지 칸 — AI 자료를 본문용 사본으로 바꿔 관리자 이미지 편집과 같은 모양(content_items)으로 저장한다. */
final class ImageColumnSpecTest extends TestCase
{
    private const DOMAIN = 7;

    private FakeImagePublisher $images;
    private SiteEditHarness $site;
    private SiteEditActor $actor;

    protected function setUp(): void
    {
        $this->images = new FakeImagePublisher();
        $this->site = new SiteEditHarness(null, null, null, $this->images);
        $this->actor = SiteEditActor::admin(3, false);
    }

    public function testAddPatchAndRestoreAnImageColumn(): void
    {
        $added = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [[
            'content_type' => 'image',
            'images' => [
                ['asset_id' => 12, 'mobile_asset_id' => 13, 'link_url' => '/event', 'link_target' => '_blank', 'title' => '봄 세일', 'desc' => '3월 한 달'],
                ['asset_id' => 14],
            ],
            'display' => ['aos' => 'fade-up'],
        ]]])], $this->actor);
        $rowId = $this->site->blocks->listPositionRows(self::DOMAIN, 'index')[0]->rowId;
        $column = $this->site->blocks->getRow(self::DOMAIN, $rowId)->columns[0];

        self::assertSame([
            ['pc_image' => '/storage/D7/site/ai/a12-content.png', 'mo_image' => '/storage/D7/site/ai/a13-content.png', 'link_url' => '/event', 'link_win' => '1', 'title' => '봄 세일', 'desc' => '3월 한 달'],
            ['pc_image' => '/storage/D7/site/ai/a14-content.png', 'mo_image' => '', 'link_url' => '', 'link_win' => '0', 'title' => '', 'desc' => ''],
        ], $column['content_items']);
        self::assertSame('fade-up', $column['content_config']['aos']);
        self::assertSame(['content'], array_unique(array_column($this->images->published, 2)), '본문용 사본');

        // 지금 1번 이미지를 앞으로, 0번은 링크만 바꾸고 모바일 이미지를 뺀다.
        $patch = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'block.update', ['row' => $rowId], ['columns' => [[
            'index' => 0,
            'images' => [['index' => 1], ['index' => 0, 'link_url' => '/spring', 'link_target' => '_self', 'mobile_asset_id' => null]],
        ]]])], $this->actor);
        $patched = $this->site->blocks->getRow(self::DOMAIN, $rowId)->columns[0];
        self::assertSame(['/storage/D7/site/ai/a14-content.png', '/storage/D7/site/ai/a12-content.png'], array_column($patched['content_items'], 'pc_image'));
        self::assertSame(['/spring', '0', '', '봄 세일'], [$patched['content_items'][1]['link_url'], $patched['content_items'][1]['link_win'], $patched['content_items'][1]['mo_image'], $patched['content_items'][1]['title']]);

        $this->site->engine->restore(self::DOMAIN, $patch, $this->actor);
        self::assertSame($column, $this->site->blocks->getRow(self::DOMAIN, $rowId)->columns[0]);
        self::assertNotSame('', $added);
    }

    public function testDisplayOnlyPatchKeepsTheImages(): void
    {
        $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [
            ['content_type' => 'image', 'images' => [['asset_id' => 12]]],
        ]])], $this->actor);
        $rowId = $this->site->blocks->listPositionRows(self::DOMAIN, 'index')[0]->rowId;
        $this->images->published = [];

        $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'block.update', ['row' => $rowId], ['columns' => [
            ['index' => 0, 'display' => ['aos' => 'zoom-in']],
        ]])], $this->actor);

        $column = $this->site->blocks->getRow(self::DOMAIN, $rowId)->columns[0];
        self::assertSame('/storage/D7/site/ai/a12-content.png', $column['content_items'][0]['pc_image']);
        self::assertSame([], $this->images->published);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badSpecs(): iterable
    {
        yield 'images 없음' => [['content_type' => 'image'], 'images 가 필요'];
        yield '빈 목록' => [['content_type' => 'image', 'images' => []], '1~10개'];
        yield '너무 많음' => [['content_type' => 'image', 'images' => array_fill(0, 11, ['asset_id' => 1])], '1~10개'];
        yield '주소 직접' => [['content_type' => 'image', 'images' => [['pc_image' => '/storage/x.png']]], '쓸 수 있는 키'];
        yield '둘 다' => [['content_type' => 'image', 'images' => [['asset_id' => 1, 'index' => 0]]], '중 하나'];
        yield '새 칸에 index' => [['content_type' => 'image', 'images' => [['index' => 0]]], 'index'];
        yield '문자 id' => [['content_type' => 'image', 'images' => [['asset_id' => '12']]], 'asset_id(정수)'];
        yield '스크립트 링크' => [['content_type' => 'image', 'images' => [['asset_id' => 12, 'link_url' => 'javascript:alert(1)']]], 'link_url'];
        yield '태그 제목' => [['content_type' => 'image', 'images' => [['asset_id' => 12, 'title' => '<b>x</b>']]], 'title'];
        yield '새창 값' => [['content_type' => 'image', 'images' => [['asset_id' => 12, 'link_target' => 'new']]], 'link_target'];
        yield '다른 타입' => [['content_type' => 'html', 'images' => [['asset_id' => 12]]], '이미지 칸'];
    }

    /** @param array<string, mixed> $spec */
    #[\PHPUnit\Framework\Attributes\DataProvider('badSpecs')]
    public function testRejectsWhatTheSpecDoesNotAllow(array $spec, string $message): void
    {
        try {
            $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
                SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [$spec]]),
            ]), $this->actor);
            self::fail('거절되어야 합니다.');
        } catch (SiteEditorOperationRejectedException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testMissingAssetAndMissingIndexAreRejected(): void
    {
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, fn () => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [['content_type' => 'image', 'images' => [['asset_id' => 404]]]]]),
        ]), $this->actor));

        $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [
            ['content_type' => 'image', 'images' => [['asset_id' => 12]]],
        ]])], $this->actor);
        $rowId = $this->site->blocks->listPositionRows(self::DOMAIN, 'index')[0]->rowId;
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'block.update', ['row' => $rowId], ['columns' => [['index' => 0, 'images' => [['index' => 3]]]]]),
        ]), $this->actor)['change_set_id'];
        SiteEditHarness::assertRejected(SiteEditErrorCode::CONTENT_REJECTED, fn () => $this->site->engine->preview(self::DOMAIN, $id, $this->actor));
    }

    public function testWithoutAPublisherImageColumnsStayReadOnly(): void
    {
        $plain = new BlockColumnBuilder(SiteEditHarness::skins([]), SiteEditHarness::passThroughHtml());
        self::assertFalse($plain->isEditable('image'));
        self::assertNull($plain->describeType(self::DOMAIN, 'image'));
        SiteEditHarness::assertRejected(SiteEditErrorCode::CONTENT_REJECTED, fn () => (new SiteEditHarness())->engine->validate(self::DOMAIN, SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'block.add', ['slot' => ['position' => 'index']], ['columns' => [['content_type' => 'image', 'images' => [['asset_id' => 12]]]]]),
        ]), $this->actor));
    }

    public function testDescribesTheTypeAndAColumnForTheSnapshot(): void
    {
        $builder = new BlockColumnBuilder(SiteEditHarness::skins([]), SiteEditHarness::passThroughHtml(), null, $this->images);

        $type = $builder->describeType(self::DOMAIN, 'image');
        self::assertTrue($type['editable']);
        self::assertSame(ImageColumnSpec::MAX_IMAGES, $type['images']['max']);
        self::assertContains('aos', $type['display']);

        $view = $builder->describeColumn(self::DOMAIN, ['content_type' => 'image', 'content_items' => [
            ['pc_image' => '/storage/D7/block/images/a.jpg', 'mo_image' => '', 'link_url' => '/a', 'link_win' => '1', 'title' => '가', 'desc' => ''],
            ['pc_image' => '/storage/D7/block/images/b.jpg'],
        ]]);
        self::assertSame([
            ['index' => 0, 'pc_image' => '/storage/D7/block/images/a.jpg', 'link_url' => '/a', 'link_target' => '_blank', 'title' => '가'],
            ['index' => 1, 'pc_image' => '/storage/D7/block/images/b.jpg'],
        ], $view['images']);
    }
}
