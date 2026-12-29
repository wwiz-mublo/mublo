<?php
declare(strict_types=1);

namespace Mublo\Plugin\Qna\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;

/**
 * 1:1 문의가 받는 개인정보 — 코어 약관·처리방침 표준 초안이 소비한다.
 *
 * 문의는 회원만 쓰고(회원 정보는 코어가 이미 적는다) 작성자 본인과 운영자만 본다.
 * 작성자 이름은 로그인한 회원 정보에서 옮겨 적고, 작성 IP 가 함께 남는다(QnaController::store).
 */
final class QnaPolicyFactProvider implements PolicyFactProviderInterface
{
    public function policyFacts(int $domainId): PolicyFacts
    {
        return new PolicyFacts(
            collections: [
                new PrivacyCollection(
                    '문의 접수와 답변',
                    ['작성자 이름', '문의 유형·제목·내용', '첨부파일', '작성 IP', '작성 일시'],
                    '문의 삭제 시까지'
                ),
            ],
        );
    }
}
