<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

use Mublo\Core\Result\Result;

/**
 * 사이트 편집 미리보기에서 확장 데이터를 운영 DB 대신 변경안의 최종 값으로 읽게 한다.
 *
 * 미리보기 요청마다 코어 로더가 변경 묶음의 자원 중 `resourceTypes()` 에 든 것만 모아 `load()` 로 넘긴다.
 * 확장은 이번 요청 동안 자기 읽기 경로(서비스·저장소)가 그 값을 보게 한다. 운영 DB 는 건드리지 않는다.
 * `ContractRegistry::register(SiteEditorPreviewOverlayInterface::class, $key, $impl)` 로 등록한다.
 *
 * 자원 모양은 도구가 SiteEditorOperationResult 의 resourceChanges 에 적은 그대로이고, 엔진이 `created`
 * (이 묶음이 만든 것)를 더한다. 새로 만든 것은 롤백된 ID 이므로 음수 임시 ID 로 바꿔 쓴다.
 * 하나라도 실패하면 로더가 모든 overlay 를 지우고(clear) 미리보기를 끝낸다.
 */
interface SiteEditorPreviewOverlayInterface
{
    /** @return list<string> 맡는 resource_type */
    public function resourceTypes(): array;

    /**
     * @param array<string, array<string, mixed>> $resources resource_id → 자원(resource_type, created, after …)
     */
    public function load(int $domainId, array $resources): Result;

    public function clear(): void;
}
