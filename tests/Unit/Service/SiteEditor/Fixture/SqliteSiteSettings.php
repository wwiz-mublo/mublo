<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Core\Result\Result;
use Mublo\Infrastructure\Database\Database;
use Mublo\Service\Domain\DomainSettingsService;

/**
 * 사이트·테마 설정 저장 경로의 SQLite 대역 — DomainSettingsService 의 관찰 가능한 규칙만 흉내 낸다.
 *
 * - 읽기는 기본값에 저장값을 덮는다. 쓰기는 저장값에 부분 병합한다
 * - 값이 그대로면 쓰지도 기록하지도 않는다. 바뀌면 config:버킷 을 병합 결과 지문으로 기록한다
 * - SUPER 도메인이 아니면 super_ 스킨을 거절한다
 */
final class SqliteSiteSettings extends DomainSettingsService
{
    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct(private readonly Database $db)
    {
        $db->execute('CREATE TABLE test_domain_configs (domain_id INTEGER NOT NULL, bucket TEXT NOT NULL, config_json TEXT NOT NULL, PRIMARY KEY (domain_id, bucket))');
    }

    /** 테스트 준비 — 기록 없이 저장값을 넣는다. @param array<string, mixed> $config */
    public function seed(int $domainId, string $bucket, array $config): void
    {
        $this->write($domainId, $bucket, $config);
    }

    /** @return array<string, mixed> 저장값(기본값 없이) */
    public function stored(int $domainId, string $bucket): array
    {
        $row = $this->db->selectOne('SELECT config_json FROM test_domain_configs WHERE domain_id = ? AND bucket = ?', [$domainId, $bucket]);
        return $row === null ? [] : (array) json_decode((string) $row['config_json'], true);
    }

    public function getSiteConfig(int $domainId): array
    {
        return array_merge($this->getDefaultSiteConfig(), $this->stored($domainId, 'site'));
    }

    public function getThemeConfig(int $domainId): array
    {
        return array_merge($this->getDefaultThemeConfig(), $this->stored($domainId, 'theme'));
    }

    public function getCompanyConfig(int $domainId): array
    {
        return array_merge($this->getDefaultCompanyConfig(), $this->stored($domainId, 'company'));
    }

    public function getSeoConfig(int $domainId): array
    {
        return array_merge($this->getDefaultSeoConfig(), $this->stored($domainId, 'seo'));
    }

    public function updateSeoConfig(int $domainId, array $config, ?SiteMutationContext $mutationContext = null): Result
    {
        $this->commit($domainId, 'seo', $config, $mutationContext);
        return Result::success('SEO 설정이 저장되었습니다.');
    }

    public function updateCompanyConfig(int $domainId, array $config, ?SiteMutationContext $mutationContext = null): Result
    {
        $this->commit($domainId, 'company', $config, $mutationContext);
        return Result::success('회사 정보가 저장되었습니다.');
    }

    public function updateSiteConfig(int $domainId, array $config, ?SiteMutationContext $mutationContext = null): Result
    {
        $this->commit($domainId, 'site', $config, $mutationContext);
        return Result::success('사이트 설정이 저장되었습니다.');
    }

    public function updateThemeConfig(int $domainId, array $config, ?SiteMutationContext $mutationContext = null): Result
    {
        foreach ($config as $skin) {
            if (is_string($skin) && str_starts_with($skin, 'super_')) {
                return Result::failure('SUPER 도메인 전용 스킨입니다.');
            }
        }
        $this->commit($domainId, 'theme', $config, $mutationContext);
        return Result::success('테마 설정이 저장되었습니다.');
    }

    /** @param array<string, mixed> $values */
    private function commit(int $domainId, string $bucket, array $values, ?SiteMutationContext $context): void
    {
        $current = $this->stored($domainId, $bucket);
        $merged = array_merge($current, $values);
        if (SiteMutationFingerprint::hash($current) === SiteMutationFingerprint::hash($merged)) {
            return;
        }
        $this->write($domainId, $bucket, $merged);
        $context?->changed('config:' . $bucket, 'config', SiteMutationFingerprint::hash($merged));
    }

    /** @param array<string, mixed> $config */
    private function write(int $domainId, string $bucket, array $config): void
    {
        $this->db->execute(
            'INSERT OR REPLACE INTO test_domain_configs (domain_id, bucket, config_json) VALUES (?, ?, ?)',
            [$domainId, $bucket, json_encode($config, JSON_UNESCAPED_UNICODE)]
        );
    }
}
