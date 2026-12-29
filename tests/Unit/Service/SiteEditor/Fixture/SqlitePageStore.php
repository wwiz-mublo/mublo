<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor\Fixture;

use Mublo\Contract\Block\BlockPageMutationInterface;
use Mublo\Contract\Site\SiteMutationContext;
use Mublo\Contract\Site\SiteMutationFingerprint;
use Mublo\Core\Result\Result;
use Mublo\Entity\Block\BlockPage;
use Mublo\Infrastructure\Database\Database;
use Mublo\Service\Block\BlockPageService;

/**
 * 블록 페이지 저장 계약의 SQLite 구현 — BlockPageService 의 관찰 가능한 규칙만 흉내 낸다.
 *
 * - 폼처럼 빈 문자열은 NULL, null 키는 건너뛴다. 코드 형식·중복은 실제 서비스 규칙(validateCode)을 쓴다
 * - 블록 행이 남은 페이지는 지우지 않는다
 * - 바뀐 페이지를 block_page:ID 로 변경 문맥에 기록한다
 */
final class SqlitePageStore implements BlockPageMutationInterface
{
    private const TEXT = ['page_title', 'page_description', 'seo_title', 'seo_description', 'seo_keywords'];

    public function __construct(private readonly Database $db, private readonly SqliteBlockStore $blocks)
    {
        $db->execute('CREATE TABLE test_pages (page_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL, page_code TEXT NOT NULL UNIQUE, values_json TEXT NOT NULL)');
    }

    /** 테스트 준비 — 기록 없이 페이지를 만든다. @param array<string,mixed> $values */
    public function seed(int $domainId, string $code, string $title, array $values = []): int
    {
        return $this->insert($domainId, $code, ['page_title' => $title] + $values);
    }

    public function getPage(int $domainId, int $pageId): ?BlockPage
    {
        $row = $this->db->selectOne('SELECT * FROM test_pages WHERE page_id = ? AND domain_id = ?', [$pageId, $domainId]);
        return $row === null ? null : BlockPage::fromArray(['page_id' => (int) $row['page_id'], 'domain_id' => $domainId, 'page_code' => $row['page_code']] + json_decode((string) $row['values_json'], true));
    }

    public function pageCodeProblem(int $domainId, string $pageCode): ?string
    {
        $validation = (new \ReflectionClass(BlockPageService::class))->newInstanceWithoutConstructor()->validateCode($pageCode);
        if (!$validation['valid']) {
            return (string) $validation['message'];
        }
        return $this->db->selectOne('SELECT page_id FROM test_pages WHERE page_code = ?', [$pageCode]) !== null ? '이미 사용중인 코드입니다.' : null;
    }

    public function createPage(int $domainId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        $code = (string) ($values['page_code'] ?? '');
        if ($this->pageCodeProblem($domainId, $code) !== null || empty($values['page_title'])) {
            return Result::failure('페이지를 만들 수 없습니다.');
        }
        unset($values['page_code']);
        $id = $this->insert($domainId, $code, $values);
        $this->record($domainId, $id, $mutationContext);
        return Result::success('', ['page_id' => $id]);
    }

    public function updatePage(int $domainId, int $pageId, array $values, ?SiteMutationContext $mutationContext = null): Result
    {
        $row = $this->db->selectOne('SELECT * FROM test_pages WHERE page_id = ? AND domain_id = ?', [$pageId, $domainId]);
        if ($row === null) {
            return Result::failure('페이지를 찾을 수 없습니다.');
        }
        unset($values['page_code']);
        $merged = array_replace(json_decode((string) $row['values_json'], true), $this->normalize($values));
        $this->db->execute('UPDATE test_pages SET values_json = ? WHERE page_id = ?', [json_encode($merged), $pageId]);
        $this->record($domainId, $pageId, $mutationContext);
        return Result::success();
    }

    public function removePage(int $domainId, int $pageId, ?SiteMutationContext $mutationContext = null): Result
    {
        if ($this->getPage($domainId, $pageId) === null) {
            return Result::failure('페이지를 찾을 수 없습니다.');
        }
        $rows = count($this->blocks->listPageRows($domainId, $pageId));
        if ($rows > 0) {
            return Result::failure("연결된 행({$rows}개)이 있어 삭제할 수 없습니다.");
        }
        $this->db->execute('DELETE FROM test_pages WHERE page_id = ?', [$pageId]);
        $this->record($domainId, $pageId, $mutationContext);
        return Result::success();
    }

    /** @param array<string,mixed> $values */
    private function insert(int $domainId, string $code, array $values): int
    {
        $defaults = ['layout_type' => 1, 'use_fullpage' => 0, 'custom_width' => 0, 'sidebar_left_width' => 0, 'sidebar_left_mobile' => 0,
            'sidebar_right_width' => 0, 'sidebar_right_mobile' => 0, 'use_header' => 1, 'use_footer' => 1, 'allow_level' => 0, 'is_active' => 1];
        $this->db->execute('INSERT INTO test_pages (domain_id, page_code, values_json) VALUES (?, ?, ?)', [$domainId, $code, json_encode($this->normalize($values) + $defaults)]);
        return (int) $this->db->getPdo()->lastInsertId();
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    private function normalize(array $values): array
    {
        $out = [];
        foreach ($values as $field => $value) {
            if ($value === null) {
                continue;
            }
            $out[$field] = in_array($field, self::TEXT, true) && trim((string) $value) === '' ? null : $value;
        }
        return $out;
    }

    private function record(int $domainId, int $pageId, ?SiteMutationContext $context): void
    {
        $page = $this->getPage($domainId, $pageId);
        $context?->changed(BlockPageService::resourceId($pageId), 'block_page', SiteMutationFingerprint::hash($page?->toArray() ?? ['deleted' => true, 'page_id' => $pageId]));
    }
}
