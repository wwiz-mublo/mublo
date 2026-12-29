<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 사실 값 객체의 문자열 검사. 사실은 일반 텍스트다(HTML 아님) — 초안 생성기가 이스케이프한다.
 *
 * @internal
 */
final class PolicyText
{
    private const MAX = 300;

    public static function required(string $value, string $name): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > self::MAX) {
            throw new \InvalidArgumentException("Policy fact {$name} must be 1 to " . self::MAX . ' characters.');
        }
        return $value;
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    public static function list(array $values, string $name): array
    {
        $out = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException("Policy fact {$name} must contain strings only.");
            }
            $out[] = self::required($value, $name);
        }
        if ($out === []) {
            throw new \InvalidArgumentException("Policy fact {$name} must not be empty.");
        }
        return array_values(array_unique($out));
    }
}
