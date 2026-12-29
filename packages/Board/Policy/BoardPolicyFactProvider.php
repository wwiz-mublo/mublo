<?php
declare(strict_types=1);

namespace Mublo\Packages\Board\Policy;

use Mublo\Contract\Policy\PolicyFactProviderInterface;
use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Contract\Policy\PrivacyCollection;
use Mublo\Infrastructure\Database\Database;

/**
 * 게시판이 처리하는 개인정보 — 코어 약관·처리방침 표준 초안이 소비한다(PolicyFactProviderInterface 참고 구현).
 *
 * 사용 중인 게시판이 없으면 아무것도 내지 않는다. 비회원이 글이나 댓글을 쓸 수 있는 게시판이 있을 때만
 * 비회원 이름·비밀번호를 더한다(레벨 0 = 비회원, BoardPermissionService 와 같은 판정).
 */
final class BoardPolicyFactProvider implements PolicyFactProviderInterface
{
    public function __construct(private readonly Database $db)
    {
    }

    public function policyFacts(int $domainId): PolicyFacts
    {
        $row = $this->db->selectOne(
            'SELECT COUNT(*) AS boards,
                    SUM(CASE WHEN write_level = 0 OR (use_comment = 1 AND comment_level = 0) THEN 1 ELSE 0 END) AS guest_boards
               FROM board_configs
              WHERE domain_id = ? AND is_active = 1',
            [$domainId]
        );
        if ((int) ($row['boards'] ?? 0) === 0) {
            return new PolicyFacts();
        }

        $collections = [
            new PrivacyCollection(
                '게시판 이용(게시물 작성·관리, 부정 이용 방지)',
                ['작성자 이름(닉네임)', '게시물·댓글 내용과 첨부파일', '작성 IP', '작성 일시'],
                '게시물 삭제 시까지(회원 탈퇴 후에도 직접 지우지 않은 게시물은 남습니다)'
            ),
        ];
        if ((int) ($row['guest_boards'] ?? 0) > 0) {
            $collections[] = new PrivacyCollection(
                '비회원 게시물 작성·수정·삭제 본인 확인',
                ['비회원 작성자 이름', '비밀번호(암호화하여 저장)'],
                '게시물 삭제 시까지'
            );
        }

        return new PolicyFacts(
            features: [PolicyFacts::FEATURE_POSTS],
            collections: $collections,
            cookies: ['게시물 조회수 중복 집계 방지(당일 자정까지)'],
        );
    }
}
