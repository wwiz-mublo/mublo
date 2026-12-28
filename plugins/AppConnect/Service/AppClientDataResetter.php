<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Service;

use Mublo\Contract\DataResetCategory;
use Mublo\Contract\DataResetResult;
use Mublo\Contract\DataResettableInterface;
use Mublo\Plugin\AppConnect\Repository\AppClientRepository;

class AppClientDataResetter implements DataResettableInterface
{
    public const CATEGORY = 'app_clients';

    public function __construct(private readonly AppClientRepository $clients)
    {
    }

    public function getResetCategories(): array
    {
        return [
            new DataResetCategory(self::CATEGORY, '앱 연결', '등록한 앱을 모두 지웁니다. 쓰던 앱은 다시 등록해야 연결됩니다.', 'bi-plug'),
        ];
    }

    public function reset(string $category, int $domainId): DataResetResult
    {
        if ($category !== self::CATEGORY) {
            return new DataResetResult(details: '알 수 없는 카테고리');
        }
        return new DataResetResult($this->clients->deleteByDomain($domainId), details: '앱 연결 삭제');
    }
}
