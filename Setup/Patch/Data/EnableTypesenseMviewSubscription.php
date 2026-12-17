<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Setup\Patch\Data;

use MageCopilot\EdgeSync\Service\MviewSubscriptionManager;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Activates Mview changelog triggers for typesense_products on module upgrade.
 */
class EnableTypesenseMviewSubscription implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly MviewSubscriptionManager $mviewSubscriptionManager
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $this->moduleDataSetup->startSetup();
        $this->mviewSubscriptionManager->ensureSubscribed();
        $this->moduleDataSetup->endSetup();

        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
