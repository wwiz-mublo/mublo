<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

use Mublo\Contract\Site\SiteMutationContext;

/**
 * 변경 묶음을 만들고 적용하는 주체.
 *
 * 권한 확인은 엔진을 부르는 쪽(관리자 컨트롤러·외부 앱 인증)이 끝낸 뒤 이 값으로 넘긴다.
 * 엔진과 도구는 이 값으로 최고관리자 전용 규칙(include 블록 등)만 판단한다.
 */
final readonly class SiteEditActor
{
    public function __construct(
        public string $source,
        public ?int $memberId = null,
        public bool $isSuper = false
    ) {
        if (!in_array($source, [SiteMutationContext::SOURCE_ADMIN, SiteMutationContext::SOURCE_API], true)) {
            throw new \InvalidArgumentException('Site edit actor source must be admin or api.');
        }
        if ($memberId !== null && $memberId <= 0) {
            throw new \InvalidArgumentException('Site edit actor member id must be positive.');
        }
    }

    public static function admin(int $memberId, bool $isSuper): self
    {
        return new self(SiteMutationContext::SOURCE_ADMIN, $memberId, $isSuper);
    }

    /** 외부 편집 앱 — 회원이 아니고 최고관리자 권한도 없다. */
    public static function api(): self
    {
        return new self(SiteMutationContext::SOURCE_API);
    }

    /** @return array{source:string,member_id:?int,is_super:bool} */
    public function toArray(): array
    {
        return ['source' => $this->source, 'member_id' => $this->memberId, 'is_super' => $this->isSuper];
    }
}
