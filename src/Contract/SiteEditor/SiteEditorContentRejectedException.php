<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

use InvalidArgumentException;

/**
 * 콘텐츠 편집 규격이 요청을 거절할 때 쓰는 예외.
 * 사이트 편집 엔진은 이것을 CONTENT_REJECTED 로 바꿔 앱에 메시지를 그대로 전한다 — AI 가 읽고 고칠 수 있게 쓴다.
 */
final class SiteEditorContentRejectedException extends InvalidArgumentException
{
    public function __construct(string $message, public readonly string $field = '')
    {
        parent::__construct($message);
    }
}
