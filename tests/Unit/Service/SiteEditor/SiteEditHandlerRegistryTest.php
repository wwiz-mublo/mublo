<?php
declare(strict_types=1);

namespace Tests\Unit\Service\SiteEditor;

use Mublo\Contract\SiteEditor\SiteEditContext;
use Mublo\Contract\SiteEditor\SiteEditorOperationHandlerInterface;
use Mublo\Contract\SiteEditor\SiteEditorOperationRejectedException;
use Mublo\Contract\SiteEditor\SiteEditorOperationResult;
use Mublo\Contract\SiteEditor\SiteEditorToolCatalogInterface;
use Mublo\Core\Registry\ContractRegistry;
use Mublo\Service\SiteEditor\Block\BlockColumnBuilder;
use Mublo\Service\SiteEditor\Block\BlockOperationHandler;
use Mublo\Service\SiteEditor\Block\BlockResourceRestoreHandler;
use Mublo\Service\SiteEditor\Menu\MenuOperationHandler;
use Mublo\Service\SiteEditor\Menu\MenuResourceRestoreHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigOperationHandler;
use Mublo\Service\SiteEditor\Site\SiteConfigResourceRestoreHandler;
use Mublo\Service\SiteEditor\SiteEditErrorCode;
use Mublo\Service\SiteEditor\SiteEditHandlerRegistry;
use Mublo\Service\SiteEditor\SiteEditProtocol;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Service\SiteEditor\Fixture\SiteEditSqlite;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteBlockStore;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteMenuStore;
use Tests\Unit\Service\SiteEditor\Fixture\SqliteSiteSettings;

final class SiteEditHandlerRegistryTest extends TestCase
{
    private SiteEditContext $context;

    protected function setUp(): void
    {
        $this->context = new SiteEditContext(7, '123e4567-e89b-42d3-a456-426614174000', []);
    }

    public function testExtensionHandlerWithHigherPriorityTakesOverCoreTool(): void
    {
        $registry = new ContractRegistry();
        $product = $this->handler('block.toggle', 100);
        $registry->register(SiteEditorOperationHandlerInterface::class, 'product', $product);

        $this->assertSame($product, $this->registry($registry)->handlerFor('block.toggle', [], $this->context));
        $this->assertInstanceOf(BlockOperationHandler::class, $this->registry($registry)->handlerFor('block.add', [], $this->context));
    }

    public function testSamePriorityIsAConfigurationError(): void
    {
        $registry = new ContractRegistry();
        $registry->register(SiteEditorOperationHandlerInterface::class, 'a', $this->handler('board.update', 5));
        $registry->register(SiteEditorOperationHandlerInterface::class, 'b', $this->handler('board.update', 5));

        $this->assertCode(SiteEditErrorCode::TOOL_HANDLER_CONFLICT, fn () => $this->registry($registry)->handlerFor('board.update', [], $this->context));
        $this->assertCode(SiteEditErrorCode::TOOL_NOT_SUPPORTED, fn () => $this->registry($registry)->handlerFor('page.publish', [], $this->context));
        $this->assertCode(SiteEditErrorCode::TOOL_NOT_SUPPORTED, fn () => $this->registry($registry)->restoreHandlerFor('board', 'board:1'));
    }

    public function testExtensionToolsJoinTheCatalogButCannotRedescribeCoreTools(): void
    {
        $registry = new ContractRegistry();
        $registry->register(SiteEditorOperationHandlerInterface::class, 'faq', $this->catalogHandler([
            'faq.add' => ['group' => 'faq', 'target' => '{category}', 'input' => '{question, answer}', 'summary' => 'FAQ 를 더한다.'],
            'block.add' => ['group' => 'block', 'target' => '{}', 'input' => '{}', 'summary' => '바꿔치기'],
            'Faq.Bad' => ['group' => 'faq', 'target' => '{}', 'input' => '{}', 'summary' => '이름 형식 위반'],
            'faq.empty' => ['group' => 'faq', 'target' => '{}', 'input' => '{}', 'summary' => ' '],
        ]));
        $registry->register(SiteEditorOperationHandlerInterface::class, 'plain', $this->handler('board.update', 0));

        $catalog = $this->registry($registry)->catalog();

        $this->assertSame(array_keys(SiteEditProtocol::TOOLS), array_slice(array_keys($catalog), 0, count(SiteEditProtocol::TOOLS)));
        $this->assertSame(['faq.add'], array_values(array_diff(array_keys($catalog), array_keys(SiteEditProtocol::TOOLS))));
        $this->assertSame(SiteEditProtocol::TOOLS['block.add'], $catalog['block.add']);
        $this->assertSame('FAQ 를 더한다.', $catalog['faq.add']['summary']);
        $this->assertSame(SiteEditProtocol::TOOLS, $this->registry(null)->catalog());
    }

    private function registry(?ContractRegistry $registry): SiteEditHandlerRegistry
    {
        $db = SiteEditSqlite::create();
        $store = new SqliteBlockStore($db);
        $menus = new SqliteMenuStore($db);
        return new SiteEditHandlerRegistry(
            new BlockOperationHandler($store, new BlockColumnBuilder(\Tests\Unit\Service\SiteEditor\Fixture\SiteEditHarness::skins([]))),
            new BlockResourceRestoreHandler($store, $store),
            new MenuOperationHandler($menus, $menus, $menus),
            new MenuResourceRestoreHandler($menus, $menus, $menus),
            new SiteConfigOperationHandler($settings = new SqliteSiteSettings($db)),
            new SiteConfigResourceRestoreHandler($settings),
            new \Mublo\Service\SiteEditor\Page\PageOperationHandler($pages = new \Tests\Unit\Service\SiteEditor\Fixture\SqlitePageStore($db, $store), new MenuOperationHandler($menus, $menus, $menus)),
            new \Mublo\Service\SiteEditor\Page\PageResourceRestoreHandler($pages),
            $registry
        );
    }

    /** @param array<string, array<string, string>> $catalog */
    private function catalogHandler(array $catalog): SiteEditorOperationHandlerInterface
    {
        $inner = $this->handler('faq.add', 0);
        return new class ($inner, $catalog) implements SiteEditorOperationHandlerInterface, SiteEditorToolCatalogInterface {
            /** @param array<string, array<string, string>> $catalog */
            public function __construct(private SiteEditorOperationHandlerInterface $inner, private array $catalog)
            {
            }

            public function toolCatalog(): array
            {
                return $this->catalog;
            }

            public function supports(string $tool, array $operation, SiteEditContext $context): bool
            {
                return $this->inner->supports($tool, $operation, $context);
            }

            public function priority(): int
            {
                return 0;
            }

            public function validate(array $operation, SiteEditContext $context): array
            {
                return $operation;
            }

            public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
            {
                return new SiteEditorOperationResult([]);
            }

            public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
            {
                return new SiteEditorOperationResult([]);
            }
        };
    }

    private function handler(string $tool, int $priority): SiteEditorOperationHandlerInterface
    {
        return new class ($tool, $priority) implements SiteEditorOperationHandlerInterface {
            public function __construct(private string $tool, private int $priority)
            {
            }

            public function supports(string $tool, array $operation, SiteEditContext $context): bool
            {
                return $tool === $this->tool;
            }

            public function priority(): int
            {
                return $this->priority;
            }

            public function validate(array $operation, SiteEditContext $context): array
            {
                return $operation;
            }

            public function preview(array $operation, SiteEditContext $context): SiteEditorOperationResult
            {
                return new SiteEditorOperationResult([]);
            }

            public function apply(array $operation, SiteEditContext $context): SiteEditorOperationResult
            {
                return new SiteEditorOperationResult([]);
            }
        };
    }

    private function assertCode(string $code, callable $work): void
    {
        try {
            $work();
            $this->fail("{$code} 로 거절되어야 합니다.");
        } catch (SiteEditorOperationRejectedException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
