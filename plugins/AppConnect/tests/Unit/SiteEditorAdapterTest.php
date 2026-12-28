<?php
declare(strict_types=1);

namespace Tests\AppConnect\Unit;

use Mublo\Contract\SiteEditor\SiteEditorAuthenticationException;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Plugin\AppConnect\AppAuthenticationException;
use Mublo\Plugin\AppConnect\AppIdentity;
use Mublo\Plugin\AppConnect\PermissionCatalog;
use Mublo\Plugin\AppConnect\Service\AppAuthenticator;
use Mublo\Plugin\AppConnect\Service\SiteEditorAdapter;
use PHPUnit\Framework\TestCase;

final class SiteEditorAdapterTest extends TestCase
{
    public function testPassesOnlySiteEditorScopesForRequestDomain(): void
    {
        $apps = $this->createMock(AppAuthenticator::class);
        $apps->expects($this->once())->method('authenticate')->with($this->anything(), 7)
            ->willReturn(new AppIdentity(7, 'app_x', ['site_editor.read', 'site_editor_other.read', 'shop.orders']));

        $identity = (new SiteEditorAdapter($apps))->authenticate(new Request('GET', '/'), $this->context());

        $this->assertSame([7, 'app_x', ['site_editor.read']], [$identity->domainId, $identity->clientId, $identity->scopes]);
    }

    public function testKeepsErrorCodeAndStatus(): void
    {
        $apps = $this->createStub(AppAuthenticator::class);
        $apps->method('authenticate')->willThrowException(new AppAuthenticationException('CLIENT_REVOKED', '끊었습니다.', 403));
        try {
            (new SiteEditorAdapter($apps))->authenticate(new Request('GET', '/'), $this->context());
            $this->fail('거절돼야 한다');
        } catch (SiteEditorAuthenticationException $e) {
            $this->assertSame(['CLIENT_REVOKED', '끊었습니다.', 403], [$e->errorCode, $e->getMessage(), $e->statusCode]);
        }
    }

    public function testDescribesHighestGrantedLevel(): void
    {
        $this->assertSame(['사이트 편집: 미리보기까지'], PermissionCatalog::describe(PermissionCatalog::scopes(['site_editor' => 'preview'])));
        $this->assertSame([], PermissionCatalog::describe(['shop.orders']));
    }

    private function context(): Context
    {
        $context = $this->createStub(Context::class);
        $context->method('getDomainId')->willReturn(7);
        return $context;
    }
}
