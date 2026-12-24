# API / 스키마 레퍼런스

빠른 조회를 위한 레퍼런스 문서입니다.

자주 보는 문서:
- 구조 확인: [디렉토리 구조](directory-structure.md)
- DB 확인: [DB 스키마](database-schema.md)
- 확장 지점 확인: [확장 포인트](hook-points.md)

| 문서 | 설명 |
|------|------|
| [디렉토리 구조](directory-structure.md) | 전체 디렉토리 구조와 각 디렉토리의 역할 |
| [DB 스키마](database-schema.md) | Core + Board 중심 테이블 구조, 컬럼, 인덱스 |
| [이벤트 사용법](event-reference.md) | 구독·발행 코드, 페이로드 확인법 (전체 목록은 [8장](../architecture/08-event.md)) |
| [설정 파일](config-reference.md) | database.php, security.php, .env 키 설명 |
| [확장 포인트](hook-points.md) | Plugin/Package가 개입할 수 있는 모든 지점 |
| [AI 확장 API](ai-extension-api.md) | `Mublo\Contract\AI` 시그니처, 신뢰 경계, 사용 예제 |
| [Front 스킨 데이터 계약](front-view-data-contract.md) | `$mublo` 공통 데이터, 화면 payload, 블록 캐시 규칙 |
| [사이트 편집 프로토콜](site-editor-protocol.md) | 외부 편집 앱용 `/api/v1/site-editor/` 주소·변경안 형식·오류 코드 |

안정 API의 범위와 변경 규칙은 [호환성 정책](../compatibility-policy.md)을 따른다.

---

[< 문서 홈으로](../README.md)
