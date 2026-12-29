<?php
declare(strict_types=1);

namespace Mublo\Core\Block;

use InvalidArgumentException;

/**
 * 칸의 공통 표시 설정 — 출력 개수·출력 스타일·등장 효과.
 *
 * 모든 콘텐츠 타입이 같은 키로 content_config 에 저장하고, 어느 키를 쓰는지는
 * 타입이 등록한 capabilities(count/style/aos)가 정한다. 관리자 행 폼과 블록 에디터가
 * 저장하는 값과 같은 모양·범위를 이 클래스가 정본으로 갖는다.
 *
 * 허용값을 바꾸면 views/Admin/Blockrow/Form.php 와 blockeditor.js 의 선택지도 함께 바꾼다
 * (tests/Unit/Core/Block/BlockDisplayOptionsTest 가 행 폼과의 차이를 잡는다).
 */
final class BlockDisplayOptions
{
    /** capability → 그 capability 가 켜졌을 때 쓰는 키 */
    public const KEYS_BY_CAPABILITY = [
        'count' => ['pc_count', 'mo_count'],
        'style' => [
            'pc_style', 'mo_style', 'pc_cols', 'mo_cols', 'pc_autoplay', 'mo_autoplay',
            'pc_loop', 'mo_loop', 'pc_slide_cover', 'mo_slide_cover',
        ],
        'aos' => ['aos', 'aos_duration'],
    ];

    public const STYLES = ['list', 'slide', 'none'];

    /** 1~12 또는 auto. 저장 형식은 문자열이다(행 폼의 select 값). */
    public const COLS_AUTO = 'auto';
    public const MAX_COLS = 12;

    public const MIN_COUNT = 1;
    public const MAX_COUNT = 100;

    /** 자동 넘김 간격(ms). 0 은 끔. */
    public const MIN_AUTOPLAY = 1000;
    public const MAX_AUTOPLAY = 30000;

    public const MIN_AOS_DURATION = 100;
    public const MAX_AOS_DURATION = 3000;

    public const AOS_EFFECTS = [
        'fade-up', 'fade-down', 'fade-left', 'fade-right',
        'fade-up-right', 'fade-up-left', 'fade-down-right', 'fade-down-left',
        'flip-up', 'flip-down', 'flip-left', 'flip-right',
        'slide-up', 'slide-down', 'slide-left', 'slide-right',
        'zoom-in', 'zoom-in-up', 'zoom-in-down', 'zoom-in-left', 'zoom-in-right',
        'zoom-out', 'zoom-out-up', 'zoom-out-down', 'zoom-out-left', 'zoom-out-right',
    ];

    /** 행 폼이 새 칸에 저장하는 값과 같다(blockrow-form.js·blockeditor.js defaultContentConfig). */
    public const DEFAULTS = [
        'pc_count' => 4, 'mo_count' => 4, 'aos' => null, 'aos_duration' => 600,
        'pc_style' => 'list', 'mo_style' => 'list', 'pc_cols' => '4', 'mo_cols' => '2',
        'pc_autoplay' => 0, 'mo_autoplay' => 0, 'pc_loop' => false, 'mo_loop' => false,
        'pc_slide_cover' => false, 'mo_slide_cover' => false,
    ];

    /** @return list<string> 모든 공통 키 */
    public static function allKeys(): array
    {
        return array_merge(...array_values(self::KEYS_BY_CAPABILITY));
    }

    /**
     * capabilities 로 켜진 키.
     *
     * @param array<string, bool> $capabilities
     * @return list<string>
     */
    public static function keysFor(array $capabilities): array
    {
        $keys = [];
        foreach (self::KEYS_BY_CAPABILITY as $capability => $capabilityKeys) {
            if (($capabilities[$capability] ?? false) === true) {
                array_push($keys, ...$capabilityKeys);
            }
        }
        return $keys;
    }

    /**
     * 바꾸려는 값을 검증해 저장 형식으로 돌려준다.
     *
     * @param array<string, bool> $capabilities 타입의 capabilities
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     * @throws InvalidArgumentException 꺼진 키·모르는 키·범위 밖 값
     */
    public static function normalize(array $capabilities, array $patch): array
    {
        $allowed = self::keysFor($capabilities);
        $normalized = [];
        foreach ($patch as $key => $value) {
            if (!in_array($key, self::allKeys(), true)) {
                throw new InvalidArgumentException("표시 설정에 없는 키입니다: {$key}");
            }
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("이 콘텐츠 타입은 {$key} 를 쓰지 않습니다.");
            }
            $normalized[$key] = self::value((string) $key, $value);
        }
        return $normalized;
    }

    /**
     * 사이트 편집 snapshot 에 싣는 필드 설명.
     *
     * @param array<string, bool> $capabilities
     * @return array<string, array<string, mixed>>
     */
    public static function describe(array $capabilities): array
    {
        $fields = [];
        foreach (self::keysFor($capabilities) as $key) {
            $fields[$key] = match (true) {
                str_ends_with($key, '_count') => ['type' => 'integer', 'min' => self::MIN_COUNT, 'max' => self::MAX_COUNT],
                str_ends_with($key, '_style') => ['enum' => self::STYLES],
                str_ends_with($key, '_cols') => ['type' => 'integer|"auto"', 'min' => 1, 'max' => self::MAX_COLS],
                str_ends_with($key, '_autoplay') => ['type' => 'integer', 'note' => '0=끔, 아니면 ' . self::MIN_AUTOPLAY . '~' . self::MAX_AUTOPLAY . 'ms'],
                $key === 'aos' => ['enum' => array_merge([null], self::AOS_EFFECTS)],
                $key === 'aos_duration' => ['type' => 'integer', 'min' => self::MIN_AOS_DURATION, 'max' => self::MAX_AOS_DURATION],
                default => ['type' => 'boolean'],
            };
        }
        return $fields;
    }

    private static function value(string $key, mixed $value): mixed
    {
        if (str_ends_with($key, '_count')) {
            return self::int($key, $value, self::MIN_COUNT, self::MAX_COUNT);
        }
        if (str_ends_with($key, '_style')) {
            if (!in_array($value, self::STYLES, true)) {
                throw new InvalidArgumentException("{$key} 는 " . implode('/', self::STYLES) . ' 중 하나여야 합니다.');
            }
            return $value;
        }
        if (str_ends_with($key, '_cols')) {
            if ($value === self::COLS_AUTO) {
                return $value;
            }
            if (is_string($value) && ctype_digit($value)) {
                $value = (int) $value;
            }
            return (string) self::int($key, $value, 1, self::MAX_COLS);
        }
        if (str_ends_with($key, '_autoplay')) {
            if ($value === 0 || $value === false) {
                return 0;
            }
            return self::int($key, $value, self::MIN_AUTOPLAY, self::MAX_AUTOPLAY);
        }
        if ($key === 'aos') {
            if ($value === null || $value === '') {
                return null;
            }
            if (!in_array($value, self::AOS_EFFECTS, true)) {
                throw new InvalidArgumentException("aos 에 없는 효과입니다: " . (is_scalar($value) ? (string) $value : gettype($value)));
            }
            return $value;
        }
        if ($key === 'aos_duration') {
            return self::int($key, $value, self::MIN_AOS_DURATION, self::MAX_AOS_DURATION);
        }
        if (!is_bool($value)) {
            throw new InvalidArgumentException("{$key} 는 true/false 여야 합니다.");
        }
        return $value;
    }

    private static function int(string $key, mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("{$key} 는 {$min}~{$max} 정수여야 합니다.");
        }
        return $value;
    }
}
