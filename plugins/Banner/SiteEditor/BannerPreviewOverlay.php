<?php
declare(strict_types=1);

namespace Mublo\Plugin\Banner\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Core\Result\Result;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\Service\BannerService;

/**
 * 사이트 편집 미리보기 — 고친 배너 값을 덧씌워 배너 블록(BannerService::findByIds)이 읽게 한다.
 *
 * banner.add 로 만든 배너는 미리보기 트랜잭션에서 받은 ID 로 더한다. 요청이 끝나면 비워진다.
 */
final class BannerPreviewOverlay implements SiteEditorPreviewOverlayInterface
{
    /** @var array<int, array<int, array<string, mixed>>> 도메인 → 배너 ID → 행 */
    private array $data = [];

    public function __construct(private readonly BannerRepository $repository)
    {
    }

    public function resourceTypes(): array
    {
        return [BannerService::RESOURCE];
    }

    public function load(int $domainId, array $resources): Result
    {
        $banners = [];
        foreach ($this->repository->findByDomain($domainId) as $row) {
            $banners[(int) $row['banner_id']] = $row;
        }
        foreach ($resources as $id => $resource) {
            $after = $resource['after'] ?? null;
            if (($resource['resource_type'] ?? null) !== BannerService::RESOURCE || !is_array($after)
                || preg_match('/^banner:([1-9][0-9]*)$/D', (string) $id, $m) !== 1) {
                continue;
            }
            $bannerId = (int) $m[1];
            if (($resource['created'] ?? false) === true) {
                // 새 배너 — 미리보기 트랜잭션에서 받은 ID 그대로 둔다. 같은 묶음의 배너 블록 items 가 이 ID 를 가리킨다.
                $banners[$bannerId] = ['banner_id' => $bannerId, 'domain_id' => $domainId, 'extras' => null]
                    + array_intersect_key($after, array_flip([...BannerService::BASIC_FIELDS, 'pc_image_url', 'mo_image_url']));
                continue;
            }
            if (!isset($banners[$bannerId])) {
                continue;
            }
            $banners[$bannerId] = array_intersect_key($after, array_flip(BannerService::BASIC_FIELDS)) + $banners[$bannerId];
        }
        $this->data[$domainId] = $banners;
        return Result::success();
    }

    public function clear(): void
    {
        $this->data = [];
    }

    /**
     * BannerRepository::findByIds 와 같은 조건(사용 중·기간 안)과 순서(요청한 ID 순). 덧씌운 게 없으면 null.
     *
     * @param array<int|string> $bannerIds
     * @return list<array<string, mixed>>|null
     */
    public function findByIds(int $domainId, array $bannerIds, ?string $today = null): ?array
    {
        if (!isset($this->data[$domainId])) {
            return null;
        }
        $today ??= date('Y-m-d');
        $rows = [];
        foreach (array_unique(array_map('intval', $bannerIds)) as $bannerId) {
            $row = $this->data[$domainId][$bannerId] ?? null;
            if ($row !== null && (int) $row['is_active'] === 1
                && (empty($row['start_date']) || $row['start_date'] <= $today)
                && (empty($row['end_date']) || $row['end_date'] >= $today)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }
}
