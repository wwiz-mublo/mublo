<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

/**
 * 아이템을 목록에서 고르고 고유 설정이 없는 타입의 규격 — 등록 한 줄로 쓴다.
 *
 *     $registry->register(SiteEditorContentSchemaInterface::class, 'board', fn() => new ListItemsContentSchema(
 *         ['board', 'boardcomment'],
 *         fn(int $domainId): array => [['id' => 'notice', 'label' => '공지사항'], ...],
 *     ));
 *
 * 저장 형식은 id 문자열 목록이다(관리자 행 폼의 목록 선택과 같다).
 * 아이템이 없는 타입(스킨만 고르는 타입)은 $candidates 를 null 로 둔다.
 */
final class ListItemsContentSchema implements SiteEditorContentSchemaInterface
{
    /** @var \Closure(int): list<array{id: string, label: string}>|null */
    private readonly ?\Closure $candidates;

    /** @var array<int, list<array{id: string, label: string}>> */
    private array $loaded = [];

    /**
     * @param list<string> $types
     * @param (callable(int): list<array{id: string|int, label: string}>)|null $candidates 도메인의 고를 수 있는 아이템 전체
     * @param int $minItems 새 칸에 필요한 최소 아이템 수. 0 이면 비워 둘 수 있다
     */
    public function __construct(
        private readonly array $types,
        ?callable $candidates,
        private readonly int $minItems = 1,
        private readonly string $note = ''
    ) {
        $this->candidates = $candidates === null ? null : \Closure::fromCallable($candidates);
    }

    public function supports(string $contentType): bool
    {
        return in_array($contentType, $this->types, true);
    }

    public function describe(int $domainId, string $contentType): array
    {
        $items = $this->candidates === null
            ? ['mode' => 'none']
            : ['mode' => 'list', 'min' => $this->minItems];
        if ($this->note !== '') {
            $items['note'] = $this->note;
        }
        return ['items' => $items];
    }

    public function normalizeConfig(int $domainId, string $contentType, ?array $current, array $patch): array
    {
        if ($patch !== []) {
            throw new SiteEditorContentRejectedException("콘텐츠 타입 {$contentType} 에는 고유 설정이 없습니다.");
        }
        return $current ?? [];
    }

    public function itemCandidates(int $domainId, string $contentType, ?string $query, int $limit): array
    {
        $items = $this->all($domainId);
        if ($query !== null && $query !== '') {
            $items = array_values(array_filter(
                $items,
                static fn (array $item): bool => mb_stripos($item['label'], $query) !== false || mb_stripos($item['id'], $query) !== false
            ));
        }
        return array_slice($items, 0, max(0, $limit));
    }

    public function normalizeItems(int $domainId, string $contentType, array $ids): array
    {
        if ($this->candidates === null) {
            throw new SiteEditorContentRejectedException("콘텐츠 타입 {$contentType} 은 아이템을 고르지 않습니다.");
        }
        $known = array_column($this->all($domainId), 'id');
        if (array_diff(array_map('strval', $ids), $known) !== []) {
            // 같은 변경안의 앞 작업이 막 만든 아이템(새 배너 등)은 처음 읽은 목록에 없다. 한 번 다시 읽는다.
            unset($this->loaded[$domainId]);
            $known = array_column($this->all($domainId), 'id');
        }
        $normalized = [];
        foreach ($ids as $id) {
            $id = (string) $id;
            if (!in_array($id, $known, true)) {
                throw new SiteEditorContentRejectedException("이 사이트에 없는 아이템입니다: {$contentType}/{$id}");
            }
            if (!in_array($id, $normalized, true)) {
                $normalized[] = $id;
            }
        }
        return $normalized;
    }

    /** @return list<array{id: string, label: string}> */
    private function all(int $domainId): array
    {
        if ($this->candidates === null) {
            return [];
        }
        if (!isset($this->loaded[$domainId])) {
            $this->loaded[$domainId] = array_values(array_map(
                static fn (array $item): array => ['id' => (string) $item['id'], 'label' => (string) $item['label']],
                ($this->candidates)($domainId)
            ));
        }
        return $this->loaded[$domainId];
    }
}
