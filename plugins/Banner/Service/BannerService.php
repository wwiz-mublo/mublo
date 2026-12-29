<?php
declare(strict_types=1);
namespace Mublo\Plugin\Banner\Service;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Contract\Site\SiteMutationScope;
use Mublo\Core\Event\EventDispatcher;
use Mublo\Core\Event\EventInterface;
use Mublo\Core\Result\Result;
use Mublo\Plugin\Banner\Event\BannerSaveEvent;
use Mublo\Plugin\Banner\Event\BannerContentChangedEvent;
use Mublo\Plugin\Banner\Repository\BannerRepository;
use Mublo\Plugin\Banner\SiteEditor\BannerPreviewOverlay;

/**
 * BannerService
 *
 * 배너 CRUD 비즈니스 로직
 *
 * 쓰기는 사이트 변경 기록에 banner:ID 로 남는다(관리자 화면과 사이트 편집이 같은 규칙).
 * 사이트 편집 미리보기 중이면 블록 렌더링 조회(findByIds)는 BannerPreviewOverlay 의 값을 쓴다.
 */
class BannerService
{
    public const RESOURCE = 'banner';

    /** updateFields 가 고치는 열 — 이미지·extras 는 건드리지 않는다. */
    public const BASIC_FIELDS = ['title', 'link_url', 'link_target', 'sort_order', 'is_active', 'start_date', 'end_date'];

    private BannerRepository $bannerRepository;
    private ?EventDispatcher $eventDispatcher;

    public function __construct(
        BannerRepository $bannerRepository,
        ?EventDispatcher $eventDispatcher = null,
        private readonly ?SiteMutationRecorderInterface $mutationRecorder = null,
        private readonly ?BannerPreviewOverlay $previewOverlay = null
    ) {
        $this->bannerRepository = $bannerRepository;
        $this->eventDispatcher = $eventDispatcher;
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
            throw new \InvalidArgumentException('Site mutation context domain does not match the banner domain.');
        }
        $owns = $context === null;
        $context ??= SiteMutationScope::context($domainId);
        return $this->bannerRepository->getDb()->transaction(function () use ($write, $context, $owns): Result {
            $result = $write($context);
            if ($owns && $result->isSuccess() && !$context->isEmpty()) {
                $this->mutationRecorder?->record($context);
            }
            return $result;
        });
    }

    private function record(?SiteMutationContext $context, int $domainId, int $bannerId): void
    {
        $row = $this->bannerRepository->findRow($bannerId, $domainId);
        $context?->changed(
            self::RESOURCE . ':' . $bannerId,
            self::RESOURCE,
            SiteMutationFingerprint::hash($row ?? ['deleted' => true, 'banner_id' => $bannerId])
        );
    }

    /**
     * @template T of EventInterface
     * @param T $event
     * @return T
     */
    private function dispatch(EventInterface $event): EventInterface
    {
        return $this->eventDispatcher?->dispatch($event) ?? $event;
    }

    /**
     * 배너 목록 (관리자)
     */
    public function getList(int $domainId, int $page = 1, int $perPage = 20, array $search = []): Result
    {
        $result = $this->bannerRepository->findPaginated($domainId, $page, $perPage, $search);

        return Result::success('', [
            'items' => $result['items'],
            'totalItems' => $result['total'],
            'perPage' => $perPage,
            'currentPage' => $page,
            'totalPages' => (int) ceil($result['total'] / $perPage),
        ]);
    }

    /**
     * 배너 단건 조회
     */
    public function getBanner(int $domainId, int $bannerId): Result
    {
        $banner = $this->bannerRepository->findWithDomain($bannerId, $domainId);

        if (!$banner) {
            return Result::failure('배너를 찾을 수 없습니다.');
        }

        return Result::success('', ['banner' => $banner->toArray()]);
    }

    /**
     * 배너 생성
     */
    public function create(int $domainId, array $data, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, fn (?SiteMutationContext $context): Result => $this->doCreate($domainId, $data, $context));
    }

    private function doCreate(int $domainId, array $data, ?SiteMutationContext $context): Result
    {
        if (empty($data['title'] ?? '')) {
            return Result::failure('배너 제목을 입력해 주세요.');
        }

        if (empty($data['pc_image_url'] ?? '')) {
            return Result::failure('PC 이미지를 등록해 주세요.');
        }

        $insertData = [
            'domain_id' => $domainId,
            'title' => $data['title'],
            'pc_image_url' => $data['pc_image_url'],
            'mo_image_url' => !empty($data['mo_image_url']) ? $data['mo_image_url'] : null,
            'link_url' => $data['link_url'] ?? null,
            'link_target' => $data['link_target'] ?? '_self',
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (int) ($data['is_active'] ?? 1),
            'start_date' => !empty($data['start_date']) ? $data['start_date'] : null,
            'end_date' => !empty($data['end_date']) ? $data['end_date'] : null,
        ];

        $bannerId = $this->bannerRepository->create($insertData);

        if (!$bannerId) {
            return Result::failure('배너 생성에 실패했습니다.');
        }

        // 패키지 확장: extras 수집
        $saveEvent = new BannerSaveEvent($domainId, $bannerId, $data, false);
        $this->dispatch($saveEvent);

        if ($saveEvent->hasExtras()) {
            $this->bannerRepository->updateWithDomain($bannerId, $domainId, [
                'extras' => json_encode($saveEvent->getExtras(), JSON_UNESCAPED_UNICODE),
            ]);
        }

        $this->record($context, $domainId, (int) $bannerId);
        $this->dispatch(new BannerContentChangedEvent($domainId));

        return Result::success('배너가 등록되었습니다.', ['banner_id' => $bannerId]);
    }

    /**
     * 배너 수정
     */
    public function update(int $domainId, int $bannerId, array $data, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, fn (?SiteMutationContext $context): Result => $this->doUpdate($domainId, $bannerId, $data, $context));
    }

    private function doUpdate(int $domainId, int $bannerId, array $data, ?SiteMutationContext $context): Result
    {
        $banner = $this->bannerRepository->findWithDomain($bannerId, $domainId);

        if (!$banner) {
            return Result::failure('배너를 찾을 수 없습니다.');
        }

        if (empty($data['title'] ?? '')) {
            return Result::failure('배너 제목을 입력해 주세요.');
        }

        if (empty($data['pc_image_url'] ?? '')) {
            return Result::failure('PC 이미지를 등록해 주세요.');
        }

        $updateData = [
            'title' => $data['title'],
            'pc_image_url' => $data['pc_image_url'],
            'mo_image_url' => !empty($data['mo_image_url']) ? $data['mo_image_url'] : null,
            'link_url' => $data['link_url'] ?? null,
            'link_target' => $data['link_target'] ?? '_self',
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (int) ($data['is_active'] ?? 1),
            'start_date' => !empty($data['start_date']) ? $data['start_date'] : null,
            'end_date' => !empty($data['end_date']) ? $data['end_date'] : null,
        ];

        // 패키지 확장: extras 수집
        $saveEvent = new BannerSaveEvent($domainId, $bannerId, $data, true);
        $this->dispatch($saveEvent);

        $updateData['extras'] = $saveEvent->hasExtras()
            ? json_encode($saveEvent->getExtras(), JSON_UNESCAPED_UNICODE)
            : null;

        $this->bannerRepository->updateWithDomain($bannerId, $domainId, $updateData);
        $this->record($context, $domainId, $bannerId);

        $this->dispatch(new BannerContentChangedEvent($domainId));

        return Result::success('배너가 수정되었습니다.');
    }

    /**
     * 배너 기본 값만 고친다(사이트 편집·되돌리기) — 이미지와 패키지 extras 는 그대로 둔다.
     *
     * 관리자 폼 저장(update)은 저장 이벤트로 extras 를 다시 모으므로, 폼 값 없이 부르면 extras 가 지워진다.
     * 그래서 폼 밖에서 고칠 때는 이 메서드를 쓴다.
     *
     * @param array<string, mixed> $fields BASIC_FIELDS 중 고칠 값
     */
    public function updateFields(int $domainId, int $bannerId, array $fields, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, function (?SiteMutationContext $context) use ($domainId, $bannerId, $fields): Result {
            if ($this->bannerRepository->findRow($bannerId, $domainId) === null) {
                return Result::failure('배너를 찾을 수 없습니다.');
            }
            $unknown = array_diff(array_keys($fields), self::BASIC_FIELDS);
            if ($unknown !== []) {
                throw new \InvalidArgumentException('Banner fields cannot be updated here: ' . implode(', ', $unknown));
            }
            if (array_key_exists('title', $fields) && trim((string) $fields['title']) === '') {
                return Result::failure('배너 제목을 입력해 주세요.');
            }
            if ($fields === []) {
                return Result::success('배너가 수정되었습니다.');
            }
            $this->bannerRepository->updateWithDomain($bannerId, $domainId, $fields);
            $this->record($context, $domainId, $bannerId);
            $this->dispatch(new BannerContentChangedEvent($domainId));

            return Result::success('배너가 수정되었습니다.');
        });
    }

    /**
     * 배너 삭제
     */
    public function delete(int $domainId, int $bannerId, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, fn (?SiteMutationContext $context): Result => $this->doDelete($domainId, $bannerId, $context));
    }

    private function doDelete(int $domainId, int $bannerId, ?SiteMutationContext $context): Result
    {
        $banner = $this->bannerRepository->findWithDomain($bannerId, $domainId);

        if (!$banner) {
            return Result::failure('배너를 찾을 수 없습니다.');
        }

        $this->bannerRepository->deleteWithDomain($bannerId, $domainId);
        $this->record($context, $domainId, $bannerId);

        $this->dispatch(new BannerContentChangedEvent($domainId));

        return Result::success('배너가 삭제되었습니다.');
    }

    /**
     * 순서 일괄 변경
     *
     * @param array $items [['banner_id' => int, 'sort_order' => int], ...]
     */
    public function updateOrder(int $domainId, array $items, ?SiteMutationContext $mutation = null): Result
    {
        return $this->mutate($domainId, $mutation, function (?SiteMutationContext $context) use ($domainId, $items): Result {
            foreach ($items as $item) {
                $bannerId = (int) ($item['banner_id'] ?? 0);
                $order = (int) ($item['sort_order'] ?? 0);
                $current = $bannerId > 0 ? $this->bannerRepository->findRow($bannerId, $domainId) : null;

                if ($current !== null && (int) $current['sort_order'] !== $order) {
                    $this->bannerRepository->updateSortOrder($bannerId, $domainId, $order);
                    $this->record($context, $domainId, $bannerId);
                }
            }

            $this->dispatch(new BannerContentChangedEvent($domainId));

            return Result::success('정렬 순서가 변경되었습니다.');
        });
    }

    /**
     * 도메인별 활성 배너 목록 (블록 에디터 아이템 선택용)
     *
     * 선택 UI 표시용 현재 배너 데이터를 반환합니다. 저장 시에는 JS provider가
     * ID 배열만 canonical form으로 반환합니다.
     *
     * @return array [['id' => string, 'label' => string, 'pc_image_url' => string, ...], ...]
     */
    public function getListForBlock(int $domainId): array
    {
        $banners = $this->bannerRepository->findByDomain($domainId, true);

        return array_map(fn($row) => [
            'id' => (string) $row['banner_id'],
            'label' => $row['title'],
            'pc_image_url' => $row['pc_image_url'] ?? '',
            'mo_image_url' => $row['mo_image_url'] ?? '',
            'link_url' => $row['link_url'] ?? '',
            'link_target' => $row['link_target'] ?? '_self',
            'extras' => isset($row['extras']) ? (is_string($row['extras']) ? json_decode($row['extras'], true) : $row['extras']) : null,
        ], $banners);
    }

    /**
     * ID 배열로 활성 배너 조회 (블록 렌더링용)
     */
    public function findByIds(int $domainId, array $bannerIds): array
    {
        $rows = $this->previewOverlay?->findByIds($domainId, $bannerIds) ?? $this->bannerRepository->findByIds($domainId, $bannerIds);

        return array_map(function ($row) {
            if (isset($row['extras']) && is_string($row['extras'])) {
                $row['extras'] = json_decode($row['extras'], true);
            }
            return $row;
        }, $rows);
    }

    /**
     * ID 배열로 extras만 조회 (banner_id → extras 매핑)
     *
     * 블록 렌더링 시 content_items 스냅샷에 의존하지 않고
     * 현재 DB의 extras를 가져오기 위해 사용합니다.
     *
     * @return array<int, array|null> [banner_id => extras, ...]
     */
    public function getExtrasMap(int $domainId, array $bannerIds): array
    {
        return $this->bannerRepository->findExtrasMap($domainId, $bannerIds);
    }
}
