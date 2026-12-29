<?php
declare(strict_types=1);

namespace Mublo\Plugin\Banner\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorSnapshotSectionInterface;
use Mublo\Plugin\Banner\Repository\BannerRepository;

/** 스냅샷 extensions.banner — banner.update 가 고치는 값과 이미지 유무. 배너 블록 칸의 items 는 banner_id 다. */
final class BannerSiteEditSnapshot implements SiteEditorSnapshotSectionInterface
{
    public function __construct(private readonly BannerRepository $repository)
    {
    }

    public function key(): string
    {
        return 'banner';
    }

    public function snapshot(int $domainId): array
    {
        $banners = [];
        foreach ($this->repository->findByDomain($domainId) as $row) {
            $banners[] = [
                'banner_id' => (int) $row['banner_id'],
                'title' => (string) $row['title'],
                'is_active' => (int) $row['is_active'] === 1,
                'start_date' => $row['start_date'] ?: null,
                'end_date' => $row['end_date'] ?: null,
                'link_url' => $row['link_url'] ?: null,
                'link_target' => (string) $row['link_target'],
                'sort_order' => (int) $row['sort_order'],
                'has_mobile_image' => !empty($row['mo_image_url']),
            ];
        }
        return ['banners' => $banners];
    }
}
