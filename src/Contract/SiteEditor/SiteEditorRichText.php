<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

use Mublo\Helper\Security\HtmlSanitizer;

/**
 * 사이트 편집 도구가 받는 본문 글(FAQ 답변·팝업 내용 등) 정화 — 확장 handler 가 같은 규칙을 쓰게 한다.
 *
 * - 태그 없는 글: 빈 줄은 문단(<p>), 줄바꿈은 <br>.
 * - HTML: 회원 글과 같은 정화(HtmlSanitizer::sanitizeEditorContent)에 더해 iframe 과 이 사이트 밖 이미지
 *   (`/` 로 시작하지 않거나 `//` 로 시작하는 src)를 지운다. 뺀 것이 있으면 warnings 에 한 줄 더한다.
 *   뺄 태그만 섞인 글은 정화 뒤 태그 없는 글처럼 문단으로 바꾼다.
 * - 비었거나, 너무 길거나, 정화 뒤 남은 내용이 없으면 OPERATION_INVALID 로 거절한다.
 */
final class SiteEditorRichText
{
    /**
     * @param list<string> $warnings 뺀 것이 있으면 한 줄 더한다
     * @throws SiteEditorOperationRejectedException
     */
    public static function clean(mixed $value, string $field, int $max, array &$warnings): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            throw self::invalid("{$field} 는 1~{$max}자 글(태그 없는 글 또는 HTML)입니다.");
        }
        $value = trim(str_replace("\r\n", "\n", $value));
        if (!str_contains($value, '<')) {
            return self::paragraphs($value);
        }
        if (preg_match('/<\s*(script|style|iframe|object|embed)\b|\son[a-z]+\s*=|javascript:|<img\b[^>]*\bsrc\s*=\s*["\']?+(?!\/[^\/])/i', $value) === 1) {
            $warnings[] = "{$field} 에서 스크립트·이벤트 속성·iframe·외부 이미지를 뺐습니다.";
        }
        $html = self::dropEmbeds(HtmlSanitizer::sanitizeEditorContent($value));
        if (trim(strip_tags($html)) === '' && !str_contains($html, '<img')) {
            throw self::invalid("{$field} 를 정화하고 나니 남은 내용이 없습니다.");
        }
        return str_contains($html, '<') ? $html : self::paragraphs(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** 태그 없는 글 — 빈 줄은 문단, 줄바꿈은 <br>. */
    private static function paragraphs(string $text): string
    {
        $paragraphs = preg_split('/\n\s*\n/', trim($text)) ?: [];
        return implode('', array_map(
            static fn (string $p): string => '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8'), false) . '</p>',
            array_filter($paragraphs, static fn (string $p): bool => trim($p) !== '')
        ));
    }

    /** 정화 뒤에도 남는 iframe(빈 태그)과 이 사이트 밖 이미지를 지운다. */
    private static function dropEmbeds(string $html): string
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="site-edit-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);
        $drop = [];
        foreach ($xpath->query('//iframe|//img') ?: [] as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $src = $node->getAttribute('src');
            if ($node->tagName === 'iframe' || !str_starts_with($src, '/') || str_starts_with($src, '//')) {
                $drop[] = $node;
            }
        }
        foreach ($drop as $node) {
            $node->parentNode?->removeChild($node);
        }
        $out = '';
        foreach ($doc->getElementById('site-edit-root')?->childNodes ?? [] as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    private static function invalid(string $message): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException('OPERATION_INVALID', $message);
    }
}
