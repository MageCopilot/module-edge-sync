<?php

/**
 * MageCopilot - AI-Powered Store Operations Platform
 *
 * @category  MageCopilot
 * @package   MageCopilot_EdgeSync
 * @author    MageCopilot Team
 * @copyright Copyright (c) 2026 MageCopilot
 * @license   Proprietary
 */

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service\Mapper;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Psr\Log\LoggerInterface;

/**
 * Batch SQL stock prefetcher for MSI (inventory_stock_* + reservations + min_qty) and legacy tables.
 */
class ProductStockPrefetcher
{
    /** @var float|null */
    private ?float $defaultMinQtyCache = null;

    /**
     * @param LoggerInterface         $logger
     * @param ResourceConnection|null $resourceConnection
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resourceConnection = null
    ) {
    }

    /**
     * Clear cached global min_qty config.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->defaultMinQtyCache = null;
    }

    /**
     * Populate stockCache entries from MSI inventory_stock_{stock_id}, reservations, and min_qty thresholds.
     *
     * @param array $skus
     * @param int   $websiteId
     * @param int   $stockId
     * @param array $stockCache
     * @return bool
     * @phpstan-param list<string> $skus
     * @phpstan-param array<string, array{0: bool, 1: float}> $stockCache
     */
    public function prefetchFromMsiTables(array $skus, int $websiteId, int $stockId, array &$stockCache): bool
    {
        if ($this->resourceConnection === null) {
            return false;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $stockTable = $this->resourceConnection->getTableName('inventory_stock_' . $stockId);
            if (!$connection->isTableExists($stockTable)) {
                return false;
            }

            $stockSelect = $connection->select()
                ->from($stockTable, ['sku', 'quantity', 'is_salable'])
                ->where('sku IN (?)', $skus);
            $stockRows = $connection->fetchAll($stockSelect);

            $reservationsBySku = [];
            $reservationTable = $this->resourceConnection->getTableName('inventory_reservation');
            if ($connection->isTableExists($reservationTable)) {
                $reservationSelect = $connection->select()
                    ->from($reservationTable, ['sku', 'reserved_qty' => new Expression('SUM(quantity)')])
                    ->where('stock_id = ?', $stockId)
                    ->where('sku IN (?)', $skus)
                    ->group('sku');

                foreach ($connection->fetchAll($reservationSelect) as $resRow) {
                    if (is_array($resRow) && isset($resRow['sku'])) {
                        $reservationsBySku[(string) $resRow['sku']] = (float) ($resRow['reserved_qty'] ?? 0.0);
                    }
                }
            }

            $globalMinQty = $this->resolveDefaultMinQty();
            $customMinQtyBySku = $this->fetchCustomMinQtyBySku($skus, $globalMinQty);

            $rowsBySku = [];
            foreach ($stockRows as $row) {
                if (is_array($row) && isset($row['sku'])) {
                    $rowsBySku[(string) $row['sku']] = $row;
                }
            }

            foreach ($skus as $sku) {
                $cacheKey = "{$websiteId}:{$sku}";
                if (!isset($rowsBySku[$sku])) {
                    $stockCache[$cacheKey] = [false, 0.0];
                    continue;
                }

                $rowIsSalable = (bool) ($rowsBySku[$sku]['is_salable'] ?? false);
                $rawQty = (float) ($rowsBySku[$sku]['quantity'] ?? 0.0);
                $reservedQty = $reservationsBySku[$sku] ?? 0.0;
                $minQty = $customMinQtyBySku[$sku] ?? $globalMinQty;
                $salableQty = max(0.0, $rawQty + $reservedQty - $minQty);

                if (!$rowIsSalable) {
                    $stockCache[$cacheKey] = [false, 0.0];
                    continue;
                }

                if ($salableQty > 0.0) {
                    $stockCache[$cacheKey] = [true, $salableQty];
                }
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Batch MSI stock prefetch failed on stock ID %d: %s',
                $stockId,
                $e->getMessage()
            ));
            return false;
        }
    }

    /**
     * Populate stockCache from cataloginventory_stock_status for single-source/legacy setups.
     *
     * @param array $idToSku
     * @param int   $websiteId
     * @param array $stockCache
     * @return void
     * @phpstan-param array<int, string> $idToSku
     * @phpstan-param array<string, array{0: bool, 1: float}> $stockCache
     */
    public function prefetchFromLegacyTable(array $idToSku, int $websiteId, array &$stockCache): void
    {
        if ($this->resourceConnection === null || $idToSku === []) {
            return;
        }

        $productIds = array_values(array_unique(array_filter(
            array_map('intval', array_keys($idToSku)),
            static fn(int $id): bool => $id > 0
        )));
        if ($productIds === []) {
            return;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $statusTable = $this->resourceConnection->getTableName('cataloginventory_stock_status');
            if (!$connection->isTableExists($statusTable)) {
                return;
            }

            $websiteIds = array_values(array_unique([0, $websiteId]));
            $select = $connection->select()
                ->from($statusTable, ['product_id', 'website_id', 'qty', 'stock_status'])
                ->where('product_id IN (?)', $productIds)
                ->where('website_id IN (?)', $websiteIds)
                ->order('website_id ASC');

            $rowsByPid = [];
            foreach ($connection->fetchAll($select) as $row) {
                if (is_array($row) && isset($row['product_id'])) {
                    $rowsByPid[(int) $row['product_id']] = $row;
                }
            }

            foreach ($idToSku as $pid => $sku) {
                $cleanSku = trim((string) $sku);
                if ($cleanSku === '' || !isset($rowsByPid[(int) $pid])) {
                    continue;
                }
                $row = $rowsByPid[(int) $pid];
                $isInStock = (bool) ($row['stock_status'] ?? false);
                $qty = max(0.0, (float) ($row['qty'] ?? 0.0));
                $cacheKey = "{$websiteId}:{$cleanSku}";
                if (!$isInStock) {
                    $stockCache[$cacheKey] = [false, 0.0];
                } elseif ($qty > 0.0) {
                    $stockCache[$cacheKey] = [true, $qty];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Batch legacy stock prefetch failed: ' . $e->getMessage()
            );
        }
    }

    /**
     * Resolve and cache global cataloginventory default min_qty threshold (defaults to 0.0).
     *
     * @return float
     */
    private function resolveDefaultMinQty(): float
    {
        if ($this->defaultMinQtyCache !== null) {
            return $this->defaultMinQtyCache;
        }

        $minQty = 0.0;
        if ($this->resourceConnection !== null) {
            try {
                $connection = $this->resourceConnection->getConnection();
                $configTable = $this->resourceConnection->getTableName('core_config_data');
                if ($connection->isTableExists($configTable)) {
                    $select = $connection->select()
                        ->from($configTable, ['value'])
                        ->where('path = ?', 'cataloginventory/item_options/min_qty')
                        ->where('scope = ?', 'default')
                        ->where('scope_id = ?', 0)
                        ->limit(1);
                    $rawValue = $connection->fetchOne($select);
                    if (is_numeric($rawValue)) {
                        $minQty = (float) $rawValue;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->debug(
                    '[MageCopilot_EdgeSync] Unable to read global min_qty config: ' . $e->getMessage()
                );
            }
        }

        return $this->defaultMinQtyCache = $minQty;
    }

    /**
     * Batch-fetch custom per-SKU min_qty overrides from cataloginventory_stock_item.
     *
     * @param array $skus
     * @param float $globalMinQty
     * @return array
     * @phpstan-param list<string> $skus
     * @phpstan-return array<string, float>
     */
    private function fetchCustomMinQtyBySku(array $skus, float $globalMinQty): array
    {
        if ($this->resourceConnection === null || $skus === []) {
            return [];
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $stockItemTable = $this->resourceConnection->getTableName('cataloginventory_stock_item');
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');
            if (!$connection->isTableExists($stockItemTable) || !$connection->isTableExists($entityTable)) {
                return [];
            }

            $select = $connection->select()
                ->from(['si' => $stockItemTable], ['min_qty'])
                ->join(['p' => $entityTable], 'si.product_id = p.entity_id', ['sku'])
                ->where('p.sku IN (?)', $skus)
                ->where('si.use_config_min_qty = ?', 0);

            if ($globalMinQty <= 0.0) {
                $select->where('si.min_qty > ?', 0);
            }

            $overrides = [];
            foreach ($connection->fetchAll($select) as $row) {
                if (is_array($row) && isset($row['sku']) && is_numeric($row['min_qty'] ?? null)) {
                    $overrides[(string) $row['sku']] = (float) $row['min_qty'];
                }
            }

            return $overrides;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Custom min_qty prefetch skipped: ' . $e->getMessage()
            );
            return [];
        }
    }
}
