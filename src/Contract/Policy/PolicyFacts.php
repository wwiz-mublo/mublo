<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 한 출처(코어 회원, 게시판, 쇼핑몰 …)가 내는 약관·처리방침 사실 묶음.
 *
 * - features: 이용약관에 조항을 더하는 기능 표시(FEATURE_* 상수). 알 수 없는 값은 무시된다.
 * - collections: 처리 목적별 수집 항목과 보유기간(처리방침의 "처리 목적·항목·보유기간" 표).
 * - legalRetentions: 관계 법령에 따라 탈퇴 뒤에도 보존하는 기록.
 * - processors: 처리 위탁(위탁받는 자와 업무).
 * - thirdParties: 제3자 제공.
 * - cookies: 쿠키·브라우저 저장소를 쓰는 용도("로그인 상태 유지").
 */
final class PolicyFacts
{
    /** 회원 가입·로그인이 있다 */
    public const FEATURE_MEMBERSHIP = 'membership';
    /** 이용자가 글·댓글 등 게시물을 올린다 */
    public const FEATURE_POSTS = 'posts';
    /** 상품·서비스를 판다(전자상거래: 청약철회·환불·배송 조항) */
    public const FEATURE_COMMERCE = 'commerce';
    /** 포인트·적립금 같은 사이트 내 가치가 있다 */
    public const FEATURE_POINTS = 'points';

    /** @var list<string> */
    public readonly array $features;
    /** @var list<PrivacyCollection> */
    public readonly array $collections;
    /** @var list<PrivacyLegalRetention> */
    public readonly array $legalRetentions;
    /** @var list<PrivacyProcessor> */
    public readonly array $processors;
    /** @var list<PrivacyThirdParty> */
    public readonly array $thirdParties;
    /** @var list<string> */
    public readonly array $cookies;

    /**
     * @param list<string> $features
     * @param list<PrivacyCollection> $collections
     * @param list<PrivacyLegalRetention> $legalRetentions
     * @param list<PrivacyProcessor> $processors
     * @param list<PrivacyThirdParty> $thirdParties
     * @param list<string> $cookies
     */
    public function __construct(
        array $features = [],
        array $collections = [],
        array $legalRetentions = [],
        array $processors = [],
        array $thirdParties = [],
        array $cookies = [],
    ) {
        $this->features = self::strings($features, 'features');
        $this->collections = self::listOf($collections, PrivacyCollection::class, 'collections');
        $this->legalRetentions = self::listOf($legalRetentions, PrivacyLegalRetention::class, 'legalRetentions');
        $this->processors = self::listOf($processors, PrivacyProcessor::class, 'processors');
        $this->thirdParties = self::listOf($thirdParties, PrivacyThirdParty::class, 'thirdParties');
        $this->cookies = self::strings($cookies, 'cookies');
    }

    /** @return list<string> */
    public static function features(): array
    {
        return [self::FEATURE_MEMBERSHIP, self::FEATURE_POSTS, self::FEATURE_COMMERCE, self::FEATURE_POINTS];
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function strings(array $values, string $name): array
    {
        $out = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException("PolicyFacts::\${$name} must contain non-empty strings.");
            }
            $out[] = trim($value);
        }
        return array_values(array_unique($out));
    }

    /**
     * @template T of object
     * @param array<mixed> $values
     * @param class-string<T> $class
     * @return list<T>
     */
    private static function listOf(array $values, string $class, string $name): array
    {
        foreach ($values as $value) {
            if (!$value instanceof $class) {
                throw new \InvalidArgumentException("PolicyFacts::\${$name} must contain {$class} only.");
            }
        }
        return array_values($values);
    }
}
