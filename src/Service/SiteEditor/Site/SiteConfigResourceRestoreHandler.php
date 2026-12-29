<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Site;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Service\Domain\DomainSettingsService;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * config 자원(config:site·config:company·config:theme)을 되돌린다 — 도구가 다루는 키를 이전 값으로 다시 쓴다.
 * 도구가 열지 않은 키는 건드리지 않는다.
 */
final class SiteConfigResourceRestoreHandler implements SiteEditorResourceRestoreHandlerInterface
{
    public function __construct(private readonly DomainSettingsService $settings)
    {
    }

    public function supportsResource(string $resourceType): bool
    {
        return $resourceType === 'config';
    }

    public function validateRestore(array $snapshot, SiteEditContext $context): array
    {
        $fields = match ($snapshot['bucket'] ?? null) {
            'site' => SiteConfigOperationHandler::SITE_FIELDS,
            'company' => SiteConfigOperationHandler::COMPANY_FIELDS,
            'seo' => SiteConfigOperationHandler::SEO_BUCKET_FIELDS,
            'theme' => SiteConfigOperationHandler::THEME_FIELDS,
            default => null,
        };
        $values = $snapshot['before']['values'] ?? null;
        if ($fields === null || !is_array($values) || array_diff(array_keys($values), $fields) !== []) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, '되돌리기 기록이 손상되었습니다.', (string) ($snapshot['resource_id'] ?? ''));
        }
        return $snapshot;
    }

    public function restore(array $snapshot, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('Site config restore must run inside a site mutation context.');
        }
        if (($snapshot['after_fingerprint'] ?? null) === null) {
            return new SiteEditorOperationResult(['skipped' => true]);
        }
        $values = (array) $snapshot['before']['values'];
        $result = match ($snapshot['bucket']) {
            'site' => $this->settings->updateSiteConfig($context->domainId, $values, $mutation),
            'company' => $this->settings->updateCompanyConfig($context->domainId, $values, $mutation),
            'seo' => $this->settings->updateSeoConfig($context->domainId, $values, $mutation),
            default => $this->settings->updateThemeConfig($context->domainId, $values, $mutation),
        };
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage(), (string) $snapshot['resource_id']);
        }
        return new SiteEditorOperationResult(['restored' => true]);
    }
}
