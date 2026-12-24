<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

/**
 * 미리보기 시험 적용을 끝내고 트랜잭션을 롤백시키기 위해 던지는 신호.
 *
 * 오류가 아니다. 엔진만 던지고 엔진만 잡는다.
 *
 * @internal
 */
final class SiteEditDryRunComplete extends \RuntimeException
{
    /** @param array{results:array<string,array<string,mixed>>,warnings:list<string>,guard:array<string,int>,state:array<string,mixed>} $payload */
    public function __construct(public readonly array $payload)
    {
        parent::__construct('Site edit dry run complete.');
    }
}
