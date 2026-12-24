<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

/**
 * 사이트 편집 프로토콜 오류 코드.
 *
 * 엔진과 도구는 {@see \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException} 에 이 코드를 담아 던진다.
 * 외부 앱은 메시지가 아니라 코드로 분기한다. 코드는 한번 공개하면 이름을 바꾸지 않는다.
 */
final class SiteEditErrorCode
{
    /** 변경안 JSON 구조가 규격과 다르다. */
    public const PLAN_SCHEMA_INVALID = 'PLAN_SCHEMA_INVALID';
    /** 이 사이트에서 처리할 수 없는 도구다. */
    public const TOOL_NOT_SUPPORTED = 'TOOL_NOT_SUPPORTED';
    /** 같은 도구를 같은 우선순위로 처리하는 handler 가 둘 이상이다(설치 구성 오류). */
    public const TOOL_HANDLER_CONFLICT = 'TOOL_HANDLER_CONFLICT';
    /** 도구 target·input 이 규격과 다르다. */
    public const OPERATION_INVALID = 'OPERATION_INVALID';
    /** `$ref` 가 앞선 operation 결과를 가리키지 않는다. */
    public const REFERENCE_INVALID = 'REFERENCE_INVALID';
    /** 대상 자원이 없거나 이 사이트 것이 아니다. */
    public const TARGET_NOT_FOUND = 'TARGET_NOT_FOUND';
    /** 최고관리자만 할 수 있는 변경이다. */
    public const PERMISSION_DENIED = 'PERMISSION_DENIED';
    /** 콘텐츠가 규격·정화 규칙을 통과하지 못했다. */
    public const CONTENT_REJECTED = 'CONTENT_REJECTED';
    /** 기존 저장 경로가 변경을 거절했다. */
    public const OPERATION_FAILED = 'OPERATION_FAILED';
    /** 변경 묶음이 없다. */
    public const CHANGE_SET_NOT_FOUND = 'CHANGE_SET_NOT_FOUND';
    /** 지금 상태에서는 할 수 없는 단계다(예: 미리보기 없이 적용). */
    public const CHANGE_SET_STATE_INVALID = 'CHANGE_SET_STATE_INVALID';
    /** 미리보기 뒤 대상 자원이 바뀌었다. 변경안을 다시 만들어야 한다. */
    public const RESOURCE_REVISION_CONFLICT = 'RESOURCE_REVISION_CONFLICT';
    /** 적용 뒤 누군가 같은 자원을 고쳐 되돌릴 수 없다. */
    public const RESTORE_RESOURCE_CHANGED = 'RESTORE_RESOURCE_CHANGED';
    /** 되돌리기 보관 기간이 지났다. */
    public const RESTORE_EXPIRED = 'RESTORE_EXPIRED';

    private function __construct()
    {
    }
}
