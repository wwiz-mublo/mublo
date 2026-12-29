<?php
declare(strict_types=1);

namespace Mublo\Service\Member\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Enum\Policy\PolicyType;
use Mublo\Repository\Domain\DomainRepository;

/**
 * 이용약관·개인정보처리방침 표준 초안 생성기 (AI 없음, 규칙 기반)
 *
 * 문구는 views/Policy/Draft/{terms,privacy}.php 틀에 고정돼 있고, 사이트마다 다른 부분만 채운다.
 * - 회사 정보는 값을 박지 않고 치환 변수({#회사명} 등)로 쓴다 → 회사 정보를 고치면 게시된 문서도 따라 바뀐다.
 *   값이 비어 있으면 변수 대신 【입력 필요: …】 를 넣고 missing 에 올린다(저장은 막지 않는다).
 * - 처리 항목·위탁·보유기간은 코어 회원 사실 + 켜진 확장이 낸 사실(PolicyFactProviderInterface)로 채운다.
 *
 * 결과는 결정적이다: 같은 설정이면 같은 본문. 법률 자문이 아니므로 운영자 검토를 전제로 한다(notes).
 */
class PolicyDraftBuilder
{
    /** 회사 정보 키 → [치환 변수, 이름] */
    public const COMPANY_FIELDS = [
        'name' => ['{#회사명}', '회사명(상호)'],
        'owner' => ['{#대표자}', '대표자'],
        'tel' => ['{#전화번호}', '대표 전화번호'],
        'email' => ['{#이메일}', '대표 이메일'],
        'address' => ['{#주소}', '사업장 주소'],
        'business_number' => ['{#사업자등록번호}', '사업자등록번호'],
        'tongsin_number' => ['{#통신판매업신고번호}', '통신판매업 신고번호'],
        'privacy_officer' => ['{#책임자}', '개인정보 보호책임자'],
        'privacy_email' => ['{#책임자이메일}', '개인정보 보호책임자 이메일'],
    ];

    public const DISCLAIMER = '법률 자문이 아닌 표준 초안입니다. 사이트에서 실제로 하는 처리와 맞는지 검토한 뒤 게시하세요.';

    private string $templateDir;

    public function __construct(
        private readonly DomainRepository $domains,
        private readonly MemberPolicyFactProvider $memberFacts,
        private readonly ?ContractRegistry $registry = null,
        ?string $templateDir = null,
    ) {
        $this->templateDir = $templateDir ?? (defined('MUBLO_VIEW_PATH') ? MUBLO_VIEW_PATH : dirname(__DIR__, 4) . '/views') . '/Policy/Draft';
    }

    /** 표준 초안을 만들 수 있는 정책 타입인지 */
    public static function supports(PolicyType|string $type): bool
    {
        $value = $type instanceof PolicyType ? $type->value : $type;
        return in_array($value, [PolicyType::TERMS->value, PolicyType::PRIVACY->value], true);
    }

    /**
     * @return array{
     *   type: string, title: string, content: string,
     *   missing: list<array{field: string, label: string}>,
     *   notes: list<string>
     * }
     */
    public function build(int $domainId, PolicyType $type): array
    {
        if (!self::supports($type)) {
            throw new \InvalidArgumentException('Standard drafts exist for terms and privacy only.');
        }

        $domain = $this->domains->findById($domainId);
        if ($domain === null) {
            throw new \InvalidArgumentException('Unknown domain: ' . $domainId);
        }
        $company = $domain->getCompanyConfig();
        $siteTitle = trim($domain->getSiteTitle());

        $notes = [self::DISCLAIMER];
        $facts = $this->collectFacts($domainId, $notes);

        $missing = [];
        $var = function (string $field, ?string $fallback = null) use ($company, &$missing): string {
            if (trim((string) ($company[$field] ?? '')) !== '') {
                return self::COMPANY_FIELDS[$field][0];
            }
            if ($fallback !== null && trim((string) ($company[$fallback] ?? '')) !== '') {
                return self::COMPANY_FIELDS[$fallback][0];
            }
            $label = self::COMPANY_FIELDS[$field][1];
            $missing[$field] = ['field' => $field, 'label' => $label];
            return '【입력 필요: ' . $label . '】';
        };
        $site = function () use ($siteTitle, &$missing): string {
            if ($siteTitle !== '') {
                return '{#사이트명}';
            }
            $missing['site_title'] = ['field' => 'site_title', 'label' => '사이트 이름'];
            return '【입력 필요: 사이트 이름】';
        };

        $content = $this->render($type->value, [
            'facts' => $facts,
            'has' => static fn(string $feature): bool => in_array($feature, $facts->features, true),
            'var' => $var,
            'site' => $site,
            'e' => static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'),
        ]);

        if ($type === PolicyType::PRIVACY) {
            if ($facts->processors === []) {
                $notes[] = '처리 위탁이 없다고 적었습니다. 서버 호스팅·메일 발송 등을 외부 업체에 맡기고 있다면 위탁 항목을 직접 더하세요.';
            } else {
                $notes[] = '위탁 항목은 사용 중인 확장이 아는 업체만 적었습니다. 서버 호스팅·메일 발송 업체 등 빠진 곳이 있으면 직접 더하세요.';
            }
            $notes[] = '만 14세 미만 아동의 가입을 받지 않는다고 적었습니다. 받는다면 법정대리인 동의 절차를 갖추고 해당 조항을 고치세요.';
        } else {
            $notes[] = '이용약관을 바꿔 게시할 때는 시행 7일 전(이용자에게 불리한 변경은 30일 전)부터 공지해야 합니다.';
        }
        if ($missing !== []) {
            $notes[] = '【입력 필요】 표시는 사이트 설정 > 회사 정보에 값을 넣은 뒤 초안을 다시 불러오면 치환 변수로 바뀝니다.';
        }

        return [
            'type' => $type->value,
            'title' => $type === PolicyType::TERMS ? '이용약관' : '개인정보처리방침',
            'content' => trim($content) . "\n",
            'missing' => array_values($missing),
            'notes' => $notes,
        ];
    }

    /**
     * 이용약관·처리방침 초안에 들어갈 회사 정보 중 비어 있는 것(두 문서 합집합) — 사이트 편집 스냅샷용.
     *
     * @return list<array{field: string, label: string}>
     */
    public function missingFacts(int $domainId): array
    {
        $missing = [];
        foreach ([PolicyType::TERMS, PolicyType::PRIVACY] as $type) {
            foreach ($this->build($domainId, $type)['missing'] as $item) {
                $missing[$item['field']] = $item;
            }
        }
        return array_values($missing);
    }

    /**
     * 코어 회원 사실을 먼저, 켜진 확장의 사실을 키 순서로 합친다. 확장 하나가 실패해도 초안은 만든다.
     *
     * @param list<string> $notes
     */
    private function collectFacts(int $domainId, array &$notes): PolicyFacts
    {
        $parts = [$this->memberFacts->policyFacts($domainId)];

        $keys = $this->registry?->keys(PolicyFactProviderInterface::class) ?? [];
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            try {
                $provider = $this->registry?->get(PolicyFactProviderInterface::class, $key);
                if ($provider instanceof PolicyFactProviderInterface) {
                    $parts[] = $provider->policyFacts($domainId);
                }
            } catch (\Throwable $e) {
                error_log("[PolicyDraft] fact provider '{$key}' failed: " . $e->getMessage());
                $notes[] = "확장 '{$key}' 의 처리 항목을 읽지 못해 초안에서 빠졌습니다. 해당 기능의 처리 내용을 직접 확인하세요.";
            }
        }

        return self::merge($parts);
    }

    /** @param list<PolicyFacts> $parts */
    public static function merge(array $parts): PolicyFacts
    {
        $features = $collections = $legal = $processors = $thirdParties = $cookies = [];
        foreach ($parts as $part) {
            array_push($features, ...$part->features);
            array_push($collections, ...$part->collections);
            array_push($legal, ...$part->legalRetentions);
            array_push($processors, ...$part->processors);
            array_push($thirdParties, ...$part->thirdParties);
            array_push($cookies, ...$part->cookies);
        }

        return new PolicyFacts(
            array_values(array_intersect(PolicyFacts::features(), $features)),
            $collections,
            $legal,
            $processors,
            $thirdParties,
            $cookies,
        );
    }

    /** @param array<string, mixed> $vars */
    private function render(string $type, array $vars): string
    {
        $file = $this->templateDir . '/' . $type . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Policy draft template missing: ' . $type);
        }

        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                include $__file;
            })($file, $vars);
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $e;
        }
    }
}
