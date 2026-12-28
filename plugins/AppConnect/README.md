# AppConnect

외부 앱(데스크톱·모바일 등)을 사이트에 등록하고, 앱이 보내는 요청의 서명과 권한을 확인하는 플러그인이다.
앱이 하는 일(API)은 코어나 각 패키지에 있고, 이 플러그인은 "누가 무엇을 할 수 있는지"만 안다.

## 사용

1. 확장 기능에서 **앱 연결**을 켠다.
2. **플러그인 > 앱 연결**에서 **앱 등록**을 누르고 이름과 허용할 작업을 고른다(도메인 운영자 이상).
3. 한 번만 보이는 비밀값을 사이트 주소·클라이언트 ID 와 함께 앱에 넣는다.
4. 이름과 허용할 작업은 목록의 **수정**에서 바꾼다. 비밀값은 그대로이고 다음 요청부터 적용된다.

플러그인을 끄면 앱 요청은 모두 거절된다. 등록한 앱은 지워지지 않는다.

## 지금 연결된 기능

| 기능 | 단계 | 권한 범위 |
|---|---|---|
| 사이트 편집(`/api/v1/site-editor/`) | 보기만 | `site_editor.read` |
| | 미리보기까지 | `read` · `site_editor.plan` |
| | 적용·되돌리기까지 | `read` · `plan` · `site_editor.apply` |

## 구조

- `Service/AppAuthenticator` — 서명·nonce·연결 끊김 확인. 어떤 API 인지 모른다.
- `Service/SiteEditorAdapter` — 코어의 `SiteEditorClientAuthenticatorInterface` 를 위 인증에 잇는다.
- `PermissionCatalog` — 등록 화면에 보일 기능과 단계.

기능을 더할 때는 `PermissionCatalog` 에 항목을, 그 API 의 인증 계약에 맞는 연결부를 하나 더한다.
다른 확장은 이 플러그인의 클래스를 직접 쓰지 않는다. 사이트 편집 외의 확장이 앱 인증을 쓰려면 코어에 공용 계약이 먼저 있어야 한다.

## 요청 서명

| 헤더 | 값 |
|---|---|
| `X-Mublo-Client` | 클라이언트 ID |
| `X-Mublo-Timestamp` | Unix 시각(초). 사이트 시각과 ±300초 |
| `X-Mublo-Nonce` | 요청마다 새로 만든 `[A-Za-z0-9_-]` 16~64자 |
| `X-Mublo-Signature` | 아래 문자열의 HMAC-SHA256, 소문자 hex. 키는 비밀값 문자열 그대로 |

```
시각 \n nonce \n 메서드(대문자) \n 경로(쿼리 제외) \n 본문 sha256(소문자 hex, 본문이 없으면 빈 문자열의 해시)
```

파일은 `multipart/form-data` 가 아니라 본문에 그대로(예: `application/octet-stream`) 보낸다. PHP 는 multipart 본문의 원문을 주지 않아 서명을 확인할 수 없고, 그런 요청은 거절된다.
쿼리스트링은 서명에 들어가지 않는다. 서명은 내용을 숨기지 않으므로 운영 사이트는 HTTPS 로만 연결한다.

## 인증 오류

| HTTP | 코드 | 뜻 |
|---|---|---|
| 401 | `AUTH_HEADERS_INVALID` | 헤더가 없거나 형식이 틀렸다 |
| 401 | `REQUEST_STALE` | 기기와 사이트 시각이 5분 넘게 다르다 |
| 401 | `CLIENT_UNKNOWN` | 이 사이트에 등록되지 않은 앱이다 |
| 401 | `SIGNATURE_INVALID` | 비밀값이 다르거나 요청이 바뀌었다 |
| 401 | `NONCE_REUSED` | 같은 요청을 다시 보냈다 |
| 401 | `CLIENT_SECRET_UNREADABLE` | 사이트 암호화 키가 바뀌었다. 앱을 다시 등록한다 |
| 403 | `CLIENT_REVOKED` | 관리자가 연결을 끊었다 |
