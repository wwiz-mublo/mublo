<?php
declare(strict_types=1);

namespace Mublo\Plugin\Popup\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Plugin\Popup\Repository\PopupRepository;

/** 스냅샷 extensions.popup — 팝업 설정과 내용 앞부분. 내용 전체는 싣지 않는다(고칠 때는 새 내용 전체를 준다). */
final class PopupSiteEditSnapshot implements SiteEditorSnapshotSectionInterface
{
    private const PREVIEW = 80;

    public function __construct(private readonly PopupRepository $repository)
    {
    }

    public function key(): string
    {
        return 'popup';
    }

    public function snapshot(int $domainId): array
    {
        $popups = [];
        foreach ($this->repository->findAll($domainId) as $row) {
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($row['html_content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $popups[] = [
                'popup_id' => (int) $row['popup_id'],
                'title' => (string) $row['title'],
                'is_active' => (int) $row['is_active'] === 1,
                'start_date' => $row['start_date'] ?: null,
                'end_date' => $row['end_date'] ?: null,
                'position' => (string) $row['position'],
                'display_device' => (string) $row['display_device'],
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
                'link_url' => $row['link_url'] ?: null,
                'link_target' => (string) $row['link_target'],
                'hide_duration' => (int) $row['hide_duration'],
                'sort_order' => (int) $row['sort_order'],
                'has_image' => str_contains((string) ($row['html_content'] ?? ''), '<img'),
                'content_preview' => mb_strlen($text) > self::PREVIEW ? mb_substr($text, 0, self::PREVIEW) . '…' : $text,
            ];
        }
        return ['shown_on' => '메인 화면(/) — 방문자가 닫거나 안 보기 전까지', 'popups' => $popups];
    }
}
