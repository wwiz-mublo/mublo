<?php
declare(strict_types=1);

namespace Mublo\Contract\Menu;

/** 메뉴 항목 한 개. values 는 표시 조건·푸터·유틸리티 표시 여부와 순서 등 저장된 값이다. */
final readonly class MenuItemDescriptor
{
    /** @param array<string, mixed> $values */
    public function __construct(
        public int $itemId,
        public string $menuCode,
        public string $label,
        public ?string $url,
        public array $values
    ) {
    }

    public function isActive(): bool
    {
        return (bool) ($this->values['is_active'] ?? true);
    }

    /** 로그인·로그아웃처럼 함께 넣고 빼는 메뉴의 묶음 이름. 없으면 null */
    public function pairCode(): ?string
    {
        $pair = $this->values['pair_code'] ?? null;
        return is_string($pair) && $pair !== '' ? $pair : null;
    }
}
