<?php
declare(strict_types=1);

namespace Mublo\Service\Member\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Repository\Domain\DomainRepository;
use Mublo\Repository\Member\MemberFieldRepository;

/**
 * 코어 회원 기능이 실제로 처리하는 개인정보.
 *
 * 무엇을 모으는지는 이 사이트의 설정에서 읽는다: 아이디 방식(이메일 아이디), 닉네임 사용(필수·선택·숨김),
 * 회원 추가 필드 중 가입 화면에 보이는 것, 회원 활동 기록 사용 여부와 보관 일수.
 * 저장 방식이 바뀌면(예: 탈퇴 시 보존 항목) 이 클래스도 같이 고친다 — MemberService::withdraw, LoginAttemptService.
 */
final class MemberPolicyFactProvider implements PolicyFactProviderInterface
{
    public function __construct(
        private readonly DomainRepository $domains,
        private readonly MemberFieldRepository $fields,
    ) {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        $domain = $this->domains->findById($domainId);

        $required = [$domain?->isUseEmailAsUserId() ? '이메일(아이디)' : '아이디', '비밀번호'];
        $optional = [];
        $nickname = $domain?->getNicknameMode() ?? 'required';
        if ($nickname === 'required') {
            $required[] = '닉네임';
        } elseif ($nickname === 'optional') {
            $optional[] = '닉네임';
        }
        foreach ($this->fields->findSignupVisibleByDomain($domainId) as $field) {
            $label = trim((string) ($field['field_label'] ?? ''));
            if ($label === '') {
                continue;
            }
            if (!empty($field['is_required'])) {
                $required[] = $label;
            } else {
                $optional[] = $label;
            }
        }

        $collections = [
            new PrivacyCollection('회원 가입 및 회원 관리', $required, '회원 탈퇴 시까지'),
        ];
        if ($optional !== []) {
            $collections[] = new PrivacyCollection('회원 가입 및 회원 관리', $optional, '회원 탈퇴 시까지', false);
        }
        $collections[] = new PrivacyCollection(
            '로그인 관리 및 부정 이용 방지',
            ['최근 로그인 일시', '최근 로그인 IP'],
            '회원 탈퇴 시까지'
        );
        $collections[] = new PrivacyCollection(
            '반복 로그인 시도 차단',
            ['로그인 시도 아이디', '접속 IP', '시도 일시'],
            '24시간'
        );
        $collections[] = new PrivacyCollection(
            '탈퇴 회원의 아이디 재사용 방지 및 분쟁 대응',
            ['아이디', '가입일', '탈퇴일', '탈퇴 사유'],
            '탈퇴 후 아이디 재사용 방지에 필요한 기간'
        );
        if ($domain?->isMemberActivityLogEnabled()) {
            $days = $domain->getMemberActivityRetentionDays();
            $collections[] = new PrivacyCollection(
                '회원별 이용 기록 제공(최근 본 페이지)',
                ['본 페이지 주소·제목', '열람 일시'],
                "{$days}일(회원 탈퇴 시 즉시 삭제)"
            );
        }

        return new PolicyFacts(
            features: [PolicyFacts::FEATURE_MEMBERSHIP],
            collections: $collections,
            cookies: [
                '로그인 상태 유지와 보안을 위한 세션 쿠키',
                '화면 모드(밝게·어둡게) 기억 — 브라우저 저장소에만 저장되며 서버로 보내지 않습니다',
            ],
        );
    }
}
