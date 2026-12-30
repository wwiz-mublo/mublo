<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Planner;

use Mublo\Core\Block\BlockDisplayOptions;
use Mublo\Enum\Block\BlockPosition;
use Mublo\Service\SiteEditor\SiteEditProtocol;

/**
 * 웹 관리자 AI 입력창용 프롬프트 — 사이트 스냅샷을 지금 편집 중인 화면 중심으로 줄여
 * 코어 AI 게이트웨이의 입력 상한 안에 넣고, 변경안을 받을 응답 스키마를 만든다.
 *
 * 응답 스키마는 공급자의 엄격 모드(OpenAI strict 등)에 맞춰 모든 객체의 키를 고정한다.
 * 그래서 도구마다 모양이 다른 target·input 은 JSON 문자열(target_json·input_json)로 받는다.
 *
 * @internal
 */
final class SiteEditPromptBuilder
{
    /** CoreAiGateway::MAX_PROMPT_CHARS(system+user 합계 상한)에서 여유를 뺀 값. */
    public const PROMPT_BUDGET = 24000;
    public const MAX_REQUEST_LENGTH = 2000;
    /** 칸 HTML 을 이 길이씩 줄여 가며 상한에 맞춘다. 0 이면 내용 없이 구조만. */
    private const HTML_LIMITS = [4000, 1500, 600, 0];
    private const MAIN_ONLY_MENU = '__index__';
    /** 헤더·푸터 도구 — 운영자가 편집 대상으로 헤더·푸터를 골랐을 때만 낸다(원문을 함께 실어야 고칠 수 있다). */
    public const FRAME_TOOLS = ['frame.update', 'frame.revert'];
    /** 헤더·푸터 편집에서 함께 쓸 수 있는 도구 — 헤더·푸터에 보이는 사이트 이름·회사 정보·로고·스킨 */
    private const FRAME_MODE_TOOLS = ['frame.update', 'frame.revert', 'site.update', 'company.update', 'site.images', 'theme.apply', 'menu_list.update'];
    /**
     * 헤더·푸터 편집에 싣는 원문(HTML+CSS) 상한. AI 가 고친 전체를 다시 써야 하므로 응답 길이도 이만큼 든다.
     * 넘으면 AI 를 부르지 않고 블록 에디터의 헤더/푸터 편집(프레임 AI)을 안내한다.
     */
    public const FRAME_MAX_CHARS = 12000;

    /**
     * @param array<string, mixed> $snapshot SiteSnapshotBuilder::build() 결과
     * @param array<string, array{group:string,target:string,input:string,summary:string}> $catalog 도구 설명(SiteEditEngine::toolCatalog())
     * @return array{system:string,user:string,schema:array<string,mixed>}
     * @throws \InvalidArgumentException 요청이 비었거나 너무 길 때, 화면이 너무 커서 상한에 못 넣을 때
     */
    public function build(array $snapshot, string $request, string $focus, array $catalog = SiteEditProtocol::TOOLS, string $frame = ''): array
    {
        $request = trim($request);
        if ($request === '' || mb_strlen($request) > self::MAX_REQUEST_LENGTH) {
            throw new \InvalidArgumentException('요청은 1자 이상 ' . number_format(self::MAX_REQUEST_LENGTH) . '자 이하로 적어 주세요.');
        }
        $tools = is_array($snapshot['tools'] ?? null) ? $snapshot['tools'] : [];
        $tools = array_intersect_key($tools, $catalog);
        if ($frame !== '') {
            return $this->buildFrame($snapshot, $request, $frame, array_intersect_key($tools, array_flip(self::FRAME_MODE_TOOLS)), $catalog);
        }
        $tools = array_diff_key($tools, array_flip(self::FRAME_TOOLS));
        $system = $this->system($tools, $catalog);
        foreach (self::HTML_LIMITS as $limit) {
            $user = $this->user($snapshot, $request, $focus, $limit);
            if (mb_strlen($system . $user) <= self::PROMPT_BUDGET) {
                return ['system' => $system, 'user' => $user, 'schema' => $this->schema(array_keys($tools))];
            }
        }
        throw new \InvalidArgumentException('이 화면은 내용이 많아 AI 에 한 번에 보낼 수 없습니다. 블록 페이지처럼 더 작은 화면에서 요청해 주세요.');
    }

    /**
     * 편집 중인 화면 — 블록 에디터 컨텍스트 ID(screen:main · menu:CODE · page:N)를 사람이 읽는 설명과 자리 조건으로.
     *
     * @return array{label:string,menu:?string,page_id:?int}
     */
    public static function focus(string $focus): array
    {
        if (preg_match('/^page:(\d+)$/D', $focus, $m) === 1) {
            return ['label' => "블록 페이지 {$m[1]}", 'menu' => null, 'page_id' => (int) $m[1]];
        }
        if (preg_match('/^menu:([A-Za-z0-9_\-]{1,64})$/D', $focus, $m) === 1) {
            return ['label' => "메뉴 {$m[1]} 화면", 'menu' => $m[1], 'page_id' => null];
        }
        return ['label' => '메인 화면', 'menu' => self::MAIN_ONLY_MENU, 'page_id' => null];
    }

    /**
     * @param array<string, mixed> $tools 이 사이트에서 쓸 수 있는 도구(카탈로그에 있는 것만)
     * @param array<string, array{group:string,target:string,input:string,summary:string}> $catalog
     */
    private function system(array $tools, array $catalog): string
    {
        $lines = [];
        foreach (array_keys($tools) as $tool) {
            $info = $catalog[$tool];
            $lines[] = "- {$tool} target {$info['target']} input {$info['input']} — {$info['summary']}";
        }
        $max = SiteEditProtocol::MAX_OPERATIONS;
        return <<<PROMPT
너는 Mublo 사이트 편집 도우미다. 운영자의 요청을 사이트 "변경안"으로 바꾼다.
변경안은 서버가 검증하고 운영자가 미리본 뒤 적용한다. 너는 저장하지 않는다.

## 출력
- reply: 운영자에게 보여 줄 한국어 설명 1~3문장(무엇을 바꾸는지, 못 하는 부분이 있으면 그 이유).
- summary: 변경 묶음 제목(60자 이내).
- operations: 순서대로 실행할 작업(최대 {$max}개). 바꿀 게 없거나 요청을 할 수 없으면 빈 배열.
  - op_id: op_01, op_02 … 순서대로.
  - tool: 아래 도구 이름.
  - note: 운영자에게 보여 줄 이 작업 한 줄 설명.
  - target_json, input_json: 도구의 target·input 을 JSON 객체 문자열로(예: "{\\"row\\":12}", 비었으면 "{}").

## 도구
{$this->joinLines($lines)}

## 규칙
- ID 는 스냅샷에 있는 값만 쓴다. 블록 행은 row_id, 메뉴는 placement_id, 게시판은 board_id, 게시판 그룹은 group_id.
- 같은 변경안에서 앞 작업이 만든 것은 {"\$ref":"op_01.result.row_id"} 처럼 가리킨다(블록 행 row_id, 페이지 page_id, 메뉴 placement_id, 그룹 group_id, 게시판 board_id).
- 블록 자리(slot): {"position":"index"} 는 메인 화면 본문(메뉴 범위 없음). 다른 위치는 {"position":"topbar"}(모든 화면),
  {"position":"contenthead","menu":"__index__"}(메인 화면에서만), {"position":"left","menu":"메뉴코드"}(그 메뉴 화면에서만), 블록 페이지는 {"page_id":12}.
  새 블록은 운영자가 보고 있는 화면의 자리에 넣는다. 메인 화면이면 보통 {"position":"index"}, 블록 페이지면 그 page_id.
- 새 블록 페이지: page.add(page_code 는 영문 소문자·숫자·하이픈, 주소 /p/page_code) 뒤에 block.add 의 slot {"page_id":{"\$ref":"op_01.result.page_id"}} 로 본문을 넣는다.
  메인 메뉴에 보이려면 page.add 의 menu {"parent":null}(1차 메뉴) 또는 {"parent":배치ID} 를 준다. 같은 페이지를 menu.add 로 따로 넣지 않는다.
- 순서(place): {"before":행ID} | {"after":행ID} | {"index":0}. 없으면 끝. 메뉴도 같다(placement_id 기준).
- 블록 칸(columns, 1~4개): HTML 칸은 {"content_type":"html","html_draft":{"request":"무엇을 만드는지","html":"…","css":"…"}}.
  그 밖의 타입은 {"content_type":"타입","skin":"스킨","items":["아이템 id"],"display":{…},"config":{…}} 이고 content_types 의 규격을 따른다.
  skin 은 그 타입의 skins 에서, items 는 items.candidates 의 id 로(최소 items.min, 최대 items.max개), display 는 그 타입의 display 에 적힌 묶음(count·style·aos)의 키만(키와 값 범위는 display_fields),
  config 는 규격에 config 가 있을 때만 쓴다. 규격에 없는 키는 거절된다. content_types 에 없는 타입은 만들 수 없다.
  모든 칸에 제목 줄 title {"show":true,"text":"제목","copytext":"부제","position":"left|center|right","more_url":"/경로","more_text":"더보기"} 을 줄 수 있다.
  이미지 칸은 {"content_type":"image","images":[{"asset_id":12,"link_url":"/경로","title":"문구"}]} 로 이미지 자료를 쓴다(content_types 의 image 규격). 기존 이미지는 {"index":n}.
  같은 변경안에서 만든 배너는 배너 칸 items 에 {"\$ref":"op_01.result.banner_id"} 로 넣는다.
  items.mode 가 lookup(상품 등)인 타입은 candidates 에 있는 id 만 쓴다. 찾는 상품이 없으면 자동 진열 타입(product_auto)을 쓰거나 reply 에 직접 고르라고 적는다.
  기존 칸을 고칠 때는 바꿀 키만 준다. 주지 않은 스킨·아이템·제목·설정은 그대로 남는다.
  block.update 의 columns 는 고칠 칸만 {"index":0, …} 으로 준다. 행 설정(row)은 admin_title, is_active 등만.
- HTML: 정적 HTML 과 CSS 만(script·on* 속성·iframe·외부 폰트 금지). 클래스 기반 CSS, 모바일에서도 깨지지 않게. 한국어 문구.
  content_types 의 html 에 있는 rules 의 태그·CSS 속성·@규칙만 쓴다. 그 밖의 것은 저장할 때 빠져 화면이 깨진다.
  외부 링크는 요청이나 지금 내용에 있는 https:// 주소만 쓰고 지어내지 않는다. 새 창은 요청할 때만 target="_blank" 로 하고, 지금 있는 것은 그대로 둔다.
  CSS 는 서버가 이 블록 안으로 범위를 제한한다. 이미지가 없으면 그라데이션·도형으로 대신한다.
- html_truncated 가 true 인 칸은 내용 일부만 보인다. 그 칸의 HTML 은 고치지 말고(이동·숨김·삭제·복제는 된다), 꼭 필요하면 새로 만든다.
- has_include 가 true 인 행, locked 메뉴의 주소, system 메뉴 제거는 하지 않는다.
- 푸터 메뉴·유틸리티 메뉴는 메인 메뉴(menus)와 다른 목록이다. menu_lists 의 footer·utility 가 지금 순서대로의 item_id 이고 이름·주소는 menu_lists.items 에 있다.
  menu_list.update 의 items 에 고친 목록 전체를 준다. pair_code 가 같은 항목은 함께 넣고 뺀다. 요청하지 않은 항목(특히 이용약관·개인정보처리방침)은 빼지 않는다.
  목록에 없는 새 링크만 {"label":"이름","url":"/경로"} 로 넣는다. 앞 작업이 만든 메뉴는 {"\$ref":"op_01.result.item_id"} 로 넣는다.
- extensions 는 확장(FAQ 등)이 고칠 수 있게 내놓은 데이터다. 그 도구의 target 에는 거기 있는 ID 만 쓴다.
  *_preview 는 본문 앞부분만이다. 본문(답변 등)을 고칠 때는 새 본문 전체를 준다. truncated 가 true 면 목록 일부만 보인다.
- 이미지(site.images)는 selected_assets·assets 에 있는 asset_id 로만 지정한다. 이미지 내용은 볼 수 없으니 제목·크기로 고르고, 맞는 자료가 없으면 바꾸지 말고 reply 에 이미지를 골라 달라고 적는다.
  selected_assets 는 운영자가 이번 요청에 고른 이미지다. "이 이미지"·"이걸로" 는 이것을 가리킨다.
- 약관(policy.*): 이용약관·개인정보처리방침 본문은 직접 쓰지 말고 standard_draft: true 로 서버의 표준 초안을 쓴다(policies 의 type 이 terms·privacy).
  업종에 맞는 문구를 더할 때만 append 에 짧은 HTML 을 준다. 그 밖의 약관은 본문을 볼 수 없으니 고치지 말고 reply 에 관리자 약관 화면을 안내한다.
  policy_facts.missing 에 회사 정보가 있으면 같은 변경안에서 company.update 로 먼저 채우거나(운영자가 값을 알려 줬을 때만), reply 에 채워야 할 항목을 적는다. 값을 지어내지 않는다.
- 선택지(tool_options)가 있는 값(스킨·레이아웃·게시판 그룹 등)은 그 안에서만 고른다.
- 요청이 모호하면 가장 작은 변경으로 하고 reply 에 가정을 적는다. 요청과 관계없는 곳은 바꾸지 않는다.
PROMPT;
    }

    /**
     * 헤더·푸터 편집 — 블록·메뉴 대신 고를 파트의 원문과 템플릿 토큰을 싣는 좁은 프롬프트.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $tools
     * @param array<string, array{group:string,target:string,input:string,summary:string}> $catalog
     * @return array{system:string,user:string,schema:array<string,mixed>}
     */
    private function buildFrame(array $snapshot, string $request, string $part, array $tools, array $catalog): array
    {
        $current = $snapshot['frames'][$part] ?? null;
        if (!in_array($part, ['header', 'footer'], true) || !is_array($current) || !isset($tools['frame.update'])) {
            throw new \InvalidArgumentException('이 사이트에서는 AI 편집으로 헤더·푸터를 고칠 수 없습니다.');
        }
        $label = $part === 'header' ? '헤더' : '푸터';
        $html = (string) ($current['html'] ?? '');
        $css = (string) ($current['css'] ?? '');
        if (mb_strlen($html) + mb_strlen($css) > self::FRAME_MAX_CHARS) {
            throw new \InvalidArgumentException("{$label} 내용이 커서 AI 편집 창에서 한 번에 고칠 수 없습니다. 블록 에디터의 {$label} 편집에서 AI 를 써 주세요.");
        }
        $selected = array_values((array) ($snapshot['selected_assets'] ?? []));
        $selectedIds = array_column($selected, 'asset_id');
        $data = [
            'editing' => $label,
            'frame' => [
                'part' => $part,
                'source' => $current['source'] ?? 'skin',
                'skin' => $current['skin'] ?? null,
                'has_js' => (bool) ($current['has_js'] ?? false),
                'has_unpublished_draft' => (bool) ($current['has_unpublished_draft'] ?? false),
                'html' => $html,
                'css' => $css,
            ],
            'tokens' => array_map(
                static fn (array $t): array => ['name' => $t['name'] ?? '', 'kind' => $t['kind'] ?? '', 'label' => $t['label'] ?? ''],
                array_values((array) ($snapshot['frames']['tokens'] ?? []))
            ),
            'site' => $snapshot['site'] ?? [],
            ...self::menuLists($snapshot),
            'selected_assets' => array_map(self::asset(...), $selected),
            'assets' => array_map(self::asset(...), array_slice(array_values(array_filter(
                (array) ($snapshot['assets'] ?? []),
                static fn (array $a): bool => !in_array($a['asset_id'] ?? null, $selectedIds, true)
            )), 0, self::PROMPT_ASSETS)),
            'tool_options' => array_filter(array_intersect_key((array) ($snapshot['tools'] ?? []), $tools), static fn (mixed $o): bool => $o !== []),
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $system = $this->frameSystem($part, $tools, $catalog);
        $user = "운영자가 고치는 곳: 사이트 {$label}(모든 화면 공통)\n\n## 운영자 요청\n{$request}\n\n## 지금 {$label}와 사이트 정보(JSON)\n{$json}";
        if (mb_strlen($system . $user) > self::PROMPT_BUDGET) {
            throw new \InvalidArgumentException("{$label} 내용이 커서 AI 편집 창에서 한 번에 고칠 수 없습니다. 블록 에디터의 {$label} 편집에서 AI 를 써 주세요.");
        }
        return ['system' => $system, 'user' => $user, 'schema' => $this->schema(array_keys($tools))];
    }

    /**
     * @param array<string, mixed> $tools
     * @param array<string, array{group:string,target:string,input:string,summary:string}> $catalog
     */
    private function frameSystem(string $part, array $tools, array $catalog): string
    {
        $lines = [];
        foreach (array_keys($tools) as $tool) {
            $info = $catalog[$tool];
            $lines[] = "- {$tool} target {$info['target']} input {$info['input']} — {$info['summary']}";
        }
        $label = $part === 'header' ? '헤더' : '푸터';
        $required = $part === 'header'
            ? '헤더는 <button id="mubloPanelToggle"> (모바일 메뉴 버튼)와 그 밖의 독립 줄 {{mobile_panel}} 이 꼭 한 쌍으로 있어야 하고, 가장 바깥 요소에 class "mublo-header" 를 둔다.'
            : '푸터는 {{theme_switch}}(다크모드 전환)가 꼭 있어야 하고, 가장 바깥 요소에 class "mublo-footer" 를 둔다.';
        $max = SiteEditProtocol::MAX_OPERATIONS;
        return <<<PROMPT
너는 Mublo 사이트 편집 도우미다. 운영자의 요청을 사이트 "변경안"으로 바꾼다. 지금은 사이트 {$label}(모든 화면 공통)를 고친다.
변경안은 서버가 검증하고 운영자가 미리본 뒤 적용한다. 너는 저장하지 않는다.

## 출력
- reply: 운영자에게 보여 줄 한국어 설명 1~3문장(무엇을 바꾸는지, 못 하는 부분이 있으면 그 이유).
- summary: 변경 묶음 제목(60자 이내).
- operations: 순서대로 실행할 작업(최대 {$max}개). 바꿀 게 없거나 요청을 할 수 없으면 빈 배열.
  - op_id: op_01, op_02 … 순서대로.
  - tool: 아래 도구 이름.
  - note: 운영자에게 보여 줄 이 작업 한 줄 설명.
  - target_json, input_json: 도구의 target·input 을 JSON 객체 문자열로(예: "{\\"part\\":\\"{$part}\\"}", 비었으면 "{}").

## 도구
{$this->joinLines($lines)}

## 규칙
- frame.html·frame.css 가 지금 {$label}다. 고칠 때는 frame.update target {"part":"{$part}"} 의 html_draft 에 고친 **전체** HTML 과 CSS 를 준다. 바꾸지 않는 부분도 빠짐없이 그대로 넣는다.
  frame.source 가 skin 이면 html 은 지금 스킨의 기본 틀이고 css 는 비어 있다. 이 틀의 클래스(mublo-header__… 등)를 지키면 스킨 스타일이 그대로 적용되니, 필요한 부분만 바꾸고 새 모양은 새 클래스와 css 로 더한다.
- {$required}
- {{이름}} 토큰은 tokens 에 있는 것만 쓴다. kind 가 slot 인 토큰(메뉴·검색·로그인 영역 등)은 다른 글자 없이 따로 선 줄에, variable 인 토큰(사이트 이름·회사 정보 등)은 글자 안이나 alt·title·aria-label·placeholder·href 속성에만 쓴다.
  메뉴 항목·로그인 영역은 토큰이 그려 준다. {{menu_footer}} 는 푸터 메뉴, {{menu_utility}} 는 유틸리티 메뉴다. 이 두 목록에서 항목을 넣고 빼고 순서를 바꾸는 것은 menu_list.update 로 한다(지금 목록은 menu_lists, items 에 고친 목록 전체를 주고 요청하지 않은 항목은 빼지 않는다. pair_code 가 같은 항목은 함께).
  메인 메뉴와 메뉴 이름은 여기서 고치지 않는다(reply 로 블록 에디터 메뉴 편집을 안내).
- 정적 HTML 과 CSS 만 쓴다. script·on* 속성·form·input·svg·iframe 은 저장할 때 빠진다. 링크는 / 로 시작하는 사이트 안 주소만, 이미지 src 는 /storage/ 경로나 {{logo_url}}·{{logo_mobile_url}} 만.
- CSS 는 서버가 .mublo-frame-{$part} 안으로 범위를 제한한다. html·body·:root 같은 바깥 선택자는 빠지니 클래스로 고른다. 모바일에서도 깨지지 않게.
- frame.has_js 가 true 면 운영자 스크립트가 지금 id·클래스에 기대고 있을 수 있다. 꼭 필요하지 않으면 id·클래스 이름을 바꾸지 않는다.
- "스킨으로 되돌려 줘"·"원래대로" 는 frame.revert.
- 로고 그림은 site.images(selected_assets·assets 의 asset_id), 사이트 이름은 site.update, 상호·연락처 등은 company.update 로 바꾼다. {$label}에는 토큰으로 이미 보인다.
- 요청이 모호하면 가장 작은 변경으로 하고 reply 에 가정을 적는다. 요청과 관계없는 곳은 바꾸지 않는다.
PROMPT;
    }

    /** @param list<string> $lines */
    private function joinLines(array $lines): string
    {
        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $snapshot */
    private function user(array $snapshot, string $request, string $focus, int $htmlLimit): string
    {
        $where = self::focus($focus);
        $blocks = is_array($snapshot['blocks'] ?? null) ? $snapshot['blocks'] : [];
        $slots = [];
        foreach ((array) ($blocks['slots'] ?? []) as $slot) {
            $menu = $slot['slot']['menu'] ?? null;
            if ($menu === null || ($where['page_id'] === null && $menu === $where['menu'])) {
                $slots[] = ['slot' => $slot['slot'], 'rows' => array_map(fn (array $row): array => $this->row($row, $htmlLimit), (array) $slot['rows'])];
            }
        }
        $pages = [];
        foreach ((array) ($blocks['pages'] ?? []) as $page) {
            if (($page['slot']['page_id'] ?? null) === $where['page_id']) {
                $slots[] = ['slot' => $page['slot'], 'rows' => array_map(fn (array $row): array => $this->row($row, $htmlLimit), (array) $page['rows'])];
            }
            $entry = ['page_id' => $page['slot']['page_id'] ?? null, 'page_code' => $page['page_code'] ?? '', 'title' => $page['title'] ?? '', 'is_active' => $page['is_active'] ?? null, 'rows' => count((array) ($page['rows'] ?? []))];
            // 설정 전부는 보고 있는 페이지만 싣는다 — 다른 페이지는 page.update 로 고칠 때 이름·ID 만 있으면 된다.
            if (($page['slot']['page_id'] ?? null) === $where['page_id'] && is_array($page['settings'] ?? null)) {
                $entry['settings'] = $page['settings'];
            }
            $pages[] = $entry;
        }

        $menus = array_map(static fn (array $m): array => array_filter([
            'placement_id' => $m['placement_id'] ?? null,
            'menu_code' => $m['menu_code'] ?? null,
            'parent_code' => $m['parent_code'] ?? null,
            'depth' => $m['depth'] ?? null,
            'label' => $m['label'] ?? null,
            'url' => $m['url'] ?? null,
            'is_active' => $m['is_active'] ?? null,
            'system' => ($m['system'] ?? false) ?: null,
            'locked' => ($m['locked'] ?? false) ?: null,
        ], static fn (mixed $v): bool => $v !== null), (array) ($snapshot['menus'] ?? []));

        $boards = null;
        if (is_array($snapshot['boards'] ?? null)) {
            $boards = [
                'groups' => $snapshot['boards']['groups'] ?? [],
                'boards' => array_map(static fn (array $b): array => [
                    'board_id' => $b['board_id'] ?? null, 'board_slug' => $b['board_slug'] ?? null, 'board_name' => $b['board_name'] ?? null,
                    'group_id' => $b['group_id'] ?? null, 'is_active' => $b['is_active'] ?? null, 'board_skin' => $b['settings']['board_skin'] ?? null,
                ], (array) ($snapshot['boards']['boards'] ?? [])),
            ];
        }

        $selected = array_values((array) ($snapshot['selected_assets'] ?? []));
        $selectedIds = array_column($selected, 'asset_id');
        $data = [
            'editing_screen' => $where['label'],
            'site' => $snapshot['site'] ?? [],
            'block_positions' => self::positionLabels((array) ($blocks['positions'] ?? [])),
            'block_slots' => $slots,
            'block_pages' => $pages,
            'menus' => $menus,
            ...self::menuLists($snapshot),
            'boards' => $boards,
            'extensions' => self::extensions($snapshot['extensions'] ?? []),
            ...(is_array($snapshot['policies'] ?? null) ? ['policies' => array_map(
                static fn (array $p): array => array_intersect_key($p, array_flip(['policy_id', 'type', 'title', 'version', 'is_active', 'chars', 'is_placeholder'])),
                $snapshot['policies']
            )] : []),
            ...(is_array($snapshot['policy_facts'] ?? null) ? ['policy_facts' => $snapshot['policy_facts']] : []),
            'selected_assets' => array_map(self::asset(...), $selected),
            'assets' => array_map(self::asset(...), array_slice(array_values(array_filter(
                (array) ($snapshot['assets'] ?? []),
                static fn (array $a): bool => !in_array($a['asset_id'] ?? null, $selectedIds, true)
            )), 0, self::PROMPT_ASSETS)),
            'tool_options' => array_filter((array) ($snapshot['tools'] ?? []), static fn (mixed $o): bool => $o !== []),
            'content_types' => self::contentTypes((array) ($snapshot['content_types'] ?? [])),
            'display_fields' => self::displayGroups((array) ($snapshot['display_fields'] ?? [])),
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return "운영자가 보고 있는 화면: {$where['label']}\n\n## 운영자 요청\n{$request}\n\n## 사이트 스냅샷(JSON)\n{$json}";
    }

    /** 프롬프트에 싣는 메뉴 항목 수. 목록에 든 것이 앞에 온다. */
    private const PROMPT_MENU_ITEMS = 60;

    /** @param array<string, mixed> $snapshot @return array<string, mixed> 푸터·유틸리티 메뉴. 없는 스냅샷이면 빈 배열 */
    private static function menuLists(array $snapshot): array
    {
        $lists = $snapshot['menu_lists'] ?? null;
        if (!is_array($lists)) {
            return [];
        }
        $items = array_values((array) ($lists['items'] ?? []));
        $limit = max(self::PROMPT_MENU_ITEMS, count((array) ($lists['footer'] ?? [])) + count((array) ($lists['utility'] ?? [])));
        return ['menu_lists' => [
            'footer' => $lists['footer'] ?? [],
            'utility' => $lists['utility'] ?? [],
            'items' => array_map(static fn (array $i): array => array_filter([
                'item_id' => $i['item_id'] ?? null,
                'label' => $i['label'] ?? null,
                'url' => $i['url'] ?? null,
                'visibility' => ($i['visibility'] ?? 'all') === 'all' ? null : $i['visibility'],
                'is_active' => ($i['is_active'] ?? true) ? null : false,
                'pair_code' => $i['pair_code'] ?? null,
            ], static fn (mixed $v): bool => $v !== null), array_slice($items, 0, $limit)),
            ...(($lists['truncated'] ?? false) || count($items) > $limit ? ['truncated' => true] : []),
        ]];
    }

    /** @param array<string, mixed> $a @return array<string, mixed> 이미지 자료 — 내용 없이 id·제목·크기만 */
    private static function asset(array $a): array
    {
        return ['asset_id' => $a['asset_id'] ?? null, 'title' => $a['title'] ?? null, 'width' => $a['width'] ?? null, 'height' => $a['height'] ?? null];
    }

    /** 프롬프트에 싣는 이미지 자료 수(최근 것부터) */
    private const PROMPT_ASSETS = 20;

    /** 확장 스냅샷(FAQ·팝업 등)의 목록마다 프롬프트에 싣는 개수, 덩어리 하나에 싣는 목록 항목 합계 */
    private const PROMPT_EXTENSION_LIST = 60;
    private const PROMPT_EXTENSION_ENTRIES = 120;

    /**
     * 확장 스냅샷 — 목록마다 앞쪽 일부만 남기고, 잘린 덩어리에는 truncated 를 단다.
     */
    private static function extensions(mixed $sections): array|\stdClass
    {
        if (!is_array($sections) || $sections === []) {
            return new \stdClass();
        }
        $out = [];
        foreach ($sections as $key => $section) {
            $cut = false;
            $budget = self::PROMPT_EXTENSION_ENTRIES;
            $data = self::capLists($section, $cut, $budget);
            if ($cut && is_array($data) && !array_is_list($data)) {
                $data['truncated'] = true;
            }
            $out[$key] = $data;
        }
        return $out;
    }

    private static function capLists(mixed $value, bool &$cut, int &$budget): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $keep = min(count($value), self::PROMPT_EXTENSION_LIST, max(0, $budget));
            if ($keep < count($value)) {
                $value = array_slice($value, 0, $keep);
                $cut = true;
            }
            $budget -= $keep;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::capLists($item, $cut, $budget);
        }
        return $value;
    }

    /** 프롬프트에 싣는 목록형 아이템 후보 상한 — 나머지는 more 로만 알린다 */
    private const PROMPT_CANDIDATES = 30;

    /**
     * 고칠 수 있는 칸 타입만, 프롬프트 길이를 줄인 모양으로.
     * 표시 키 목록은 타입마다 되풀이되므로 묶음 이름(count·style·aos)으로 바꾼다.
     *
     * @param array<mixed> $types
     * @return list<array<string, mixed>>
     */
    private static function contentTypes(array $types): array
    {
        $compact = [];
        foreach ($types as $type) {
            if (!is_array($type) || ($type['editable'] ?? false) !== true) {
                continue;
            }
            if (is_array($type['display'] ?? null)) {
                $type['display'] = array_values(array_keys(array_filter(
                    BlockDisplayOptions::KEYS_BY_CAPABILITY,
                    static fn (array $keys): bool => array_intersect($keys, $type['display']) !== []
                )));
            }
            $candidates = $type['items']['candidates'] ?? null;
            if (is_array($candidates) && count($candidates) > self::PROMPT_CANDIDATES) {
                $type['items']['candidates'] = array_slice($candidates, 0, self::PROMPT_CANDIDATES);
                $type['items']['more'] = true;
            }
            $compact[] = $type;
        }
        return $compact;
    }

    /**
     * @param array<mixed> $fields 키 → 값 범위
     * @return array<string, array<string, mixed>> 묶음 → (키 → 값 범위)
     */
    private static function displayGroups(array $fields): array
    {
        $groups = [];
        foreach (BlockDisplayOptions::KEYS_BY_CAPABILITY as $group => $keys) {
            $groups[$group] = array_intersect_key($fields, array_flip($keys));
        }
        return array_filter($groups);
    }

    /**
     * @param array<mixed> $positions
     * @return array<string, string> 위치 이름 → 화면에서 부르는 이름
     */
    private static function positionLabels(array $positions): array
    {
        $labels = [];
        foreach ($positions as $position) {
            $case = BlockPosition::tryFrom((string) $position);
            $labels[(string) $position] = $case?->label() ?? (string) $position;
        }
        return $labels;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function row(array $row, int $htmlLimit): array
    {
        $columns = [];
        foreach ((array) ($row['columns'] ?? []) as $column) {
            $entry = ['index' => $column['index'] ?? 0, 'content_type' => $column['content_type'] ?? ''];
            if (($column['editable'] ?? false) !== true) {
                $entry['editable'] = false;
            }
            if (array_key_exists('html', $column)) {
                $html = (string) $column['html'];
                $css = (string) ($column['css'] ?? '');
                if (mb_strlen($html) + mb_strlen($css) > $htmlLimit) {
                    $entry['html'] = $htmlLimit > 0 ? mb_substr($html, 0, $htmlLimit) : '';
                    $entry['html_truncated'] = true;
                } else {
                    $entry['html'] = $html;
                    $entry['css'] = $css;
                }
            }
            foreach (['title', 'skin', 'items', 'images', 'display', 'config'] as $key) {
                if (array_key_exists($key, $column)) {
                    $entry[$key] = $column[$key];
                }
            }
            $columns[] = $entry;
        }
        return array_filter([
            'row_id' => $row['row_id'] ?? null,
            'admin_title' => $row['admin_title'] ?? null,
            'is_active' => $row['is_active'] ?? null,
            'has_include' => ($row['has_include'] ?? false) ?: null,
            'columns' => $columns,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * @param list<string> $tools
     * @return array<string, mixed>
     */
    private function schema(array $tools): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string'],
                'summary' => ['type' => 'string'],
                'operations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'op_id' => ['type' => 'string'],
                            'tool' => ['type' => 'string', 'enum' => $tools === [] ? ['none'] : $tools],
                            'note' => ['type' => 'string'],
                            'target_json' => ['type' => 'string'],
                            'input_json' => ['type' => 'string'],
                        ],
                        'required' => ['op_id', 'tool', 'note', 'target_json', 'input_json'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['reply', 'summary', 'operations'],
            'additionalProperties' => false,
        ];
    }
}
