<?php
declare(strict_types=1);

namespace Mublo\Plugin\Faq\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolCatalogInterface;
use Mublo\Core\Result\Result;
use Mublo\Helper\Security\HtmlSanitizer;
use Mublo\Plugin\Faq\Repository\FaqRepository;
use Mublo\Plugin\Faq\Service\FaqService;

/**
 * 사이트 편집 도구 faq_category.add·faq_category.update·faq.add·faq.update — FAQ 분류와 질문을 만들고 고친다.
 *
 * | 도구 | target | input |
 * |---|---|---|
 * | faq_category.add | {} | {category_name, sort_order?, is_active?} |
 * | faq_category.update | {category: 분류ID} | {category_name?, sort_order?, is_active?} |
 * | faq.add | {category: 분류ID} | {question, answer, sort_order?, is_active?} |
 * | faq.update | {faq: 항목ID} | {question?, answer?, category_id?, sort_order?, is_active?} |
 *
 * - 저장은 관리자 화면과 같은 FaqService 로 한다. 분류 주소(slug)는 FaqService 가 정하고 바꾸지 않는다(블록이 가리킨다).
 * - 답변은 회원 글과 같은 정화를 거친다. 스크립트·이벤트 속성·iframe·외부 이미지는 빠지고 warnings 로 알린다.
 *   태그가 없는 글은 빈 줄을 문단으로, 줄바꿈을 <br> 로 바꾼다.
 * - 삭제 도구는 없다. 끄기는 is_active: false. 만든 것은 묶음 되돌리기로만 지운다.
 */
final class FaqSiteEditHandler implements SiteEditorOperationHandlerInterface, SiteEditorToolCatalogInterface
{
    public const TOOLS = ['faq_category.add', 'faq_category.update', 'faq.add', 'faq.update'];

    private const CATEGORY_FIELDS = ['category_name', 'sort_order', 'is_active'];
    public const ITEM_FIELDS = ['question', 'answer', 'category_id', 'sort_order', 'is_active'];
    private const MAX_ANSWER = 20000;

    /** 만든 분류는 그 안의 항목(0)을 되돌린 뒤 지운다. */
    public const CREATED_CATEGORY_PHASE = 10;

    public function __construct(
        private readonly FaqService $faq,
        private readonly FaqRepository $repository
    ) {
    }

    public function toolCatalog(): array
    {
        return [
            'faq_category.add' => [
                'group' => 'faq',
                'target' => '{}',
                'input' => '{category_name, sort_order?, is_active?}',
                'summary' => 'FAQ 분류를 만든다(/faq 페이지·FAQ 블록에 보인다). 결과 category_id 로 같은 변경안의 faq.add 가 가리킨다.',
            ],
            'faq_category.update' => [
                'group' => 'faq',
                'target' => '{category: 분류ID}',
                'input' => '{category_name?, sort_order?, is_active?}',
                'summary' => 'FAQ 분류 이름·순서·사용 여부를 고친다. 지우기 대신 is_active:false.',
            ],
            'faq.add' => [
                'group' => 'faq',
                'target' => '{category: 분류ID}',
                'input' => '{question, answer, sort_order?, is_active?}',
                'summary' => 'FAQ 질문을 분류에 추가한다. answer 는 글 또는 간단한 HTML(p·ul·strong·a). 스크립트·iframe·외부 이미지는 빠진다.',
            ],
            'faq.update' => [
                'group' => 'faq',
                'target' => '{faq: 항목ID}',
                'input' => '{question?, answer?, category_id?, sort_order?, is_active?}',
                'summary' => 'FAQ 질문을 고친다. answer 를 고칠 때는 새 답변 전체를 준다. 지우기 대신 is_active:false.',
            ],
        ];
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
        $this->clean($operation, $context);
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
            throw new \LogicException('FAQ site edit operations must run inside a site mutation context.');
        }
        [$values, $warnings] = $this->clean($operation, $context);
        $domainId = $context->domainId;
        $target = (array) $operation['target'];

        switch ($operation['tool']) {
            case 'faq_category.add':
                $created = $this->ensure($this->faq->createCategory($domainId, $values, $mutation));
                $category = $this->category($domainId, (int) $created->get('category_id'));
                return new SiteEditorOperationResult(
                    ['category_id' => (int) $category['category_id'], 'category_slug' => (string) $category['category_slug']],
                    [self::categoryChange($category, null)]
                );

            case 'faq_category.update':
                $category = $this->category($domainId, $target['category']);
                $this->ensure($this->faq->updateCategory($domainId, (int) $category['category_id'], $values + self::pick($category, self::CATEGORY_FIELDS), $mutation));
                return new SiteEditorOperationResult(
                    ['category_id' => (int) $category['category_id'], 'updated' => array_keys($values)],
                    [self::categoryChange($this->category($domainId, (int) $category['category_id']), self::pick($category, self::CATEGORY_FIELDS))]
                );

            case 'faq.add':
                $category = $this->category($domainId, $target['category']);
                $created = $this->ensure($this->faq->createItem($domainId, ['category_id' => (int) $category['category_id']] + $values, $mutation));
                $item = $this->item($domainId, (int) $created->get('faq_id'));
                return new SiteEditorOperationResult(['faq_id' => (int) $item['faq_id']], [self::itemChange($item, null)], $warnings);

            default:
                $item = $this->item($domainId, $target['faq']);
                if (isset($values['category_id'])) {
                    $this->category($domainId, $values['category_id']);
                }
                $before = self::pick($item, self::ITEM_FIELDS);
                $this->ensure($this->faq->updateItem($domainId, (int) $item['faq_id'], $values + $before, $mutation));
                return new SiteEditorOperationResult(
                    ['faq_id' => (int) $item['faq_id'], 'updated' => array_keys($values)],
                    [self::itemChange($this->item($domainId, (int) $item['faq_id']), $before)],
                    $warnings
                );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    public static function pick(array $row, array $fields): array
    {
        $picked = [];
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            $picked[$field] = in_array($field, ['sort_order', 'is_active', 'category_id'], true) ? (int) $value : (string) $value;
        }
        return $picked;
    }

    /**
     * 도구 입력을 검증하고 저장할 값으로 바꾼다.
     *
     * @param array<string, mixed> $operation
     * @return array{0: array<string, mixed>, 1: list<string>} 저장할 값, 경고
     * @throws SiteEditorOperationRejectedException
     */
    private function clean(array $operation, SiteEditContext $context): array
    {
        $tool = (string) $operation['tool'];
        $target = (array) $operation['target'];
        $input = (array) $operation['input'];
        $domainId = $context->domainId;

        $targetKey = match ($tool) {
            'faq_category.add' => null,
            'faq_category.update', 'faq.add' => 'category',
            default => 'faq',
        };
        if ($targetKey === null ? $target !== [] : array_keys($target) !== [$targetKey]) {
            throw $this->invalid($tool . ' 의 target 은 ' . ($targetKey === null ? '{}' : '{' . $targetKey . '}') . ' 입니다.');
        }
        if ($targetKey !== null && !self::isReference($target[$targetKey])) {
            $targetKey === 'faq' ? $this->item($domainId, $target['faq']) : $this->category($domainId, $target['category']);
        }

        $allowed = str_starts_with($tool, 'faq_category.') ? self::CATEGORY_FIELDS
            : ($tool === 'faq.add' ? ['question', 'answer', 'sort_order', 'is_active'] : self::ITEM_FIELDS);
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) {
            throw $this->invalid("{$tool} 로 바꿀 수 없는 값입니다: " . implode(', ', $unknown));
        }
        if ($input === [] && str_ends_with($tool, '.update')) {
            throw $this->invalid("{$tool} 에는 고칠 값이 필요합니다.");
        }
        $required = match ($tool) {
            'faq_category.add' => ['category_name'],
            'faq.add' => ['question', 'answer'],
            default => [],
        };
        foreach ($required as $field) {
            if (!array_key_exists($field, $input)) {
                throw $this->invalid("{$tool} 에는 {$field} 가 필요합니다.");
            }
        }

        $values = [];
        $warnings = [];
        foreach ($input as $field => $value) {
            $values[$field] = match ($field) {
                'category_name' => $this->plain($field, $value, 100),
                'question' => $this->plain($field, $value, 500),
                'answer' => $this->answer($value, $warnings),
                'category_id' => self::isReference($value) ? $value : (int) $this->category($domainId, $value)['category_id'],
                'sort_order' => is_int($value) && $value >= 0 && $value <= 9999 ? $value : throw $this->invalid('sort_order 는 0~9999 정수입니다.'),
                default => is_bool($value) ? ($value ? 1 : 0) : throw $this->invalid("{$field} 는 true/false 입니다."),
            };
        }
        return [$values, $warnings];
    }

    /** @throws SiteEditorOperationRejectedException */
    private function plain(string $field, mixed $value, int $max): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > $max || preg_match('/[<>\x00-\x1F\x7F]/', $text) === 1) {
            throw $this->invalid("{$field} 는 태그·줄바꿈 없는 1~{$max}자 글입니다.");
        }
        return $text;
    }

    /**
     * 답변 — 회원 글과 같은 정화 + iframe·외부 이미지 제거. 태그 없는 글은 문단으로 바꾼다.
     *
     * @param list<string> $warnings
     * @throws SiteEditorOperationRejectedException
     */
    private function answer(mixed $value, array &$warnings): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > self::MAX_ANSWER) {
            throw $this->invalid('answer 는 1~' . self::MAX_ANSWER . '자 글(태그 없는 글 또는 HTML)입니다.');
        }
        $value = trim(str_replace("\r\n", "\n", $value));
        if (!str_contains($value, '<')) {
            return self::paragraphs($value);
        }
        if (preg_match('/<\s*(script|style|iframe|object|embed)\b|\son[a-z]+\s*=|javascript:|<img\b[^>]*\bsrc\s*=\s*["\']?(?!\/)/i', $value) === 1) {
            $warnings[] = '답변에서 스크립트·이벤트 속성·iframe·외부 이미지를 뺐습니다.';
        }
        $html = self::dropEmbeds(HtmlSanitizer::sanitizeEditorContent($value));
        if (trim(strip_tags($html)) === '' && !str_contains($html, '<img')) {
            throw $this->invalid('answer 를 정화하고 나니 남은 내용이 없습니다.');
        }
        // 글에 뺄 태그만 섞여 있었으면 정화 뒤에는 태그 없는 글이다 — 그 글처럼 문단으로.
        return str_contains($html, '<') ? $html : self::paragraphs(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** 태그 없는 글 — 빈 줄은 문단, 줄바꿈은 <br>. */
    private static function paragraphs(string $text): string
    {
        $paragraphs = preg_split('/\n\s*\n/', trim($text)) ?: [];
        return implode('', array_map(
            static fn (string $p): string => '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8'), false) . '</p>',
            array_filter($paragraphs, static fn (string $p): bool => trim($p) !== '')
        ));
    }

    /** 정화 뒤에도 남는 iframe(빈 태그)과 이 사이트 밖 이미지를 지운다. */
    private static function dropEmbeds(string $html): string
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="faq-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);
        $drop = [];
        foreach ($xpath->query('//iframe|//img') ?: [] as $node) {
            if ($node instanceof \DOMElement && ($node->tagName === 'iframe' || !str_starts_with($node->getAttribute('src'), '/') || str_starts_with($node->getAttribute('src'), '//'))) {
                $drop[] = $node;
            }
        }
        foreach ($drop as $node) {
            $node->parentNode?->removeChild($node);
        }
        $root = $doc->getElementById('faq-root');
        $out = '';
        foreach ($root?->childNodes ?? [] as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $category
     * @param array<string, mixed>|null $before 새로 만든 분류면 null
     * @return array<string, mixed>
     */
    private static function categoryChange(array $category, ?array $before): array
    {
        return [
            'resource_id' => FaqService::CATEGORY_RESOURCE . ':' . (int) $category['category_id'],
            'resource_type' => FaqService::CATEGORY_RESOURCE,
            'restore_phase' => $before === null ? self::CREATED_CATEGORY_PHASE : 0,
            'category_id' => (int) $category['category_id'],
            'before' => $before === null ? null : ['values' => $before],
            // 미리보기 overlay 가 분류 전체를 그린다.
            'after' => ['category_slug' => (string) $category['category_slug']] + self::pick($category, self::CATEGORY_FIELDS),
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed>|null $before 새로 만든 항목이면 null
     * @return array<string, mixed>
     */
    private static function itemChange(array $item, ?array $before): array
    {
        return [
            'resource_id' => FaqService::ITEM_RESOURCE . ':' . (int) $item['faq_id'],
            'resource_type' => FaqService::ITEM_RESOURCE,
            'restore_phase' => 0,
            'faq_id' => (int) $item['faq_id'],
            'before' => $before === null ? null : ['values' => $before],
            'after' => self::pick($item, self::ITEM_FIELDS),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    private function category(int $domainId, mixed $categoryId): array
    {
        $row = is_int($categoryId) && $categoryId > 0 ? $this->repository->findCategory($categoryId, $domainId) : null;
        if ($row === null) {
            throw new SiteEditorOperationRejectedException('TARGET_NOT_FOUND', 'FAQ 분류를 찾을 수 없습니다: ' . json_encode($categoryId), is_int($categoryId) ? FaqService::CATEGORY_RESOURCE . ':' . $categoryId : '');
        }
        return $row;
    }

    /**
     * @return array<string, mixed>
     * @throws SiteEditorOperationRejectedException
     */
    private function item(int $domainId, mixed $faqId): array
    {
        $row = is_int($faqId) && $faqId > 0 ? $this->repository->findItem($faqId, $domainId) : null;
        if ($row === null) {
            throw new SiteEditorOperationRejectedException('TARGET_NOT_FOUND', 'FAQ 항목을 찾을 수 없습니다: ' . json_encode($faqId), is_int($faqId) ? FaqService::ITEM_RESOURCE . ':' . $faqId : '');
        }
        return $row;
    }

    /** 앞 operation 결과 참조({"$ref": "op_01.result.category_id"}) — 엔진이 적용 직전에 값으로 바꾼다. */
    private static function isReference(mixed $value): bool
    {
        return is_array($value) && array_keys($value) === ['$ref'];
    }

    /** @throws SiteEditorOperationRejectedException */
    private function ensure(Result $result): Result
    {
        if ($result->isFailure()) {
            throw new SiteEditorOperationRejectedException('OPERATION_FAILED', $result->getMessage());
        }
        return $result;
    }

    private function invalid(string $message): SiteEditorOperationRejectedException
    {
        return new SiteEditorOperationRejectedException('OPERATION_INVALID', $message);
    }
}
