<?php
declare(strict_types=1);

namespace Tests\Unit\Service\Block;

use Mublo\Core\Result\Result;
use Mublo\Entity\Block\BlockPage;
use Mublo\Repository\Block\BlockPageRepository;
use Mublo\Service\Block\BlockPageMutationGateway;
use Mublo\Service\Block\BlockPageService;
use PHPUnit\Framework\TestCase;

/**
 * 저장 경로(관리자 폼 정규화)는 빠진 사용 여부 키를 0 으로 저장한다 — 게이트웨이가 "넘긴 키만 바꾼다"를 지키는지 본다.
 */
final class BlockPageMutationGatewayTest extends TestCase
{
    public function testNewPageKeepsDatabaseDefaultsForFlagsNotGiven(): void
    {
        $service = $this->createMock(BlockPageService::class);
        $service->expects($this->once())->method('createPage')
            ->with(1, ['page_code' => 'about', 'page_title' => '소개', 'use_header' => 0, 'use_footer' => 1, 'is_active' => 1, 'sidebar_left_mobile' => 0, 'sidebar_right_mobile' => 0])
            ->willReturn(Result::success('', ['page_id' => 3]));
        $gateway = new BlockPageMutationGateway($service, $this->createStub(BlockPageRepository::class));

        $this->assertTrue($gateway->createPage(1, ['page_code' => 'about', 'page_title' => '소개', 'use_header' => 0])->isSuccess());
    }

    public function testUpdateKeepsCurrentFlagsAndNeverChangesTheCode(): void
    {
        $repository = $this->createStub(BlockPageRepository::class);
        $repository->method('find')->willReturn(BlockPage::fromArray([
            'page_id' => 3, 'domain_id' => 1, 'page_code' => 'about', 'page_title' => '소개',
            'use_header' => 0, 'use_footer' => 1, 'is_active' => 1, 'sidebar_left_mobile' => 1, 'sidebar_right_mobile' => 0,
        ]));
        $service = $this->createMock(BlockPageService::class);
        $service->expects($this->once())->method('updatePage')
            ->with(3, ['page_title' => '회사 소개', 'is_active' => 0, 'use_header' => 0, 'use_footer' => 1, 'sidebar_left_mobile' => 1, 'sidebar_right_mobile' => 0], 1, null)
            ->willReturn(Result::success());
        $gateway = new BlockPageMutationGateway($service, $repository);

        $this->assertTrue($gateway->updatePage(1, 3, ['page_title' => '회사 소개', 'is_active' => 0, 'page_code' => 'x'])->isSuccess());
        $this->assertTrue($gateway->updatePage(2, 3, ['page_title' => '다른 사이트'])->isFailure());
    }
}
