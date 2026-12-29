<?php
declare(strict_types=1);

namespace Tests\Unit\Contract\SiteEditor;

use Mublo\Contract\SiteEditor\ListItemsContentSchema;
use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use PHPUnit\Framework\TestCase;

final class ListItemsContentSchemaTest extends TestCase
{
    private int $loads = 0;

    private function schema(): ListItemsContentSchema
    {
        return new ListItemsContentSchema(['board'], function (int $domainId): array {
            $this->loads++;
            return [['id' => 'notice', 'label' => '공지사항'], ['id' => 3, 'label' => '자유게시판']];
        });
    }

    public function testNormalizesKnownIdsToStringsWithoutDuplicates(): void
    {
        self::assertSame(['3', 'notice'], $this->schema()->normalizeItems(1, 'board', ['3', 'notice', '3']));
    }

    public function testRejectsIdsTheSiteDoesNotHave(): void
    {
        $this->expectException(SiteEditorContentRejectedException::class);
        $this->expectExceptionMessage('board/ghost');
        $this->schema()->normalizeItems(1, 'board', ['ghost']);
    }

    public function testSearchesLabelsAndLoadsOncePerDomain(): void
    {
        $schema = $this->schema();

        self::assertSame([['id' => '3', 'label' => '자유게시판']], $schema->itemCandidates(1, 'board', '자유', 10));
        self::assertCount(1, $schema->itemCandidates(1, 'board', null, 1));
        self::assertSame(1, $this->loads);
    }

    public function testHasNoOwnConfig(): void
    {
        $schema = $this->schema();

        self::assertSame(['a' => 1], $schema->normalizeConfig(1, 'board', ['a' => 1], []));
        $this->expectException(SiteEditorContentRejectedException::class);
        $schema->normalizeConfig(1, 'board', null, ['sort' => 'new']);
    }

    public function testTypeWithoutItems(): void
    {
        $schema = new ListItemsContentSchema(['outlogin'], null);

        self::assertSame(['items' => ['mode' => 'none']], $schema->describe(1, 'outlogin'));
        self::assertSame([], $schema->itemCandidates(1, 'outlogin', null, 5));
    }

    public function testItemsCreatedAfterTheFirstReadAreFound(): void
    {
        $rows = [['id' => 1, 'label' => '봄']];
        $schema = new ListItemsContentSchema(['banner'], static function (int $domainId) use (&$rows): array {
            return $rows;
        });
        self::assertCount(1, $schema->itemCandidates(7, 'banner', null, 10));

        $rows[] = ['id' => 2, 'label' => '가을']; // 같은 변경안의 banner.add
        self::assertSame(['2', '1'], $schema->normalizeItems(7, 'banner', ['2', '1']));
        $this->expectException(\Mublo\Contract\SiteEditor\SiteEditorContentRejectedException::class);
        $schema->normalizeItems(7, 'banner', ['3']);
    }
}
