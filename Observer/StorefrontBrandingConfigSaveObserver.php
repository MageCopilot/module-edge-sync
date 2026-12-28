<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Observer;

use MageCopilot\EdgeSync\Service\StorefrontBrandingPublisher;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Syncs Storefront Branding configuration to Typesense after Admin config save.
 */
class StorefrontBrandingConfigSaveObserver implements ObserverInterface
{
    /**
     * @param StorefrontBrandingPublisher $publisher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StorefrontBrandingPublisher $publisher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Publish branding overrides without blocking Magento Admin save on transient failures.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $this->publisher->publishAllStores();
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Storefront branding sync failed after config save: ' . $e->getMessage()
            );
        }
    }
}
