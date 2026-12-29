<?php
declare(strict_types=1);

namespace Tests\Unit\Service\Member\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Contract\Policy\PrivacyLegalRetention;
use Mublo\Contract\Policy\PrivacyProcessor;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Entity\Domain\Domain;
use Mublo\Enum\Policy\PolicyType;
use Mublo\Repository\Domain\DomainRepository;
use Mublo\Repository\Member\MemberFieldRepository;
use Mublo\Service\Member\Policy\MemberPolicyFactProvider;
use Mublo\Service\Member\Policy\PolicyDraftBuilder;
use PHPUnit\Framework\TestCase;

final class PolicyDraftBuilderTest extends TestCase
{
    private const FULL_COMPANY = [
        'name' => '예시상점', 'owner' => '홍길동', 'tel' => '02-000-0000', 'email' => 'help@example.test',
        'address' => '서울시 어딘가', 'business_number' => '000-00-00000', 'tongsin_number' => '제2026-서울-0000호',
        'privacy_officer' => '김보호', 'privacy_email' => 'privacy@example.test',
    ];

    private ContractRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new ContractRegistry();
    }

    /** @param array<string, mixed> $company @param array<string, mixed> $site @param list<array<string, mixed>> $fields */
    private function builder(array $company = self::FULL_COMPANY, array $site = ['site_title' => '예시몰'], array $fields = []): PolicyDraftBuilder
    {
        $domain = Domain::fromArray([
            'domain_id' => 7,
            'domain' => 'example.test',
            'site_config' => $site,
            'company_config' => $company,
        ]);
        $domains = $this->createMock(DomainRepository::class);
        $domains->method('findById')->willReturnCallback(fn (int $id) => $id === 7 ? $domain : null);
        $fieldRepo = $this->createMock(MemberFieldRepository::class);
        $fieldRepo->method('findSignupVisibleByDomain')->willReturn($fields);

        return new PolicyDraftBuilder($domains, new MemberPolicyFactProvider($domains, $fieldRepo), $this->registry);
    }

    private function provide(string $key, PolicyFacts|\Throwable $facts): void
    {
        $this->registry->register(PolicyFactProviderInterface::class, $key, fn () => new class ($facts) implements PolicyFactProviderInterface {
            public function __construct(private PolicyFacts|\Throwable $facts)
            {
            }

            public function policyFacts(int $domainId): PolicyFacts
            {
                if ($this->facts instanceof \Throwable) {
                    throw $this->facts;
                }
                return $this->facts;
            }
        });
    }

    public function testPrivacyDraftUsesVariablesAndSignupFields(): void
    {
        $draft = $this->builder(fields: [
            ['field_label' => '휴대폰 번호', 'is_required' => 1],
            ['field_label' => '생일', 'is_required' => 0],
        ])->build(7, PolicyType::PRIVACY);

        self::assertSame('privacy', $draft['type']);
        self::assertSame('개인정보처리방침', $draft['title']);
        self::assertSame([], $draft['missing']);
        $content = $draft['content'];
        self::assertStringContainsString('{#회사명}(이하 "회사")', $content);
        self::assertStringContainsString('개인정보 보호책임자: {#책임자}', $content);
        self::assertStringContainsString('이메일: {#책임자이메일}', $content);
        self::assertStringContainsString('{#적용일자}부터 적용', $content);
        self::assertStringContainsString('<td>아이디, 비밀번호, 닉네임, 휴대폰 번호</td><td>필수</td>', $content);
        self::assertStringContainsString('<td>생일</td><td>선택</td>', $content);
        self::assertStringContainsString('외부에 위탁하지 않습니다', $content);
        self::assertStringContainsString('제3자에게 제공하지 않습니다', $content);
        self::assertStringNotContainsString('입력 필요', $content);
        self::assertStringNotContainsString('<?', $content);
        self::assertSame(PolicyDraftBuilder::DISCLAIMER, $draft['notes'][0]);
    }

    public function testMissingCompanyValuesBecomeMarkersAndAreListed(): void
    {
        $draft = $this->builder(company: ['name' => '예시', 'email' => 'help@example.test'], site: [])
            ->build(7, PolicyType::PRIVACY);

        self::assertStringContainsString('【입력 필요: 개인정보 보호책임자】', $draft['content']);
        self::assertStringContainsString('【입력 필요: 사이트 이름】', $draft['content']);
        // 책임자 이메일이 없으면 대표 이메일로 대신한다
        self::assertStringContainsString('이메일: {#이메일}', $draft['content']);
        $fields = array_column($draft['missing'], 'field');
        self::assertContains('privacy_officer', $fields);
        self::assertContains('site_title', $fields);
        self::assertContains('tel', $fields);
        self::assertNotContains('privacy_email', $fields);
        self::assertNotContains('name', $fields);
    }

    public function testExtensionFactsAreMergedAndFailuresBecomeNotes(): void
    {
        $this->provide('shop', new PolicyFacts(
            features: [PolicyFacts::FEATURE_COMMERCE, 'unknown-feature'],
            collections: [new PrivacyCollection('주문·배송', ['수령인 이름', '배송지 주소'], '5년')],
            legalRetentions: [new PrivacyLegalRetention('대금결제 및 재화 등의 공급에 관한 기록', '5년', '전자상거래법')],
            processors: [new PrivacyProcessor('예시페이 <주>', '결제 처리')],
        ));
        $this->provide('broken', new \RuntimeException('boom'));

        $draft = $this->builder()->build(7, PolicyType::PRIVACY);
        $content = $draft['content'];

        self::assertStringContainsString('<td>주문·배송</td><td>수령인 이름, 배송지 주소</td>', $content);
        self::assertStringContainsString('<td>대금결제 및 재화 등의 공급에 관한 기록</td><td>5년</td>', $content);
        self::assertStringContainsString('<td>예시페이 &lt;주&gt;</td><td>결제 처리</td>', $content);
        self::assertStringNotContainsString('외부에 위탁하지 않습니다', $content);
        self::assertTrue((bool) array_filter($draft['notes'], fn (string $n) => str_contains($n, "'broken'")));
        // 확장이 아는 업체만 적었으니 호스팅·메일 업체는 직접 확인하라고 알린다
        self::assertTrue((bool) array_filter($draft['notes'], fn (string $n) => str_contains($n, '확장이 아는 업체만')));
        self::assertFalse((bool) array_filter($draft['notes'], fn (string $n) => str_contains($n, '처리 위탁이 없다고')));
    }

    public function testTermsAddsSectionsOnlyForActiveFeatures(): void
    {
        $plain = $this->builder()->build(7, PolicyType::TERMS)['content'];
        self::assertStringContainsString('<h3>제1조 (목적)</h3>', $plain);
        self::assertStringContainsString('회원 가입', $plain);
        self::assertStringNotContainsString('청약철회', $plain);
        self::assertStringNotContainsString('게시물의 저작권', $plain);
        self::assertStringNotContainsString('사업자 정보', $plain);

        $this->provide('board', new PolicyFacts(features: [PolicyFacts::FEATURE_POSTS]));
        $this->provide('shop', new PolicyFacts(features: [PolicyFacts::FEATURE_COMMERCE]));
        $draft = $this->builder(company: ['name' => '예시', 'email' => 'a@b.test'])->build(7, PolicyType::TERMS);
        $content = $draft['content'];

        self::assertStringContainsString('게시물의 저작권', $content);
        self::assertStringContainsString('청약철회', $content);
        self::assertStringContainsString('통신판매업 신고번호: 【입력 필요: 통신판매업 신고번호】', $content);
        self::assertContains('business_number', array_column($draft['missing'], 'field'));

        preg_match_all('/<h3>제(\d+)조 /', $content, $m);
        self::assertSame(range(1, count($m[1])), array_map('intval', $m[1]), '조 번호는 실린 순서대로 1부터 이어진다');
    }

    public function testDraftIsDeterministic(): void
    {
        $builder = $this->builder();
        self::assertSame($builder->build(7, PolicyType::TERMS), $builder->build(7, PolicyType::TERMS));
    }

    public function testActivityLogAppearsOnlyWhenEnabled(): void
    {
        $off = $this->builder()->build(7, PolicyType::PRIVACY)['content'];
        self::assertStringNotContainsString('최근 본 페이지', $off);

        $on = $this->builder(site: ['site_title' => 'x', 'member_activity_log' => true, 'member_activity_days' => 120])
            ->build(7, PolicyType::PRIVACY)['content'];
        self::assertStringContainsString('120일(회원 탈퇴 시 즉시 삭제)', $on);
    }

    public function testOnlyTermsAndPrivacyAreSupported(): void
    {
        self::assertTrue(PolicyDraftBuilder::supports('terms'));
        self::assertFalse(PolicyDraftBuilder::supports(PolicyType::MARKETING));
        $this->expectException(\InvalidArgumentException::class);
        $this->builder()->build(7, PolicyType::MARKETING);
    }
}
