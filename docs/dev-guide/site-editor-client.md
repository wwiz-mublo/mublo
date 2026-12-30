# 외부 편집 앱 만들기

데스크톱 앱 같은 독립 편집기가 Mublo 사이트를 고치게 하는 방법이다.
주소·필드·오류 코드는 [사이트 편집 프로토콜](../reference/site-editor-protocol.md)이 정본이고, 이 문서는 만드는 순서를 다룬다.

## 누가 무엇을 하나

| 쪽 | 하는 일 |
|---|---|
| Mublo 코어 | 사이트 상태를 읽어 주고, 변경안을 검증·미리보기·적용·되돌리기 한다. 저장은 관리자 화면과 같은 경로로 한다 |
| 인증 어댑터(플러그인) | 요청이 어느 앱에서 왔는지 확인하고, 그 앱의 사이트와 권한 범위를 정한다 |
| 편집 앱 | 사용자 요청을 받아 AI 로 변경안을 만들고, 미리보기를 보여 주고, 적용을 누르게 한다 |

코어는 AI 를 부르지 않는다. AI 토큰·모델·비용은 앱의 몫이다.
코어는 인증 방식도 정하지 않는다. 사이트에 인증 어댑터가 없으면 모든 주소가 `503 SITE_EDITOR_UNAVAILABLE` 이다 — 설치만 해서는 외부에 열리지 않는다.

## 1. 인증 어댑터

플러그인이 `SiteEditorClientAuthenticatorInterface` 를 `ContractRegistry` 에 바인딩한다. 한 사이트에 하나만 바인딩할 수 있다.

```php
use Mublo\Contract\SiteEditor\SiteEditorAuthenticationException;
use Mublo\Contract\SiteEditor\SiteEditorClientAuthenticatorInterface;
use Mublo\Contract\SiteEditor\SiteEditorClientIdentity;

final class DesktopAppAuthenticator implements SiteEditorClientAuthenticatorInterface
{
    public function __construct(private readonly DesktopClientRepository $clients) {}

    public function authenticate(Request $request, Context $context): SiteEditorClientIdentity
    {
        $domainId = (int) $context->getDomainId();
        $clientId = (string) $request->header('X-Mublo-Client', '');
        $client = $this->clients->find($domainId, $clientId);   // 사이트별로 발급한 앱
        if ($client === null || $client->revoked) {
            throw new SiteEditorAuthenticationException('CLIENT_UNKNOWN', '등록되지 않은 앱입니다.', 401);
        }

        // 요청 서명: 시각 + nonce + 메서드 + 경로 + 본문 해시
        $timestamp = (string) $request->header('X-Mublo-Timestamp', '');
        $nonce = (string) $request->header('X-Mublo-Nonce', '');
        if (abs(time() - (int) $timestamp) > 300 || !$this->clients->useNonce($clientId, $nonce)) {
            throw new SiteEditorAuthenticationException('REQUEST_STALE', '요청 시각이 맞지 않습니다.', 401);
        }
        $payload = implode("\n", [$timestamp, $nonce, $request->getMethod(), $request->getPath(),
            hash('sha256', (string) file_get_contents('php://input'))]);
        $expected = hash_hmac('sha256', $payload, $client->secret);
        if (!hash_equals($expected, (string) $request->header('X-Mublo-Signature', ''))) {
            throw new SiteEditorAuthenticationException('SIGNATURE_INVALID', '서명이 맞지 않습니다.', 401);
        }

        return new SiteEditorClientIdentity($domainId, $clientId, $client->scopes);
    }
}
```

플러그인 `boot()` 에서:

```php
$container->get(ContractRegistry::class)->bind(
    SiteEditorClientAuthenticatorInterface::class,
    fn () => new DesktopAppAuthenticator($container->get(DesktopClientRepository::class))
);
```

지킬 것:

- identity 의 `domainId` 는 **현재 요청 사이트**여야 한다. 다르면 코어가 `403 CLIENT_DOMAIN_MISMATCH` 로 막는다.
- 실패는 `SiteEditorAuthenticationException(코드, 메시지, 4xx)` 로 던진다. 코드와 상태는 그대로 앱에 간다.
- 비밀값을 URL 쿼리에 넣지 않는다(접속 기록에 남는다). 헤더로 받는다.
- 앱 등록·폐기 화면, 비밀값 저장, nonce 저장소는 플러그인이 만든다. 코어 쪽 테이블은 없다.

### 권한 범위

| 범위 | 열리는 주소 |
|---|---|
| `site_editor.read` | capabilities · snapshot · 묶음 조회 |
| `site_editor.plan` | validate · preview |
| `site_editor.apply` | apply · restore |

"읽고 미리보기만" 하는 앱에는 `read`·`plan` 만 준다. 외부 앱은 최고관리자 권한이 없어서 include 칸이 든 블록 행과 `super_` 스킨은 건드릴 수 없다.

## 2. 앱의 흐름

1. **연결 확인** — `GET capabilities`. `protocol_version` 이 앱이 아는 버전인지, 받은 `scopes` 가 기대한 것인지 본다. `mublo_version` 은 사용자에게 보여 줄 때만 쓰고(1.13.0 사이트에는 없다), 할 수 있는 일은 버전이 아니라 `tools` 로 판단한다.
2. **상태 읽기** — `GET snapshot`. 요청마다 새로 읽는다(다른 사람이 관리자 화면에서 고쳤을 수 있다).
   상품처럼 스냅샷에 후보 일부만 실리는 칸 아이템은 `GET content-items?type=product&q=…` 로 찾는다. AI 에 검색 도구로 쥐여 주면 된다.
   로고·파비콘으로 쓸 이미지는 `POST assets?name=logo.png` 에 파일 바이트를 그대로 본문으로 올려(multipart 아님, 서명은 이 본문의 해시) `asset_id` 를 받고, `site.images` 에 `{"asset_id": N}` 으로 쓴다. AI 는 이미지를 보지 못하니 운영자가 고르게 하는 편이 낫다.
3. **변경안 만들기** — AI 에 사용자 요청과 함께 스냅샷, `capabilities.tools`(도구 설명과 선택지), 프로토콜 문서의 변경안 형식을 준다. 응답은 변경안 JSON 하나만 받는다.
4. **검증** — `POST plans/validate`. 422 면 `message` 를 AI 에 돌려주고 다시 만들게 한다(몇 번까지 할지는 앱이 정한다).
5. **미리보기** — `POST change-sets/{id}/preview`. `사이트 주소 + preview_url` 을 앱 안 웹뷰나 브라우저로 연다. `results`·`warnings` 를 함께 보여 준다.
6. **적용** — 사용자가 확인하면 `POST change-sets/{id}/apply`. `409 RESOURCE_REVISION_CONFLICT` 면 2단계부터 다시 한다.
7. **되돌리기** — 앱에 기록 화면을 두고 `GET change-sets` 와 `POST change-sets/{id}/restore` 로 묶음째 되돌린다.

한 요청 = 한 변경안이다. 앞 대화에 이어 고치는 기능은 프로토콜에 없다. 고친 결과를 다시 고치려면 새 스냅샷으로 새 변경안을 만든다.

## 3. AI 에 줄 것과 받을 것

- **도구 목록은 capabilities 에서 받은 것만** 준다. 사이트마다 다르다(Board 가 꺼져 있으면 게시판 도구가 없다).
- **선택지(`options`)를 그대로 준다.** 스킨 이름·레이아웃·게시판 그룹 ID 는 지어내면 거절된다.
- **ID 는 스냅샷에서만** 쓴다. 블록 행은 `row_id`, 메뉴는 `placement_id`, 게시판은 `board_id` 다. 같은 변경안 안에서 새로 만든 것은 `{"$ref": "op_01.result.…"}` 로 가리킨다.
- **HTML 칸**은 `html_draft` 의 `html`·`css` 로 완성본을 준다. 서버가 스크립트와 위험 속성을 거른다. 스크립트가 필요한 화면은 블록 HTML 로 만들 수 없다.
- **헤더·푸터**는 `snapshot.frames` 의 `html`·`css` 와 `tokens` 를 주고 고친 전체를 `frame.update` 의 `html_draft` 로 받는다. 헤더의 `button#mubloPanelToggle`+`{{mobile_panel}}`, 푸터의 `{{theme_switch}}` 를 지키라고 알려 준다(빠지면 거절). 헤더·푸터는 크니 요청이 헤더·푸터를 바꿀 때만 넣는 편이 낫다.
- **약관**(이용약관·개인정보처리방침)은 AI 에게 본문을 쓰게 하지 말고 `policy.update`·`policy.add` 의 `standard_draft: true` 를 쓰게 한다. 업종 문구만 `append` 로 받는다. `snapshot.policy_facts.missing` 이 있으면 운영자에게 값을 물어 `company.update` 를 앞에 넣는다(값을 지어내지 않게).
- 스냅샷이 크면 요청과 관계있는 부분(그 화면의 자리, 메뉴 트리)만 추려 줘도 된다. 검증은 서버가 전체 상태로 한다.

## 4. 앱이 믿어도 되는 것

- 미리보기는 운영 DB 를 바꾸지 않는다. 미리보기에서 본 것과 적용 결과는 같은 코드로 만든다.
- 적용은 전부 되거나 전부 안 된다. 중간에 실패하면 아무것도 바뀌지 않는다.
- 적용 한 번은 사이트 변경 기록 한 건으로 남는다(출처 `api`, `correlation_id` = 묶음 ID).
- 되돌리기는 적용 뒤 같은 자원을 누가 또 고쳤으면 거절하고 아무것도 바꾸지 않는다. 남의 작업을 덮어쓰지 않는다.

---

[< 개발자 가이드](README.md)
