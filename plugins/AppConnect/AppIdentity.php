<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect;

/** 서명을 확인한 앱. */
final readonly class AppIdentity
{
    /** @param list<string> $scopes */
    public function __construct(
        public int $domainId,
        public string $clientId,
        public array $scopes
    ) {
    }

    /** @return list<string> 한 기능의 권한만. 예: site_editor → site_editor.read, site_editor.plan */
    public function scopesOf(string $feature): array
    {
        return array_values(array_filter($this->scopes, static fn (string $scope): bool => str_starts_with($scope, $feature . '.')));
    }
}
