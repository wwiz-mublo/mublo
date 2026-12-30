<?php

namespace Tests\Unit\Core\Provider;

use Mublo\Contract\Block\BlockKitGatewayInterface;
use Mublo\Contract\Block\BlockPageQueryInterface;
use Mublo\Contract\Block\BlockContentCacheInvalidatorInterface;
use Mublo\Contract\Block\BlockPreviewRendererInterface;
use Mublo\Contract\Block\BlockMutationInterface;
use Mublo\Contract\Block\BlockMutationPreviewInterface;
use Mublo\Contract\Block\BlockReadOverlayInterface;
use Mublo\Contract\Block\BlockRenderContextInterface;
use Mublo\Contract\Board\BoardReadOverlayInterface;
use Mublo\Contract\Site\CompanyInfoInterface;
use Mublo\Contract\Site\DomainQueryInterface;
use Mublo\Contract\Site\SiteMutationRecorderInterface;
use Mublo\Contract\Site\ThemeReadOverlayInterface;
use Mublo\Contract\Menu\MenuManagementInterface;
use Mublo\Contract\Menu\MenuTreeManagementInterface;
use Mublo\Contract\Menu\MenuReadOverlayInterface;
use Mublo\Contract\Auth\ReauthenticationInterface;
use Mublo\Contract\Member\MemberAccountGatewayInterface;
use Mublo\Contract\Member\MemberLevelCatalogInterface;
use Mublo\Contract\Member\MemberActionQueryInterface;
use Mublo\Contract\Member\MemberPublicAppearanceQueryInterface;
use Mublo\Contract\Security\SensitiveValueCodecInterface;
use Mublo\Contract\CustomField\CustomFieldValueValidatorInterface;
use Mublo\Contract\CustomField\CustomFieldFileManagerInterface;
use Mublo\Core\Container\DependencyContainer;
use Mublo\Core\Provider\ServiceProvider;
use Mublo\Core\Registry\ContractRegistry;
use PHPUnit\Framework\TestCase;

class ServiceProviderContractBindingTest extends TestCase
{
    protected function tearDown(): void
    {
        DependencyContainer::resetInstance();
        parent::tearDown();
    }

    public function testMandatoryCoreContractsAreDiBindingsNotRegistryEntries(): void
    {
        $container = DependencyContainer::getInstance();
        (new ServiceProvider())->register($container);

        $registry = $container->get(ContractRegistry::class);
        foreach ([
            BlockKitGatewayInterface::class,
            BlockPageQueryInterface::class,
            BlockContentCacheInvalidatorInterface::class,
            BlockPreviewRendererInterface::class,
            BlockMutationInterface::class,
            BlockMutationPreviewInterface::class,
            BlockReadOverlayInterface::class,
            \Mublo\Contract\Block\BlockImageCleanupInterface::class,
            BlockRenderContextInterface::class,
            BoardReadOverlayInterface::class,
            CompanyInfoInterface::class,
            DomainQueryInterface::class,
            SiteMutationRecorderInterface::class,
            ThemeReadOverlayInterface::class,
            MenuManagementInterface::class,
            \Mublo\Contract\Menu\MenuItemQueryInterface::class,
            MenuTreeManagementInterface::class,
            MenuReadOverlayInterface::class,
            MemberAccountGatewayInterface::class,
            ReauthenticationInterface::class,
            MemberLevelCatalogInterface::class,
            MemberActionQueryInterface::class,
            MemberPublicAppearanceQueryInterface::class,
            SensitiveValueCodecInterface::class,
            CustomFieldValueValidatorInterface::class,
            CustomFieldFileManagerInterface::class,
        ] as $contract) {
            $this->assertTrue($container->has($contract));
            $this->assertFalse($registry->has($contract));
        }
    }
}
