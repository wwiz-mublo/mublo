<?php
declare(strict_types=1);

namespace Mublo\Plugin\Popup\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorPreviewOverlayInterface;
use Mublo\Core\Result\Result;
use Mublo\Plugin\Popup\Repository\PopupRepository;
use Mublo\Plugin\Popup\Service\PopupService;

/**
 * 사이트 편집 미리보기 — 바뀐·새 팝업을 덧씌운 목록을 PopupService::getActivePopups 가 읽게 한다.
 *
 * 프런트 팝업 스크립트가 부르는 /popup/api/active 요청에도 미리보기 쿠키가 실려 같은 값이 보인다.
 * 새 팝업은 0 미만 임시 ID 를 받는다(롤백되어 실제 ID 가 없다). 요청이 끝나면 비워진다.
 */
final class PopupPreviewOverlay implements SiteEditorPreviewOverlayInterface
{
    /** @var array<int, array<int, array<string, mixed>>> 도메인 → 팝업 ID → 행 */
    private array $data = [];

    public function __construct(private readonly PopupRepository $repository)
    {
    }

    public function resourceTypes(): array
    {
        return [PopupService::RESOURCE];
    }

    public function load(int $domainId, array $resources): Result
    {
        $popups = [];
        foreach ($this->repository->findAll($domainId) as $row) {
            $popups[(int) $row['popup_id']] = $row;
        }
        $draft = 0;
        foreach ($resources as $id => $resource) {
            $after = $resource['after'] ?? null;
            if (($resource['resource_type'] ?? null) !== PopupService::RESOURCE || !is_array($after)
                || preg_match('/^popup:([1-9][0-9]*)$/D', (string) $id, $m) !== 1) {
                continue;
            }
            $previewId = ($resource['created'] ?? false) === true ? --$draft : (int) $m[1];
            $popups[$previewId] = ['popup_id' => $previewId, 'domain_id' => $domainId] + $after + ($popups[$previewId] ?? []);
            $popups[$previewId]['popup_id'] = $previewId;
        }
        $this->data[$domainId] = $popups;
        return Result::success();
    }

    public function clear(): void
    {
        $this->data = [];
    }

    /**
     * 오늘 보일 팝업 — PopupRepository::findActiveForPage 와 같은 조건·순서. 덧씌운 게 없으면 null.
     *
     * @return list<array<string, mixed>>|null
     */
    public function activePopups(int $domainId, ?string $today = null): ?array
    {
        if (!isset($this->data[$domainId])) {
            return null;
        }
        $today ??= date('Y-m-d');
        $rows = array_values(array_filter($this->data[$domainId], static fn (array $p): bool =>
            (int) ($p['is_active'] ?? 0) === 1
            && (($p['start_date'] ?? null) === null || $p['start_date'] === '' || $p['start_date'] <= $today)
            && (($p['end_date'] ?? null) === null || $p['end_date'] === '' || $p['end_date'] >= $today)));
        // sort_order 오름차순, 같으면 ID 내림차순 — 새 팝업(음수)은 저장하면 가장 큰 ID 를 받으므로 앞에.
        usort($rows, static fn (array $a, array $b): int =>
            [(int) $a['sort_order'], self::order((int) $b['popup_id'])] <=> [(int) $b['sort_order'], self::order((int) $a['popup_id'])]);
        return $rows;
    }

    private static function order(int $id): int
    {
        return $id < 0 ? PHP_INT_MAX + $id : $id;
    }
}
