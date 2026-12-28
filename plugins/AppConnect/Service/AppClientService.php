<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Service;

use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Plugin\AppConnect\PermissionCatalog;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;

/** 외부 앱의 등록·목록·연결 끊기. */
class AppClientService
{
    public const MAX_NAME_LENGTH = 100;

    public function __construct(
        private readonly AppClientRepository $clients,
        private readonly SensitiveValueCodecInterface $codec
    ) {
    }

    /**
     * 비밀값 원문은 이 반환값에만 있다. 저장은 암호문으로 하고 다시 보여 주지 않는다.
     *
     * @param array<mixed> $permissions 기능 => 단계
     * @return array{client_id:string,secret:string,name:string}
     * @throws \InvalidArgumentException 이름이나 권한이 잘못됐을 때
     */
    public function register(int $domainId, string $name, array $permissions, ?int $createdBy): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException('앱 이름은 1자 이상 ' . self::MAX_NAME_LENGTH . '자 이하로 적어 주세요.');
        }
        $scopes = PermissionCatalog::scopes($permissions);

        $clientId = 'app_' . bin2hex(random_bytes(12));
        $secret = bin2hex(random_bytes(32));
        $this->clients->create(
            $domainId,
            $clientId,
            $name,
            json_encode($scopes, JSON_THROW_ON_ERROR),
            $this->codec->encrypt($secret),
            $createdBy,
            date('Y-m-d H:i:s')
        );

        return ['client_id' => $clientId, 'secret' => $secret, 'name' => $name];
    }

    /**
     * @param array{status:string,permission:string,search_field:string,search_keyword:string} $filters
     * @return array{items:list<array<string, mixed>>,pagination:array{totalItems:int,currentPage:int,totalPages:int,perPage:int}}
     *         items 의 permissions = 화면에 보여 줄 권한 설명
     */
    public function list(int $domainId, array $filters, int $page, int $perPage, string $sort, string $order): array
    {
        $perPage = max(1, min($perPage, 100));
        $found = $this->clients->search(
            $domainId,
            $filters + (PermissionCatalog::levelScopes($filters['permission']) ?? []),
            $page,
            $perPage,
            $sort,
            $order
        );
        return [
            'items' => array_map(
                static fn (array $row): array => $row + ['permissions' => PermissionCatalog::describe(self::decodeScopes((string) $row['scopes']))],
                $found['items']
            ),
            'pagination' => [
                'totalItems' => $found['total'],
                'currentPage' => $found['page'],
                'totalPages' => max(1, (int) ceil($found['total'] / $perPage)),
                'perPage' => $perPage,
            ],
        ];
    }

    public function revoke(int $domainId, string $clientId): bool
    {
        return $this->clients->revoke($domainId, $clientId, date('Y-m-d H:i:s'));
    }

    /** @return list<string> 읽을 수 없으면 권한 없음 */
    public static function decodeScopes(string $json): array
    {
        $scopes = json_decode($json, true);
        return is_array($scopes) ? array_values(array_filter($scopes, 'is_string')) : [];
    }
}
