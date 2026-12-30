<?php
declare(strict_types=1);

namespace Mublo\Service\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorResourceRestoreHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorToolCatalogInterface;
use Mublo\Contract\SiteEditor\SiteEditorToolOptionsInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Service\SiteEditor\Block\BlockOperationHandler;
use Mublo\Service\SiteEditor\Block\BlockResourceRestoreHandler;
use Mublo\Service\SiteEditor\Frame\FrameOperationHandler;
use Mublo\Service\SiteEditor\Frame\FrameResourceRestoreHandler;
use Mublo\Service\SiteEditor\Menu\MenuListOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuResourceRestoreHandler;
use Mublo\Service\SiteEditor\Page\PageOperationHandler;
use Mublo\Service\SiteEditor\Page\PageResourceRestoreHandler;
use Mublo\Service\SiteEditor\Policy\PolicyOperationHandler;
use Mublo\Service\SiteEditor\Policy\PolicyResourceRestoreHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigOperationHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigResourceRestoreHandler;

/**
 * 도구 handler 와 자원 복원 handler 를 찾는다.
 *
 * 코어 도구(block.*·page.*·menu.*·menu_list.update·site.update·company.update·seo.update·theme.apply·frame.*·policy.*)는 생성자로 받고, 패키지·플러그인 도구는 ContractRegistry 의
 * `register(SiteEditorOperationHandlerInterface::class, $key, $impl)` 로 받는다.
 * 같은 도구를 여러 handler 가 지원하면 priority() 가 큰 쪽이 맡고, 같으면 설치 구성 오류로 거절한다.
 */
final class SiteEditHandlerRegistry
{
    /** @var list<SiteEditorOperationHandlerInterface> */
    private array $coreHandlers;
    /** @var list<SiteEditorResourceRestoreHandlerInterface> */
    private array $coreRestoreHandlers;

    public function __construct(
        BlockOperationHandler $blockHandler,
        BlockResourceRestoreHandler $blockRestoreHandler,
        MenuOperationHandler $menuHandler,
        MenuResourceRestoreHandler $menuRestoreHandler,
        SiteConfigOperationHandler $siteConfigHandler,
        SiteConfigResourceRestoreHandler $siteConfigRestoreHandler,
        PageOperationHandler $pageHandler,
        PageResourceRestoreHandler $pageRestoreHandler,
        private readonly ?ContractRegistry $registry = null,
        ?FrameOperationHandler $frameHandler = null,
        ?FrameResourceRestoreHandler $frameRestoreHandler = null,
        ?PolicyOperationHandler $policyHandler = null,
        ?PolicyResourceRestoreHandler $policyRestoreHandler = null,
        ?MenuListOperationHandler $menuListHandler = null
    ) {
        $this->coreHandlers = [$blockHandler, $pageHandler, $menuHandler, $siteConfigHandler];
        $this->coreRestoreHandlers = [$blockRestoreHandler, $pageRestoreHandler, $menuRestoreHandler, $siteConfigRestoreHandler];
        if ($menuListHandler !== null) {
            $this->coreHandlers[] = $menuListHandler;
        }
        if ($frameHandler !== null) {
            $this->coreHandlers[] = $frameHandler;
        }
        if ($frameRestoreHandler !== null) {
            $this->coreRestoreHandlers[] = $frameRestoreHandler;
        }
        if ($policyHandler !== null) {
            $this->coreHandlers[] = $policyHandler;
        }
        if ($policyRestoreHandler !== null) {
            $this->coreRestoreHandlers[] = $policyRestoreHandler;
        }
    }

    /**
     * @param array<string, mixed> $operation
     * @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException
     */
    public function handlerFor(string $tool, array $operation, SiteEditContext $context): SiteEditorOperationHandlerInterface
    {
        $best = null;
        $bestPriority = null;
        $tie = false;
        foreach ($this->operationHandlers() as $handler) {
            if (!$handler->supports($tool, $operation, $context)) {
                continue;
            }
            $priority = $handler->priority();
            if ($bestPriority === null || $priority > $bestPriority) {
                $best = $handler;
                $bestPriority = $priority;
                $tie = false;
            } elseif ($priority === $bestPriority) {
                $tie = true;
            }
        }
        if ($best === null) {
            throw SiteEditRejection::of(SiteEditErrorCode::TOOL_NOT_SUPPORTED, "이 사이트에서 처리할 수 없는 도구입니다: {$tool}");
        }
        if ($tie) {
            throw SiteEditRejection::of(SiteEditErrorCode::TOOL_HANDLER_CONFLICT, "도구 {$tool} 를 같은 우선순위로 처리하는 handler 가 둘 이상입니다.");
        }
        return $best;
    }

    /**
     * 이 사이트에서 handler 가 맡는 카탈로그 도구와 그 선택지.
     *
     * @param list<string> $tools 프로토콜 카탈로그의 도구 이름
     * @return array<string, array<string, list<array<string, mixed>>>> 도구 → 입력 필드 → 선택지
     */
    public function availableTools(array $tools, SiteEditContext $context): array
    {
        $available = [];
        foreach ($tools as $tool) {
            try {
                $handler = $this->handlerFor($tool, ['tool' => $tool, 'target' => [], 'input' => []], $context);
            } catch (\Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException) {
                continue;
            }
            $available[$tool] = $handler instanceof SiteEditorToolOptionsInterface
                ? $handler->toolOptions($tool, $context->domainId)
                : [];
        }
        return $available;
    }

    /**
     * 프로토콜이 아는 도구 전부 — 코어 카탈로그 뒤에 패키지·플러그인 handler 가 알린 도구.
     *
     * 코어 이름과 겹치거나 형식이 틀린 항목은 버린다(설치된 확장이 코어 도구 설명을 바꿀 수 없다).
     *
     * @return array<string, array{group:string,target:string,input:string,summary:string}>
     */
    public function catalog(): array
    {
        $catalog = SiteEditProtocol::TOOLS;
        foreach ($this->registered(SiteEditorOperationHandlerInterface::class) as $handler) {
            if (!$handler instanceof SiteEditorToolCatalogInterface) {
                continue;
            }
            foreach ($handler->toolCatalog() as $tool => $info) {
                if (isset($catalog[$tool]) || !self::validEntry($tool, $info)) {
                    continue;
                }
                $catalog[$tool] = [
                    'group' => $info['group'],
                    'target' => $info['target'],
                    'input' => $info['input'],
                    'summary' => $info['summary'],
                ];
            }
        }
        return $catalog;
    }

    /** @throws \Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException */
    public function restoreHandlerFor(string $resourceType, string $resourceId): SiteEditorResourceRestoreHandlerInterface
    {
        $found = [];
        foreach ($this->restoreHandlers() as $handler) {
            if ($handler->supportsResource($resourceType)) {
                $found[] = $handler;
            }
        }
        if (count($found) !== 1) {
            throw SiteEditRejection::of(
                $found === [] ? SiteEditErrorCode::TOOL_NOT_SUPPORTED : SiteEditErrorCode::TOOL_HANDLER_CONFLICT,
                "자원 {$resourceType} 를 되돌릴 handler 를 하나로 정할 수 없습니다.",
                $resourceId
            );
        }
        return $found[0];
    }

    private static function validEntry(mixed $tool, mixed $info): bool
    {
        if (!is_string($tool) || preg_match('/^[a-z][a-z0-9_]{0,39}\.[a-z][a-z0-9_]{0,39}$/D', $tool) !== 1 || !is_array($info)) {
            return false;
        }
        foreach (['group', 'target', 'input', 'summary'] as $key) {
            if (!is_string($info[$key] ?? null) || trim($info[$key]) === '' || mb_strlen($info[$key]) > 400) {
                return false;
            }
        }
        return true;
    }

    /** @return list<SiteEditorOperationHandlerInterface> */
    private function operationHandlers(): array
    {
        return [...$this->coreHandlers, ...$this->registered(SiteEditorOperationHandlerInterface::class)];
    }

    /** @return list<SiteEditorResourceRestoreHandlerInterface> */
    private function restoreHandlers(): array
    {
        return [...$this->coreRestoreHandlers, ...$this->registered(SiteEditorResourceRestoreHandlerInterface::class)];
    }

    /**
     * @template T of object
     * @param class-string<T> $contract
     * @return list<T>
     */
    private function registered(string $contract): array
    {
        if ($this->registry === null) {
            return [];
        }
        $handlers = [];
        foreach ($this->registry->keys($contract) as $key) {
            $handler = $this->registry->get($contract, $key);
            if ($handler instanceof $contract) {
                $handlers[] = $handler;
            }
        }
        return $handlers;
    }
}
