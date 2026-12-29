<?php
declare(strict_types=1);

namespace Mublo\Plugin\Faq\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Core\Result\Result;
use Mublo\Plugin\Faq\Repository\FaqRepository;
use Mublo\Plugin\Faq\Service\FaqService;

/**
 * 사이트 편집 미리보기 동안 손님 화면의 FAQ(블록·/faq)를 변경안의 최종 값으로 읽게 한다.
 *
 * 운영 분류·항목 전체를 읽어 바뀐 것만 덧씌운다. 새로 만든 분류·항목은 음수 임시 ID 를 쓰고,
 * 새 분류에 넣은 항목도 그 임시 ID 를 가리킨다. 요청이 끝나면 사라진다.
 */
final class FaqPreviewOverlay implements SiteEditorPreviewOverlayInterface
{
    /** @var array<int, array{categories: array<int, array<string, mixed>>, items: array<int, array<string, mixed>>}> */
    private array $data = [];

    public function __construct(private readonly FaqRepository $repository)
    {
    }

    public function resourceTypes(): array
    {
        return [FaqService::CATEGORY_RESOURCE, FaqService::ITEM_RESOURCE];
    }

    public function load(int $domainId, array $resources): Result
    {
        $categories = [];
        foreach ($this->repository->findCategories($domainId) as $row) {
            $categories[(int) $row['category_id']] = $row;
        }
        $items = [];
        foreach ($this->repository->findItems($domainId) as $row) {
            $items[(int) $row['faq_id']] = $row;
        }

        $draft = 0;
        $categoryIds = [];
        foreach ($resources as $id => $resource) {
            $after = $resource['after'] ?? null;
            if (($resource['resource_type'] ?? null) !== FaqService::CATEGORY_RESOURCE || !is_array($after)
                || preg_match('/^faq_category:([1-9][0-9]*)$/D', (string) $id, $m) !== 1) {
                continue;
            }
            $categoryId = (int) $m[1];
            $previewId = ($resource['created'] ?? false) === true ? --$draft : $categoryId;
            $categoryIds[$categoryId] = $previewId;
            $categories[$previewId] = ['category_id' => $previewId, 'domain_id' => $domainId] + $after + ($categories[$previewId] ?? []);
            $categories[$previewId]['category_id'] = $previewId;
        }
        foreach ($resources as $id => $resource) {
            $after = $resource['after'] ?? null;
            if (($resource['resource_type'] ?? null) !== FaqService::ITEM_RESOURCE || !is_array($after)
                || preg_match('/^faq_item:([1-9][0-9]*)$/D', (string) $id, $m) !== 1) {
                continue;
            }
            $faqId = (int) $m[1];
            $previewId = ($resource['created'] ?? false) === true ? --$draft : $faqId;
            $row = $after + ($items[$previewId] ?? []);
            $row['faq_id'] = $previewId;
            $row['domain_id'] = $domainId;
            $row['category_id'] = $categoryIds[(int) ($row['category_id'] ?? 0)] ?? (int) ($row['category_id'] ?? 0);
            $items[$previewId] = $row;
        }

        $this->data[$domainId] = ['categories' => $categories, 'items' => $items];
        return Result::success();
    }

    public function clear(): void
    {
        $this->data = [];
    }

    /**
     * 활성 분류 + 활성 항목 수 — FaqRepository::findCategoriesWithCount 와 같은 모양. 덧씌운 게 없으면 null.
     *
     * @return list<array<string, mixed>>|null
     */
    public function activeCategories(int $domainId): ?array
    {
        if (!isset($this->data[$domainId])) {
            return null;
        }
        $counts = [];
        foreach ($this->data[$domainId]['items'] as $item) {
            if ((int) ($item['is_active'] ?? 0) === 1) {
                $counts[(int) $item['category_id']] = ($counts[(int) $item['category_id']] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach ($this->sortedCategories($domainId) as $category) {
            $rows[] = $category + ['item_count' => $counts[(int) $category['category_id']] ?? 0];
        }
        return $rows;
    }

    /**
     * 활성 분류의 활성 항목 — FaqRepository::findGroupedAll 과 같은 모양·순서. 덧씌운 게 없으면 null.
     *
     * @return list<array<string, mixed>>|null
     */
    public function activeRows(int $domainId): ?array
    {
        if (!isset($this->data[$domainId])) {
            return null;
        }
        $byCategory = [];
        foreach ($this->data[$domainId]['items'] as $item) {
            if ((int) ($item['is_active'] ?? 0) === 1) {
                $byCategory[(int) $item['category_id']][] = $item;
            }
        }
        $rows = [];
        foreach ($this->sortedCategories($domainId) as $category) {
            $items = $byCategory[(int) $category['category_id']] ?? [];
            usort($items, static fn (array $a, array $b): int => [(int) $a['sort_order'], self::order((int) $a['faq_id'])] <=> [(int) $b['sort_order'], self::order((int) $b['faq_id'])]);
            foreach ($items as $item) {
                $rows[] = [
                    'category_id' => $category['category_id'],
                    'category_name' => $category['category_name'],
                    'category_slug' => $category['category_slug'],
                    'faq_id' => $item['faq_id'],
                    'question' => $item['question'],
                    'answer' => $item['answer'],
                ];
            }
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> 활성 분류, 순서대로 */
    private function sortedCategories(int $domainId): array
    {
        $categories = array_values(array_filter(
            $this->data[$domainId]['categories'],
            static fn (array $c): bool => (int) ($c['is_active'] ?? 0) === 1
        ));
        usort($categories, static fn (array $a, array $b): int => [(int) $a['sort_order'], self::order((int) $a['category_id'])] <=> [(int) $b['sort_order'], self::order((int) $b['category_id'])]);
        return $categories;
    }

    /** 새로 만든 것(음수 임시 ID)은 저장하면 가장 큰 ID 를 받으므로 같은 순서값에서 뒤에 둔다. */
    private static function order(int $id): int
    {
        return $id < 0 ? PHP_INT_MAX + $id : $id;
    }
}
