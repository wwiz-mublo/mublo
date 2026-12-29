<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Entity\Domain\Domain;
use Mublo\Infrastructure\Database\Database;
use Mublo\Repository\Domain\DomainRepository;
use Mublo\Repository\Member\MemberFieldRepository;
use Mublo\Repository\Member\PolicyRepository;
use Mublo\Repository\Member\PolicyRevisionRepository;
use Mublo\Service\Member\Policy\MemberPolicyFactProvider;
use Mublo\Service\Member\Policy\PolicyDraftBuilder;
use Mublo\Service\Member\PolicyReadOverlay;
use Mublo\Service\Member\PolicyService;

/**
 * 약관 저장소의 SQLite 판 — 진짜 PolicyRepository·PolicyRevisionRepository·PolicyService 를 같은 열로 세운다.
 * 표준 초안 생성기는 SqliteSiteSettings 의 company·site 버킷을 회사 정보로 읽는다.
 */
final class SqlitePolicyStore
{
    public readonly PolicyRepository $repository;
    public readonly PolicyRevisionRepository $revisions;
    public readonly PolicyService $service;
    public readonly PolicyDraftBuilder $drafts;
    public readonly PolicyReadOverlay $overlay;

    public function __construct(private readonly Database $db, SqliteSiteSettings $settings, ?SqliteMutationRecorder $recorder = null)
    {
        $db->execute('CREATE TABLE policies (
            policy_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, slug TEXT NOT NULL,
            policy_type TEXT NOT NULL DEFAULT \'custom\', title TEXT NOT NULL, content TEXT NOT NULL,
            version TEXT NOT NULL DEFAULT \'1.0\', current_revision_id INTEGER NULL,
            is_required INTEGER NOT NULL DEFAULT 1, is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0, show_in_register INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NULL, updated_at TEXT NULL, UNIQUE (domain_id, slug))');
        $db->execute('CREATE TABLE policy_revisions (
            revision_id INTEGER PRIMARY KEY AUTOINCREMENT, policy_id INTEGER NOT NULL, domain_id INTEGER NOT NULL,
            version TEXT NOT NULL, title TEXT NOT NULL, content TEXT NOT NULL, content_hash TEXT NOT NULL,
            published_at TEXT NULL, created_by INTEGER NULL, created_at TEXT NULL, UNIQUE (policy_id, version))');
        $db->execute('CREATE TABLE member_policy_agreements (
            id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL, domain_id INTEGER NOT NULL,
            policy_id INTEGER NOT NULL, revision_id INTEGER NOT NULL)');

        $this->repository = new PolicyRepository($db);
        $this->revisions = new PolicyRevisionRepository($db);
        $this->overlay = new PolicyReadOverlay();
        $this->service = new PolicyService($this->repository, $this->revisions, $recorder, $this->overlay);

        $domains = new class ($settings) extends DomainRepository {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteSiteSettings $settings)
            {
            }

            public function findById(int $domainId): ?Domain
            {
                return Domain::fromArray([
                    'domain_id' => $domainId,
                    'domain' => 'site.test',
                    'site_config' => $this->settings->getSiteConfig($domainId),
                    'company_config' => $this->settings->getCompanyConfig($domainId),
                ]);
            }
        };
        $fields = new class extends MemberFieldRepository {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct()
            {
            }

            public function findSignupVisibleByDomain(int $domainId): array
            {
                return [];
            }
        };
        $this->drafts = new PolicyDraftBuilder($domains, new MemberPolicyFactProvider($domains, $fields));
    }

    /** 관리자 화면처럼 정책을 하나 만든다(개정본 포함). */
    public function seed(int $domainId, string $type, string $content = '<p>기존 본문</p>', string $version = '1.0'): int
    {
        $result = $this->service->create($domainId, [
            'policy_type' => $type,
            'slug' => $type,
            'title' => $type === 'terms' ? '이용약관' : '개인정보처리방침',
            'content' => $content,
            'version' => $version,
            'is_required' => 1,
            'is_active' => 1,
            'show_in_register' => 1,
        ]);
        if ($result->isFailure()) {
            throw new \RuntimeException($result->getMessage());
        }
        return (int) $result->get('policy_id');
    }

    public function agree(int $memberId, int $policyId): void
    {
        $policy = $this->repository->findById($policyId);
        $this->db->execute(
            'INSERT INTO member_policy_agreements (member_id, domain_id, policy_id, revision_id) VALUES (?, ?, ?, ?)',
            [$memberId, $policy?->getDomainId(), $policyId, $policy?->getCurrentRevisionId()]
        );
    }

    /** @return list<array<string, mixed>> */
    public function revisionsOf(int $policyId): array
    {
        return $this->db->select('SELECT revision_id, version FROM policy_revisions WHERE policy_id = ? ORDER BY revision_id', [$policyId]);
    }
}
