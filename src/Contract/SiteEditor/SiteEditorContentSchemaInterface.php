<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

/**
 * 블록 콘텐츠 타입의 사이트 편집 규격 — 타입 소유자가 맡는 고유부.
 *
 * 콘텐츠 타입을 소유한 패키지·플러그인이 ContractRegistry에
 * `register(SiteEditorContentSchemaInterface::class, $key, $impl)`로 등록한다.
 * 사이트 편집기는 규격이 등록된 타입만 추가·내용 변경을 허용하고, 나머지 타입은 보존한 채 이동·표시 여부만 바꾼다.
 *
 * 칸의 공통부(스킨·제목·출력 개수·출력 스타일·등장 효과)는 코어가 BlockRegistry 의 capabilities 로
 * 처리한다. 규격은 **무엇을 보여줄지(아이템)**와 **타입 고유 설정**만 맡는다.
 * 아이템 목록에서 고르는 타입은 {@see ListItemsContentSchema} 로 한 줄에 등록할 수 있다.
 */
interface SiteEditorContentSchemaInterface
{
    public function supports(string $contentType): bool;

    /**
     * 타입 고유부 설명. snapshot에 실어 AI 계획 입력으로 쓴다. 공통부는 넣지 않는다.
     *
     * @return array{config?: array<string, mixed>, items?: array{mode: 'list'|'lookup'|'none', min?: int, note?: string}, note?: string}
     *         config: 고유 설정 필드(예: {"sort_order": {"enum": ["newest", "popular"]}}), 없으면 고유 설정을 받지 않는다.
     *         items.mode: list=후보 전체를 보여줄 수 있음, lookup=검색해서 고름, none=아이템 없음.
     */
    public function describe(int $domainId, string $contentType): array;

    /**
     * 고유 설정 변경을 검증하고 저장할 고유 설정 전체를 돌려준다.
     * 공통 키(출력 개수 등)는 코어가 떼어 낸 뒤라 $current·$patch 에 없다.
     *
     * @param array<string, mixed>|null $current 기존 고유 설정. 새 콘텐츠면 null
     * @param array<string, mixed> $patch 바꾸려는 값
     * @return array<string, mixed>
     * @throws SiteEditorContentRejectedException 규격에 없는 필드·범위 밖 값
     */
    public function normalizeConfig(int $domainId, string $contentType, ?array $current, array $patch): array;

    /**
     * 고를 수 있는 아이템. list 형은 $query 없이 전체를, lookup 형은 $query 로 찾은 것을 돌려준다.
     *
     * @return list<array{id: string, label: string}>
     */
    public function itemCandidates(int $domainId, string $contentType, ?string $query, int $limit): array;

    /**
     * AI 가 고른 아이템 id 를 저장 형식(content_items)으로 바꾼다.
     * 이 사이트에 없는 id 는 거부한다 — 렌더러가 조용히 빼고 그리면 AI 는 됐다고 믿는다.
     *
     * @param list<string> $ids
     * @return list<mixed>
     * @throws SiteEditorContentRejectedException 없는 아이템
     */
    public function normalizeItems(int $domainId, string $contentType, array $ids): array;
}
