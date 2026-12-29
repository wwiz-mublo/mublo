<?php
declare(strict_types=1);

namespace Mublo\Plugin\Faq\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Plugin\Faq\Repository\FaqRepository;

/**
 * 사이트 편집 스냅샷의 `extensions.faq` — 분류와 그 질문(답변은 앞 80자만).
 *
 * 비활성 분류·항목도 싣는다(도구로 다시 켤 수 있다).
 */
final class FaqSiteEditSnapshot implements SiteEditorSnapshotSectionInterface
{
    private const PREVIEW = 80;

    public function __construct(private readonly FaqRepository $repository)
    {
    }

    public function key(): string
    {
        return 'faq';
    }

    public function snapshot(int $domainId): array
    {
        $items = [];
        foreach ($this->repository->findItems($domainId) as $row) {
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $row['answer']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $items[(int) $row['category_id']][] = [
                'faq_id' => (int) $row['faq_id'],
                'question' => (string) $row['question'],
                'answer_preview' => mb_strlen($text) > self::PREVIEW ? mb_substr($text, 0, self::PREVIEW) . '…' : $text,
                'sort_order' => (int) $row['sort_order'],
                'is_active' => (int) $row['is_active'] === 1,
            ];
        }
        $categories = [];
        foreach ($this->repository->findCategories($domainId) as $row) {
            $categories[] = [
                'category_id' => (int) $row['category_id'],
                'category_name' => (string) $row['category_name'],
                'category_slug' => (string) $row['category_slug'],
                'sort_order' => (int) $row['sort_order'],
                'is_active' => (int) $row['is_active'] === 1,
                'items' => $items[(int) $row['category_id']] ?? [],
            ];
        }
        return ['url' => '/faq', 'categories' => $categories];
    }
}
