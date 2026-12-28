<?php
declare(strict_types=1);

namespace Mublo\Plugin\AppConnect\Service;

use Mublo\Contract\SiteEditor\SiteEditorAuthenticationException;
use Mublo\Contract\SiteEditor\SiteEditorClientAuthenticatorInterface;
use Mublo\Contract\SiteEditor\SiteEditorClientIdentity;
use Mublo\Core\Context\Context;
use Mublo\Core\Http\Request;
use Mublo\Plugin\AppConnect\AppAuthenticationException;

/** 코어 사이트 편집 API 의 인증 계약을 앱 인증에 잇는다. 사이트 편집 권한만 넘긴다. */
final class SiteEditorAdapter implements SiteEditorClientAuthenticatorInterface
{
    public function __construct(private readonly AppAuthenticator $apps)
    {
    }

    public function authenticate(Request $request, Context $context): SiteEditorClientIdentity
    {
        try {
            $app = $this->apps->authenticate($request, (int) $context->getDomainId());
        } catch (AppAuthenticationException $e) {
            throw new SiteEditorAuthenticationException($e->errorCode, $e->getMessage(), $e->statusCode);
        }
        return new SiteEditorClientIdentity($app->domainId, $app->clientId, $app->scopesOf('site_editor'));
    }
}
