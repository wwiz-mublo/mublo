# 사이트 편집 프로토콜 (v1)

외부 편집 앱(데스크톱 앱 등)이 Mublo 사이트의 블록·메뉴·사이트 설정·스킨·게시판을 고치는 HTTP 계약이다.
앱은 사이트 상태를 읽고, **변경안**(JSON)을 보내 검증받고, 미리 본 뒤 적용한다. 적용한 묶음은 통째로 되돌릴 수 있다.

- AI 는 앱 쪽에서 부른다. 서버는 변경안을 검증·적용만 하고 AI 를 부르지 않는다.
- 앱 만드는 순서와 인증 구현은 [외부 편집 앱 만들기](../dev-guide/site-editor-client.md)를 본다.
- 이 문서의 주소·필드·오류 코드는 `protocol_version` 1 안에서 유지한다. 깨는 변경은 버전을 올린다.

## 흐름

```
GET  capabilities ─┐
GET  snapshot      ├─ 읽기 (site_editor.read)
GET  content-items │   (상품처럼 스냅샷에 다 싣지 못하는 아이템 검색)
GET  assets       ─┘   (로고·아이콘으로 쓸 이미지 자료)
                   │
POST assets ──→ asset_id   (이미지 올리기)        (site_editor.plan)
POST plans/validate ──→ change_set_id            (site_editor.plan)
POST change-sets/{id}/preview ──→ preview_url    (site_editor.plan)
     브라우저로 preview_url 열어 확인
POST change-sets/{id}/apply                      (site_editor.apply)
POST change-sets/{id}/restore   (필요하면)        (site_editor.apply)
```

묶음 상태: `validated` → `previewed` → `applied` → `restored`. 적용은 미리본 묶음만 된다.

## 주소

모두 사이트 도메인 아래 `/api/v1/site-editor/` 다. `{id}` 는 소문자 UUID.

| 메서드 | 경로 | 범위 | 하는 일 |
|---|---|---|---|
| GET | `capabilities` | read | 프로토콜 버전·MUBLO 버전(`mublo_version`, 1.13.0 에는 없다)·내 권한 범위·쓸 수 있는 도구와 선택지 |
| GET | `snapshot` | read | 사이트 현재 상태 전체(변경안 작성 재료) |
| GET | `content-items?type=product&q=검색어&limit=20` | read | 블록 칸 아이템 검색(`items.mode` 가 `lookup` 이거나 `items.more` 가 참인 타입). `limit` 1~50, 응답 `{content_type, query, items[{id, label}]}`. 아이템을 고르지 않는 타입은 422 `OPERATION_INVALID` |
| GET | `assets?limit=50` | read | 이미지 자료 목록(최근 것부터, 1~200). 응답 `{assets[{asset_id, title, name, mime_type, width, height, size, created_at}]}` |
| POST | `assets?name=logo.png` | plan | 본문 = 이미지 파일 바이트 그대로(multipart 아님). jpg·jpeg·png·gif·webp, 20MB 이하, 실제 형식이 확장자와 맞아야 한다. 응답 `{asset: {asset_id, …, duplicate}}` — 같은 파일은 다시 만들지 않고 있던 자료를 준다(`duplicate: true`). 맞지 않으면 422 `OPERATION_INVALID` |
| GET | `change-sets?limit=20` | read | 최근 묶음 목록(1~100) |
| GET | `change-sets/{id}` | read | 묶음 하나 — operation·결과 포함 |
| POST | `plans/validate` | plan | 본문 = 변경안. 묶음을 만든다 |
| POST | `change-sets/{id}/preview` | plan | 롤백되는 시험 적용 → 미리보기 토큰 |
| POST | `change-sets/{id}/apply` | apply | 적용 |
| POST | `change-sets/{id}/restore` | apply | 묶음 전체를 적용 전으로 |

쿠키·세션·CSRF 토큰을 쓰지 않는다. 인증은 사이트가 켠 인증 어댑터가 요청마다 한다(헤더 형식은 어댑터가 정한다).
모든 응답은 `Cache-Control: no-store` 다.

## 응답 형식

```json
{"result": "success", "success": true, "message": "", "data": { ... }}
{"result": "error", "success": false, "message": "사람이 읽는 설명", "data": {"error_code": "RESOURCE_REVISION_CONFLICT", "resource_id": "block_row:12"}}
```

`resource_id` 는 특정 자원 때문에 거절됐을 때만 온다. 앱은 `error_code` 로 분기하고 `message` 는 사용자에게 보여 준다.

## 변경안

```json
{
  "schema_version": 1,
  "summary": "메인에 신상품 소개 추가, 커뮤니티 메뉴 이름 변경",
  "observed_site_revision": 1234,
  "operations": [
    {"op_id": "op_01", "tool": "menu.add", "target": {"parent": null}, "input": {"label": "이벤트"}},
    {"op_id": "op_02", "tool": "block.add", "target": {"slot": {"position": "index"}},
     "input": {"columns": [{"content_type": "html", "html_draft": {"request": "신상품 소개", "html": "<section>…</section>", "css": ""}}]}}
  ]
}
```

- 최상위 키는 이 넷뿐이다. `summary` 500자 이하, `operations` 1~20개.
- `op_id` 는 `op_01` 형식, 변경안 안에서 겹치지 않는다. 적용 순서는 배열 순서다.
- 앞 operation 결과는 `{"$ref": "op_01.result.group_id"}` 로 가리킨다(새로 만든 그룹 ID 를 게시판 target 에 넣을 때, 새 페이지 ID 를 블록 자리 `{"page_id": {"$ref": "op_01.result.page_id"}}` 에 넣을 때 등).
- `observed_site_revision` 은 앱이 읽은 스냅샷의 `site_revision` 을 적는 기록용이다. 충돌 판정은 서버가 미리보기 때 잡은 자원별 revision 으로 한다.
- 같은 변경안을 다시 보내면 적용 전 묶음을 다시 쓴다(`reused: true`).

### 도구

`capabilities.tools[]` 가 실제 쓸 수 있는 목록이다. Board 가 꺼진 사이트에는 게시판 도구가 없고, FAQ·팝업·배너 도구는 그 플러그인이 켜진 사이트에만 있다.
각 항목의 `group`·`target`·`input`·`summary` 가 도구 설명이다. 아래 표에 없는 확장 도구도 같은 모양으로 실린다.
각 도구의 `options` 는 고를 수 있는 값(스킨·레이아웃·게시판 그룹 등)이고, 거기 없는 값은 거절된다.

| 도구 | target | input |
|---|---|---|
| `block.add` | `{slot}` | `{row?, columns: [칸 1~4], place?}` |
| `block.update` | `{row}` | `{row?, columns?: [{index, ...}]}` |
| `block.move` | `{row}` | `{slot?, place?}` — 같은 메뉴 범위 안에서 |
| `block.toggle` | `{row}` | `{active}` |
| `block.remove` | `{row}` | `{}` |
| `block.duplicate` | `{row}` | `{slot?, place?}` — 없으면 바로 뒤 |
| `page.add` | `{}` | `{page_code, page_title, page_description?, seo_title?, seo_description?, seo_keywords?, layout_type?, use_fullpage?, custom_width?, sidebar_left_width?, sidebar_left_mobile?, sidebar_right_width?, sidebar_right_mobile?, use_header?, use_footer?, allow_level?, is_active?, menu?: {parent: 배치ID\|null, place?}}` — 블록 페이지(`/p/page_code`)를 만든다. 결과는 `{page_id, page_code, url, menu?}` |
| `page.update` | `{page: 페이지ID}` | page.add 설정 중 고칠 것(`page_code`·`menu` 제외) |
| `menu.add` | `{parent: 배치ID\|null}` | `{label, url?, target?, visibility?, min_level?, show_on_pc?, show_on_mobile?, is_active?, icon?, place?}` |
| `menu.update` | `{menu: 배치ID}` | menu.add 필드(place 제외) |
| `menu.move` | `{menu: 배치ID}` | `{parent?, place?}` |
| `menu.remove` | `{menu: 배치ID}` | `{}` — 트리에서만 빠지고 메뉴 항목은 남는다 |
| `menu_list.update` | `{list: "footer"\|"utility"}` | `{items: [메뉴 항목 ID \| {label, url, target?, visibility?}]}` — 푸터·유틸리티 메뉴 목록 전체(50개까지)를 바꾼다. 빠뜨린 항목은 그 목록에서만 빠진다. 객체는 새 메뉴 항목을 만들어 넣는다. `menu.add` 결과의 `item_id` 도 쓸 수 있다. 짝 메뉴(`pair_code`)가 빠졌으면 함께 넣고 `warnings` 로 알린다. 결과는 `{list, item_ids}` |
| `site.update` | `{}` | `{site_title?, site_subtitle?, primary_color?, layout_type?, layout_left_width?, layout_right_width?, sidebar_left_mobile?, sidebar_right_mobile?, layout_max_width?, content_max_width?, use_main_layout?, front_theme_default?}` |
| `company.update` | `{}` | `{name?, owner?, tel?, fax?, email?, business_number?, tongsin_number?, zipcode?, address?, address_detail?, privacy_officer?, privacy_email?, cs_tel?, cs_time?}` — 태그 없는 글만, 빈 문자열은 지운다. 줄바꿈은 `cs_time` 만 |
| `seo.update` | `{}` | `{meta_title?, meta_description?, meta_keywords?, sns_channels?}` — 검색 결과·공유 미리보기 정보. 태그·줄바꿈 없는 글(제목 100자, 설명·키워드 300자). `sns_channels` 는 `[{type, url}]` 목록 전체를 바꾸고(최대 20개, 빈 목록은 모두 지움), `type` 은 `tool_options`, `url` 은 http(s) 주소만. 분석·추적 코드, 스크립트, 소유 확인 코드, robots.txt 는 다루지 않는다 |
| `site.images` | `{}` | `{logo_pc?, logo_mobile?, favicon?, app_icon?, og_image?}` — 값은 `{"asset_id": 자료ID}`(`assets` 의 이미지) 또는 `null`(비움). 아래 [사이트 이미지](#사이트-이미지) |
| `theme.apply` | `{}` | `{frame?, index?, member?, auth?, mypage?, policy?, search?}` |
| `frame.update` | `{part: "header"\|"footer"}` | `{html_draft: {request, html, css}}` — 헤더·푸터 전체를 바꾸고 바로 게시한다. 아래 [헤더·푸터](#헤더푸터) |
| `frame.revert` | `{part: "header"\|"footer"}` | `{}` — 파일 스킨으로 되돌린다. 편집 내용은 관리자 편집기에 초안으로 남는다 |
| `policy.update` | `{policy: 정책ID}` | `{standard_draft?: true, content?: HTML, append?: HTML, title?, version?, is_active?}` — 약관 본문을 고친다. 아래 [약관](#약관) |
| `policy.add` | `{}` | `{type: "terms"\|"privacy", standard_draft: true \| content: HTML, append?, title?, version?, is_active?}` — 그 종류의 정책이 없을 때만(보관한 것 포함). 결과는 `{policy_id, slug, url, version}` |
| `board_group.add` | `{}` | `{group_slug, group_name}` |
| `board.add` | `{group: 그룹ID}` | `{board_slug, board_name, 설정?}` |
| `board.update` | `{board: 게시판ID}` | `{board_name?, board_description?, group_id?, list_level?, read_level?, write_level?, …, board_skin?, per_page?, use_comment?, is_active?}` |
| `faq_category.add` | `{}` | `{category_name, sort_order?, is_active?}` — FAQ 분류. 결과는 `{category_id, category_slug}`. 주소용 slug 는 서버가 정하고 바꾸지 않는다 |
| `faq_category.update` | `{category: 분류ID}` | `{category_name?, sort_order?, is_active?}` |
| `faq.add` | `{category: 분류ID}` | `{question, answer, sort_order?, is_active?}` — 결과는 `{faq_id}`. `answer` 는 태그 없는 글(빈 줄은 문단, 줄바꿈은 `<br>`) 또는 HTML. HTML 은 회원 글과 같은 정화를 거치고 iframe·이 사이트 밖 이미지도 빠지며, 뺀 것은 `warnings` 로 알린다 |
| `faq.update` | `{faq: 항목ID}` | `{question?, answer?, category_id?, sort_order?, is_active?}` — `answer` 는 새 답변 전체 |
| `popup.add` | `{}` | `{title, content, link_url?, link_target?, position?, width?, height?, display_device?, start_date?, end_date?, hide_duration?, sort_order?, is_active?}` — 메인 화면(`/`) 팝업. 결과는 `{popup_id}`. `content` 는 `faq.add` 의 `answer` 와 같은 규칙으로 정화한다. `link_url` 은 관리자 화면과 같은 규칙(http(s)·mailto·tel·`/` 경로, 스킴 없는 주소는 https), `position` 은 `center`·`top-left`·`top-right`·`bottom-left`·`bottom-right`, `display_device` 는 `all`·`pc`·`mo`, 날짜는 `YYYY-MM-DD` 또는 `null`(기한 없음), `width` 100~2000, `height` 0(자동)~2000, `hide_duration`(“안 보기” 시간) 0~8760. 빠진 값은 관리자 새 팝업과 같은 기본값 |
| `popup.update` | `{popup: 팝업ID}` | popup.add 값 중 고칠 것 — `content` 는 새 내용 전체 |
| `banner.add` | `{}` | `{title, asset_id, mobile_asset_id?, link_url?, link_target?, sort_order?, is_active?, start_date?, end_date?}` — 결과는 `{banner_id}`. 이미지는 `assets` 의 이미지로, 서버가 본문용 공개 사본(가로 1920px 이하)을 만든다. 모바일 이미지를 빼면 PC 이미지를 쓴다. 배너 블록에 보이려면 같은 변경안에서 그 칸 `items` 에 `{"$ref": "op_01.result.banner_id"}` 를 넣는다. 되돌리면 배너를 지운다 |
| `banner.update` | `{banner: 배너ID}` | `{title?, link_url?, link_target?, sort_order?, is_active?, start_date?, end_date?}` — 배너 이미지·패키지 확장 값(`extras`)은 바꾸지 않는다. 링크·날짜 규칙은 `popup.add` 와 같다 |

**블록 자리(slot)** — `{"position": "index"}`, `{"position": "left", "menu": "community"}`, `{"page_id": 12}`.
`menu` 가 `__index__` 이면 메인 화면 전용 자리다. `index`(메인 화면 본문)는 메뉴 범위가 없어 `menu` 를 주어도 버린다. 위치 이름은 `snapshot.blocks.positions` 에 있다.
`row.is_active` 를 주지 않은 새 행은 보이는 행으로 만든다.

**블록 페이지** — 관리자 **블록 페이지** 화면과 같은 값이다.

- `page_code` 는 영문 소문자·숫자·하이픈 2~50자이고 예약어(`admin`, `board`, `p` 등)와 이미 쓴(지운 페이지 포함) 코드는 거절한다. 만든 뒤에는 바꾸지 않는다.
- 글 값은 태그 없이 `page_title` 1~100자, `page_description` 500자(줄바꿈 가능), `seo_title` 200자, `seo_description` 300자, `seo_keywords` 255자. `null` 이나 빈 문자열은 지운다.
- `layout_type` 1~4(1단·2단 좌측·2단 우측·3단), `use_fullpage` 0~2(최대넓이·와이드·사용자 지정), `custom_width` 300~2400, 사이드바 너비 0~500, `allow_level` 0~255, 나머지는 true/false.
- 페이지를 만들면 코어가 적용 뒤에 메뉴 항목을 자동 등록한다(트리에는 놓지 않는다). `menu` 를 주면 그 항목을 지금 만들어 트리에 놓는다 — 미리보기에 보이고 묶음째 되돌아간다. 같은 페이지를 `menu.add` 로 따로 넣으면 메뉴 항목이 둘이 된다.
- 되돌리기는 만든 페이지를 그 안의 블록·메뉴와 함께 지운다. 그 뒤 다른 블록이 들어왔으면 거절한다. 페이지 삭제 도구는 없다.

**순서(place)** — `{"before": 행ID}`, `{"after": 행ID}`, `{"index": 0}`. 없으면 자리의 끝. 메뉴도 같다(배치ID 기준).

**블록 칸(columns)**

- HTML 칸: `{"content_type": "html", "html_draft": {"request": "무엇을 만들었는지", "html": "...", "css": "..."}, "width": 50}`.
  서버가 스크립트·위험 속성을 걸러 저장한다. 거르고 남은 게 의도와 다르면 `CONTENT_REJECTED` 다.
  쓸 수 있는 태그·CSS 속성·@규칙은 `snapshot.content_types` 에서 `html` 의 `rules` 에 있다. 링크는 `rules.links` 에 있는 것으로 시작하는 주소만 남는다(`links` 가 없는 버전은 `/` 만). 새 창 열기(`target`)는 `rules.link_targets` 에 있는 값만 남는다(없는 버전은 모두 지운다). 규칙 밖이라 버린 내용은 미리보기·적용 응답의 `warnings` 로 알린다.
- 이미지 칸: 이미지 목록 전체를 `images` 로 준다(1~10개, 이 순서대로).

  ```json
  {"content_type": "image", "images": [
     {"asset_id": 12, "mobile_asset_id": 13, "link_url": "/event", "link_target": "_blank", "title": "봄 세일", "desc": "3월 한 달"},
     {"index": 0, "link_url": "/new"}],
   "display": {"aos": "fade-up"}}
  ```

  새 이미지는 `assets` 의 `asset_id`(서버가 가로 1920px 이하 공개 사본을 만든다), 이미 있는 이미지는 `{"index": n}`(snapshot 의 칸 `images[].index`)이고, 함께 준 값만 바꾼다.
  `mobile_asset_id: null` 은 모바일 이미지를 빼고, `title`(100자)·`desc`(300자)는 태그 없는 글이다. 고치기에서 `images` 를 빼면 이미지는 그대로다.
  `skin`·`items`·`config` 는 쓰지 않는다. 이미지 게시기가 없는 사이트에서는 이미지 칸이 `editable: false` 다.
- 다른 콘텐츠 타입(게시판 최신글·메뉴 등):

  ```json
  {"content_type": "board", "skin": "basic", "items": ["notice"],
   "title": {"show": true, "text": "공지사항", "more_url": "/board/notice"},
   "display": {"pc_count": 5, "pc_style": "slide", "pc_cols": 4, "aos": "fade-up"},
   "width": 50}
  ```

  | 키 | 쓸 수 있는 값 |
  |---|---|
  | `skin` | 그 타입의 `skins` 중 하나. 새 칸에서 빼면 `basic`(없으면 첫 스킨) |
  | `items` | 그 타입의 `items.candidates` 의 `id`. 개수는 `items.min`~`items.max`. `items.mode` 가 `lookup`(상품 등)이거나 `items.more` 가 참이면 후보는 일부라, 그 밖의 아이템은 `content-items` 로 찾아 id 를 쓴다. 같은 변경안에서 앞 작업이 만든 것(새 배너 등)은 `{"$ref": "op_01.result.banner_id"}` |
  | `display` | 그 타입의 `display` 에 있는 키만. 값 범위는 `snapshot.display_fields` |
  | `config` | 그 타입에 `config` 규격이 있을 때만, 그 규격의 키만 |
  | `title` | 모든 칸(HTML 포함). `show`, `text`, `copytext`, `position`(left/center/right), `more_url`(`/` 로 시작하는 경로나 http(s) 주소), `more_text` |

  규격(`snapshot.content_types` 에서 `editable: true`)이 없는 타입은 넣을 수 없다. 규격에 없는 키·값, 이 사이트에 없는 아이템·스킨은 `CONTENT_REJECTED` 로 거절하고, 메시지에 쓸 수 있는 값을 적는다.
- `block.update` 는 `index` 로 고칠 칸을 고르고, 준 칸의 준 키만 바뀐다. 주지 않은 스킨·아이템·제목·설정은 그대로다.
  `content_type` 을 바꾸면 이전 타입의 스킨·아이템·설정은 버리고 제목 줄은 둔다.

### 사이트 이미지

`site.images` 는 비공개 자료함의 이미지(`assets`)를 용도에 맞게 바꿔 공개 사본을 만들고, 그 주소를 사이트 설정에 넣는다.
AI 는 이미지 내용을 보지 못하므로, 앱이 운영자에게 고르게 하거나 자료 제목·크기로 고른다.

| 키 | 용도 | 사본 |
|---|---|---|
| `logo_pc`, `logo_mobile` | 헤더 로고 | 가로 1200px 이하로 줄이고 투명도 유지. jpg 는 jpg, 그 밖은 png(webp 는 서버가 지원하면 webp). gif 는 움직임을 지키려고 그대로. 2MB 이하 |
| `favicon` | 브라우저 탭 아이콘 | 가운데 정사각형 64×64 png, 512KB 이하 |
| `app_icon` | 홈 화면 추가 아이콘 | 가운데 정사각형 192×192 png, 1MB 이하 |
| `og_image` | 공유 미리보기 이미지 | 가운데를 1.91:1 로 잘라 1200×630 jpg(작으면 키우지 않는다), 5MB 이하 |

- 비율이 달라 잘랐거나 원본이 작으면 `warnings` 에 적는다. 다시 인코딩하므로 사진 정보(EXIF 위치 등)는 지워진다.
- 사본은 `/storage/D{사이트}/site/ai/` 아래에 내용 해시 이름으로 미리보기 때 만들어지고, 되돌리거나 다른 이미지로 바꿔도 지우지 않는다. 이미지 칸·`banner.add` 도 같은 곳에 본문용(`content`) 사본을 두며, 관리자 화면에서 블록 이미지를 바꿔도 이 경로의 파일은 지우지 않는다.
- 결과 `results.{op_id}.images` 에 키별 새 주소(비운 키는 `null`)가 온다.
- 없는 자료는 `TARGET_NOT_FOUND`(`resource_id: asset:{id}`), 이미지가 아니거나 너무 크면 `OPERATION_INVALID`.
- 같은 묶음 안의 `seo.update` 와 함께 되돌린다(둘 다 `config:seo` 자원).

### 헤더·푸터

`frame.update` 는 관리자 **블록 에디터 → 헤더/푸터 편집**과 같은 저장소에 쓴다. 적용하면 초안과 게시본이 같은 내용이 되어, 편집기를 열면 그대로 보인다.

- 고칠 때는 `snapshot.frames.{part}.html`·`css` 를 받아 고친 **전체**를 보낸다(부분 패치는 없다). `source: "skin"` 이면 `html` 은 지금 프레임 스킨의 시드(편집 출발점)이고 `css` 는 비어 있다.
- 템플릿 토큰 `{{이름}}` 은 `snapshot.frames.tokens` 의 것만 쓴다. `kind: "slot"`(메뉴·로그인 영역 등 HTML 조각)은 따로 선 텍스트로, `kind: "variable"`(사이트 이름·회사 정보 등)은 텍스트나 `alt`·`title`·`aria-label`·`placeholder`·`href` 속성 안에서만. 이미지 `src` 는 `/storage/` 경로나 `{{logo_url}}`·`{{logo_mobile_url}}` 만.
- 헤더는 `<button id="mubloPanelToggle">` 와 `{{mobile_panel}}` 이 한 쌍으로, 푸터는 `{{theme_switch}}` 가 꼭 있어야 한다. 어기거나 없는 토큰을 쓰면 `CONTENT_REJECTED` 이고 메시지에 사유를 모두 적는다.
- 서버는 관리자 프레임 AI 와 같은 정화를 거친다. 스크립트·이벤트 속성·폼 요소는 빠지고, CSS 는 `.mublo-frame-{part}` 안으로 제한되어 범위 밖 선택자는 버린다(`warnings`). 반응형 검사 오류도 `warnings` 로 알린다.
- 스크립트는 다루지 않는다. 게시본에 운영자가 넣은 JS 가 있으면 그대로 두고 `warnings` 로 확인을 권한다(`snapshot.frames.{part}.has_js`).
- 운영자가 편집기에 저장만 하고 게시하지 않은 초안이 있으면(`has_unpublished_draft`) 적용할 때 그 초안이 새 내용으로 바뀐다. 미리보기 `warnings` 로 알리고, 묶음을 되돌리면 초안도 돌아온다.
- 패키지가 자체 프레임을 쓰는 화면(쇼핑몰 등 `theme_config.frame_overrides`)에서는 바뀐 헤더·푸터가 보이지 않을 수 있다 — `warnings` 로 알린다.
- 되돌리면 적용 전 행(초안 포함)과 게시 상태로 돌아간다. 적용 뒤 운영자가 편집기에서 **게시**했으면 거절하고, 초안만 저장했으면 그 초안은 남기고 되돌린다.
- 결과는 `{part, source: "override"|"skin"}`. 자원은 `frame:header`·`frame:footer` 다.

### 약관

`policy.*` 는 관리자 **약관/정책 관리**와 같은 저장 경로를 쓴다. 본문·제목이 바뀔 때마다 새 개정본이 생기고, 그 뒤 가입하는 회원은 새 개정본에 동의한다.

- **이용약관·개인정보처리방침은 `standard_draft: true` 를 쓴다.** 서버가 코어의 표준 문구에 회사 정보(치환 변수 `{#회사명}` 등)와 이 사이트에서 켜진 기능이 처리하는 항목(회원 가입 항목·게시판 등)을 채운다. AI 가 법률 문서를 새로 쓰지 않는다. 관리자 화면의 "표준 초안 불러오기"와 같은 결과다.
- 업종에 맞는 문구는 `append`(HTML, 10,000자 이하)로 본문 끝에 덧붙인다. `content` 는 본문 전체를 바꾼다(100,000자 이하). 둘 다 FAQ 답변과 같은 정화를 거친다. `standard_draft` 와 `content` 는 함께 쓸 수 없다. 그 밖의 약관(마케팅·위치정보·커스텀)은 표준 초안이 없다.
- 표준 초안에 회사 정보가 비어 있으면 그 자리에 `【입력 필요: …】` 가 들어가고 `warnings` 로 알린다. `snapshot.policy_facts.missing` 을 보고 같은 변경안에서 `company.update` 를 **먼저** 넣으면 초안이 그 값을 쓴다.
- `version` 을 주지 않으면 본문·제목이 바뀔 때 한 단계 올린다(1.0 → 1.1). 주면 지금 버전보다 높아야 한다.
- 언제나 "법률 자문이 아닌 초안" 경고가 붙고, 이용약관이면 시행 7일 전(불리한 변경은 30일 전) 공지 경고도 붙는다. 기존 회원 재동의나 공지 발송은 하지 않는다.
- 되돌리면 이전 제목·본문·버전으로 돌아가고 이 묶음이 만든 개정본은 지운다. `policy.add` 는 정책을 지운다. **그 사이 새 개정본에 회원 동의가 생겼으면 거절**한다(동의 기록은 지울 수 없다).
- 삭제·필수 동의·가입 화면 표시·주소(slug)는 도구에 없다. 자원은 `policy:{policy_id}` 다.

### 막혀 있는 것

- include 칸이 든 행(`has_include: true`)은 외부 앱이 고치거나 복제·이동·숨김·삭제할 수 없다.
- 시스템 메뉴(`system: true`)는 트리에서 뺄 수 없고, 확장이 관리하는 메뉴(`locked: true`)와 함께 이름·표시 여부만 바꾼다.
- `super_` 로 시작하는 스킨, 관리자 스킨, 헤더·푸터의 스크립트, 게시판·블록 페이지·FAQ·팝업·배너 삭제, 기존 배너의 이미지 변경, 페이지 주소 변경은 도구에 없다. FAQ·팝업·배너는 `is_active: false`(팝업·배너는 `end_date` 도) 로 끈다.
- 분석·추적 코드(GA·GTM 등), 사이트 소유 확인 코드, 사용자 스크립트, robots.txt 는 관리자 화면에서만 고친다.

## 스냅샷

`GET snapshot` 의 `data`:

| 키 | 내용 |
|---|---|
| `protocol_version`, `site_revision` | 변경안의 `observed_site_revision` 에 그대로 적는다 |
| `site.config`, `site.company`, `site.seo`, `site.theme` | `site.update`·`company.update`·`seo.update`·`theme.apply` 가 고치는 값만 |
| `site.images` | `{logo_pc, logo_mobile, favicon, app_icon, og_image}` — 지금 쓰는 이미지 주소, 없으면 `null` |
| `assets` | 이미지 자료 최근 50개(`GET assets` 와 같은 모양). `site.images` 의 `asset_id` 는 여기서 고른다 |
| `frames` | `{header, footer, tokens}`. 파트마다 `{source: "override"\|"skin", skin, html, css, has_js, has_unpublished_draft, chars}` — 게시본이 있으면 그 원문, 없으면 지금 프레임 스킨의 시드. 스크립트 본문은 싣지 않는다. `tokens[]` 는 `{name, kind: "variable"\|"slot", label, source}` |
| `policies[]` | `{policy_id, type, slug, title, version, is_active, is_required, show_in_register, chars, is_placeholder, standard_draft}` — 본문은 싣지 않는다. `is_placeholder` 는 사이트를 만들 때 넣은 기본 껍데기 그대로인지, `standard_draft` 는 표준 초안을 쓸 수 있는 종류인지 |
| `policy_facts` | `{missing: [{field, label}]}` — 표준 초안에 들어갈 회사 정보 중 비어 있는 것. `field` 는 `company.update` 의 키(`site_title` 은 `site.update`) |
| `blocks.positions` | 쓸 수 있는 위치 이름 |
| `blocks.slots[]` | `{slot, rows[]}` — 전역 자리는 비어 있어도, 메뉴 자리는 행이 있을 때만 |
| `blocks.pages[]` | 블록 페이지(`slot: {page_id}`, `page_code`, `title`, `url`, `is_active`, `settings` — page.update 로 고칠 수 있는 값)와 그 행 |
| `menus[]` | 메인 메뉴 트리 배치(`placement_id`, `menu_code`, `parent_code`, `depth`, `label`, `url`, `system`, `locked` …). 메뉴 도구의 `menu`·`parent` 에는 `placement_id` 를 쓴다 |
| `menu_lists` | `{footer: [item_id], utility: [item_id], items: [{item_id, menu_code, label, url, visibility, is_active, pair_code}], truncated}` — 푸터·유틸리티 메뉴의 지금 순서와 넣을 수 있는 메뉴 항목(목록에 든 것 먼저, 200개까지). 없으면 그 버전은 `menu_list.update` 를 지원하지 않는다 |
| `boards` | `{groups[], boards[]}` — 그룹(`group_id`, `group_slug`, `group_name`)과 게시판(`board_id`, `board_slug`, `group_id`, `article_count`, `settings` …). Board 가 없으면 `null` |
| `extensions` | 확장이 싣는 요약, 확장 이름 → 내용. 없으면 `{}`. FAQ: `faq.categories[]` `{category_id, category_name, category_slug, sort_order, is_active, items[{faq_id, question, answer_preview, sort_order, is_active}]}` — `answer_preview` 는 답변 앞 80자(태그 뺀 글)라 고칠 때는 새 답변 전체를 준다. 배너: `banner.banners[]` `{banner_id, title, is_active, start_date, end_date, link_url, link_target, sort_order, has_mobile_image}` — 배너 블록 칸 `items` 의 id 가 `banner_id` 다. 팝업: `popup.shown_on`(뜨는 화면), `popup.popups[]` `{popup_id, title, is_active, start_date, end_date, position, display_device, width, height, link_url, link_target, hide_duration, sort_order, has_image, content_preview}` |
| `tools` | 도구 → 선택지(capabilities 와 같다) |
| `content_types` | 블록 칸 타입. 고칠 수 있는 타입은 `{content_type, title, editable: true, skins?, items?: {mode, min, max, candidates[{id, label}], more?}, display?: [키], config?: {규격}, note?}` |
| `display_fields` | `display` 키별 값 범위(정수 범위·선택지) |

행: `row_id`, `revision`, `admin_title`, `is_active`, `sort_order`, `has_include`, `columns[]`.
칸은 칸 명세와 같은 키로 보인다: `{index, content_type, editable, title?, html?, css?, skin?, items?[{id, label?}], images?[{index, pc_image, mo_image?, link_url?, link_target?, title?, desc?}], display?, config?}`. `editable: false` 인 칸은 타입만 보인다.

## 미리보기

`preview` 응답:

```json
{"change_set_id": "…", "preview_token": "64자 hex", "preview_url": "/?_mublo_site_preview=…",
 "expires_at": "2026-12-24 10:30:00", "results": {"op_01": {...}}, "warnings": [], "resources": ["menu_tree", "block_order:screen:index"]}
```

- `preview_url` 을 사이트 주소에 붙여 브라우저로 연다. 운영 DB 는 바뀌지 않는다.
- 첫 요청에서 쿠키가 생겨 다른 페이지도 미리보기로 보이고, `?_mublo_site_preview=off` 로 끝난다.
- 토큰은 30분(`capabilities.preview.ttl_minutes`) 뒤, 또는 묶음을 적용하면 끝난다.
- 미리보기에서 새로 생길 행·게시판·FAQ·팝업의 ID 는 0 이하 임시값이다. 적용 결과의 ID 를 쓴다.
- FAQ 를 고친 묶음은 `/faq` 와 FAQ 블록에서 볼 수 있다.
- 배너를 고치거나 만든 묶음은 그 배너를 쓰는 배너 블록에서 보인다. 미리보기에서 새 배너의 ID 는 임시 값이 아니라 그 묶음의 배너 칸 `items` 가 가리키는 값이다(적용하면 새 ID 를 받는다).
- 로고·파비콘·공유 이미지를 바꾼 묶음은 모든 화면에서 보인다(파비콘은 브라우저가 캐시해 늦게 바뀔 수 있다).
- 헤더·푸터를 바꾼 묶음은 모든 화면에서 보인다(자체 프레임을 쓰는 패키지 화면은 빼고).
- 약관을 고치거나 만든 묶음은 `/policy/view/{slug}` 와 회원가입 동의 화면에서 보인다. 쓰기 요청(가입 제출)은 운영 약관으로 처리한다.
- 팝업을 고친 묶음은 메인 화면(`/`)에서 보인다. 브라우저에서 그 팝업을 “안 보기”로 닫았다면 미리보기에서도 안 보일 수 있다.
- 미리보기는 다시 부를 수 있다(새 토큰, 그 시점 기준으로 다시 계산).

## 적용과 되돌리기

- `apply` 는 미리본 묶음만 받는다. 미리본 뒤 누가 같은 자원을 고쳤으면 `RESOURCE_REVISION_CONFLICT` — 스냅샷을 다시 읽고 변경안을 새로 만든다.
- 적용 한 번은 사이트 변경 기록 한 건이다(`correlation_id` = 묶음 ID).
- `restore` 는 묶음 전체를 되돌린다. 적용 뒤 같은 자원을 누가 또 고쳤거나(예: 만든 게시판에 글이 생김) 되돌리기 기간(90일)이 지났으면 거절하고 아무것도 바꾸지 않는다.
- 같은 자원을 고친 묶음이 여럿이면 나중 것부터 차례로 되돌린다. 단, 블록 삭제를 되돌리면 블록이 새 ID 를 받아 그 블록과 순서를 고친 앞선 묶음은 되돌릴 수 없다.

## 확장이 도구를 더하는 법

패키지·플러그인은 `ContractRegistry::register(계약, 키, 구현)` 으로 아래를 등록한다(모두 `Mublo\Contract\SiteEditor`). 레퍼런스는 FAQ 플러그인(`plugins/Faq/SiteEditor/`)이다.

| 계약 | 하는 일 |
|---|---|
| `SiteEditorOperationHandlerInterface` | 도구 검증·미리보기·적용. 저장은 관리자 화면과 같은 서비스로, 넘겨받은 `mutationContext` 에 바뀐 자원을 남긴다 |
| `SiteEditorToolCatalogInterface` (handler 에 함께 구현) | 도구 설명 `{group, target, input, summary}`. 없으면 capabilities·AI 프롬프트에 도구가 나오지 않는다. 코어 도구 이름은 덮어쓸 수 없다 |
| `SiteEditorResourceRestoreHandlerInterface` | 그 확장 자원의 되돌리기 |
| `SiteEditorSnapshotSectionInterface` | 스냅샷 `extensions.{key}` 요약. 실패하면 그 요약만 빠진다 |
| `SiteEditorPreviewOverlayInterface` | 미리보기 요청에서 그 확장 자원의 미리보기 값을 받아, 읽기 서비스가 운영 DB 대신 보게 한다 |
| `SiteEditorRichText::clean()` | 본문 글(답변·팝업 내용) 정화 — 확장 도구가 같은 규칙을 쓴다 |

## 오류 코드

| HTTP | 코드 | 뜻 · 앱이 할 일 |
|---|---|---|
| 503 | `SITE_EDITOR_UNAVAILABLE` | 사이트가 외부 편집 연결(인증 어댑터)을 켜지 않았다 |
| 401·403 등 | 어댑터가 정한 코드 | 인증 실패. 코드·상태는 어댑터가 정한다 |
| 403 | `CLIENT_DOMAIN_MISMATCH` | 다른 사이트용 인증이다 |
| 403 | `SCOPE_REQUIRED` | 이 주소에 필요한 범위가 없다 |
| 403 | `PERMISSION_DENIED` | 도구가 이 대상을 외부 앱에 허용하지 않는다(include 행 등) |
| 404 | `DOMAIN_NOT_FOUND` · `CHANGE_SET_NOT_FOUND` | |
| 409 | `CHANGE_SET_STATE_INVALID` | 상태가 맞지 않다(미리보기 전 적용, 두 번 적용 등) |
| 409 | `RESOURCE_REVISION_CONFLICT` | 미리본 뒤 사이트가 바뀌었다 — 다시 읽고 새 변경안 |
| 409 | `RESTORE_RESOURCE_CHANGED` | 적용 뒤 사이트가 바뀌어 되돌릴 수 없다 |
| 410 | `RESTORE_EXPIRED` | 되돌리기 기간이 지났다 |
| 422 | `PLAN_SCHEMA_INVALID` · `TOOL_NOT_SUPPORTED` · `OPERATION_INVALID` · `REFERENCE_INVALID` · `TARGET_NOT_FOUND` · `CONTENT_REJECTED` · `OPERATION_FAILED` | 변경안을 고쳐 다시 보낸다. `message` 를 AI 에 그대로 돌려줘도 된다 |
| 500 | `TOOL_HANDLER_CONFLICT` | 같은 도구를 두 확장이 같은 우선순위로 등록했다 — 사이트 문제 |

---

[< 레퍼런스 목록](README.md)
