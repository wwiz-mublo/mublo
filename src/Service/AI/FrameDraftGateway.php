<?php
declare(strict_types=1);

namespace Mublo\Service\AI;

use Mublo\Contract\Frame\FrameDraftInterface;
use Mublo\Service\Frame\FrameTemplatePalette;

/** {@see FrameDraftInterface} 구현 — 관리자 프레임 AI 와 같은 마무리 경로를 연다. */
final class FrameDraftGateway implements FrameDraftInterface
{
    public function __construct(
        private readonly FrameAiService $service,
        private readonly FrameTemplatePalette $palette,
    ) {
    }

    public function tokens(int $domainId): array
    {
        return $this->palette->forDomain($domainId);
    }

    public function finalize(int $domainId, string $part, string $html, string $css): array
    {
        if (trim($html) === '') {
            throw new \InvalidArgumentException('헤더·푸터 HTML 이 비어 있습니다.');
        }
        $final = $this->service->finalize($part, $html, $css, $this->tokens($domainId));
        if ($final['errors'] !== []) {
            throw new \InvalidArgumentException('프레임 규칙에 맞지 않습니다: ' . implode(' / ', $final['errors']));
        }
        return [
            'html' => $final['html'],
            'css' => $final['css'],
            'warnings' => $final['warnings'],
            'audit' => $final['audit'],
        ];
    }
}
