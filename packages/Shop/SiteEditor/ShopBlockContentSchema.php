<?php
declare(strict_types=1);

namespace Mublo\Packages\Shop\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorContentRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorContentSchemaInterface;
use Mublo\Packages\Shop\Service\ProductService;

/**
 * 사이트 편집의 쇼핑몰 블록 칸 규격 — 상품 선택·상품 자동 진열·구매후기.
 *
 * 공통부(스킨·제목·출력 개수·스타일)는 코어가 맡고, 여기서는 관리자 블록 설정
 * 화면(assets/js/block-product*.js, block-review-auto.js)이 저장하는 값만 같은 모양으로 받는다.
 *
 * - product: 상품을 직접 고른다. 상품이 많아 후보는 검색으로 찾는다(lookup).
 *   저장 형식은 관리자 화면과 같은 {id, label, main_image_url, price} 목록이다.
 * - product_auto: 카테고리·정렬·개수로 자동 진열. 아이템 없음.
 * - review_auto: 정렬·개수·포토/베스트 필터로 구매후기 자동 진열. 아이템 없음.
 */
final class ShopBlockContentSchema implements SiteEditorContentSchemaInterface
{
    public const TYPES = ['product', 'product_auto', 'review_auto'];

    /** 관리자 화면 SORT_OPTIONS 와 같다 */
    private const PRODUCT_SORTS = ['newest', 'popular', 'price_asc', 'price_desc'];
    private const REVIEW_SORTS = ['newest', 'rating_high', 'best'];

    private const MIN_COUNT = 1;
    private const MAX_COUNT = 100;

    /** snapshot 에 싣는 카테고리 상한 */
    private const MAX_CATEGORIES = 100;

    /** 관리자 화면이 새 칸에 저장하는 값 */
    private const DEFAULTS = [
        'product_auto' => ['sort_order' => 'newest', 'display_count' => 4, 'category_code' => ''],
        'review_auto' => ['sort_order' => 'newest', 'display_count' => 4, 'photo_only' => false, 'best_only' => false],
    ];

    /** @var array<int, list<array{code: string, name: string}>> */
    private array $categories = [];

    public function __construct(private readonly ProductService $products)
    {
    }

    public function supports(string $contentType): bool
    {
        return in_array($contentType, self::TYPES, true);
    }

    public function describe(int $domainId, string $contentType): array
    {
        return match ($contentType) {
            'product' => ['items' => [
                'mode' => 'lookup',
                'min' => 1,
                'note' => 'items 는 상품 id. 후보에 없는 상품은 상품 이름으로 찾아 id 를 쓴다(외부 앱은 content-items 검색).',
            ]],
            'product_auto' => ['config' => [
                'sort_order' => ['enum' => self::PRODUCT_SORTS, 'note' => '최신순·인기순·낮은 가격순·높은 가격순'],
                'display_count' => ['type' => 'integer', 'min' => self::MIN_COUNT, 'max' => self::MAX_COUNT],
                'category_code' => [
                    'enum' => array_merge([''], array_column(array_slice($this->categories($domainId), 0, self::MAX_CATEGORIES), 'code')),
                    'labels' => array_column(array_slice($this->categories($domainId), 0, self::MAX_CATEGORIES), 'name', 'code'),
                    'note' => '빈 값이면 전체 상품, 카테고리를 고르면 하위 카테고리까지',
                ],
            ]],
            'review_auto' => ['config' => [
                'sort_order' => ['enum' => self::REVIEW_SORTS, 'note' => '최신순·평점 높은순·베스트순'],
                'display_count' => ['type' => 'integer', 'min' => self::MIN_COUNT, 'max' => self::MAX_COUNT],
                'photo_only' => ['type' => 'boolean', 'note' => '사진 있는 후기만'],
                'best_only' => ['type' => 'boolean', 'note' => '베스트 후기만'],
            ]],
            default => [],
        };
    }

    public function normalizeConfig(int $domainId, string $contentType, ?array $current, array $patch): array
    {
        if ($contentType === 'product') {
            if ($patch !== []) {
                throw new SiteEditorContentRejectedException('상품 선택 블록에는 고유 설정이 없습니다. 상품은 items 로 고릅니다.');
            }
            return $current ?? [];
        }

        $config = $current ?? self::DEFAULTS[$contentType];
        foreach ($patch as $key => $value) {
            $config[$key] = $this->value($domainId, $contentType, (string) $key, $value);
        }
        return $config;
    }

    public function itemCandidates(int $domainId, string $contentType, ?string $query, int $limit): array
    {
        if ($contentType !== 'product' || $limit < 1) {
            return [];
        }
        $filters = $query !== null && trim($query) !== '' ? ['keyword' => trim($query)] : [];
        $items = $this->products->getListForBlock($domainId, $filters, 1, $limit)['items'] ?? [];
        return array_values(array_map(
            static fn (array $item): array => ['id' => (string) $item['id'], 'label' => (string) $item['label']],
            $items
        ));
    }

    public function normalizeItems(int $domainId, string $contentType, array $ids): array
    {
        if ($contentType !== 'product') {
            throw new SiteEditorContentRejectedException("콘텐츠 타입 {$contentType} 은 아이템을 고르지 않습니다.");
        }
        $goodsIds = [];
        foreach ($ids as $id) {
            if (!ctype_digit($id) || (int) $id < 1) {
                throw new SiteEditorContentRejectedException("상품 id 는 숫자입니다: {$id}");
            }
            $goodsIds[(int) $id] = (int) $id;
        }
        $goodsIds = array_values($goodsIds);
        $items = $this->products->getBlockItemsByIds($domainId, $goodsIds);
        $missing = array_diff(array_map('strval', $goodsIds), array_column($items, 'id'));
        if ($missing !== []) {
            throw new SiteEditorContentRejectedException('이 사이트에 없거나 판매하지 않는 상품입니다: ' . implode(', ', $missing));
        }
        return $items;
    }

    private function value(int $domainId, string $type, string $key, mixed $value): mixed
    {
        $allowed = array_keys(self::DEFAULTS[$type]);
        if (!in_array($key, $allowed, true)) {
            throw new SiteEditorContentRejectedException("{$type} 설정에 없는 키입니다: {$key}. 쓸 수 있는 키: " . implode(', ', $allowed));
        }
        return match ($key) {
            'sort_order' => in_array($value, $type === 'review_auto' ? self::REVIEW_SORTS : self::PRODUCT_SORTS, true)
                ? $value
                : throw new SiteEditorContentRejectedException('sort_order 는 ' . implode('/', $type === 'review_auto' ? self::REVIEW_SORTS : self::PRODUCT_SORTS) . ' 중 하나입니다.'),
            'display_count' => is_int($value) && $value >= self::MIN_COUNT && $value <= self::MAX_COUNT
                ? $value
                : throw new SiteEditorContentRejectedException('display_count 는 ' . self::MIN_COUNT . '~' . self::MAX_COUNT . ' 정수입니다.'),
            'category_code' => $this->categoryCode($domainId, $value),
            default => is_bool($value) ? $value : throw new SiteEditorContentRejectedException("{$key} 는 true/false 입니다."),
        };
    }

    private function categoryCode(int $domainId, mixed $value): string
    {
        if ($value === '' || $value === null) {
            return '';
        }
        if (is_string($value) && in_array($value, array_column($this->categories($domainId), 'code'), true)) {
            return $value;
        }
        throw new SiteEditorContentRejectedException('이 쇼핑몰에 없는 카테고리입니다: ' . (is_scalar($value) ? (string) $value : gettype($value)));
    }

    /** @return list<array{code: string, name: string}> */
    private function categories(int $domainId): array
    {
        return $this->categories[$domainId] ??= $this->products->getCategoryChoicesForBlock($domainId);
    }
}
