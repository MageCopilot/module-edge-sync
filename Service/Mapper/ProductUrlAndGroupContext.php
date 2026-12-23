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
use Psr\Log\LoggerInterface;

/**
 * Batch-prefetches and resolves canonical URL rewrites and Adobe Commerce Shared Catalog group ACLs.
 */
class ProductUrlAndGroupContext
{
    /** @var array<int, string> */
    private array $urlRewriteCache = [];

    /** @var array<string, list<int>> */
    private array $sharedCatalogGroupsCache = [];

    /** @var bool|null */
    private ?bool $hasSharedCatalogTablesCache = null;

    /**
     * @param ProductAttributeHelper  $attributeHelper
     * @param LoggerInterface         $logger
     * @param ResourceConnection|null $resourceConnection
     */
    public function __construct(
        private readonly ProductAttributeHelper $attributeHelper,
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resourceConnection = null
    ) {
    }

    /**
     * Clear per-batch URL rewrite and shared catalog group caches.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->urlRewriteCache = [];
        $this->sharedCatalogGroupsCache = [];
    }

    /**
     * Clear runtime shared catalog table existence cache.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->resetBatchCaches();
        $this->hasSharedCatalogTablesCache = null;
    }

    /**
     * Resolve canonical URL path from batch rewrite cache or fallback slug.
     *
     * @param int    $productId
     * @param string $fallbackUrlKey
     * @return string
     */
    public function resolveUrlPath(int $productId, string $fallbackUrlKey): string
    {
        return ($productId > 0 && isset($this->urlRewriteCache[$productId]))
            ? $this->urlRewriteCache[$productId]
            : ltrim($fallbackUrlKey, '/');
    }

    /**
     * Return allowed customer groups from Adobe Commerce Shared Catalogs when installed.
     *
     * @param string $sku
     * @return array
     * @phpstan-return list<int>
     */
    public function getAllowedCustomerGroups(string $sku): array
    {
        return $this->hasSharedCatalogTablesCache === true
            ? ($this->sharedCatalogGroupsCache[$sku] ?? [])
            : [];
    }

    /**
     * Batch-prefetch canonical product URL rewrites for a page of product IDs.
     *
     * @param array $productIds
     * @return void
     * @phpstan-param list<int> $productIds
     */
    public function prefetchUrlRewrites(array $productIds): void
    {
        if ($this->resourceConnection === null) {
            return;
        }

        $missingIds = [];
        foreach ($productIds as $pid) {
            if ($pid > 0 && !array_key_exists($pid, $this->urlRewriteCache)) {
                $missingIds[] = $pid;
            }
        }

        if ($missingIds === []) {
            return;
        }

        $storeId = $this->attributeHelper->resolveCurrentStoreId();

        try {
            $connection = $this->resourceConnection->getConnection();
            $rewriteTable = $this->resourceConnection->getTableName('url_rewrite');
            if (!$connection->isTableExists($rewriteTable)) {
                return;
            }

            $select = $connection->select()
                ->from($rewriteTable, ['entity_id', 'request_path', 'metadata'])
                ->where('entity_type = ?', 'product')
                ->where('entity_id IN (?)', $missingIds)
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->order('url_rewrite_id ASC');

            $canonicalPaths = [];
            $fallbackPaths = [];

            foreach ($connection->fetchAll($select) as $row) {
                if (!is_array($row) || !isset($row['entity_id'], $row['request_path'])) {
                    continue;
                }
                $entityId = (int) $row['entity_id'];
                $requestPath = ltrim(trim((string) $row['request_path']), '/');
                if ($entityId <= 0 || $requestPath === '') {
                    continue;
                }

                $rawMeta = trim((string) ($row['metadata'] ?? ''));
                $isCanonical = ($rawMeta === '' || $rawMeta === '[]');
                if ($isCanonical && !isset($canonicalPaths[$entityId])) {
                    $canonicalPaths[$entityId] = $requestPath;
                } elseif (!isset($fallbackPaths[$entityId])) {
                    $fallbackPaths[$entityId] = $requestPath;
                }
            }

            foreach ($missingIds as $pid) {
                if (isset($canonicalPaths[$pid])) {
                    $this->urlRewriteCache[$pid] = $canonicalPaths[$pid];
                } elseif (isset($fallbackPaths[$pid])) {
                    $this->urlRewriteCache[$pid] = $fallbackPaths[$pid];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed batch-prefetching url_rewrite paths: ' . $e->getMessage()
            );
        }
    }

    /**
     * Batch-prefetch allowed customer groups from Adobe Commerce Shared Catalogs when installed.
     *
     * @param array $skus
     * @return void
     * @phpstan-param array<int|string> $skus
     */
    public function prefetchSharedCatalogGroups(array $skus): void
    {
        if ($this->resourceConnection === null || $this->hasSharedCatalogTablesCache === false) {
            return;
        }

        $missingSkus = [];
        foreach ($skus as $rawSku) {
            $cleanSku = trim((string) $rawSku);
            if ($cleanSku !== '' && !array_key_exists($cleanSku, $this->sharedCatalogGroupsCache)) {
                $missingSkus[$cleanSku] = $cleanSku;
            }
        }
        $missingSkuList = array_values($missingSkus);
        if ($missingSkuList === []) {
            return;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $scpiTable = $this->resourceConnection->getTableName('shared_catalog_product_item');
            $scTable = $this->resourceConnection->getTableName('shared_catalog');

            if ($this->hasSharedCatalogTablesCache === null) {
                $this->hasSharedCatalogTablesCache =
                    $connection->isTableExists($scpiTable) && $connection->isTableExists($scTable);
            }

            if (!$this->hasSharedCatalogTablesCache) {
                return;
            }

            $select = $connection->select()
                ->from(['scpi' => $scpiTable], ['sku'])
                ->join(['sc' => $scTable], 'scpi.customer_group_id = sc.customer_group_id', ['customer_group_id'])
                ->where('scpi.sku IN (?)', $missingSkuList);

            $groupsBySku = [];
            foreach ($connection->fetchAll($select) as $row) {
                if (!is_array($row) || !isset($row['sku'], $row['customer_group_id'])) {
                    continue;
                }
                $rowSku = trim((string) $row['sku']);
                $groupId = (int) $row['customer_group_id'];
                if ($rowSku !== '' && $groupId >= 0) {
                    $groupsBySku[$rowSku][$groupId] = $groupId;
                }
            }

            foreach ($groupsBySku as $rowSku => $groupMap) {
                $groupIds = array_values($groupMap);
                sort($groupIds, SORT_NUMERIC);
                $this->sharedCatalogGroupsCache[$rowSku] = $groupIds;
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed batch-prefetching Shared Catalog groups: ' . $e->getMessage()
            );
        }
    }
}
