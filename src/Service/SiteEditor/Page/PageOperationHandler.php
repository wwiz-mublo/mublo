<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor\Page;

use Mublo\Contract\Block\BlockPageMutationInterface;
use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Core\Result\Result;
use Mublo\Entity\Block\BlockPage;
use Mublo\Service\Block\BlockPageService;
use Mublo\Service\SiteEditor\Menu\MenuOperationHandler;
use Mublo\Service\SiteEditor\ReferenceResolver;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditRejection;

/**
 * page.add·page.update 도구 — 블록 페이지(/p/코드)를 만들고 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | page.add | {} | {page_code, page_title, + FIELDS 중 나머지, menu?: {parent: 배치ID\|null, place?}} |
 * | page.update | {page: 페이지ID} | FIELDS 중 고칠 것 |
 *
 * - 저장은 관리자 페이지 화면과 같은 경로(BlockPageMutationInterface → BlockPageService)로 한다.
 * - 페이지 본문은 block.add 의 slot {"page_id": ...} 로 넣는다. 같은 변경안이면 {"$ref": "op_01.result.page_id"}.
 * - 페이지를 만들면 코어가 커밋 뒤에 메뉴 항목을 자동 등록한다(트리에는 놓지 않는다).
 *   menu 를 주면 그 항목을 지금 만들어 트리에 놓는다 — 미리보기에 보이고 묶음째 되돌아간다.
 * - 페이지 주소(page_code)는 만든 뒤 바꾸지 않는다(링크·메뉴가 주소를 가리킨다). 페이지 삭제는 도구에 없다.
 */
final class PageOperationHandler implements SiteEditorOperationHandlerInterface
{
    public const TOOLS = ['page.add', 'page.update'];

    /** 변경안이 바꿀 수 있는 페이지 설정 — 관리자 페이지 폼과 같은 필드(page_code 제외). */
    public const FIELDS = [
        'page_title', 'page_description', 'seo_title', 'seo_description', 'seo_keywords',
        'layout_type', 'use_fullpage', 'custom_width',
        'sidebar_left_width', 'sidebar_left_mobile', 'sidebar_right_width', 'sidebar_right_mobile',
        'use_header', 'use_footer', 'allow_level', 'is_active',
    ];

    /** 글자 수 상한. 태그는 어디에도 쓸 수 없고, 줄바꿈은 page_description 만 쓴다. */
    private const TEXT_LIMITS = [
        'page_title' => 100,
        'page_description' => 500,
        'seo_title' => 200,
        'seo_description' => 300,
        'seo_keywords' => 255,
    ];

    /** 정수 설정의 허용 범위 — 관리자 폼과 같다. */
    private const INT_RANGES = [
        'layout_type' => [1, 4],
        'use_fullpage' => [0, 2],
        'custom_width' => [300, 2400],
        'sidebar_left_width' => [0, 500],
        'sidebar_right_width' => [0, 500],
        'allow_level' => [0, 255],
    ];

    private const BOOL_FIELDS = ['sidebar_left_mobile', 'sidebar_right_mobile', 'use_header', 'use_footer', 'is_active'];

    /** 만든 페이지는 그 안의 블록 행(0)과 메뉴(10~)를 되돌린 뒤 지운다. */
    public const CREATED_RESTORE_PHASE = 30;

    public function __construct(
        private readonly BlockPageMutationInterface $pages,
        private readonly MenuOperationHandler $menus
    ) {
    }

    public function supports(string $tool, array $operation, SiteEditContext $context): bool
    {
        return in_array($tool, self::TOOLS, true);
    }

    public function priority(): int
    {
        return 0;
    }

    public function validate(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        $domainId = $context->domainId;

        if ($tool === 'page.add') {
            if ($target !== []) {
                throw $this->invalid('page.add 의 target 은 {} 입니다.');
            }
            $code = $input['page_code'] ?? null;
            if (!is_string($code)) {
                throw $this->invalid('page.add 에는 page_code(영문 소문자·숫자·하이픈 2~50자)가 필요합니다.');
            }
            $problem = $this->pages->pageCodeProblem($domainId, $code);
            if ($problem !== null) {
                throw $this->invalid("page_code {$code}: {$problem}");
            }
            if (!array_key_exists('page_title', $input)) {
                throw $this->invalid('page.add 에는 page_title 이 필요합니다.');
            }
            if (array_key_exists('menu', $input)) {
                $this->menus->assertPageMenu($input['menu'], $context);
            }
            $values = $input;
            unset($values['page_code'], $values['menu']);
            $this->assertValues($values);
            return $operation;
        }

        if (array_keys($target) !== ['page']) {
            throw $this->invalid('page.update 의 target 은 {page} 입니다.');
        }
        if (!ReferenceResolver::containsReference($target['page'])) {
            $this->page($domainId, $target['page']);
        }
        if (array_key_exists('page_code', $input)) {
            throw $this->invalid('페이지 주소(page_code)는 바꾸지 않습니다 — 링크와 메뉴가 이 주소를 가리킵니다.');
        }
        if ($input === []) {
            throw $this->invalid('page.update 에는 고칠 설정이 필요합니다.');
        }
        $this->assertValues($input);
        return $operation;
    }

    public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        // 엔진이 롤백되는 트랜잭션 안에서 부른다 — 적용과 같은 코드를 지난다.
        return $this->apply($operation, $context);
    }

    public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
    {
        $mutation = $context->mutationContext;
        if ($mutation === null) {
            throw new \LogicException('page.* operations must run inside a site mutation context.');
        }
        $operation = $this->validate($operation, $context);
        $domainId = $context->domainId;
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];

        if ($operation['tool'] === 'page.add') {
            $values = $input;
            unset($values['menu']);
            $created = $this->ensure($this->pages->createPage($domainId, self::storage($values), $mutation));
            $page = $this->page($domainId, (int) $created->get('page_id'));
            $result = ['page_id' => $page->getPageId(), 'page_code' => $page->getPageCode(), 'url' => $page->getUrl()];
            $changes = [self::change($page, null)];
            if (array_key_exists('menu', $input)) {
                $menu = $this->menus->addPageMenu($domainId, $mutation, $input['menu'], $page->getPageTitle(), $page->getUrl());
                $result['menu'] = $menu->result;
                $changes = [...$changes, ...$menu->resourceChanges];
            }
            return new SiteEditorOperationResult($result, $changes);
        }

        $page = $this->page($domainId, $target['page']);
        $before = self::pick($page);
        $this->ensure($this->pages->updatePage($domainId, $page->getPageId(), self::storage($input), $mutation));
        return new SiteEditorOperationResult(
            ['page_id' => $page->getPageId(), 'updated' => array_keys($input)],
            [self::change($this->page($domainId, $page->getPageId()), $before)]
        );
    }

    /**
     * 도구가 다루는 설정 전부 — 스냅샷과 되돌리기용 이전 값.
     *
     * @return array<string, mixed>
     */
    public static function pick(BlockPage $page): array
    {
        $values = $page->toArray();
        $picked = [];
        foreach (self::FIELDS as $field) {
            $value = $values[$field] ?? null;
            $picked[$field] = in_array($field, self::BOOL_FIELDS, true) ? (bool) $value : $value;
        }
        return $picked;
    }

    /**
     * 저장 경로에 넘길 값 — 불린은 폼처럼 1/0. 글을 비울 때는 폼처럼 빈 문자열을 넘긴다
     * (저장 경로가 null 키는 건너뛰고 빈 문자열을 NULL 로 저장한다).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function storage(array $values): array
    {
        foreach ($values as $field => $value) {
            if (is_bool($value)) {
                $values[$field] = $value ? 1 : 0;
            } elseif (is_string($value)) {
                $values[$field] = trim(str_replace("\r\n", "\n", $value));
            } elseif ($value === null && isset(self::TEXT_LIMITS[$field])) {
                $values[$field] = '';
            }
        }
        return $values;
    }

    /**
     * @param array<string, mixed>|null $before 새로 만든 페이지면 null
     * @return array<string, mixed>
     */
    private static function change(BlockPage $page, ?array $before): array
    {
        return [
            'resource_id' => BlockPageService::resourceId($page->getPageId()),
            'resource_type' => 'block_page',
            'restore_phase' => $before === null ? self::CREATED_RESTORE_PHASE : 0,
            'page_id' => $page->getPageId(),
            'before' => $before === null ? null : ['values' => $before],
            // 미리보기 overlay 가 페이지 전체를 그린다.
            'after' => ['page_code' => $page->getPageCode(), 'values' => self::pick($page)],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @throws SiteEditorOperationRejectedException
     */
    private function assertValues(array $values): void
    {
        $unknown = array_diff(array_keys($values), self::FIELDS);
        if ($unknown !== []) {
            throw $this->invalid('바꿀 수 없는 페이지 설정입니다: ' . implode(', ', $unknown));
        }
        foreach ($values as $field => $value) {
            if (isset(self::TEXT_LIMITS[$field])) {
                $this->assertText($field, $value);
                continue;
            }
            if (isset(self::INT_RANGES[$field])) {
                [$min, $max] = self::INT_RANGES[$field];
                if (!is_int($value) || $value < $min || $value > $max) {
                    throw $this->invalid("페이지 설정 {$field} 는 {$min}~{$max} 정수입니다.");
                }
                continue;
            }
            if (!is_bool($value)) {
                throw $this->invalid("페이지 설정 {$field} 는 true/false 입니다.");
            }
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function assertText(string $field, mixed $value): void
    {
        if ($field !== 'page_title' && $value === null) {
            return;
        }
        $multiline = $field === 'page_description';
        $text = is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : null;
        $valid = $text !== null
            && ($field !== 'page_title' || $text !== '')
            && mb_strlen($text) <= self::TEXT_LIMITS[$field]
            && !str_contains($text, '<') && !str_contains($text, '>')
            && preg_match($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $text) !== 1;
        if (!$valid) {
            throw $this->invalid(sprintf(
                '페이지 설정 %s 는 태그%s 없는 %s%d자 이하 글입니다.',
                $field,
                $multiline ? '' : '·줄바꿈',
                $field === 'page_title' ? '1~' : '',
                self::TEXT_LIMITS[$field]
            ));
        }
    }

    /** @throws SiteEditorOperationRejectedException */
    private function page(int $domainId, mixed $pageId): BlockPage
    {
        $page = is_int($pageId) && $pageId > 0 ? $this->pages->getPage($domainId, $pageId) : null;
        if ($page === null) {
            throw SiteEditRejection::of(
                SiteEditErrorCode::TARGET_NOT_FOUND,
                '블록 페이지를 찾을 수 없습니다: ' . json_encode($pageId),
                is_int($pageId) ? BlockPageService::resourceId($pageId) : ''
            );
        }
        return $page;
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw SiteEditRejection::of(SiteEditErrorCode::OPERATION_FAILED, $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return SiteEditRejection::of(SiteEditErrorCode::OPERATION_INVALID, $message);
    }
}
