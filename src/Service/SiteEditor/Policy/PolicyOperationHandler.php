<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Policy;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorRichText;
use Mublo\Core\Result\Result;
use Mublo\Entity\Member\Policy;
use Mublo\Enum\Policy\PolicyType;
use Mublo\Repository\Member\PolicyRepository;
use Mublo\Service\Member\Policy\PolicyDraftBuilder;
use Mublo\Service\Member\PolicyService;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * policy.update·policy.add 도구 — 이용약관·개인정보처리방침과 그 밖의 약관 본문을 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | policy.update | {policy: 정책ID} | {standard_draft?: true \| content?: HTML, append?: HTML, title?, version?, is_active?} |
 * | policy.add | {} | {type: "terms"\|"privacy", standard_draft: true \| content: HTML, append?, title?, version?, is_active?} |
 *
 * - standard_draft 는 서버가 표준 초안(PolicyDraftBuilder)으로 본문을 만든다 — AI 가 긴 법률 문서를 쓰지 않게 한다.
 *   append 는 그 뒤에 붙일 업종 문구 등이다. content·append 는 FAQ 답변과 같은 정화를 거친다.
 * - 본문·제목을 바꾸고 version 을 주지 않으면 한 단계 올린다(1.0 → 1.1). 저장은 관리자 화면과 같은 PolicyService 로
 *   하므로 바뀔 때마다 새 개정본이 생긴다. policy.add 는 그 타입의 정책이 없을 때만(보관한 것 포함) 된다.
 * - 정책 삭제·필수 동의·가입 화면 표시·주소(slug)는 도구에 없다.
 */
final class PolicyOperationHandler implements SiteEditorOperationHandlerInterface
{
    public const TOOLS = ['policy.update', 'policy.add'];

    private const UPDATE_KEYS = ['standard_draft', 'content', 'append', 'title', 'version', 'is_active'];
    private const ADD_KEYS = ['type', ...self::UPDATE_KEYS];

    public const CONTENT_MAX = 100000;
    public const APPEND_MAX = 10000;
    private const TITLE_MAX = 200;

    /** 변경 기록·미리보기·되돌리기에 남기는 정책 값 */
    public const ROW_FIELDS = [
        'policy_type', 'slug', 'title', 'content', 'version', 'current_revision_id',
        'is_required', 'is_active', 'show_in_register', 'sort_order',
    ];

    /** 만든 정책은 다른 자원보다 뒤에 지운다. */
    public const CREATED_RESTORE_PHASE = 30;

    public function __construct(
        private readonly PolicyService $policies,
        private readonly PolicyRepository $repository,
        private readonly PolicyDraftBuilder $drafts,
    ) {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true);
    }

    public function priority(): int
    {
        return 0;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        $domainId = $context->domainId;

        if ($tool === 'policy.add') {
            if ($target !== []) {
                throw $this->invalid('policy.add 의 target 은 {} 입니다.');
            }
            $this->assertKeys($input, self::ADD_KEYS);
            $type = $input['type'] ?? null;
            if (!is_string($type) || !PolicyDraftBuilder::supports($type)) {
                throw $this->invalid('policy.add 의 type 은 "terms"(이용약관) 또는 "privacy"(개인정보처리방침)입니다.');
            }
            if ($this->repository->existsByType($domainId, $type)) {
                throw $this->invalid("이 사이트에는 이미 {$type} 정책이 있습니다(보관한 것 포함). policy.update 로 고치세요.");
            }
            if (!array_key_exists('standard_draft', $input) && !array_key_exists('content', $input)) {
                throw $this->invalid('policy.add 에는 standard_draft: true 또는 content 가 필요합니다.');
            }
            $this->assertInput($input, null);
            return $operation;
        }

        if (array_keys($target) !== ['policy']) {
            throw $this->invalid('policy.update 의 target 은 {policy} 입니다.');
        }
        $this->assertKeys($input, self::UPDATE_KEYS);
        if ($input === []) {
            throw $this->invalid('policy.update 에는 고칠 내용이 필요합니다.');
        }
        $policy = ReferenceResolver::containsReference($target['policy']) ? null : $this->policy($domainId, $target['policy']);
        $this->assertInput($input, $policy);
        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지난다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('policy.* operations must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $domainId = $context->domainId;
        $input = (array) $operation['input'];
        $warnings = [];

        if ($operation['tool'] === 'policy.add') {
            $type = PolicyType::from((string) $input['type']);
            [$content, $draftTitle] = $this->content($domainId, $type, null, $input, $warnings);
            $title = isset($input['title']) ? trim((string) $input['title']) : ($draftTitle ?? $type->label());
            // 미리보기와 적용이 같은 주소가 되도록 정해진 순서로 빈 주소를 고른다(제목 기반 자동 주소는 무작위가 섞인다).
            $slug = $type->value;
            for ($n = 2; $this->repository->existsBySlug($domainId, $slug); $n++) {
                $slug = $type->value . '-' . $n;
            }
            $created = $this->ensure($this->policies->create($domainId, [
                'policy_type' => $type->value,
                'slug' => $slug,
                'title' => $title,
                'content' => $content,
                'version' => (string) ($input['version'] ?? '1.0'),
                'is_required' => 1,
                'is_active' => ($input['is_active'] ?? true) ? 1 : 0,
                'show_in_register' => 1,
            ], $mutation));
            $policy = $this->policy($domainId, (int) $created->get('policy_id'));
            $warnings = [...$warnings, ...self::alwaysWarnings($policy)];
            return new SiteEditorOperationResult(
                ['policy_id' => $policy->getPolicyId(), 'slug' => $policy->getSlug(), 'url' => '/policy/view/' . $policy->getSlug(), 'version' => $policy->getPolicyVersion()],
                [self::change($policy, null)],
                $warnings
            );
        }

        $policy = $this->policy($domainId, ((array) $operation['target'])['policy']);
        $before = self::row($policy);
        [$content, $draftTitle] = $this->content($domainId, $policy->getPolicyType(), $policy, $input, $warnings);
        $title = isset($input['title']) ? trim((string) $input['title']) : $policy->getPolicyTitle();
        $documentChanged = $content !== $policy->getPolicyContent() || $title !== $policy->getPolicyTitle();
        $version = isset($input['version'])
            ? (string) $input['version']
            : ($documentChanged ? PolicyService::nextVersion($policy->getPolicyVersion()) : $policy->getPolicyVersion());

        // PolicyService::update 는 관리자 폼처럼 빠진 체크박스를 꺼짐으로, 빠진 종류를 custom 으로 저장한다
        // — 고치지 않는 값도 지금 값 그대로 함께 넘긴다.
        $data = [
            'policy_type' => $policy->getPolicyType()->value,
            'title' => $title,
            'content' => $content,
            'version' => $version,
            'is_required' => $policy->isRequired() ? 1 : 0,
            'is_active' => (array_key_exists('is_active', $input) ? $input['is_active'] : $policy->isActive()) ? 1 : 0,
            'show_in_register' => $policy->showInRegister() ? 1 : 0,
            'sort_order' => $policy->getSortOrder(),
        ];
        if (!$documentChanged && $version === $policy->getPolicyVersion() && !array_key_exists('is_active', $input)) {
            $warnings[] = '본문과 제목이 지금과 같아 바꾸지 않았습니다.';
        }
        $this->ensure($this->policies->update($policy->getPolicyId(), $data, $mutation));
        $after = $this->policy($domainId, $policy->getPolicyId());
        if ($documentChanged) {
            $warnings = [...$warnings, ...self::alwaysWarnings($after)];
        }

        return new SiteEditorOperationResult(
            ['policy_id' => $after->getPolicyId(), 'version' => $after->getPolicyVersion(), 'updated' => array_keys($input)],
            [self::change($after, $before)],
            $warnings
        );
    }

    /**
     * 변경 기록·미리보기용 정책 값.
     *
     * @return array<string, mixed>
     */
    public static function row(Policy $policy): array
    {
        return array_intersect_key($policy->toArray(), array_flip(self::ROW_FIELDS));
    }

    /**
     * 새 본문과 (표준 초안이면) 초안 제목.
     *
     * @param array<string, mixed> $input
     * @param list<string> $warnings
     * @return array{0:string,1:?string}
     */
    private function content(int $domainId, PolicyType $type, ?Policy $policy, array $input, array &$warnings): array
    {
        $title = null;
        if (($input['standard_draft'] ?? false) === true) {
            $draft = $this->drafts->build($domainId, $type);
            $content = $draft['content'];
            $title = $draft['title'];
            if ($draft['missing'] !== []) {
                $warnings[] = '비어 있는 회사 정보가 본문에 【입력 필요】로 들어갔습니다: '
                    . implode(', ', array_column($draft['missing'], 'label')) . ' — company.update 로 채운 뒤 표준 초안을 다시 만드세요.';
            }
            foreach ($draft['notes'] as $note) {
                if ($note !== PolicyDraftBuilder::DISCLAIMER) {
                    $warnings[] = $note;
                }
            }
        } elseif (array_key_exists('content', $input)) {
            $content = SiteEditorRichText::clean($input['content'], 'content', self::CONTENT_MAX, $warnings);
        } else {
            $content = $policy?->getPolicyContent() ?? '';
        }
        if (array_key_exists('append', $input)) {
            $content = rtrim($content) . "\n" . SiteEditorRichText::clean($input['append'], 'append', self::APPEND_MAX, $warnings);
        }
        return [$content, $title];
    }

    /** @return list<string> */
    private static function alwaysWarnings(Policy $policy): array
    {
        $warnings = [PolicyDraftBuilder::DISCLAIMER];
        if ($policy->getPolicyType() === PolicyType::TERMS) {
            $warnings[] = '이용약관 변경은 시행 7일 전(이용자에게 불리한 변경은 30일 전)부터 공지해야 합니다.';
        }
        return $warnings;
    }

    /**
     * @param array<string, mixed>|null $before 새로 만든 정책이면 null
     * @return array<string, mixed>
     */
    private static function change(Policy $policy, ?array $before): array
    {
        return [
            'resource_id' => PolicyService::resourceId($policy->getPolicyId()),
            'resource_type' => 'policy',
            'restore_phase' => $before === null ? self::CREATED_RESTORE_PHASE : 0,
            'policy_id' => $policy->getPolicyId(),
            'before' => $before === null ? null : ['values' => $before],
            // 미리보기 overlay 가 약관 화면·가입 동의 화면을 그린다.
            'after' => ['values' => self::row($policy)],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $allowed
     * @throws SiteEditorOperationRejectedException
     */
    private function assertKeys(array $input, array $allowed): void
    {
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) {
            throw $this->invalid('정책 도구에서 쓸 수 없는 값입니다: ' . implode(', ', $unknown)
                . ' (삭제·필수 동의·가입 화면 표시·주소는 관리자 약관 화면에서 바꿉니다)');
        }
    }

    /**
     * @param array<string, mixed> $input
     * @throws SiteEditorOperationRejectedException
     */
    private function assertInput(array $input, ?Policy $policy): void
    {
        if (array_key_exists('standard_draft', $input)) {
            if ($input['standard_draft'] !== true) {
                throw $this->invalid('standard_draft 는 true 만 씁니다.');
            }
            if (array_key_exists('content', $input)) {
                throw $this->invalid('standard_draft 와 content 는 함께 쓸 수 없습니다. 표준 초안에 덧붙일 문구는 append 로 주세요.');
            }
            if ($policy !== null && !PolicyDraftBuilder::supports($policy->getPolicyType())) {
                throw $this->invalid('표준 초안은 이용약관과 개인정보처리방침에만 있습니다.');
            }
        }
        foreach (['content' => self::CONTENT_MAX, 'append' => self::APPEND_MAX] as $field => $max) {
            if (array_key_exists($field, $input)) {
                $ignored = [];
                SiteEditorRichText::clean($input[$field], $field, $max, $ignored);
            }
        }
        if (array_key_exists('title', $input)) {
            $title = $input['title'];
            if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > self::TITLE_MAX
                || preg_match('/[<>\x00-\x1F\x7F]/', $title) === 1) {
                throw $this->invalid('title 은 태그·줄바꿈 없는 1~' . self::TITLE_MAX . '자 글입니다.');
            }
        }
        if (array_key_exists('version', $input)) {
            $version = $input['version'];
            if (!is_string($version) || preg_match('/^\d+(\.\d+){0,3}$/D', $version) !== 1 || strlen($version) > 20) {
                throw $this->invalid('version 은 "1.1" 처럼 숫자와 점으로 된 값입니다. 주지 않으면 한 단계 올립니다.');
            }
            if ($policy !== null && !version_compare($version, $policy->getPolicyVersion(), '>')) {
                throw $this->invalid("version 은 지금 버전({$policy->getPolicyVersion()})보다 높아야 합니다. 주지 않으면 한 단계 올립니다.");
            }
        }
        if (array_key_exists('is_active', $input) && !is_bool($input['is_active'])) {
            throw $this->invalid('is_active 는 true/false 입니다.');
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function policy(int $domainId, mixed $policyId): Policy
    {
        $policy = is_int($policyId) && $policyId > 0 ? $this->repository->findById($policyId) : null;
        if ($policy === null || $policy->getDomainId() !== $domainId) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::TARGET_NOT_FOUND,
                '정책을 찾을 수 없습니다: ' . json_encode($policyId),
                is_int($policyId) ? PolicyService::resourceId($policyId) : ''
            );
        }
        return $policy;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
