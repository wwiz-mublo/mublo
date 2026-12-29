<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Frame;

use Mublo\Service\SiteEditor\SiteEditActor;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness;

/** frame.update·frame.revert — 헤더·푸터를 게시·해제하고, 묶음으로 되돌린다. */
final class FrameSiteEditTest extends TestCase
{
    private const DOMAIN = 3;

    private SiteEditHarness $site;

    protected function setUp(): void
    {
        $this->site = new SiteEditHarness();
    }

    public function testUpdateFromSkinPublishesOnApplyAndRestoreReturnsToSkin(): void
    {
        $actor = SiteEditActor::api();
        $plan = SiteEditHarness::plan([$this->update('header', '<header>새 헤더</header>', '.a{color:red}')]);
        $id = $this->site->engine->validate(self::DOMAIN, $plan, $actor)['change_set_id'];

        $preview = $this->site->engine->preview(self::DOMAIN, $id, $actor);
        $this->assertNull($this->site->frameStore->find(self::DOMAIN, 'header'), '미리보기는 운영 DB 를 바꾸지 않는다');
        $this->assertSame([], $this->flag());
        $this->assertSame(['part' => 'header', 'source' => 'override'], $preview['results']['op_01']);
        $state = $this->site->engine->previewState(self::DOMAIN, $preview['preview_token'])['state']['resources']['frame:header'];
        $this->assertSame('frame', $state['resource_type']);
        $this->assertSame('published', $state['after']['status']);
        $this->assertSame('<header>새 헤더</header>', $state['after']['html']);

        $this->site->engine->apply(self::DOMAIN, $id, $actor);
        $row = $this->site->frameStore->find(self::DOMAIN, 'header');
        $this->assertSame('published', $row['status']);
        $this->assertSame('<header>새 헤더</header>', $row['html']);
        $this->assertSame($row['html'], $row['draft_html'], '초안도 같은 내용 — 편집기를 열면 그대로 보인다');
        $this->assertSame('.a{color:red}', $row['css']);
        $this->assertSame(['header'], $this->flag());

        $this->site->engine->restore(self::DOMAIN, $id, $actor);
        $this->assertNull($this->site->frameStore->find(self::DOMAIN, 'header'), '없던 행은 지운다');
        $this->assertSame([], $this->flag());
    }

    public function testUpdateKeepsOperatorScriptWarnsAboutDraftAndRestoresWholeRow(): void
    {
        $this->site->frameStore->restoreRow(self::DOMAIN, 'footer', [
            'status' => 'published', 'html' => '<footer>옛</footer>', 'css' => '.o{}', 'js' => 'console.log(1)',
            'draft_html' => '<footer>작업 중</footer>', 'draft_css' => '.o{}', 'draft_js' => 'console.log(1)',
            'seeded_from_skin' => 'basic', 'updated_by' => 9,
        ]);
        $this->site->settings->seed(self::DOMAIN, 'theme', ['frame_edit' => ['parts' => ['footer']]]);
        $before = $this->site->frameStore->find(self::DOMAIN, 'footer');

        $actor = SiteEditActor::api();
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$this->update('footer', '<footer>새</footer>')]), $actor)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $actor);
        $this->assertCount(2, $preview['warnings']);
        $this->assertStringContainsString('게시하지 않은 푸터 초안', $preview['warnings'][0]);
        $this->assertStringContainsString('스크립트는 그대로', $preview['warnings'][1]);

        $this->site->engine->apply(self::DOMAIN, $id, $actor);
        $row = $this->site->frameStore->find(self::DOMAIN, 'footer');
        $this->assertSame('<footer>새</footer>', $row['html']);
        $this->assertSame('console.log(1)', $row['js'], '게시본 스크립트는 그대로');
        $this->assertSame('', $row['css']);

        $this->site->engine->restore(self::DOMAIN, $id, $actor);
        $this->assertEquals($before, $this->site->frameStore->find(self::DOMAIN, 'footer'), '초안까지 적용 전 그대로');
        $this->assertSame(['footer'], $this->flag());
    }

    public function testRevertUnpublishesAndRestoreRepublishes(): void
    {
        $this->site->frames->saveDraft(self::DOMAIN, 'header', '<header>운영</header>');
        $this->site->frames->publish(self::DOMAIN, 'header');
        $this->assertSame(['header'], $this->flag());

        $actor = SiteEditActor::api();
        $plan = SiteEditHarness::plan([SiteEditHarness::op('op_01', 'frame.revert', ['part' => 'header'])]);
        $id = $this->site->engine->validate(self::DOMAIN, $plan, $actor)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $actor);
        $this->assertSame('skin', $preview['results']['op_01']['source']);
        $this->assertSame(['header'], $this->flag(), '미리보기 중에는 그대로');

        $this->site->engine->apply(self::DOMAIN, $id, $actor);
        $this->assertSame('draft', $this->site->frameStore->find(self::DOMAIN, 'header')['status']);
        $this->assertSame([], $this->flag());

        $this->site->engine->restore(self::DOMAIN, $id, $actor);
        $this->assertSame('published', $this->site->frameStore->find(self::DOMAIN, 'header')['status']);
        $this->assertSame(['header'], $this->flag());
    }

    public function testRevertOfSkinWarnsAndRestoreSkipsUnchangedResource(): void
    {
        $actor = SiteEditActor::api();
        $plan = SiteEditHarness::plan([SiteEditHarness::op('op_01', 'frame.revert', ['part' => 'footer'])]);
        $id = $this->site->engine->validate(self::DOMAIN, $plan, $actor)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $actor);
        $this->assertSame(['op_01: 푸터는 이미 파일 스킨을 쓰고 있습니다.'], $preview['warnings']);
        $this->site->engine->apply(self::DOMAIN, $id, $actor);
        $this->site->engine->restore(self::DOMAIN, $id, $actor);
        $this->assertNull($this->site->frameStore->find(self::DOMAIN, 'footer'));
    }

    public function testRestoreKeepsDraftSavedInEditorAfterApply(): void
    {
        $actor = SiteEditActor::api();
        $id = $this->site->applied(self::DOMAIN, [$this->update('header', '<header>AI</header>')], $actor);
        // 운영자가 편집기에서 저장만(게시는 안 함) — 게시본 지문은 그대로라 되돌릴 수 있다.
        $this->site->frames->saveDraft(self::DOMAIN, 'header', '<header>운영자 작업</header>');

        $result = $this->site->engine->restore(self::DOMAIN, $id, $actor);
        $this->assertSame(['적용 뒤 편집기에 저장한 헤더 초안은 그대로 두었습니다.'], $result['warnings']);
        $row = $this->site->frameStore->find(self::DOMAIN, 'header');
        $this->assertSame('draft', $row['status']);
        $this->assertNull($row['html']);
        $this->assertSame('<header>운영자 작업</header>', $row['draft_html']);
        $this->assertSame([], $this->flag());
    }

    public function testRestoreIsRejectedWhenOperatorPublishedAfterApply(): void
    {
        $actor = SiteEditActor::api();
        $id = $this->site->applied(self::DOMAIN, [$this->update('header', '<header>AI</header>')], $actor);
        $this->site->frames->saveDraft(self::DOMAIN, 'header', '<header>운영자</header>');
        $this->site->frames->publish(self::DOMAIN, 'header');
        // 편집기 게시는 사이트 변경 기록에 frame:header 를 남긴다.

        SiteEditHarness::assertRejected(
            SiteEditErrorCode::RESTORE_RESOURCE_CHANGED,
            fn () => $this->site->engine->restore(self::DOMAIN, $id, $actor)
        );
    }

    public function testContractViolationAndBadShapesAreRejectedAtValidate(): void
    {
        $actor = SiteEditActor::api();
        $validate = fn (array $op) => $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$op]), $actor);

        SiteEditHarness::assertRejected(SiteEditErrorCode::CONTENT_REJECTED, fn () => $validate($this->update('header', '<div>INVALID</div>')));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $validate($this->update('sidebar', '<div></div>')));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $validate(
            SiteEditHarness::op('op_01', 'frame.update', ['part' => 'header'], ['html_draft' => ['request' => 'x', 'html' => '<b></b>', 'css' => ''], 'js' => 'alert(1)'])
        ));
        SiteEditHarness::assertRejected(SiteEditErrorCode::OPERATION_INVALID, fn () => $validate(
            SiteEditHarness::op('op_01', 'frame.revert', ['part' => 'header'], ['html' => 'x'])
        ));
        $this->assertNull($this->site->frameStore->find(self::DOMAIN, 'header'));
    }

    public function testPackageFrameOverrideWarnsThatSomeScreensKeepTheirOwnFrame(): void
    {
        $this->site->settings->seed(self::DOMAIN, 'theme', ['frame_overrides' => ['packages' => ['Shop' => 'basic', 'Board' => '']]]);
        $actor = SiteEditActor::api();
        $id = $this->site->engine->validate(self::DOMAIN, SiteEditHarness::plan([$this->update('header', '<header>x</header>')]), $actor)['change_set_id'];
        $preview = $this->site->engine->preview(self::DOMAIN, $id, $actor);
        $this->assertSame(['op_01: Shop 화면은 자체 프레임을 써서 이 변경이 보이지 않을 수 있습니다.'], $preview['warnings']);
    }

    /** @return array<string, mixed> */
    private function update(string $part, string $html, string $css = ''): array
    {
        return SiteEditHarness::op('op_01', 'frame.update', ['part' => $part], [
            'html_draft' => ['request' => '헤더·푸터', 'html' => $html, 'css' => $css],
        ]);
    }

    /** @return list<string> theme_config 게시 플래그 */
    private function flag(): array
    {
        return $this->site->settings->stored(self::DOMAIN, 'theme')['frame_edit']['parts'] ?? [];
    }
}
