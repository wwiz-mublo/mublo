<?php
declare(strict_types=1);

namespace Mublo\Contract\Policy;

/**
 * 약관·개인정보처리방침 표준 초안에 들어갈 "사실" 제공 계약
 *
 * 코어 PolicyDraftBuilder 가 소비한다. 패키지·플러그인이 구현해 ContractRegistry 에 1:N 으로 등록한다.
 *
 *   $registry->register(
 *       PolicyFactProviderInterface::class,
 *       'shop',
 *       fn() => new ShopPolicyFacts(...)   // Closure = 지연 생성
 *   );
 *
 * 확장이 꺼져 있으면 등록되지 않으므로 그 확장의 처리 항목도 초안에서 빠진다.
 * 코어는 확장의 테이블을 모른다. 무엇을 모으고 누구에게 맡기는지는 확장이 가장 잘 안다.
 *
 * ── 구현 시 반드시 지킬 것 ──
 *
 * 1. **실제로 하는 처리만 낸다.** 초안은 운영자가 그대로 게시할 수 있는 문서다. 기능이 꺼져 있거나
 *    (예: 비회원 글쓰기를 허용한 게시판이 없음) 설정이 비어 있으면(예: 결제 키 미입력) 그 항목을 내지 않는다.
 * 2. **도메인으로 거른다.** $domainId 의 설정·데이터만 본다.
 * 3. **문장은 짧은 명사구로.** 항목("주문자 이름"), 목적("상품 배송"), 보유기간("회원 탈퇴 시까지")을 표에 그대로
 *    넣는다. 조문 전체를 쓰지 않는다.
 * 4. **가볍게.** 관리자가 버튼을 누를 때마다 불린다. 큰 테이블을 훑지 말고 설정·존재 여부만 본다.
 */
interface PolicyFactProviderInterface
{
    public function policyFacts(int $domainId): PolicyFacts;
}
