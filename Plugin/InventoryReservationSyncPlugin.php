<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Plugin;

use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use Magento\InventorySalesApi\Api\Data\ItemToSellInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesEventInterface;
use Magento\InventorySalesApi\Api\PlaceReservationsForSalesEventInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Psr\Log\LoggerInterface;

class InventoryReservationSyncPlugin
{
    /**
     * @param Publisher $publisher
     * @param LoggerInterface $logger
     * @param StockUpdateCoalescer|null $coalescer
     * @param StockResolverInterface|null $stockResolver
     */
    public function __construct(
        private Publisher $publisher,
        private LoggerInterface $logger,
        private readonly ?StockUpdateCoalescer $coalescer = null,
        private readonly ?StockResolverInterface $stockResolver = null
    ) {
    }

    /**
     * @param PlaceReservationsForSalesEventInterface $subject
     * @param mixed $result
     * @param array<int, mixed> $items
     * @param SalesChannelInterface $salesChannel
     * @param SalesEventInterface $salesEvent
     * @return void
     */
    public function afterExecute(
        PlaceReservationsForSalesEventInterface $subject,
        mixed $result,
        array $items,
        SalesChannelInterface $salesChannel,
        SalesEventInterface $salesEvent
    ): void {
        try {
            $affectedSkus = [];
            foreach ($items as $item) {
                if ($item instanceof ItemToSellInterface) {
                    $sku = (string) $item->getSku();
                    if ($sku !== '') {
                        $affectedSkus[] = $sku;
                    }
                }
            }

            $uniqueSkus = array_values(array_unique($affectedSkus));
            if ($uniqueSkus === []) {
                return;
            }

            $stockId = $this->resolveStockId($salesChannel);
            if ($this->coalescer !== null) {
                $uniqueSkus = $this->coalescer->filterSkusForPublish($uniqueSkus, $stockId);
                if ($uniqueSkus === []) {
                    return;
                }
            }

            $this->publisher->publish([
                'type' => 'stock_delta_update',
                'stock_id' => $stockId,
                'skus' => $uniqueSkus,
                'sales_channel_type' => (string) ($salesChannel->getType() ?: SalesChannelInterface::TYPE_WEBSITE),
                'sales_channel_code' => (string) ($salesChannel->getCode() ?: 'base'),
                'timestamp' => time(),
                'updated_at_ms' => (int) round(microtime(true) * 1000)
            ]);
        } catch (\Throwable $e) {
            $this->logger->critical(
                sprintf('[MageCopilot_EdgeSync] Error publishing stock event to RabbitMQ: %s', $e->getMessage())
            );
        }
    }

    /**
     * Resolve MSI stock ID from sales channel, falling back to default stock 1.
     *
     * @param SalesChannelInterface $salesChannel
     * @return int
     */
    private function resolveStockId(SalesChannelInterface $salesChannel): int
    {
        if ($this->stockResolver === null) {
            return 1;
        }

        try {
            $channelType = (string) ($salesChannel->getType() ?: SalesChannelInterface::TYPE_WEBSITE);
            $channelCode = (string) ($salesChannel->getCode() ?: 'base');
            $stock = $this->stockResolver->execute($channelType, $channelCode);
            return (int) ($stock->getStockId() ?? 1);
        } catch (\Throwable) {
            return 1;
        }
    }
}
