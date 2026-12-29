<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Frame\FrameDraftInterface;
use Mublo\Entity\Domain\Domain;
use Mublo\Infrastructure\Database\Database;
use Mublo\Repository\Domain\DomainRepository;
use Mublo\Repository\Frame\DomainFrameOverrideRepository;
use Mublo\Service\Domain\DomainResolver;
use Mublo\Service\Frame\DomainFrameService;

/**
 * 헤더·푸터 저장소(domain_frame_overrides)의 SQLite 대역 — 같은 열, 같은 갱신 규칙.
 *
 * service() 는 진짜 DomainFrameService 를 이 저장소와 SqliteSiteSettings 의 theme 버킷(게시 플래그)으로 세운다.
 */
final class SqliteFrameStore extends DomainFrameOverrideRepository
{
    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct(private readonly Database $db)
    {
        $db->execute('CREATE TABLE test_frames (
            domain_id INTEGER NOT NULL, part TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'draft\',
            html TEXT NULL, css TEXT NULL, js TEXT NULL, draft_html TEXT NULL, draft_css TEXT NULL, draft_js TEXT NULL,
            seeded_from_skin TEXT NULL, updated_by INTEGER NULL, PRIMARY KEY (domain_id, part))');
    }

    public static function service(Database $db, self $store, SqliteSiteSettings $settings, ?SqliteMutationRecorder $recorder = null): DomainFrameService
    {
        $domains = new class ($settings) extends DomainRepository {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteSiteSettings $settings)
            {
            }

            public function find(int|string $id): ?object
            {
                return Domain::fromArray(['domain_id' => (int) $id, 'domain' => 'site.test', 'theme_config' => $this->settings->stored((int) $id, 'theme')]);
            }

            public function updateThemeConfig(int $domainId, array $themeConfig): bool
            {
                $this->settings->seed($domainId, 'theme', $themeConfig);
                return true;
            }
        };
        $resolver = new class extends DomainResolver {
            /** @var list<string> */
            public array $invalidated = [];

            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct()
            {
            }

            public function invalidate(string $domainName): void
            {
                $this->invalidated[] = $domainName;
            }
        };
        return new DomainFrameService($store, $domains, $resolver, $db, $recorder);
    }

    /** html 을 그대로 받되 'INVALID' 가 들면 계약 위반으로 거절하는 마무리 대역. */
    public static function passThroughDraft(): FrameDraftInterface
    {
        return new class implements FrameDraftInterface {
            public function tokens(int $domainId): array
            {
                return [['name' => 'site_name', 'kind' => 'variable', 'label' => '사이트명', 'source' => 'site_name']];
            }

            public function finalize(int $domainId, string $part, string $html, string $css): array
            {
                if (str_contains($html, 'INVALID')) {
                    throw new \InvalidArgumentException('프레임 규칙에 맞지 않습니다: 필수 요소 없음');
                }
                return ['html' => $html, 'css' => $css, 'warnings' => [], 'audit' => []];
            }
        };
    }

    public function findPublished(int $domainId, string $part): ?array
    {
        return $this->db->selectOne(
            "SELECT html, css, js, seeded_from_skin FROM test_frames WHERE domain_id = ? AND part = ? AND status = 'published'",
            [$domainId, $part]
        );
    }

    public function find(int $domainId, string $part): ?array
    {
        return $this->db->selectOne('SELECT * FROM test_frames WHERE domain_id = ? AND part = ?', [$domainId, $part]);
    }

    public function saveDraft(int $domainId, string $part, string $html, string $css, string $js, ?string $seededFromSkin, ?int $updatedBy): void
    {
        $this->db->execute(
            "INSERT INTO test_frames (domain_id, part, status, draft_html, draft_css, draft_js, seeded_from_skin, updated_by)
             VALUES (?, ?, 'draft', ?, ?, ?, ?, ?)
             ON CONFLICT (domain_id, part) DO UPDATE SET draft_html = excluded.draft_html, draft_css = excluded.draft_css,
                draft_js = excluded.draft_js, seeded_from_skin = COALESCE(test_frames.seeded_from_skin, excluded.seeded_from_skin),
                updated_by = excluded.updated_by",
            [$domainId, $part, $html, $css, $js, $seededFromSkin, $updatedBy]
        );
    }

    public function publish(int $domainId, string $part, ?int $updatedBy): bool
    {
        return $this->db->execute(
            "UPDATE test_frames SET html = draft_html, css = draft_css, js = draft_js, status = 'published', updated_by = ?
              WHERE domain_id = ? AND part = ? AND draft_html IS NOT NULL",
            [$updatedBy, $domainId, $part]
        ) > 0;
    }

    public function replacePublished(int $domainId, string $part, string $html, string $css, string $js, ?int $updatedBy): void
    {
        $this->db->execute(
            "INSERT INTO test_frames (domain_id, part, status, html, css, js, draft_html, draft_css, draft_js, updated_by)
             VALUES (?, ?, 'published', ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (domain_id, part) DO UPDATE SET status = 'published', html = excluded.html, css = excluded.css,
                js = excluded.js, draft_html = excluded.draft_html, draft_css = excluded.draft_css, draft_js = excluded.draft_js,
                updated_by = excluded.updated_by",
            [$domainId, $part, $html, $css, $js, $html, $css, $js, $updatedBy]
        );
    }

    public function restoreRow(int $domainId, string $part, ?array $row): void
    {
        if ($row === null) {
            $this->delete($domainId, $part);
            return;
        }
        $this->db->execute(
            'INSERT OR REPLACE INTO test_frames
                (domain_id, part, status, html, css, js, draft_html, draft_css, draft_js, seeded_from_skin, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $domainId, $part, $row['status'], $row['html'], $row['css'], $row['js'],
                $row['draft_html'], $row['draft_css'], $row['draft_js'], $row['seeded_from_skin'], $row['updated_by'],
            ]
        );
    }

    public function unpublish(int $domainId, string $part): void
    {
        $this->db->execute("UPDATE test_frames SET status = 'draft' WHERE domain_id = ? AND part = ?", [$domainId, $part]);
    }

    public function delete(int $domainId, string $part): void
    {
        $this->db->execute('DELETE FROM test_frames WHERE domain_id = ? AND part = ?', [$domainId, $part]);
    }
}
