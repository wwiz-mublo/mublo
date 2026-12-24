<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

/**
 * operation 의 target·input 안에 있는 `{"$ref": "op_01.result.row_id"}` 를 앞선 결과 값으로 바꾼다.
 *
 * 참조는 정확히 `$ref` 키 하나만 가진 객체여야 하고, 자기보다 앞선 operation 만 가리킬 수 있다.
 */
final class ReferenceResolver
{
    private const PATTERN = '/^(op_\d{2})\.result((?:\.[A-Za-z0-9_]+)+)$/D';

    /**
     * 변경안 검증 단계: 참조가 앞선 op 를 가리키는지만 본다.
     *
     * @param array<string, true> $earlierOpIds
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public static function assertReferences(mixed $value, array $earlierOpIds, string $opId): void
    {
        if (!is_array($value)) {
            return;
        }
        if (self::isReference($value)) {
            $ref = $value['$ref'];
            if (!is_string($ref) || preg_match(self::PATTERN, $ref, $m) !== 1 || !isset($earlierOpIds[$m[1]])) {
                throw SiteEditRejection::of(
                    SiteEditErrorCode::REFERENCE_INVALID,
                    "{$opId} 의 참조는 앞선 operation 결과(op_NN.result.필드)를 가리켜야 합니다."
                );
            }
            return;
        }
        foreach ($value as $item) {
            self::assertReferences($item, $earlierOpIds, $opId);
        }
    }

    /**
     * 실행 단계: 참조를 실제 값으로 바꾼다.
     *
     * @param array<string, array<string, mixed>> $priorResults op_id → 공개 result
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public static function resolve(mixed $value, array $priorResults): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (self::isReference($value)) {
            $ref = (string) $value['$ref'];
            if (preg_match(self::PATTERN, $ref, $m) !== 1 || !isset($priorResults[$m[1]])) {
                throw SiteEditRejection::of(SiteEditErrorCode::REFERENCE_INVALID, "참조 {$ref} 를 풀 수 없습니다.");
            }
            $current = $priorResults[$m[1]];
            foreach (explode('.', ltrim($m[2], '.')) as $segment) {
                if (!is_array($current) || !array_key_exists($segment, $current)) {
                    throw SiteEditRejection::of(SiteEditErrorCode::REFERENCE_INVALID, "참조 {$ref} 의 값이 결과에 없습니다.");
                }
                $current = $current[$segment];
            }
            return $current;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::resolve($item, $priorResults);
        }
        return $value;
    }

    /** @param array<mixed> $value */
    public static function isReference(array $value): bool
    {
        return count($value) === 1 && array_key_exists('$ref', $value);
    }

    /** 값 어딘가에 아직 풀지 않은 참조가 있는지. 검증 단계에서 대상 존재 확인을 미룰지 정할 때 쓴다. */
    public static function containsReference(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if (self::isReference($value)) {
            return true;
        }
        foreach ($value as $item) {
            if (self::containsReference($item)) {
                return true;
            }
        }
        return false;
    }
}
