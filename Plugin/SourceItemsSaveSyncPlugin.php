<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Plugin;

use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Psr\Log\LoggerInterface;

class SourceItemsSaveSyncPlugin
{
    /**
     * @param Publisher $publisher
     * @param LoggerInterface $logger
     * @param StockUpdateCoalescer|null $coalescer
     */
    public function __construct(
        private readonly Publisher $publisher,
        private readonly LoggerInterface $logger,
        private readonly ?StockUpdateCoalescer $coalescer = null
    ) {
    }

    /**
     * Intercept MSI source item inventory updates and publish affected SKUs to RabbitMQ.
     *
     * @param SourceItemsSaveInterface $subject
     * @param mixed $result
     * @param array<int, mixed> $sourceItems
     * @return void
     */
    public function afterExecute(
        SourceItemsSaveInterface $subject,
        mixed $result,
        array $sourceItems
    ): void {
        try {
            $skus = [];
            foreach ($sourceItems as $item) {
                if ($item instanceof SourceItemInterface) {
                    $sku = (string) $item->getSku();
                    if ($sku !== '') {
                        $skus[] = $sku;
                    }
                }
            }

            $uniqueSkus = array_values(array_unique($skus));
            if ($uniqueSkus === []) {
                return;
            }

            if ($this->coalescer !== null) {
                $uniqueSkus = $this->coalescer->filterSkusForPublish($uniqueSkus, 1);
                if ($uniqueSkus === []) {
                    return;
                }
            }

            $nowMs = (int) round(microtime(true) * 1000);
            $this->publisher->publish([
                'updated_at_ms' => $nowMs,
                'timestamp' => (int) floor($nowMs / 1000),
                'type' => 'stock_delta_update',
                'skus' => $uniqueSkus,
            ]);
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Dispatched MSI source item updates for %d SKUs',
                count($uniqueSkus)
            ));
        } catch (\Throwable $e) {
            $this->logger->critical(sprintf(
                '[MageCopilot_EdgeSync] Error publishing MSI source items update to RabbitMQ: %s',
                $e->getMessage()
            ));
        }
    }
}
