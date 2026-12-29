<?php
declare(strict_types=1);

namespace Mublo\Plugin\Popup\Service;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Contract\Site\SiteMutationScope;
use Mublo\Core\Result\Result;
use Mublo\Plugin\Popup\Repository\PopupRepository;
use Mublo\Plugin\Popup\Repository\PopupConfigRepository;
use Mublo\Plugin\Popup\SiteEditor\PopupPreviewOverlay;

/**
 * 팝업 관리·표시.
 *
 * 쓰기는 사이트 변경 기록에 popup:ID 로 남는다(관리자 화면과 사이트 편집이 같은 규칙).
 * 사이트 편집 미리보기 중이면 손님 화면 목록(getActivePopups)은 PopupPreviewOverlay 의 값을 쓴다.
 */
class PopupService
{
    public const RESOURCE = 'popup';

    private const INVALID_LINK_MESSAGE = '링크 URL은 http(s)·mailto·tel 주소나 / 로 시작하는 경로만 쓸 수 있습니다.';

    public function __construct(
        private PopupRepository $repository,
        private PopupConfigRepository $configRepository,
        private ?SiteMutationRecorderInterface $mutationRecorder = null,
        private ?PopupPreviewOverlay $previewOverlay = null
    ) {
    }

    /**
     * 쓰기를 사이트 변경 기록과 함께 한다.
     *
     * 호출자가 문맥을 넘기면 거기에 담기만 하고(기록은 호출자 몫), 넘기지 않으면 지금 범위의 주체로
     * 문맥을 만들어 같은 트랜잭션에서 기록한다. 기록기도 문맥도 없으면 예전처럼 쓰기만 한다.
     *
     * @param callable(?SiteMutationContext): Result $write
     */
    private function mutate(int $domainId, ?SiteMutationContext $context, callable $write): Result
    {
        if ($context === null && $this->mutationRecorder === null) {
            return $write(null);
        }
        if ($context !== null && $context->domainId !== $domainId) {
            throw new \InvalidArgumentException('Site mutation context domain does not match the popup domain.');
        }
        $owns = $context === null;
        $context ??= SiteMutationScope::context($domainId);
        return $this->repository->getDb()->transaction(function () use ($write, $context, $owns): Result {
            $result = $write($context);
            if ($owns && $result->isSuccess() && !$context->isEmpty()) {
                $this->mutationRecorder?->record($context);
            }
            return $result;
        });
    }

    private function record(?SiteMutationContext $context, int $domainId, int $popupId): void
    {
        $row = $this->repository->findById($domainId, $popupId);
        $context?->changed(
            self::RESOURCE . ':' . $popupId,
            self::RESOURCE,
            SiteMutationFingerprint::hash($row ?? ['deleted' => true, 'popup_id' => $popupId])
        );
    }

    // === 설정 ===

    public function getConfig(int $domainId): array
    {
        $config = $this->configRepository->findByDomainId($domainId);

        return array_merge([
            'popup_skin' => 'basic',
        ], $config ?? []);
    }

    public function saveConfig(int $domainId, array $data): Result
    {
        $this->configRepository->upsert($domainId, $data);
        return Result::success('설정이 저장되었습니다.');
    }

    /**
     * 현재 도메인의 팝업 스킨 경로 반환
     */
    public function getSkinPath(int $domainId): string
    {
        $config = $this->getConfig($domainId);
        $skin = $config['popup_skin'] ?? 'basic';

        $skinPath = MUBLO_PLUGIN_PATH . '/Popup/views/Front/skins/' . $skin . '/popup.php';
        if (!file_exists($skinPath)) {
            $skinPath = MUBLO_PLUGIN_PATH . '/Popup/views/Front/skins/basic/popup.php';
        }

        return $skinPath;
    }

    public function getList(int $domainId, int $page = 1, int $perPage = 20, string $search = ''): array
    {
        return $this->repository->findPaginated($domainId, $page, $perPage, $search);
    }

    public function getPopup(int $domainId, int $popupId): ?array
    {
        return $this->repository->findById($domainId, $popupId);
    }

    public function create(int $domainId, array $data, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, fn (?SiteMutationContext $context): Result => $this->doCreate($domainId, $data, $context));
    }

    private function doCreate(int $domainId, array $data, ?SiteMutationContext $context): Result
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            return Result::failure('제목은 필수 항목입니다.');
        }

        $link = $this->normalizeLinkUrl($data['link_url'] ?? null);
        if ($link === false) {
            return Result::failure(self::INVALID_LINK_MESSAGE);
        }

        $data['title'] = $title;
        $data['link_url'] = $link;
        $popupId = $this->repository->create($domainId, $data);

        if ($popupId <= 0) {
            return Result::failure('팝업 생성에 실패했습니다.');
        }
        $this->record($context, $domainId, $popupId);

        return Result::success('팝업이 등록되었습니다.', ['popup_id' => $popupId]);
    }

    public function update(int $domainId, int $popupId, array $data, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, fn (?SiteMutationContext $context): Result => $this->doUpdate($domainId, $popupId, $data, $context));
    }

    private function doUpdate(int $domainId, int $popupId, array $data, ?SiteMutationContext $context): Result
    {
        $existing = $this->repository->findById($domainId, $popupId);
        if ($existing === null) {
            return Result::failure('팝업을 찾을 수 없습니다.');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            return Result::failure('제목은 필수 항목입니다.');
        }

        $link = $this->normalizeLinkUrl($data['link_url'] ?? null);
        if ($link === false) {
            return Result::failure(self::INVALID_LINK_MESSAGE);
        }

        $data['title'] = $title;
        $data['link_url'] = $link;
        $updated = $this->repository->update($domainId, $popupId, $data);
        if ($updated) {
            $this->record($context, $domainId, $popupId);
        }

        return $updated
            ? Result::success('팝업이 수정되었습니다.', ['popup_id' => $popupId])
            : Result::failure('팝업 수정에 실패했습니다.');
    }

    public function delete(int $domainId, int $popupId, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, fn (?SiteMutationContext $context): Result => $this->doDelete($domainId, $popupId, $context));
    }

    private function doDelete(int $domainId, int $popupId, ?SiteMutationContext $context): Result
    {
        $existing = $this->repository->findById($domainId, $popupId);
        if ($existing === null) {
            return Result::failure('팝업을 찾을 수 없습니다.');
        }

        $deleted = $this->repository->delete($domainId, $popupId);
        if ($deleted) {
            $this->record($context, $domainId, $popupId);
        }

        return $deleted
            ? Result::success('팝업이 삭제되었습니다.')
            : Result::failure('팝업 삭제에 실패했습니다.');
    }

    public function updateOrder(int $domainId, array $orders, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, function (?SiteMutationContext $context) use ($domainId, $orders): Result {
            foreach ($orders as $item) {
                $popupId = (int) ($item['id'] ?? 0);
                $order = (int) ($item['order'] ?? 0);
                $current = $popupId > 0 ? $this->repository->findById($domainId, $popupId) : null;
                if ($current !== null && (int) $current['sort_order'] !== $order) {
                    $this->repository->updateSortOrder($domainId, $popupId, $order);
                    $this->record($context, $domainId, $popupId);
                }
            }

            return Result::success('순서가 변경되었습니다.');
        });
    }

    /**
     * 프론트 표시용: 메인 페이지 활성 팝업 목록
     */
    public function getActivePopups(int $domainId): array
    {
        return $this->previewOverlay?->activePopups($domainId) ?? $this->repository->findActiveForPage($domainId);
    }

    /**
     * 팝업 전체 링크 정제
     *
     * 상대 경로(/, ./, ../, #)와 http·https·mailto·tel 만 허용한다.
     * 스킴 없는 주소(example.com)는 브라우저가 상대 경로로 읽으므로 https:// 를 붙인다.
     *
     * @return string|null|false 빈 값이면 null, 허용하지 않는 스킴(javascript: 등)이면 false
     */
    public function normalizeLinkUrl(mixed $url): string|null|false
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#^[/\#]#', $url) || preg_match('#^\.{1,2}/#', $url)) {
            return $url;
        }

        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $matches)) {
            return in_array(strtolower($matches[1]), ['http', 'https', 'mailto', 'tel'], true) ? $url : false;
        }

        return 'https://' . $url;
    }
}
