<?php
declare(strict_types=1);

namespace Mublo\Service\Frame;

/**
 * 사이트 편집 미리보기 — 한 요청 동안 헤더·푸터 게시본을 변경안의 최종 값으로 바꿔 읽게 한다.
 *
 * 등록한 파트는 운영 DB·게시 플래그 대신 이 값을 쓴다. null 은 "오버라이드 없음(파일 스킨)"이다.
 * 등록하지 않은 파트는 평소대로 읽는다. 운영 DB 는 건드리지 않는다.
 */
final class FrameReadOverlay
{
    /** @var array<int, array<string, array{html:string,css:string,js:string}|null>> domainId → part → 게시본 */
    private array $parts = [];

    /** @param array{html:string,css:string,js:string}|null $published null = 파일 스킨 */
    public function replace(int $domainId, string $part, ?array $published): void
    {
        if (!in_array($part, DomainFrameService::PARTS, true)) {
            throw new \InvalidArgumentException("지원하지 않는 프레임 파트: {$part}");
        }
        $this->parts[$domainId][$part] = $published;
    }

    public function has(int $domainId, string $part): bool
    {
        return array_key_exists($part, $this->parts[$domainId] ?? []);
    }

    /** @return array{html:string,css:string,js:string}|null */
    public function get(int $domainId, string $part): ?array
    {
        return $this->parts[$domainId][$part] ?? null;
    }

    public function clear(): void
    {
        $this->parts = [];
    }
}
