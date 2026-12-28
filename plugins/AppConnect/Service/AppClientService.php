<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Service;

use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Plugin\AppConnect\PermissionCatalog;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;

/** 외부 앱의 등록·수정·목록·연결 끊기·삭제. */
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
        $name = self::validName($name);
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
     * 이름과 권한만 바꾼다. 비밀값은 그대로라 앱은 접속 정보를 다시 넣지 않아도 되고, 권한은 다음 요청부터 적용된다.
     *
     * @param array<mixed> $permissions 기능 => 단계
     * @return bool 연결된 앱이 없으면 false
     * @throws \InvalidArgumentException 이름이나 권한이 잘못됐을 때
     */
    public function update(int $domainId, string $clientId, string $name, array $permissions): bool
    {
        $name = self::validName($name);
        if (array_filter($permissions, static fn (mixed $level): bool => $level !== '') === []) {
            throw new \InvalidArgumentException('허용할 작업을 하나 이상 골라 주세요. 모두 막으려면 연결 끊기를 쓰세요.');
        }
        $scopes = PermissionCatalog::scopes($permissions);
        // 값이 그대로면 UPDATE 가 0행이라, 있는지는 먼저 읽어 확인한다.
        $client = $this->clients->find($domainId, $clientId);
        if ($client === null || $client['revoked_at'] !== null) {
            return false;
        }
        $this->clients->update($domainId, $clientId, $name, json_encode($scopes, JSON_THROW_ON_ERROR));
        return true;
    }

    /**
     * @param array{status:string,permission:string,search_field:string,search_keyword:string} $filters
     * @return array{items:list<array<string, mixed>>,pagination:array{totalItems:int,currentPage:int,totalPages:int,perPage:int}}
     *         items 의 permissions = 화면에 보여 줄 권한 설명, levels = 기능 => 지금 단계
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
                static function (array $row): array {
                    $scopes = self::decodeScopes((string) $row['scopes']);
                    return $row + ['permissions' => PermissionCatalog::describe($scopes), 'levels' => PermissionCatalog::levels($scopes)];
                },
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

    /** 연결을 끊은 앱만 목록에서 지운다. 쓰는 중인 앱을 실수로 지우지 않게 한다. */
    public function delete(int $domainId, string $clientId): bool
    {
        return $this->clients->deleteRevoked($domainId, $clientId);
    }

    /** @throws \InvalidArgumentException */
    private static function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException('앱 이름은 1자 이상 ' . self::MAX_NAME_LENGTH . '자 이하로 적어 주세요.');
        }
        return $name;
    }

    /** @return list<string> 읽을 수 없으면 권한 없음 */
    public static function decodeScopes(string $json): array
    {
        $scopes = json_decode($json, true);
        return is_array($scopes) ? array_values(array_filter($scopes, 'is_string')) : [];
    }
}
