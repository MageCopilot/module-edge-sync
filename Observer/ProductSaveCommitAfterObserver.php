<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Observer;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Service\IndexerService;
use Magento\Catalog\Model\Product;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes real-time product delta sync events to RabbitMQ after DB transaction commit.
 */
class ProductSaveCommitAfterObserver implements ObserverInterface
{
    /**
     * @param Config $config
     * @param IndexerService $indexerService
     * @param LoggerInterface $logger
     * @param PublisherInterface|null $publisher
     */
    public function __construct(
        private readonly Config $config,
        private readonly IndexerService $indexerService,
        private readonly LoggerInterface $logger,
        private readonly ?PublisherInterface $publisher = null
    ) {
    }

    /**
     * Dispatch product upsert delta to Typesense queue on product save commit.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        $product = $observer->getEvent()->getData('product');
        if (!$product instanceof Product) {
            return;
        }

        $productId = (int) $product->getId();
        if ($productId <= 0) {
            return;
        }

        $sku = (string) $product->getSku();
        $nowMs = (int) round(microtime(true) * 1000);
        $payload = [
            'updated_at_ms' => $nowMs,
            'timestamp' => (int) floor($nowMs / 1000),
            'action' => 'upsert',
            'ids' => [$productId],
            'skus' => array_values(array_filter([$sku])),
        ];

        $published = false;
        if ($this->publisher !== null) {
            try {
                $this->publisher->publish(
                    Consumer::TOPIC_PRODUCT_SYNC,
                    json_encode($payload, JSON_THROW_ON_ERROR)
                );
                $published = true;
                $this->logger->info(sprintf(
                    '[MageCopilot_EdgeSync] Dispatched product save event for ID %d (SKU: %s) to RabbitMQ',
                    $productId,
                    $sku
                ));
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    '[MageCopilot_EdgeSync] RabbitMQ publish failed for product save %d, executing direct sync: %s',
                    $productId,
                    $e->getMessage()
                ));
            }
        }

        if (!$published) {
            try {
                $this->indexerService->reindexList([$productId]);
            } catch (\Throwable $e) {
                $this->logger->error(sprintf(
                    '[MageCopilot_EdgeSync] Direct delta sync failed for saved product ID %d: %s',
                    $productId,
                    $e->getMessage()
                ));
            }
        }
    }
}
