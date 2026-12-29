<?php
declare(strict_types=1);

namespace Tests\Shop\Unit\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use Mublo\Packages\Shop\Service\ProductService;
use Mublo\Packages\Shop\SiteEditor\ShopBlockContentSchema;
use PHPUnit\Framework\TestCase;

/** 사이트 편집의 쇼핑몰 블록 칸 — 관리자 블록 설정 화면과 같은 값만 같은 모양으로 저장한다. */
final class ShopBlockContentSchemaTest extends TestCase
{
    private ProductService $products;
    private ShopBlockContentSchema $schema;

    protected function setUp(): void
    {
        $this->products = $this->createMock(ProductService::class);
        $this->products->method('getCategoryChoicesForBlock')->willReturn([['code' => 'TOP', 'name' => '상의'], ['code' => 'BAG', 'name' => '가방']]);
        $this->schema = new ShopBlockContentSchema($this->products);
    }

    public function testProductItemsAreStoredLikeTheAdminPicker(): void
    {
        $stored = [['id' => '12', 'label' => '티셔츠', 'main_image_url' => '/a.jpg', 'price' => '10,000원']];
        $this->products->expects($this->once())->method('getBlockItemsByIds')->with(7, [12])->willReturn($stored);

        self::assertSame($stored, $this->schema->normalizeItems(7, 'product', ['12', '12']));
    }

    public function testRejectsProductsTheShopDoesNotSell(): void
    {
        $this->products->method('getBlockItemsByIds')->willReturn([['id' => '12', 'label' => '티셔츠', 'main_image_url' => '', 'price' => '0원']]);

        $this->expectException(SiteEditorContentRejectedException::class);
        $this->expectExceptionMessage('99');
        $this->schema->normalizeItems(7, 'product', ['12', '99']);
    }

    public function testRejectsNonNumericProductIds(): void
    {
        $this->expectException(SiteEditorContentRejectedException::class);
        $this->schema->normalizeItems(7, 'product', ['abc']);
    }

    public function testSearchesProductsByName(): void
    {
        $this->products->expects($this->once())->method('getListForBlock')->with(7, ['keyword' => '티'], 1, 5)
            ->willReturn(['items' => [['id' => '12', 'label' => '티셔츠', 'main_image_url' => '', 'price' => '']]]);

        self::assertSame([['id' => '12', 'label' => '티셔츠']], $this->schema->itemCandidates(7, 'product', ' 티 ', 5));
        self::assertSame([], $this->schema->itemCandidates(7, 'review_auto', null, 5));
    }

    public function testNewAutoDisplayStartsFromTheAdminDefaults(): void
    {
        self::assertSame(
            ['sort_order' => 'popular', 'display_count' => 8, 'category_code' => 'TOP'],
            $this->schema->normalizeConfig(7, 'product_auto', null, ['sort_order' => 'popular', 'display_count' => 8, 'category_code' => 'TOP'])
        );
        self::assertSame(
            ['sort_order' => 'newest', 'display_count' => 4, 'photo_only' => true, 'best_only' => false],
            $this->schema->normalizeConfig(7, 'review_auto', null, ['photo_only' => true])
        );
    }

    public function testPatchKeepsOtherSettings(): void
    {
        $current = ['sort_order' => 'newest', 'display_count' => 6, 'category_code' => 'BAG'];

        self::assertSame(['sort_order' => 'price_asc', 'display_count' => 6, 'category_code' => 'BAG'], $this->schema->normalizeConfig(7, 'product_auto', $current, ['sort_order' => 'price_asc']));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function rejected(): iterable
    {
        yield '없는 카테고리' => ['product_auto', ['category_code' => 'SHOES']];
        yield '후기 정렬을 상품에' => ['product_auto', ['sort_order' => 'rating_high']];
        yield '개수 범위' => ['review_auto', ['display_count' => 0]];
        yield '모르는 키' => ['review_auto', ['category_code' => 'TOP']];
        yield '불리언 아님' => ['review_auto', ['photo_only' => 'yes']];
        yield '상품 선택에 설정' => ['product', ['show_price' => true]];
    }

    /** @param array<string, mixed> $patch */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejected')]
    public function testRejectsValuesTheAdminScreenCannotSave(string $type, array $patch): void
    {
        $this->expectException(SiteEditorContentRejectedException::class);
        $this->schema->normalizeConfig(7, $type, null, $patch);
    }

    public function testDescribesCategoriesWithNames(): void
    {
        $config = $this->schema->describe(7, 'product_auto')['config'];

        self::assertSame(['', 'TOP', 'BAG'], $config['category_code']['enum']);
        self::assertSame(['TOP' => '상의', 'BAG' => '가방'], $config['category_code']['labels']);
        self::assertSame(['mode' => 'lookup', 'min' => 1], array_intersect_key($this->schema->describe(7, 'product')['items'], ['mode' => 1, 'min' => 1]));
    }
}
