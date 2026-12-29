<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

/**
 * 사이트 편집 스냅샷에 확장 데이터 한 덩어리를 싣는다 — `snapshot.extensions[key()]`.
 *
 * 확장이 자기 도구가 고칠 대상(FAQ 분류·항목, 팝업 등)을 외부 앱과 AI 에 알려 준다.
 * `ContractRegistry::register(SiteEditorSnapshotSectionInterface::class, $key, $impl)` 로 등록한다.
 *
 * - 도구 target 에 쓰는 ID 를 함께 싣는다. 긴 본문은 미리보기 글(80자 안팎)로 줄인다.
 * - 웹 AI 편집 프롬프트에는 목록마다 앞쪽 일부만 실린다(외부 앱 스냅샷은 전부).
 * - 데이터를 읽지 못하면 예외를 던지지 말고 빈 배열을 돌려준다.
 */
interface SiteEditorSnapshotSectionInterface
{
    /** 영문 소문자·숫자·밑줄. 보통 확장 이름(faq, popup). */
    public function key(): string;

    /** @return array<string, mixed> JSON 으로 바꿀 수 있는 값 */
    public function snapshot(int $domainId): array;
}
