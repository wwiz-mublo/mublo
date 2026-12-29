<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Policy;

use Mublo\Service\Member\Policy\PolicyDraftBuilder;
use Mublo\Service\Member\PolicyService;
use Mublo\Service\SiteEditor\Policy\PolicyPreviewOverlay;
use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** policy.update·policy.add — 표준 초안·본문으로 약관을 고치고, 묶음으로 되돌린다(동의가 생기면 거절). */
final class PolicySiteEditTest extends TestCase
{
    private const DOMAIN = 3;

    private SiteEditHarness $site;
    private SiteEditActor $actor;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
        $this->actor = SiteEditActor::api();
        $this->site->settings->seed(self::DOMAIN, 'company', ['name' => '예시상점', 'email' => 'help@example.test']);
        $this->site->settings->seed(self::DOMAIN, 'site', ['site_title' => '예시몰']);
    }

    public function testStandardDraftUpdateBumpsVersionAndRestoreDropsRevision(): void
    {
        $policyId = $this->site->policies->seed(self::DOMAIN, 'privacy');
        $before = $this->site->policies->repository->findById($policyId);
        $plan = SiteEditHarness::plan([SiteEditHarness::op('op_01', 'policy.update', ['policy' => $policyId], [
            'standard_draft' => true,
            'append' => '<p>업종 안내</p>',
        ])]);
        $id = $this->site->engine->validate(self::DOMAIN, $plan, $this->actor)['change_set_id'];

        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->actor);
        $this->assertSame('1.0', $this->site->policies->repository->findById($policyId)?->getPolicyVersion(), '미리보기는 운영 DB 를 바꾸지 않는다');
        $this->assertSame('1.1', $preview['results']['op_01']['version']);
        $warnings = implode("\n", $preview['warnings']);
        $this->assertStringContainsString('개인정보 보호책임자', $warnings, '비어 있는 회사 정보를 알린다');
        $this->assertStringContainsString(PolicyDraftBuilder::DISCLAIMER, $warnings);
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources']['policy:' . $policyId];
        $this->assertSame('policy', $state['resource_type']);
        $this->assertStringContainsString('{#회사명}', $state['after']['values']['content']);
        $this->assertStringEndsWith("<p>업종 안내</p>", trim($state['after']['values']['content']));

        $this->site->engine->apply(self::DOMAIN, $id, $this->actor);
        $after = $this->site->policies->repository->findById($policyId);
        $this->assertSame('1.1', $after?->getPolicyVersion());
        $this->assertSame('privacy', $after->getPolicyType()->value, '고치지 않은 종류·동의 설정은 그대로');
        $this->assertTrue($after->isActive() && $after->isRequired() && $after->showInRegister());
        $this->assertStringContainsString('【입력 필요: 개인정보 보호책임자】', $after->getPolicyContent());
        $this->assertCount(2, $this->site->policies->revisionsOf($policyId));
        $this->assertNotSame($before?->getCurrentRevisionId(), $after->getCurrentRevisionId());

        $this->site->engine->restore(self::DOMAIN, $id, $this->actor);
        $restored = $this->site->policies->repository->findById($policyId);
        $this->assertSame('1.0', $restored?->getPolicyVersion());
        $this->assertSame('<p>기존 본문</p>', $restored->getPolicyContent());
        $this->assertSame($before?->getCurrentRevisionId(), $restored->getCurrentRevisionId());
        $this->assertCount(1, $this->site->policies->revisionsOf($policyId), '이 묶음이 만든 개정본은 지운다 — 같은 버전을 다시 쓸 수 있다');

        // 되돌린 뒤 같은 변경을 다시 적용할 수 있다(1.1 이 비었다)
        $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'policy.update', ['policy' => $policyId], ['standard_draft' => true])], $this->actor);
        $this->assertSame('1.1', $this->site->policies->repository->findById($policyId)?->getPolicyVersion());
    }

    public function testRestoreIsRejectedWhenMembersAgreedToNewRevision(): void
    {
        $policyId = $this->site->policies->seed(self::DOMAIN, 'terms');
        $id = $this->site->applied(self::DOMAIN, [SiteEditHarness::op('op_01', 'policy.update', ['policy' => $policyId], [
            'content' => "새 약관 첫 줄\n\n둘째 문단", 'version' => '2.0',
        ])], $this->actor);
        $this->assertSame('<p>새 약관 첫 줄</p><p>둘째 문단</p>', $this->site->policies->repository->findById($policyId)?->getPolicyContent());
        $this->site->policies->agree(77, $policyId);

        SiteEditHarness::assertRejected(SiteEditErrorCode::RESTORE_RESOURCE_CHANGED, fn () => $this->site->engine->restore(self::DOMAIN, $id, $this->actor));
        $this->assertSame('2.0', $this->site->policies->repository->findById($policyId)?->getPolicyVersion(), '거절하면 아무것도 바뀌지 않는다');
        $this->assertCount(2, $this->site->policies->revisionsOf($policyId));
    }

    public function testAddCreatesMissingTypeAndRestoreRemovesIt(): void
    {
        $preview = null;
        $plan = SiteEditHarness::plan([SiteEditHarness::op('op_01', 'policy.add', [], ['type' => 'privacy', 'standard_draft' => true])]);
        $id = $this->site->engine->validate(self::DOMAIN, $plan, $this->actor)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->actor);
        $this->assertSame('/policy/view/privacy', $preview['results']['op_01']['url']);
        $this->site->engine->apply(self::DOMAIN, $id, $this->actor);

        $policy = $this->site->policies->repository->findByType(self::DOMAIN, 'privacy');
        $this->assertNotNull($policy);
        $this->assertSame('개인정보처리방침', $policy->getPolicyTitle());
        $this->assertSame('privacy', $policy->getSlug());
        $this->assertSame('1.0', $policy->getPolicyVersion());

        $this->site->engine->restore(self::DOMAIN, $id, $this->actor);
        $this->assertNull($this->site->policies->repository->findByType(self::DOMAIN, 'privacy'));
        $this->assertSame([], $this->site->policies->revisionsOf($policy->getPolicyId()));
    }

    public function testAddIsRejectedWhenTypeExistsEvenArchived(): void
    {
        $policyId = $this->site->policies->seed(self::DOMAIN, 'terms');
        $this->site->policies->service->updateField($policyId, 'is_active', 0);
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', 'policy.add', [], ['type' => 'terms', 'standard_draft' => true])]),
            $this->actor
        ));
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function invalidInputs(): iterable
    {
        yield 'standard_draft 와 content 동시' => [['standard_draft' => true, 'content' => '<p>x</p>']];
        yield 'standard_draft false' => [['standard_draft' => false]];
        yield '버전 그대로' => [['content' => '<p>x</p>', 'version' => '1.0']];
        yield '버전 형식' => [['content' => '<p>x</p>', 'version' => 'v2']];
        yield '모르는 값(slug)' => [['slug' => 'x']];
        yield '태그 든 제목' => [['title' => '<b>약관</b>']];
        yield '빈 입력' => [[]];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputsAreRejected(array $input): void
    {
        $policyId = $this->site->policies->seed(self::DOMAIN, 'terms');
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', 'policy.update', ['policy' => $policyId], $input)]),
            $this->actor
        ));
    }

    public function testStandardDraftOnlyForTermsAndPrivacy(): void
    {
        $result = $this->site->policies->service->create(self::DOMAIN, [
            'policy_type' => 'marketing', 'slug' => 'marketing', 'title' => '마케팅', 'content' => '<p>x</p>', 'version' => '1.0',
        ]);
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', 'policy.update', ['policy' => (int) $result->get('policy_id')], ['standard_draft' => true])]),
            $this->actor
        ));
    }

    public function testOtherDomainPolicyIsNotFound(): void
    {
        $policyId = $this->site->policies->seed(9, 'terms');
        SiteEditHarness::assertRejected(SiteEditErrorCode::TARGET_NOT_FOUND, fn () => $this->site->engine->validate(
            self::DOMAIN,
            SiteEditHarness::plan([SiteEditHarness::op('op_01', 'policy.update', ['policy' => $policyId], ['title' => '새 제목'])]),
            $this->actor
        ));
    }

    public function testPreviewOverlayShowsChangedAndCreatedPolicies(): void
    {
        $termsId = $this->site->policies->seed(self::DOMAIN, 'terms');
        $plan = SiteEditHarness::plan([
            SiteEditHarness::op('op_01', 'policy.update', ['policy' => $termsId], ['content' => '<p>미리 볼 약관</p>']),
            SiteEditHarness::op('op_02', 'policy.add', [], ['type' => 'privacy', 'content' => '<p>새 방침</p>']),
        ]);
        $id = $this->site->engine->validate(self::DOMAIN, $plan, $this->actor)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $this->actor);
        $resources = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources'];
        $policyResources = array_filter($resources, static fn (array $r): bool => $r['resource_type'] === 'policy');

        $overlay = new PolicyPreviewOverlay($this->site->policies->overlay);
        $this->assertTrue($overlay->load(self::DOMAIN, $policyResources)->isSuccess());
        $service = $this->site->policies->service;

        $this->assertSame('<p>미리 볼 약관</p>', $service->findBySlug(self::DOMAIN, 'terms')?->getPolicyContent());
        $register = $service->getRegisterPolicies(self::DOMAIN);
        $this->assertSame(['terms', 'privacy'], array_map(static fn ($p) => $p->getPolicyType()->value, $register));
        $this->assertLessThan(0, $register[1]->getPolicyId(), '새 정책은 임시 ID');
        $documents = $service->registerDocuments(self::DOMAIN);
        $this->assertSame(0, $documents[0]->revisionId, '미리보기 문서는 개정본이 없다');
        $this->assertSame('<p>미리 볼 약관</p>', $documents[0]->content);

        $overlay->clear();
        $this->assertSame('<p>기존 본문</p>', $service->findBySlug(self::DOMAIN, 'terms')?->getPolicyContent());
        $this->assertCount(1, $service->getRegisterPolicies(self::DOMAIN));
    }

    public function testNextVersion(): void
    {
        $this->assertSame('1.1', PolicyService::nextVersion('1.0'));
        $this->assertSame('1.10', PolicyService::nextVersion('1.9'));
        $this->assertSame('3', PolicyService::nextVersion('2'));
    }
}
