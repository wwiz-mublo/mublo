<?php
declare(strict_types=1);

namespace Tests\Board\Unit\Policy;

use Mublo\Contract\Policy\PolicyFacts;
use Mublo\Infrastructure\Database\Database;
use Mublo\Packages\Board\Policy\BoardPolicyFactProvider;
use PHPUnit\Framework\TestCase;

final class BoardPolicyFactProviderTest extends TestCase
{
    private function facts(?array $row): PolicyFacts
    {
        $db = $this->createMock(Database::class);
        $db->method('selectOne')->willReturn($row);
        return (new BoardPolicyFactProvider($db))->policyFacts(7);
    }

    public function testNoActiveBoardMeansNoFacts(): void
    {
        $facts = $this->facts(['boards' => 0, 'guest_boards' => null]);

        self::assertSame([], $facts->features);
        self::assertSame([], $facts->collections);
    }

    public function testMemberOnlyBoardsDeclarePostsWithoutGuestPassword(): void
    {
        $facts = $this->facts(['boards' => 2, 'guest_boards' => 0]);

        self::assertSame([PolicyFacts::FEATURE_POSTS], $facts->features);
        self::assertCount(1, $facts->collections);
        self::assertContains('작성 IP', $facts->collections[0]->items);
        self::assertNotEmpty($facts->cookies);
    }

    public function testGuestBoardsAddGuestCredentials(): void
    {
        $facts = $this->facts(['boards' => 2, 'guest_boards' => 1]);

        self::assertCount(2, $facts->collections);
        self::assertContains('비밀번호(암호화하여 저장)', $facts->collections[1]->items);
    }
}
