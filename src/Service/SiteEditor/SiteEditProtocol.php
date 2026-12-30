<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

/**
 * 사이트 편집 프로토콜 v1 — 도구 카탈로그, 오류 코드의 HTTP 상태, 클라이언트 권한(scope).
 *
 * 문서: docs/reference/site-editor-protocol.md. 이 클래스와 문서가 어긋나면 이 클래스가 기준이다.
 * 카탈로그는 프로토콜이 아는 도구 전부다. 실제로 쓸 수 있는 도구는 사이트에 handler 가 있는 것뿐이다(capabilities).
 */
final class SiteEditProtocol
{
    public const VERSION = 1;

    /** 사이트 요약·이력·변경 묶음 읽기 */
    public const SCOPE_READ = 'site_editor.read';
    /** 변경안 검증·미리보기(운영 사이트는 바뀌지 않는다) */
    public const SCOPE_PLAN = 'site_editor.plan';
    /** 적용·되돌리기(운영 사이트가 바뀐다) */
    public const SCOPE_APPLY = 'site_editor.apply';

    /** 변경안 한 개에 담을 수 있는 operation 수 — ChangePlan 과 같다. */
    public const MAX_OPERATIONS = ChangePlan::MAX_OPERATIONS;

    /**
     * @var array<string, array{group:string,target:string,input:string,summary:string}>
     */
    public const TOOLS = [
        'block.add' => [
            'group' => 'block',
            'target' => '{slot}',
            'input' => '{row?, columns: [칸 1~4], place?}',
            'summary' => '블록 행을 자리에 추가한다. 칸은 html(html_draft) 또는 규격이 등록된 콘텐츠 타입(config).',
        ],
        'block.update' => [
            'group' => 'block',
            'target' => '{row}',
            'input' => '{row?, columns?: [{index, ...}]}',
            'summary' => '행 설정·칸 내용을 고친다. include 칸이 든 행은 고칠 수 없다.',
        ],
        'block.move' => ['group' => 'block', 'target' => '{row}', 'input' => '{slot?, place?}', 'summary' => '행을 같은 메뉴 범위 안에서 옮긴다.'],
        'block.toggle' => ['group' => 'block', 'target' => '{row}', 'input' => '{active: bool}', 'summary' => '행을 보이거나 숨긴다.'],
        'block.remove' => ['group' => 'block', 'target' => '{row}', 'input' => '{}', 'summary' => '행을 지운다.'],
        'block.duplicate' => ['group' => 'block', 'target' => '{row}', 'input' => '{slot?, place?}', 'summary' => '행을 복제한다. 자리를 주지 않으면 원래 자리 바로 뒤.'],
        'page.add' => [
            'group' => 'page',
            'target' => '{}',
            'input' => '{page_code, page_title, page_description?, seo_title?, seo_description?, seo_keywords?, layout_type?, use_header?, use_footer?, use_fullpage?, custom_width?, allow_level?, is_active?, ..., menu?: {parent: 배치ID|null, place?}}',
            'summary' => '블록 페이지(/p/코드)를 만든다. 본문은 block.add 의 slot {page_id} 로 넣는다. menu 를 주면 메인 메뉴에도 놓는다.',
        ],
        'page.update' => ['group' => 'page', 'target' => '{page: 페이지ID}', 'input' => 'page.add 설정(page_code·menu 제외)', 'summary' => '블록 페이지 설정을 고친다. 주소(page_code)는 바꾸지 않고 삭제는 없다.'],
        'menu.add' => [
            'group' => 'menu',
            'target' => '{parent: 배치ID|null}',
            'input' => '{label, url?, target?, visibility?, min_level?, show_on_pc?, show_on_mobile?, is_active?, icon?, place?}',
            'summary' => '메인 메뉴 트리에 메뉴를 추가한다.',
        ],
        'menu.update' => ['group' => 'menu', 'target' => '{menu: 배치ID}', 'input' => 'menu.add 필드(place 제외)', 'summary' => '메뉴를 고친다. 시스템·확장 메뉴는 이름·표시 여부만.'],
        'menu.move' => ['group' => 'menu', 'target' => '{menu: 배치ID}', 'input' => '{parent?, place?}', 'summary' => '메뉴를 다른 부모·자리로 옮긴다.'],
        'menu.remove' => ['group' => 'menu', 'target' => '{menu: 배치ID}', 'input' => '{}', 'summary' => '트리에서 뺀다(메뉴 항목은 남는다). 시스템 메뉴는 뺄 수 없다.'],
        'menu_list.update' => [
            'group' => 'menu',
            'target' => '{list: "footer"|"utility"}',
            'input' => '{items: [메뉴 항목 ID | {label, url, target?, visibility?}]}',
            'summary' => '푸터 메뉴·유틸리티 메뉴(헤더 위쪽 로그인 등)에 나올 항목과 순서를 바꾼다. items 는 스냅샷 menu_lists 의 지금 목록에서 고친 전체이고, 빠뜨린 항목은 목록에서 빠진다. 스냅샷에 menu_lists 가 없으면 쓰지 않는다. 메인 메뉴는 menu.* 로 고친다.',
        ],
        'site.update' => [
            'group' => 'site',
            'target' => '{}',
            'input' => '{site_title?, site_subtitle?, primary_color?, layout_type?, layout_*_width?, sidebar_*_mobile?, layout_max_width?, content_max_width?, use_main_layout?, front_theme_default?}',
            'summary' => '사이트 이름·대표색·레이아웃 등 화면 모습 설정을 고친다.',
        ],
        'company.update' => [
            'group' => 'site',
            'target' => '{}',
            'input' => '{name?, owner?, tel?, fax?, email?, business_number?, tongsin_number?, zipcode?, address?, address_detail?, privacy_officer?, privacy_email?, cs_tel?, cs_time?}',
            'summary' => '화면 하단 등에 나오는 회사 정보(상호·대표자·연락처·사업자번호·통신판매업 신고번호·주소·개인정보 보호책임자·상담 전화와 시간)를 고친다. 운영자가 알려 준 값만 넣고 지어내지 않는다. 빈 문자열은 지운다.',
        ],
        'seo.update' => [
            'group' => 'site',
            'target' => '{}',
            'input' => '{meta_title?, meta_description?, meta_keywords?, sns_channels?: [{type, url}]}',
            'summary' => '검색 결과·공유 미리보기에 쓰는 사이트 제목·설명·키워드와 SNS 채널 링크를 고친다. sns_channels 는 목록 전체를 바꾼다(type 은 tool_options). 분석·추적 코드와 스크립트는 다루지 않는다.',
        ],
        'site.images' => [
            'group' => 'site',
            'target' => '{}',
            'input' => '{logo_pc?, logo_mobile?, favicon?, app_icon?, og_image?: {asset_id} | null}',
            'summary' => '로고·파비콘·앱 아이콘·공유 이미지를 이미지 자료(assets 의 asset_id)로 바꾼다. 용도에 맞게 잘라 공개 사본을 만든다(파비콘 64px·앱 아이콘 192px 정사각, 공유 이미지 1200×630). null 은 비운다.',
        ],
        'theme.apply' => ['group' => 'site', 'target' => '{}', 'input' => '{frame?, index?, member?, auth?, mypage?, policy?, search?}', 'summary' => '프런트 스킨을 바꾼다. tool_options 의 스킨만.'],
        'frame.update' => [
            'group' => 'frame',
            'target' => '{part: "header"|"footer"}',
            'input' => '{html_draft: {request, html, css}}',
            'summary' => '사이트 헤더·푸터를 새 HTML·CSS 로 통째 바꾸고 바로 게시한다. 현재 내용은 frames 에서 받아 고친다. frames.tokens 의 {{토큰}}만 쓰고, 헤더는 button#mubloPanelToggle 와 {{mobile_panel}}, 푸터는 {{theme_switch}} 가 꼭 있어야 한다. CSS 는 .mublo-frame-{part} 안으로 제한된다. 스크립트는 다루지 않는다(기존 스크립트는 그대로).',
        ],
        'frame.revert' => ['group' => 'frame', 'target' => '{part: "header"|"footer"}', 'input' => '{}', 'summary' => '헤더·푸터를 파일 스킨으로 되돌린다(편집 내용은 초안으로 남는다).'],
        'policy.update' => [
            'group' => 'policy',
            'target' => '{policy: 정책ID}',
            'input' => '{standard_draft?: true, content?: HTML, append?: HTML, title?, version?, is_active?}',
            'summary' => '약관 본문을 고친다. 이용약관·개인정보처리방침은 standard_draft: true 로 서버의 표준 초안(회사 정보·사용 중인 기능으로 채움)을 쓰고, 업종 문구는 append 로 덧붙인다. version 을 주지 않으면 한 단계 올린다. 법률 자문이 아닌 초안이다.',
        ],
        'policy.add' => [
            'group' => 'policy',
            'target' => '{}',
            'input' => '{type: "terms"|"privacy", standard_draft: true | content: HTML, append?, title?, version?, is_active?}',
            'summary' => '이용약관·개인정보처리방침이 없는 사이트에 만든다(보관한 것도 없을 때만). 보통 standard_draft: true.',
        ],
        'board_group.add' => ['group' => 'board', 'target' => '{}', 'input' => '{group_slug, group_name}', 'summary' => '게시판 그룹을 만든다.'],
        'board.add' => ['group' => 'board', 'target' => '{group: 그룹ID}', 'input' => '{board_slug, board_name, 설정?}', 'summary' => '게시판을 만든다. 첫 안내 글은 넣지 않는다.'],
        'board.update' => ['group' => 'board', 'target' => '{board: 게시판ID}', 'input' => '{board_name?, group_id?, *_level?, board_skin?, ...}', 'summary' => '게시판 설정을 고친다. 삭제는 없다.'],
    ];

    /** 오류 코드 → HTTP 상태. */
    public static function httpStatus(string $errorCode): int
    {
        return match ($errorCode) {
            SiteEditErrorCode::CHANGE_SET_NOT_FOUND => 404,
            SiteEditErrorCode::PERMISSION_DENIED => 403,
            SiteEditErrorCode::CHANGE_SET_STATE_INVALID,
            SiteEditErrorCode::RESOURCE_REVISION_CONFLICT,
            SiteEditErrorCode::RESTORE_RESOURCE_CHANGED => 409,
            SiteEditErrorCode::RESTORE_EXPIRED => 410,
            SiteEditErrorCode::TOOL_HANDLER_CONFLICT => 500,
            default => 422,
        };
    }
}
