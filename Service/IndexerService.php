<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class IndexerService
{
    public const REBUILD_LOCK_NAME = 'magecopilot_edgesync_bluegreen_rebuild';

    public function __construct(
        private TypesenseClient $client,
        private ProductSchema $schema,
        private ProductDataMapper $mapper,
        private ProductCollectionFactory $productCollectionFactory,
        private Config $config,
        private LoggerInterface $logger,
        private StoreManagerInterface $storeManager,
        private ?ResourceConnection $resourceConnection = null,
        private ?LockManagerInterface $lockManager = null
    ) {
    }

    /**
     * Ensure collection (and alias) exists in Typesense with current schema.
     *
     * @param bool $recreate
     * @param string|null $customCollectionName
     * @return void
     */
    public function ensureCollection(bool $recreate = false, ?string $customCollectionName = null): void
    {
        $collectionName = $customCollectionName ?: $this->config->getCollectionName();

        if ($recreate) {
            $physicalName = $this->buildVersionedCollectionName($collectionName, time());
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Recreating collection %s via physical target %s',
                $collectionName,
                $physicalName
            ));
            $this->client->createCollection($this->schema->getSchema($physicalName));
            $this->swapAliasSafely($collectionName, $physicalName);
            return;
        }

        if (!$this->client->collectionExists($collectionName)) {
            $physicalName = $this->buildVersionedCollectionName($collectionName, time());
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Bootstrapping alias "%s" -> physical collection "%s"',
                $collectionName,
                $physicalName
            ));
            $this->client->createCollection($this->schema->getSchema($physicalName));
            $this->client->upsertAlias($collectionName, $physicalName);
        }
    }

    /**
     * Atomically swap a Typesense alias to a newly built physical collection.
     *
     * Handles first-time cutover from legacy non-aliased collections.
     *
     * @param string $aliasName
     * @param string $newPhysicalCollection
     * @return void
     */
    public function swapAliasSafely(string $aliasName, string $newPhysicalCollection): void
    {
        $oldPhysical = $this->swapAliasWithoutCleanup($aliasName, $newPhysicalCollection);
        if ($oldPhysical !== null) {
            $this->client->deleteCollection($oldPhysical);
        }
    }

    /**
     * Copy rules and atomically point an alias to a new physical collection.
     *
     * Returns any superseded physical collection name for deferred deletion.
     *
     * @param string $aliasName
     * @param string $newPhysicalCollection
     * @return string|null Superseded physical collection to delete after swap
     */
    private function swapAliasWithoutCleanup(string $aliasName, string $newPhysicalCollection): ?string
    {
        $existingAlias = $this->client->getAlias($aliasName);
        if ($existingAlias !== null
            && isset($existingAlias['collection_name'])
            && is_string($existingAlias['collection_name'])
            && $existingAlias['collection_name'] !== ''
        ) {
            $oldPhysical = $existingAlias['collection_name'];
            if ($oldPhysical !== $newPhysicalCollection) {
                $this->client->copyCollectionRules($oldPhysical, $newPhysicalCollection);
            }
            $this->client->upsertAlias($aliasName, $newPhysicalCollection);
            return $oldPhysical !== $newPhysicalCollection ? $oldPhysical : null;
        }

        if ($this->client->collectionExists($aliasName)) {
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Migrating legacy physical collection "%s" to Blue-Green alias -> "%s"',
                $aliasName,
                $newPhysicalCollection
            ));
            $this->client->copyCollectionRules($aliasName, $newPhysicalCollection);
            $this->client->deleteCollection($aliasName);
        }

        $this->client->upsertAlias($aliasName, $newPhysicalCollection);
        return null;
    }

    /**
     * Swap all aliases simultaneously first, then delete superseded physical collections.
     *
     * @param array $physicalMap Logical alias => new physical collection
     * @phpstan-param array<string, string> $physicalMap
     * @param array $unswappedPhysical Tracked unswapped collections
     * @phpstan-param array<string, string> $unswappedPhysical
     * @return void
     */
    private function swapAllAliasesAtomically(array $physicalMap, array &$unswappedPhysical): void
    {
        $swapPlan = [];
        foreach ($physicalMap as $logicalName => $physicalName) {
            $existingAlias = $this->client->getAlias($logicalName);
            if ($existingAlias !== null
                && isset($existingAlias['collection_name'])
                && is_string($existingAlias['collection_name'])
                && $existingAlias['collection_name'] !== ''
            ) {
                $oldPhysical = $existingAlias['collection_name'];
                if ($oldPhysical !== $physicalName) {
                    $this->client->copyCollectionRules($oldPhysical, $physicalName);
                }
                $swapPlan[] = [
                    'logical' => $logicalName,
                    'physical' => $physicalName,
                    'mode' => 'alias',
                    'old_physical' => $oldPhysical !== $physicalName ? $oldPhysical : null,
                ];
                continue;
            }

            $isLegacy = $this->client->collectionExists($logicalName);
            if ($isLegacy) {
                $this->logger->info(sprintf(
                    '[MageCopilot_EdgeSync] Migrating legacy physical collection "%s" to Blue-Green alias -> "%s"',
                    $logicalName,
                    $physicalName
                ));
                $this->client->copyCollectionRules($logicalName, $physicalName);
            }

            $swapPlan[] = [
                'logical' => $logicalName,
                'physical' => $physicalName,
                'mode' => $isLegacy ? 'legacy' : 'fresh',
                'old_physical' => null,
            ];
        }

        // Execute all alias flips back-to-back before deleting any old physical collections
        $oldPhysicalToDelete = [];
        foreach ($swapPlan as $entry) {
            if ($entry['mode'] === 'legacy') {
                $this->client->deleteCollection($entry['logical']);
            }
            $this->client->upsertAlias($entry['logical'], $entry['physical']);
            unset($unswappedPhysical[$entry['logical']]);
            if ($entry['old_physical'] !== null) {
                $oldPhysicalToDelete[] = $entry['old_physical'];
            }
        }

        foreach ($oldPhysicalToDelete as $oldPhysical) {
            $this->client->deleteCollection($oldPhysical);
        }
    }

    /**
     * Reindex all catalog products to Typesense with zero-downtime Blue-Green alias swaps.
     *
     * @param bool $recreateCollection
     * @param string|null $targetStore Optional store code (e.g. 'es', 'pt', 'default')
     * @return array{total: int, indexed: int, failed: int, duration_seconds: float}
     */
    public function reindexAll(bool $recreateCollection = false, ?string $targetStore = null): array
    {
        $startTime = microtime(true);
        $startedAtMs = (int) round($startTime * 1000);
        $startedAtDb = gmdate('Y-m-d H:i:s', (int) floor($startedAtMs / 1000) - 2);
        $startClVersionId = $this->getMaxChangelogVersionId();

        $mainCollection = $this->config->getCollectionName();
        $targetStores = $this->resolveTargetStoreNames($targetStore);
        $logicalTargets = array_merge([$mainCollection], $targetStores);

        $useBlueGreen = $recreateCollection || !$this->allCollectionsExist($logicalTargets);
        $physicalMap = [];
        $unswappedPhysical = [];

        if ($useBlueGreen) {
            $lockAcquired = false;
            if ($this->lockManager !== null) {
                $lockAcquired = $this->lockManager->lock(self::REBUILD_LOCK_NAME, 0);
                if (!$lockAcquired) {
                    throw new \RuntimeException(
                        'Another Blue-Green Typesense rebuild is already in progress.'
                    );
                }
            }

            $timestamp = (int) floor($startedAtMs / 1000);
            foreach ($logicalTargets as $logicalName) {
                $physicalName = $this->buildVersionedCollectionName($logicalName, $timestamp);
                $physicalMap[$logicalName] = $physicalName;
            }

            try {
                foreach ($physicalMap as $logicalName => $physicalName) {
                    $this->logger->info(sprintf(
                        '[MageCopilot_EdgeSync] Creating Blue-Green physical collection "%s" for alias "%s"',
                        $physicalName,
                        $logicalName
                    ));
                    $this->client->createCollection($this->schema->getSchema($physicalName));
                    $unswappedPhysical[$logicalName] = $physicalName;
                }

                $targetPhysicalList = array_values($physicalMap);
                $stats = $this->indexFullCatalogIntoTargets(
                    $physicalMap[$mainCollection],
                    array_values(array_diff_key($physicalMap, [$mainCollection => true]))
                );

                if ($stats['total'] > 0
                    && ($stats['failed'] > $stats['indexed'] || $stats['indexed'] === 0)
                ) {
                    throw new \RuntimeException(sprintf(
                        'Blue-Green rebuild aborted before alias swap (total=%d, indexed=%d, failed=%d).',
                        $stats['total'],
                        $stats['indexed'],
                        $stats['failed']
                    ));
                }

                $this->mapper->resetRuntimeCache();
                $deltaStats = $this->catchUpDeltasDuringRebuild(
                    $startedAtDb,
                    $startClVersionId,
                    $targetPhysicalList
                );
                $stats['indexed'] += $deltaStats['indexed'];
                $stats['failed'] += $deltaStats['failed'];

                $this->swapAllAliasesAtomically($physicalMap, $unswappedPhysical);
            } catch (\Throwable $e) {
                $this->cleanupPhysicalCollections(array_values($unswappedPhysical));
                throw $e;
            } finally {
                if ($lockAcquired && $this->lockManager !== null) {
                    $this->lockManager->unlock(self::REBUILD_LOCK_NAME);
                }
            }
        } else {
            foreach ($logicalTargets as $logicalName) {
                $physicalMap[$logicalName] = $this->client->resolvePhysicalCollectionName($logicalName);
            }

            $stats = $this->indexFullCatalogIntoTargets(
                $physicalMap[$mainCollection],
                array_values(array_diff_key($physicalMap, [$mainCollection => true]))
            );
        }

        $duration = round(microtime(true) - $startTime, 2);

        return [
            'total' => $stats['total'],
            'indexed' => $stats['indexed'],
            'failed' => $stats['failed'],
            'duration_seconds' => $duration,
        ];
    }

    /**
     * Resolve target store partition collection names.
     *
     * @param string|null $targetStore
     * @return list<string>
     */
    private function resolveTargetStoreNames(?string $targetStore): array
    {
        if ($targetStore !== null && $targetStore !== '') {
            return ["products_{$targetStore}"];
        }

        $partitionedStores = array_map(
            fn(\Magento\Store\Api\Data\StoreInterface $store) => (string) $store->getCode(),
            $this->storeManager->getStores(false)
        );
        if (!in_array('default', $partitionedStores, true)) {
            $partitionedStores[] = 'default';
        }

        return array_values(array_map(
            static fn(string $storeCode): string => "products_{$storeCode}",
            $partitionedStores
        ));
    }

    /**
     * Check whether all logical collection names (or their aliases) exist in Typesense.
     *
     * @param list<string> $logicalNames
     * @return bool
     */
    private function allCollectionsExist(array $logicalNames): bool
    {
        foreach ($logicalNames as $logicalName) {
            if (!$this->client->collectionExists($logicalName)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Generate a non-colliding timestamped physical collection name.
     *
     * @param string $logicalName
     * @param int $timestamp
     * @return string
     */
    private function buildVersionedCollectionName(string $logicalName, int $timestamp): string
    {
        $candidate = "{$logicalName}_{$timestamp}";
        $currentPhysical = $this->client->resolvePhysicalCollectionName($logicalName);

        while ($candidate === $currentPhysical || $this->client->collectionExists($candidate)) {
            $timestamp++;
            $candidate = "{$logicalName}_{$timestamp}";
        }

        return $candidate;
    }

    /**
     * Index all enabled and visible products in paginated chunks into physical target collections.
     *
     * @param string $mainTarget
     * @param list<string> $storeTargets
     * @return array{total: int, indexed: int, failed: int}
     */
    private function indexFullCatalogIntoTargets(string $mainTarget, array $storeTargets): array
    {
        $batchSize = $this->config->getBatchSize();

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('*')
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_BOTH,
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH
            ]])
            ->setPageSize($batchSize);

        $totalProducts = (int) $collection->getSize();
        $indexedCount = 0;
        $failedCount = 0;

        $pages = (int) $collection->getLastPageNumber();

        for ($currentPage = 1; $currentPage <= $pages; $currentPage++) {
            $collection->setCurPage($currentPage)
                ->addMediaGalleryData()
                ->addTierPriceData()
                ->load();

            $batch = [];
            foreach ($collection as $product) {
                try {
                    $batch[] = $this->mapper->map($product);
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf(
                        '[MageCopilot_EdgeSync] Error mapping product ID %s: %s',
                        (string) $product->getId(),
                        $e->getMessage()
                    ));
                    $failedCount++;
                }
            }

            if (!empty($batch)) {
                $res = $this->client->importDocuments($mainTarget, $batch, 'upsert');
                $indexedCount += $res['success_count'];
                $failedCount += $res['failed_count'];

                foreach ($storeTargets as $storeTarget) {
                    $this->client->importDocuments($storeTarget, $batch, 'upsert');
                }
            }

            $collection->clear();
        }

        return [
            'total' => $totalProducts,
            'indexed' => $indexedCount,
            'failed' => $failedCount,
        ];
    }

    /**
     * Catch up product mutations, failures, and deletions that occurred during Blue-Green rebuild.
     *
     * @param string $startedAtDb
     * @param int|null $startClVersionId
     * @param list<string> $physicalTargets
     * @return array{indexed: int, deleted: int, failed: int}
     */
    private function catchUpDeltasDuringRebuild(
        string $startedAtDb,
        ?int $startClVersionId,
        array $physicalTargets
    ): array {
        $deltaIds = $this->collectDeltaProductIdsSince($startedAtDb, $startClVersionId);
        if ($deltaIds === [] || $physicalTargets === []) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $parentIds = $this->resolveParentProductIds($deltaIds);
        $candidateIds = array_values(array_unique(array_merge($deltaIds, $parentIds)));

        $this->logger->info(sprintf(
            '[MageCopilot_EdgeSync] Applying %d delta candidate product(s) from rebuild window (since %s)',
            count($candidateIds),
            $startedAtDb
        ));

        return $this->syncIdsIntoCollections($candidateIds, $physicalTargets);
    }

    /**
     * Capture the current max version_id of typesense_products_cl before rebuild starts.
     *
     * @return int|null
     */
    private function getMaxChangelogVersionId(): ?int
    {
        if ($this->resourceConnection === null) {
            return null;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $clTable = $this->resourceConnection->getTableName('typesense_products_cl');
            if (!$connection->isTableExists($clTable)) {
                return null;
            }

            $maxVersion = $connection->fetchOne(
                $connection->select()->from($clTable, ['max_v' => new \Zend_Db_Expr('COALESCE(MAX(version_id), 0)')])
            );

            return is_numeric($maxVersion) ? (int) $maxVersion : 0;
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Unable to read typesense_products_cl max version_id: ' . $e->getMessage()
            );
            return null;
        }
    }

    /**
     * Collect distinct product entity IDs modified or failed during the rebuild window.
     *
     * @param string $startedAtDb
     * @param int|null $startClVersionId
     * @return list<int>
     */
    private function collectDeltaProductIdsSince(string $startedAtDb, ?int $startClVersionId): array
    {
        if ($this->resourceConnection === null) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $ids = [];

        try {
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');
            $entitySelect = $connection->select()
                ->from($entityTable, ['entity_id'])
                ->where('updated_at >= ?', $startedAtDb);
            foreach ($connection->fetchCol($entitySelect) as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Delta catch-up query failed on catalog_product_entity: ' . $e->getMessage()
            );
        }

        try {
            $clTable = $this->resourceConnection->getTableName('typesense_products_cl');
            if ($startClVersionId !== null && $connection->isTableExists($clTable)) {
                $clSelect = $connection->select()
                    ->distinct(true)
                    ->from($clTable, ['entity_id'])
                    ->where('version_id > ?', $startClVersionId);
                foreach ($connection->fetchCol($clSelect) as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Delta catch-up query failed on typesense_products_cl: ' . $e->getMessage()
            );
        }

        try {
            $failureTable = $this->resourceConnection->getTableName('magecopilot_edgesync_failure');
            if ($connection->isTableExists($failureTable)) {
                $failSelect = $connection->select()
                    ->distinct(true)
                    ->from($failureTable, ['entity_id'])
                    ->where('entity_id IS NOT NULL')
                    ->where('updated_at >= ?', $startedAtDb);
                foreach ($connection->fetchCol($failSelect) as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $ids[] = (int) $id;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Delta catch-up query failed on magecopilot_edgesync_failure: '
                . $e->getMessage()
            );
        }

        return array_values(array_unique($ids));
    }

    /**
     * Delete temporary unswapped physical collections when a Blue-Green rebuild fails.
     *
     * @param list<string> $physicalCollections
     * @return void
     */
    private function cleanupPhysicalCollections(array $physicalCollections): void
    {
        foreach ($physicalCollections as $collectionName) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Cleaning up aborted temporary collection "%s"',
                $collectionName
            ));
            $this->client->deleteCollection($collectionName);
        }
    }

    /**
     * Resolve parent configurable, bundle, and grouped product IDs for given child product IDs.
     *
     * @param int[] $childIds
     * @return int[]
     */
    public function resolveParentProductIds(array $childIds): array
    {
        if (empty($childIds) || $this->resourceConnection === null) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $parentIds = [];

        try {
            // 1. Configurable Parents
            $superLinkTable = $this->resourceConnection->getTableName('catalog_product_super_link');
            $selectSuper = $connection->select()
                ->from($superLinkTable, ['parent_id'])
                ->where('product_id IN (?)', $childIds);
            $parentsSuper = $connection->fetchCol($selectSuper);
            foreach ($parentsSuper as $pId) {
                $parentIds[] = (int) $pId;
            }

            // 2. Bundle Parents
            $bundleTable = $this->resourceConnection->getTableName('catalog_product_bundle_selection');
            $selectBundle = $connection->select()
                ->from($bundleTable, ['parent_product_id'])
                ->where('product_id IN (?)', $childIds);
            $parentsBundle = $connection->fetchCol($selectBundle);
            foreach ($parentsBundle as $pId) {
                $parentIds[] = (int) $pId;
            }

            // 3. Grouped Parents
            $linkTable = $this->resourceConnection->getTableName('catalog_product_link');
            $selectGrouped = $connection->select()
                ->from($linkTable, ['product_id'])
                ->where('linked_product_id IN (?)', $childIds)
                ->where('link_type_id = ?', 3);
            $parentsGrouped = $connection->fetchCol($selectGrouped);
            foreach ($parentsGrouped as $pId) {
                $parentIds[] = (int) $pId;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Error resolving parent product IDs: ' . $e->getMessage());
        }

        return array_values(array_unique(array_filter($parentIds)));
    }

    /**
     * Reindex product IDs (alias for reindexList).
     *
     * @param list<int|string> $ids
     * @param string|null $targetStore
     * @return array{indexed: int, deleted: int, failed: int}
     */
    public function reindexIds(array $ids, ?string $targetStore = null): array
    {
        return $this->reindexList($ids, $targetStore);
    }

    /**
     * Reindex a specific list of product IDs or SKUs across all or specific store collections.
     *
     * Deletes obsolete, disabled, or missing products from Typesense collections automatically.
     *
     * @param list<int|string> $ids
     * @param string|null $targetStore Optional store code (e.g. 'es', 'pt', 'default')
     * @return array{indexed: int, deleted: int, failed: int}
     */
    public function reindexList(array $ids, ?string $targetStore = null): array
    {
        if (empty($ids)) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $this->mapper->resetRuntimeCache();

        $numericIds = array_values(array_unique(array_map('intval', $ids)));

        // Resolve parent product IDs for configurables, bundles, and grouped products
        $parentIds = $this->resolveParentProductIds($numericIds);
        $candidateIds = array_values(array_unique(array_merge($numericIds, $parentIds)));

        $collectionName = $this->config->getCollectionName();
        $this->ensureCollection(false, $collectionName);

        $targetCollections = $this->resolveTargetStoreNames($targetStore);
        foreach ($targetCollections as $col) {
            $this->ensureCollection(false, $col);
        }

        return $this->syncIdsIntoCollections(
            $candidateIds,
            array_merge([$collectionName], $targetCollections)
        );
    }

    /**
     * Upsert active products and purge deleted/disabled products across target collections.
     *
     * @param list<int> $candidateIds
     * @param list<string> $targetCollections Primary collection first, followed by store partitions
     * @return array{indexed: int, deleted: int, failed: int}
     */
    private function syncIdsIntoCollections(array $candidateIds, array $targetCollections): array
    {
        if ($candidateIds === [] || $targetCollections === []) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $primaryCollection = $targetCollections[0];
        $secondaryCollections = array_slice($targetCollections, 1);
        $chunkSize = max(1, $this->config->getBatchSize());

        $indexedCount = 0;
        $deletedCount = 0;
        $failedCount = 0;
        $purgedIds = [];

        foreach (array_chunk($candidateIds, $chunkSize) as $idChunk) {
            $collection = $this->productCollectionFactory->create();
            $collection->addAttributeToSelect('*');
            $collection->addFieldToFilter('entity_id', ['in' => $idChunk]);
            $collection->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED]);
            $collection->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_BOTH,
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH
            ]]);
            $collection->addMediaGalleryData();
            $collection->addTierPriceData();

            $batch = [];
            $foundActiveIds = [];

            foreach ($collection as $product) {
                try {
                    $batch[] = $this->mapper->map($product);
                    $foundActiveIds[] = (int) $product->getId();
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf(
                        '[MageCopilot_EdgeSync] Error mapping product ID %s: %s',
                        (string) $product->getId(),
                        $e->getMessage()
                    ));
                    $failedCount++;
                }
            }

            if (!empty($batch)) {
                $res = $this->client->importDocuments($primaryCollection, $batch, 'upsert');
                $indexedCount += $res['success_count'];
                $failedCount += $res['failed_count'];

                foreach ($secondaryCollections as $col) {
                    $this->client->importDocuments($col, $batch, 'upsert');
                }
            }

            $idsToDelete = array_diff($idChunk, $foundActiveIds);
            foreach ($idsToDelete as $delId) {
                $this->client->deleteDocument($primaryCollection, (string) $delId);
                foreach ($secondaryCollections as $col) {
                    $this->client->deleteDocument($col, (string) $delId);
                }
                $deletedCount++;
                $purgedIds[] = $delId;
            }
        }

        if ($deletedCount > 0) {
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Purged %d obsolete/deleted/disabled product documents (IDs: %s)',
                $deletedCount,
                implode(', ', $purgedIds)
            ));
        }

        return [
            'indexed' => $indexedCount,
            'deleted' => $deletedCount,
            'failed' => $failedCount,
        ];
    }
}
