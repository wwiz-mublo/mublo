<?php
declare(strict_types=1);

namespace Mublo\Contract\Frame;

/**
 * 몰 밖의 AI(예: 사이트 편집 앱)가 만든 헤더·푸터를 코어 프레임 규칙으로 마무리하는 단계.
 *
 * 관리자 프레임 AI 와 같은 HTML 정화·`.mublo-frame-{part}` 범위 CSS·템플릿 계약 검증·반응형 검사를 거친다.
 * 스크립트는 만들지 않는다(정적 HTML·CSS 만).
 */
interface FrameDraftInterface
{
    /**
     * 이 사이트의 헤더·푸터 템플릿에 쓸 수 있는 토큰(`{{name}}`).
     *
     * @return list<array{name: string, kind: string, label: string, source: string}>
     */
    public function tokens(int $domainId): array;

    /**
     * @param string $part header | footer
     * @return array{html: string, css: string, warnings: list<string>, audit: array<string, mixed>}
     * @throws \InvalidArgumentException 계약 위반(필수 요소 누락·등록되지 않은 토큰 등). 메시지에 사유를 모두 담는다
     */
    public function finalize(int $domainId, string $part, string $html, string $css): array;
}
