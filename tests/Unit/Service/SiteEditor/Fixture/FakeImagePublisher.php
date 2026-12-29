<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteImagePublisherInterface;

/** 사이트 이미지 게시기 대역 — 자료 1~99 는 이미지, 404 는 없음. 만든 주소는 /storage/D{도메인}/site/ai/a{자료}-{용도}.png */
final class FakeImagePublisher implements SiteImagePublisherInterface
{
    /** @var list<array{int, int, string}> publish 호출(도메인, 자료, 용도) */
    public array $published = [];

    public function publish(int $domainId, int $assetId, string $profile): array
    {
        $this->assertPublishable($domainId, $assetId);
        $this->published[] = [$domainId, $assetId, $profile];
        return [
            'url' => "/storage/D{$domainId}/site/ai/a{$assetId}-{$profile}.png",
            'width' => 800,
            'height' => 400,
            'warnings' => $assetId === 99 ? ["{$profile}: 원본이 작습니다."] : [],
        ];
    }

    public function assertPublishable(int $domainId, int $assetId): void
    {
        if ($assetId < 1 || $assetId >= 100) {
            throw new SiteEditorOperationRejectedException('TARGET_NOT_FOUND', "AI 자산 {$assetId} 를 찾을 수 없습니다.", 'asset:' . $assetId);
        }
    }
}
