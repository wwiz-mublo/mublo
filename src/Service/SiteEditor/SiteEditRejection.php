<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;

/** 엔진 내부에서 프로토콜 오류를 짧게 던지기 위한 생성 도우미. */
final class SiteEditRejection
{
    public static function of(string $code, string $message, string $resourceId = ''): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException($code, $message, $resourceId);
    }

    private function __construct()
    {
    }
}
