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

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Batch-prefetches and resolves category assignments, anchor inheritance, slugs, and positions.
 */
class ProductCatalogContextResolver
{
    public const MAX_CATEGORY_POSITIONS = 50;

    /** @var array<int, array{name: string, url_key: string}> */
    private array $categoryCache = [];

    /** @var array<int, array{category_ids: list<int>, positions: array<int, int>}> */
    private array $categoryIndexCache = [];

    /**
     * @param CategoryCollectionFactory $categoryCollectionFactory
     * @param StoreManagerInterface     $storeManager
     * @param ProductAttributeHelper    $attributeHelper
     * @param LoggerInterface           $logger
     * @param ResourceConnection|null   $resourceConnection
     */
    public function __construct(
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly ProductAttributeHelper $attributeHelper,
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resourceConnection = null
    ) {
    }

    /**
     * Clear per-batch category index caches.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->categoryIndexCache = [];
    }

    /**
     * Clear all runtime category caches across store/emulation transitions.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->resetBatchCaches();
        $this->categoryCache = [];
    }

    /**
     * Ensure category names and slugs are loaded for the active store.
     *
     * @return void
     */
    public function ensureCategoriesLoaded(): void
    {
        if (!empty($this->categoryCache)) {
            return;
        }

        try {
            $collection = $this->categoryCollectionFactory->create();
            $collection->addAttributeToSelect(['name', 'url_key']);
            foreach ($collection as $category) {
                $this->categoryCache[(int) $category->getId()] = [
                    'name' => (string) $category->getName(),
                    'url_key' => (string) $category->getUrlKey(),
                ];
            }
        } catch (\Throwable) {
            $this->logger->warning('[MageCopilot_EdgeSync] Failed loading category cache.');
        }
    }

    /**
     * Resolve category IDs, names, slugs, and positions for a product.
     *
     * @param Product $product
     * @return array
     * @phpstan-return array{
     *     category_ids: list<int>,
     *     category_names: list<string>,
     *     category_slugs: list<string>,
     *     positions: array<int, int>
     * }
     */
    public function resolveCategoryData(Product $product): array
    {
        $productId = (int) $product->getId();
        $categoryPositions = [];

        if ($productId > 0 && isset($this->categoryIndexCache[$productId])) {
            $categoryIds = $this->categoryIndexCache[$productId]['category_ids'];
            $categoryPositions = $this->categoryIndexCache[$productId]['positions'];
        } else {
            $excludedRootIds = $this->resolveExcludedRootCategoryIds();
            $categoryIds = array_values(array_unique(array_filter(
                array_map('intval', (array) $product->getCategoryIds()),
                static fn(int $id): bool => $id > 0 && !in_array($id, $excludedRootIds, true)
            )));
        }

        $categoryNames = [];
        $categorySlugs = [];
        foreach ($categoryIds as $catId) {
            if (isset($this->categoryCache[$catId])) {
                $categoryNames[] = $this->categoryCache[$catId]['name'];
                $categorySlugs[] = $this->categoryCache[$catId]['url_key'];
            }
        }

        return [
            'category_ids' => array_values(array_unique($categoryIds)),
            'category_names' => array_values(array_unique($categoryNames)),
            'category_slugs' => array_values(array_unique($categorySlugs)),
            'positions' => $categoryPositions,
        ];
    }

    /**
     * Batch-prefetch category assignments (including anchor parents) and positions.
     *
     * @param array $productIds
     * @return void
     * @phpstan-param list<int> $productIds
     */
    public function prefetchCategoryIndex(array $productIds): void
    {
        if ($this->resourceConnection === null) {
            return;
        }

        $missingIds = [];
        foreach ($productIds as $pid) {
            if ($pid > 0 && !array_key_exists($pid, $this->categoryIndexCache)) {
                $missingIds[] = $pid;
            }
        }

        if ($missingIds === []) {
            return;
        }

        $storeId = $this->attributeHelper->resolveCurrentStoreId();

        try {
            $connection = $this->resourceConnection->getConnection();
            $tableInfo = $this->resolveCategoryIndexTable($connection, $storeId);
            if ($tableInfo === null) {
                return;
            }

            $select = $connection->select()
                ->from($tableInfo['table'], ['product_id', 'category_id', 'position'])
                ->where('product_id IN (?)', $missingIds);

            if ($tableInfo['scoped_to_store']) {
                $select->where('store_id = ?', $storeId);
            }

            $rows = $connection->fetchAll($select);
            if ($rows === []) {
                return;
            }

            $excludedRootIds = $this->resolveExcludedRootCategoryIds();
            $positionsByProduct = [];

            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['product_id'], $row['category_id'])) {
                    continue;
                }
                $pid = (int) $row['product_id'];
                $catId = (int) $row['category_id'];
                if ($pid <= 0 || $catId <= 0 || in_array($catId, $excludedRootIds, true)) {
                    continue;
                }
                $positionsByProduct[$pid][$catId] = (int) ($row['position'] ?? 0);
            }

            foreach ($positionsByProduct as $pid => $positions) {
                ksort($positions, SORT_NUMERIC);
                $this->categoryIndexCache[$pid] = [
                    'category_ids' => array_keys($positions),
                    'positions' => $positions,
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed batch-prefetching category index: ' . $e->getMessage()
            );
        }
    }

    /**
     * Resolve the category-product index table to query for the active store.
     *
     * @param AdapterInterface $connection
     * @param int              $storeId
     * @return array|null
     * @phpstan-return array{table: string, scoped_to_store: bool}|null
     */
    private function resolveCategoryIndexTable(AdapterInterface $connection, int $storeId): ?array
    {
        if ($this->resourceConnection === null) {
            return null;
        }

        $candidates = [
            [
                'table' => $this->resourceConnection->getTableName('catalog_category_product_index_store' . $storeId),
                'scoped_to_store' => true,
            ],
            [
                'table' => $this->resourceConnection->getTableName('catalog_category_product_index'),
                'scoped_to_store' => true,
            ],
            [
                'table' => $this->resourceConnection->getTableName('catalog_category_product'),
                'scoped_to_store' => false,
            ],
        ];

        foreach ($candidates as $candidate) {
            if ($connection->isTableExists($candidate['table'])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolve root category IDs to omit from product category_ids and position fields.
     *
     * @return array
     * @phpstan-return list<int>
     */
    private function resolveExcludedRootCategoryIds(): array
    {
        $excluded = [1];
        try {
            $store = $this->storeManager->getStore();
            if ($store instanceof Store) {
                $rootCategoryId = (int) $store->getRootCategoryId();
                if ($rootCategoryId > 1) {
                    $excluded[] = $rootCategoryId;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Unable to resolve store root category ID: ' . $e->getMessage()
            );
        }

        return $excluded;
    }
}
