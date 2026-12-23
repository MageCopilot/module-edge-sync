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

use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves MSI and legacy inventory status and salable quantities with page-level caching.
 */
class ProductStockResolver
{
    /** @var array<int, int> */
    private array $websiteStockIdCache = [];

    /** @var array<string, array{0: bool, 1: float}> */
    private array $stockCache = [];

    /** @var ProductStockPrefetcher */
    private ProductStockPrefetcher $stockPrefetcher;

    /**
     * @param StockRegistryInterface             $stockRegistry
     * @param IsProductSalableInterface|null     $isSalable
     * @param GetProductSalableQtyInterface|null $salableQty
     * @param StoreManagerInterface              $storeManager
     * @param LoggerInterface                    $logger
     * @param ResourceConnection|null            $resourceConnection
     * @param StockResolverInterface|null        $stockResolver
     * @param ProductStockPrefetcher|null        $stockPrefetcher
     */
    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly ?IsProductSalableInterface $isSalable,
        private readonly ?GetProductSalableQtyInterface $salableQty,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resourceConnection = null,
        private readonly ?StockResolverInterface $stockResolver = null,
        ?ProductStockPrefetcher $stockPrefetcher = null
    ) {
        $this->stockPrefetcher = $stockPrefetcher ?? new ProductStockPrefetcher($logger, $resourceConnection);
    }

    /**
     * Clear per-batch stock entries.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->stockCache = [];
    }

    /**
     * Clear all cached stock, website-stock IDs, and min_qty defaults.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->resetBatchCaches();
        $this->websiteStockIdCache = [];
        $this->stockPrefetcher->resetRuntimeCache();
    }

    /**
     * Batch-prefetch stock status and salable quantities for a page or composite children.
     *
     * @param array $skus
     * @param int   $websiteId
     * @param array $idToSku
     * @return void
     * @phpstan-param array<int|string> $skus
     * @phpstan-param array<int, string> $idToSku
     */
    public function prefetchStockForSkus(array $skus, int $websiteId = 1, array $idToSku = []): void
    {
        if ($this->resourceConnection === null) {
            return;
        }

        $missingSkus = [];
        foreach ($skus as $rawSku) {
            $sku = trim((string) $rawSku);
            if ($sku === '') {
                continue;
            }
            $cacheKey = "{$websiteId}:{$sku}";
            if (!array_key_exists($cacheKey, $this->stockCache)) {
                $missingSkus[$sku] = $sku;
            }
        }
        $missingSkuList = array_values($missingSkus);
        if ($missingSkuList === []) {
            return;
        }

        if ($this->isSalable !== null && $this->salableQty !== null) {
            $stockId = $this->resolveStockIdForWebsite($websiteId);
            $handled = $this->stockPrefetcher->prefetchFromMsiTables(
                $missingSkuList,
                $websiteId,
                $stockId,
                $this->stockCache
            );
            if ($handled) {
                return;
            }
        }

        if ($idToSku !== []) {
            $this->stockPrefetcher->prefetchFromLegacyTable($idToSku, $websiteId, $this->stockCache);
        }
    }

    /**
     * Resolve availability and salable quantity for a SKU/product from cache or Magento resolvers.
     *
     * @param string $sku
     * @param int    $productId
     * @param int    $websiteId
     * @return array
     * @phpstan-return array{0: bool, 1: float}
     */
    public function resolveStock(string $sku, int $productId, int $websiteId = 1): array
    {
        $cacheKey = "{$websiteId}:{$sku}";
        if (array_key_exists($cacheKey, $this->stockCache)) {
            return $this->stockCache[$cacheKey];
        }

        $stockId = $this->resolveStockIdForWebsite($websiteId);

        if ($this->isSalable !== null && $this->salableQty !== null) {
            try {
                $isAvailable = (bool) $this->isSalable->execute($sku, $stockId);
                $qty = $isAvailable ? (float) $this->salableQty->execute($sku, $stockId) : 0.0;
                return $this->stockCache[$cacheKey] = [$isAvailable, $qty];
            } catch (NoSuchEntityException) {
                return $this->stockCache[$cacheKey] = [false, 0.0];
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    '[MageCopilot_EdgeSync] MSI stock lookup failed for SKU "%s" on stock ID %d: %s',
                    $sku,
                    $stockId,
                    $e->getMessage()
                ));
            }
        }

        try {
            $stockItem = $this->stockRegistry->getStockItem($productId);
            $manageStock = (bool) $stockItem->getManageStock();
            $qty = (float) $stockItem->getQty();
            $isInStock = (bool) $stockItem->getIsInStock();
            if ($manageStock) {
                $isInStock = $isInStock && ($qty > 0);
            }
            return $this->stockCache[$cacheKey] = [$isInStock, $qty];
        } catch (\Throwable) {
            return [false, 0.0];
        }
    }

    /**
     * Resolve and cache the MSI stock ID assigned to a website.
     *
     * @param  int $websiteId
     * @return int
     */
    private function resolveStockIdForWebsite(int $websiteId): int
    {
        if (isset($this->websiteStockIdCache[$websiteId])) {
            return $this->websiteStockIdCache[$websiteId];
        }

        $stockId = 1;
        if ($this->stockResolver !== null) {
            try {
                $website = $this->storeManager->getWebsite($websiteId);
                $stock = $this->stockResolver->execute(
                    SalesChannelInterface::TYPE_WEBSITE,
                    (string) $website->getCode()
                );
                $stockId = (int) $stock->getStockId();
            } catch (\Throwable $e) {
                $this->logger->debug(sprintf(
                    '[MageCopilot_EdgeSync] Falling back to stock ID 1 for website %d: %s',
                    $websiteId,
                    $e->getMessage()
                ));
                $stockId = 1;
            }
        }

        return $this->websiteStockIdCache[$websiteId] = $stockId;
    }
}
