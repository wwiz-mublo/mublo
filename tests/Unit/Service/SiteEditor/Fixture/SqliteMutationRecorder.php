<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationReceipt;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Infrastructure\Database\Database;

/** 코어 SiteMutationRecorder 와 같은 규칙(자원별 단조 revision + fingerprint)을 SQLite 에 기록한다. */
final class SqliteMutationRecorder implements SiteMutationRecorderInterface
{
    /** @var list<SiteMutationContext> */
    public array $recorded = [];

    public function __construct(private readonly Database $db)
    {
    }

    public function record(SiteMutationContext $context): SiteMutationReceipt
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('record() must run inside a transaction.');
        }
        $this->recorded[] = $context;
        if ($context->isEmpty()) {
            return new SiteMutationReceipt(0, $context->domainId, $this->currentSiteRevision($context->domainId), $context->source, $context->correlationId, []);
        }
        $siteRevision = $this->currentSiteRevision($context->domainId) + 1;
        $this->db->execute('INSERT OR REPLACE INTO test_site_revisions (domain_id, revision) VALUES (?, ?)', [$context->domainId, $siteRevision]);
        $revisions = [];
        foreach ($context->resources() as $resource) {
            $current = $this->db->selectOne(
                'SELECT revision FROM test_resource_revisions WHERE domain_id = ? AND resource_id = ?',
                [$context->domainId, $resource->resourceId]
            );
            $revision = (int) ($current['revision'] ?? 0) + 1;
            $this->db->execute(
                'INSERT OR REPLACE INTO test_resource_revisions (domain_id, resource_id, resource_type, revision, fingerprint) VALUES (?, ?, ?, ?, ?)',
                [$context->domainId, $resource->resourceId, $resource->resourceType, $revision, $resource->fingerprint]
            );
            $revisions[$resource->resourceId] = $revision;
        }
        return new SiteMutationReceipt(1, $context->domainId, $siteRevision, $context->source, $context->correlationId, $revisions);
    }

    public function currentSiteRevision(int $domainId): int
    {
        $row = $this->db->selectOne('SELECT revision FROM test_site_revisions WHERE domain_id = ?', [$domainId]);
        return (int) ($row['revision'] ?? 0);
    }

    public function resourceRevisions(int $domainId, array $resourceIds): array
    {
        $result = [];
        foreach ($resourceIds as $id) {
            $row = $this->db->selectOne(
                'SELECT resource_type, revision, fingerprint FROM test_resource_revisions WHERE domain_id = ? AND resource_id = ?',
                [$domainId, $id]
            );
            if ($row !== null) {
                $result[$id] = [
                    'resource_type' => (string) $row['resource_type'],
                    'revision' => (int) $row['revision'],
                    'fingerprint' => (string) $row['fingerprint'],
                ];
            }
        }
        return $result;
    }
}
