<?php
declare(strict_types=1);

namespace Mublo\Contract\SiteEditor;

/**
 * 사이트 편집 도구가 받는 링크 주소 규칙 — 배너·이미지 블록 등 확장 도구가 같은 규칙을 쓴다.
 *
 * http(s)·mailto·tel 주소나 / # ./ ../ 로 시작하는 경로만 받는다. 스킴 없는 주소(example.com)는 https 를 붙인다.
 * javascript: 같은 스킴, 공백·따옴표·꺾쇠, 500자를 넘는 주소는 거절한다.
 */
final class SiteEditorLink
{
    public const MAX_LENGTH = 500;

    private function __construct()
    {
    }

    /**
     * @return string|null 저장할 주소. null·빈 문자열은 null(링크 없음)
     * @throws \InvalidArgumentException 받을 수 없는 주소
     */
    public static function normalize(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || mb_strlen($url) > self::MAX_LENGTH || preg_match('/[\s<>"\x00-\x1F\x7F]/', $url) === 1) {
            throw new \InvalidArgumentException('링크는 공백·따옴표 없는 ' . self::MAX_LENGTH . '자 이하 주소입니다. 지우려면 null.');
        }
        if (preg_match('#^([/\#]|\.{1,2}/)#', $url) === 1) {
            return $url;
        }
        if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $m) === 1) {
            if (!in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true)) {
                throw new \InvalidArgumentException('링크는 http(s)·mailto·tel 주소나 / 로 시작하는 경로만 쓸 수 있습니다.');
            }
            return $url;
        }
        return 'https://' . $url;
    }
}
