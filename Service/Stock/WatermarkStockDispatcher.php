<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service\Stock;

use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Model\StockSyncConfig;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Routes pure MSI inventory changelog and reservation deltas to the lightweight stock update queue.
 */
class WatermarkStockDispatcher
{
    /**
     * @param StockSyncConfig $config
     * @param PublisherInterface $publisher
     * @param StockUpdateCoalescer $coalescer
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StockSyncConfig $config,
        private readonly PublisherInterface $publisher,
        private readonly StockUpdateCoalescer $coalescer,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Check whether routing MSI watermark deltas to the lightweight stock queue is enabled.
     *
     * @return bool
     */
    public function isRoutingEnabled(): bool
    {
        return $this->config->isRouteInventoryWatermarksToStockQueueEnabled();
    }

    /**
     * Fetch and dispatch inventory_cl and inventory_reservation deltas grouped by MSI stock ID.
     *
     * @param AdapterInterface $connection
     * @param int|null $invWatermark
     * @param int|null $resWatermark
     * @param string $invClTable
     * @param string $sourceItemTable
     * @param string $sourceStockLinkTable
     * @param string $resTable
     * @param int $limit
     * @return array{
     *     status: string,
     *     total_skus: int,
     *     skipped_fresh: int,
     *     published_chunks: int,
     *     new_inv_version: int|null,
     *     new_res_id: int|null
     * }
     */
    public function dispatchChangelogDeltas(
        AdapterInterface $connection,
        ?int $invWatermark,
        ?int $resWatermark,
        string $invClTable,
        string $sourceItemTable,
        string $sourceStockLinkTable,
        string $resTable,
        int $limit
    ): array {
        $skusByStockId = [];
        $newInvVersion = $invWatermark;
        $newResId = $resWatermark;

        if ($invWatermark !== null) {
            [$invMap, $newInvVersion] = $this->fetchInventoryClStockDelta(
                $connection,
                $invClTable,
                $sourceItemTable,
                $sourceStockLinkTable,
                $invWatermark,
                $limit
            );
            $skusByStockId = $this->mergeStockMaps($skusByStockId, $invMap);
        }

        if ($resWatermark !== null) {
            [$resMap, $newResId] = $this->fetchReservationStockDelta(
                $connection,
                $resTable,
                $resWatermark,
                $limit
            );
            $skusByStockId = $this->mergeStockMaps($skusByStockId, $resMap);
        }

        if ($skusByStockId === []) {
            return [
                'status' => 'ok',
                'total_skus' => 0,
                'skipped_fresh' => 0,
                'published_chunks' => 0,
                'new_inv_version' => $newInvVersion,
                'new_res_id' => $newResId,
            ];
        }

        $result = $this->dispatchStockMap($skusByStockId, 'mview_inventory_watermark');

        return [
            'status' => $result['status'],
            'total_skus' => $result['total_skus'],
            'skipped_fresh' => $result['skipped_fresh'],
            'published_chunks' => $result['published_chunks'],
            'new_inv_version' => $newInvVersion,
            'new_res_id' => $newResId,
        ];
    }

    /**
     * Fetch changed SKUs grouped by stock ID and highest version ID from inventory_cl.
     *
     * @param AdapterInterface $connection
     * @param string $invClTable
     * @param string $sourceItemTable
     * @param string $sourceStockLinkTable
     * @param int $watermark
     * @param int $limit
     * @return array{0: array<int, list<string>>, 1: int}
     */
    public function fetchInventoryClStockDelta(
        AdapterInterface $connection,
        string $invClTable,
        string $sourceItemTable,
        string $sourceStockLinkTable,
        int $watermark,
        int $limit
    ): array {
        if (!$connection->isTableExists($sourceItemTable)) {
            return [[], $watermark];
        }

        $select = $connection->select()
            ->from(['icl' => $invClTable], ['version_id'])
            ->joinLeft(
                ['isi' => $sourceItemTable],
                'isi.source_item_id = icl.entity_id',
                ['sku' => 'isi.sku']
            );

        if ($connection->isTableExists($sourceStockLinkTable)) {
            $select->joinLeft(
                ['issl' => $sourceStockLinkTable],
                'issl.source_code = isi.source_code',
                ['stock_id' => 'issl.stock_id']
            );
        }

        $select->where('icl.version_id > ?', $watermark)
            ->order('icl.version_id ASC')
            ->limit($limit);

        return $this->collectStockSkuRows(
            array_values($connection->fetchAll($select)),
            'version_id',
            $watermark
        );
    }

    /**
     * Fetch changed SKUs grouped by stock ID and highest reservation ID from inventory_reservation.
     *
     * @param AdapterInterface $connection
     * @param string $resTable
     * @param int $watermark
     * @param int $limit
     * @return array{0: array<int, list<string>>, 1: int}
     */
    public function fetchReservationStockDelta(
        AdapterInterface $connection,
        string $resTable,
        int $watermark,
        int $limit
    ): array {
        $select = $connection->select()
            ->from(['ir' => $resTable], ['reservation_id', 'sku', 'stock_id'])
            ->where('ir.reservation_id > ?', $watermark)
            ->order('ir.reservation_id ASC')
            ->limit($limit);

        return $this->collectStockSkuRows(
            array_values($connection->fetchAll($select)),
            'reservation_id',
            $watermark
        );
    }

    /**
     * Deduplicate, skip freshly synced SKUs per stock ID, chunk, and publish to the stock queue.
     *
     * @param array $skusByStockId
     * @phpstan-param array<int, list<string>> $skusByStockId
     * @param string $reason
     * @return array{status: string, total_skus: int, skipped_fresh: int, published_chunks: int}
     */
    public function dispatchStockMap(array $skusByStockId, string $reason = 'mview_inventory_watermark'): array
    {
        $totalSkus = 0;
        $skippedFresh = 0;
        $publishedChunks = 0;
        $status = 'ok';
        $chunkSize = max(1, $this->config->getStockChunkSize());

        foreach ($skusByStockId as $stockId => $skus) {
            $normalizedStockId = $stockId > 0 ? $stockId : 1;
            $uniqueSkus = $this->normalizeSkus($skus);
            $totalSkus += count($uniqueSkus);

            $toDispatch = [];
            foreach ($uniqueSkus as $sku) {
                if ($this->coalescer->shouldDispatchWatermarkSku($sku, $normalizedStockId)) {
                    $toDispatch[] = $sku;
                } else {
                    $skippedFresh++;
                }
            }

            if ($toDispatch === []) {
                continue;
            }

            $chunks = array_chunk($toDispatch, $chunkSize);
            foreach ($chunks as $index => $chunk) {
                try {
                    $nowMs = (int) round(microtime(true) * 1000);
                    $payload = [
                        'updated_at_ms' => $nowMs,
                        'timestamp' => (int) floor($nowMs / 1000),
                        'type' => 'stock_delta_update',
                        'reason' => $reason,
                        'stock_id' => $normalizedStockId,
                        'skus' => $chunk,
                    ];
                    $this->publisher->publish(
                        Publisher::TOPIC_NAME,
                        json_encode($payload, JSON_THROW_ON_ERROR)
                    );
                    $publishedChunks++;
                } catch (\Throwable $e) {
                    $status = 'error';
                    $this->logger->error(sprintf(
                        '[MageCopilot_EdgeSync] Watermark stock publish failed at chunk %d/%d '
                        . '(stock_id=%d, reason=%s): %s',
                        $index + 1,
                        count($chunks),
                        $normalizedStockId,
                        $reason,
                        $e->getMessage()
                    ));
                    break 2;
                }
            }
        }

        if ($totalSkus > 0) {
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Watermark stock dispatch finished '
                . '(total_skus=%d, skipped_fresh=%d, published_chunks=%d, status=%s)',
                $totalSkus,
                $skippedFresh,
                $publishedChunks,
                $status
            ));
        }

        return [
            'status' => $status,
            'total_skus' => $totalSkus,
            'skipped_fresh' => $skippedFresh,
            'published_chunks' => $publishedChunks,
        ];
    }

    /**
     * Dispatch a flat list of SKUs for default stock 1.
     *
     * @param list<string> $skus
     * @param string $reason
     * @return array{status: string, total_skus: int, skipped_fresh: int, published_chunks: int}
     */
    public function dispatchSkus(array $skus, string $reason = 'mview_inventory_watermark'): array
    {
        return $this->dispatchStockMap([1 => $skus], $reason);
    }

    /**
     * Extract unique non-empty SKUs grouped by stock ID and highest watermark value from rows.
     *
     * @param array $rows
     * @phpstan-param list<array<string, mixed>> $rows
     * @param string $versionColumn
     * @param int $watermark
     * @return array{0: array<int, list<string>>, 1: int}
     */
    private function collectStockSkuRows(array $rows, string $versionColumn, int $watermark): array
    {
        $skusByStock = [];
        $maxVersion = $watermark;

        foreach ($rows as $row) {
            $ver = (int) ($row[$versionColumn] ?? 0);
            if ($ver > $maxVersion) {
                $maxVersion = $ver;
            }
            $rawSku = $row['sku'] ?? null;
            if (!is_string($rawSku)) {
                continue;
            }
            $trimmed = trim($rawSku);
            if ($trimmed === '') {
                continue;
            }
            $stockId = isset($row['stock_id']) && is_numeric($row['stock_id']) && (int) $row['stock_id'] > 0
                ? (int) $row['stock_id']
                : 1;
            $skusByStock[$stockId][] = $trimmed;
        }

        foreach ($skusByStock as $stockId => $skus) {
            $skusByStock[$stockId] = array_values(array_unique($skus));
        }

        return [$skusByStock, $maxVersion];
    }

    /**
     * Merge two per-stock-ID SKU maps into a single map.
     *
     * @param array $base
     * @phpstan-param array<int, list<string>> $base
     * @param array $addition
     * @phpstan-param array<int, list<string>> $addition
     * @return array<int, list<string>>
     */
    private function mergeStockMaps(array $base, array $addition): array
    {
        foreach ($addition as $stockId => $skus) {
            if (!isset($base[$stockId])) {
                $base[$stockId] = [];
            }
            foreach ($skus as $sku) {
                $base[$stockId][] = $sku;
            }
        }

        return $base;
    }

    /**
     * Normalize SKU list into unique non-empty trimmed strings.
     *
     * @param list<string> $skus
     * @return list<string>
     */
    private function normalizeSkus(array $skus): array
    {
        $normalized = [];
        foreach ($skus as $sku) {
            $trimmed = trim($sku);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }
}
