<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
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
        private ?LockManagerInterface $lockManager = null,
        private ?Emulation $appEmulation = null,
        private ?State $appState = null,
        private ?CategoryIndexerService $categoryIndexerService = null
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
     * @return array{alias_swap_ms: float, cleanup_ms: float}
     */
    private function swapAllAliasesAtomically(array $physicalMap, array &$unswappedPhysical): array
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
        $swapStart = microtime(true);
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
        $aliasSwapMs = round((microtime(true) - $swapStart) * 1000, 2);

        $cleanupStart = microtime(true);
        foreach ($oldPhysicalToDelete as $oldPhysical) {
            $this->client->deleteCollection($oldPhysical);
        }
        $cleanupMs = round((microtime(true) - $cleanupStart) * 1000, 2);

        return [
            'alias_swap_ms' => $aliasSwapMs,
            'cleanup_ms' => $cleanupMs,
        ];
    }

    /**
     * Reindex all catalog products to Typesense with zero-downtime Blue-Green alias swaps.
     *
     * @param bool $recreateCollection
     * @param string|null $targetStore Optional store code (e.g. 'es', 'pt', 'default')
     * @return array{
     *   total: int,
     *   indexed: int,
     *   failed: int,
     *   duration_seconds: float,
     *   alias_swap_ms: float,
     *   cleanup_ms: float,
     *   peak_memory_mb: float
     * }
     */
    public function reindexAll(bool $recreateCollection = false, ?string $targetStore = null): array
    {
        $startTime = microtime(true);
        $startedAtMs = (int) round($startTime * 1000);
        $startedAtDb = gmdate('Y-m-d H:i:s', (int) floor($startedAtMs / 1000) - 2);
        $startClVersionId = $this->getMaxChangelogVersionId();

        $mainCollection = $this->config->getCollectionName();
        $partitions = $this->resolveStorePartitions($targetStore);
        $targetStores = array_map(
            static fn(array $partition): string => $partition['collection'],
            $partitions
        );
        $includeMain = $this->shouldIncludeMainCollection($targetStore);
        $logicalTargets = $includeMain
            ? array_merge([$mainCollection], $targetStores)
            : $targetStores;

        $useBlueGreen = $recreateCollection || !$this->allCollectionsExist($logicalTargets);
        $physicalMap = [];
        $unswappedPhysical = [];
        $aliasSwapMs = 0.0;
        $cleanupMs = 0.0;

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

                $stats = $this->indexPartitionsFullCatalog($mainCollection, $partitions, $physicalMap);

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
                    $mainCollection,
                    $partitions,
                    $physicalMap
                );
                $stats['indexed'] += $deltaStats['indexed'];
                $stats['failed'] += $deltaStats['failed'];

                $swapTiming = $this->swapAllAliasesAtomically($physicalMap, $unswappedPhysical);
                $aliasSwapMs = $swapTiming['alias_swap_ms'];
                $cleanupMs = $swapTiming['cleanup_ms'];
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

            $stats = $this->indexPartitionsFullCatalog($mainCollection, $partitions, $physicalMap);
        }

        if ($this->categoryIndexerService !== null) {
            try {
                $this->categoryIndexerService->syncAllStores($targetStore, $recreateCollection);
            } catch (\Throwable $e) {
                $this->logger->warning(
                    '[MageCopilot_EdgeSync] Category collection sync failed during reindexAll: ' . $e->getMessage()
                );
            }
        }

        $duration = round(microtime(true) - $startTime, 2);
        $peakMemoryMb = round(memory_get_peak_usage(true) / 1048576, 2);

        return [
            'total' => $stats['total'],
            'indexed' => $stats['indexed'],
            'failed' => $stats['failed'],
            'duration_seconds' => $duration,
            'alias_swap_ms' => $aliasSwapMs,
            'cleanup_ms' => $cleanupMs,
            'peak_memory_mb' => $peakMemoryMb,
        ];
    }

    /**
     * Resolve active store views with store IDs and logical partition names.
     *
     * @param string|null $targetStore
     * @return list<array{code: string, id: int|null, collection: string}>
     */
    private function resolveStorePartitions(?string $targetStore): array
    {
        $storesByCode = [];
        try {
            foreach ($this->storeManager->getStores(false) as $store) {
                if (!$store instanceof StoreInterface) {
                    continue;
                }
                $code = (string) $store->getCode();
                if ($code === '') {
                    continue;
                }
                $storeId = (int) $store->getId();
                $storesByCode[$code] = [
                    'code' => $code,
                    'id' => $storeId > 0 ? $storeId : null,
                    'collection' => "products_{$code}",
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Unable to list active stores: ' . $e->getMessage()
            );
        }

        if ($targetStore !== null && $targetStore !== '') {
            return [$storesByCode[$targetStore] ?? [
                'code' => $targetStore,
                'id' => null,
                'collection' => "products_{$targetStore}",
            ]];
        }

        if (!isset($storesByCode['default'])) {
            $storesByCode['default'] = [
                'code' => 'default',
                'id' => null,
                'collection' => 'products_default',
            ];
        }

        return array_values($storesByCode);
    }

    /**
     * Determine whether the primary "products" alias should be included alongside store partitions.
     *
     * Targeted rebuilds for non-default stores (e.g. --store=es) update only products_es
     * without overwriting the primary products alias.
     *
     * @param string|null $targetStore
     * @return bool
     */
    private function shouldIncludeMainCollection(?string $targetStore): bool
    {
        return $targetStore === null || $targetStore === '' || $targetStore === 'default';
    }

    /**
     * Run full-catalog indexing across store partitions, emulating each active store when Emulation is available.
     *
     * @param string $mainCollection
     * @param array $partitions
     * @param array $targetMap Logical collection name => target collection name
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @phpstan-param array<string, string> $targetMap
     * @return array
     * @phpstan-return array{total: int, indexed: int, failed: int}
     */
    private function indexPartitionsFullCatalog(
        string $mainCollection,
        array $partitions,
        array $targetMap
    ): array {
        $hasMainTarget = isset($targetMap[$mainCollection]);

        if ($this->appEmulation === null || !$this->hasEmulatableStore($partitions)) {
            $primaryTarget = $hasMainTarget
                ? $targetMap[$mainCollection]
                : $targetMap[$partitions[0]['collection']];
            $secondaryTargets = array_values(array_diff_key(
                $targetMap,
                $hasMainTarget ? [$mainCollection => true] : [$partitions[0]['collection'] => true]
            ));

            return $this->indexFullCatalogIntoTargets($primaryTarget, $secondaryTargets);
        }

        $primaryIndex = $this->findPrimaryPartitionIndex($partitions);
        $primaryStats = ['total' => 0, 'indexed' => 0, 'failed' => 0];
        $extraFailures = 0;

        foreach ($partitions as $idx => $partition) {
            $partitionTarget = $targetMap[$partition['collection']];
            $isPrimary = ($idx === $primaryIndex);
            if ($isPrimary && $hasMainTarget) {
                $primaryTarget = $targetMap[$mainCollection];
                $secondaryTargets = [$partitionTarget];
            } else {
                $primaryTarget = $partitionTarget;
                $secondaryTargets = [];
            }

            $storeStats = $this->runInStoreEmulation(
                $partition['id'],
                fn(?int $emulatedStoreId): array => $this->indexFullCatalogIntoTargets(
                    $primaryTarget,
                    $secondaryTargets,
                    $emulatedStoreId
                )
            );

            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Store "%s" full index pass: total=%d, indexed=%d, failed=%d',
                $partition['code'],
                $storeStats['total'],
                $storeStats['indexed'],
                $storeStats['failed']
            ));

            if ($isPrimary) {
                $primaryStats = $storeStats;
            } else {
                $extraFailures += $storeStats['failed'];
            }
        }

        $primaryStats['failed'] += $extraFailures;

        return $primaryStats;
    }

    /**
     * Execute a callback within Magento store frontend emulation and clean mapper caches around each pass.
     *
     * @template T
     * @param int|null $storeId
     * @param callable $callback
     * @phpstan-param callable(int|null): T $callback
     * @return mixed
     * @phpstan-return T
     */
    private function runInStoreEmulation(?int $storeId, callable $callback): mixed
    {
        $this->mapper->resetRuntimeCache();

        if ($this->appEmulation === null || $storeId === null || $storeId <= 0) {
            return $callback(null);
        }

        $this->ensureAreaCodeInitialized();
        $this->appEmulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return $callback($storeId);
        } finally {
            $this->appEmulation->stopEnvironmentEmulation();
            $this->mapper->resetRuntimeCache();
        }
    }

    /**
     * Ensure Magento application area code is initialized before store emulation runs in CLI or queue workers.
     *
     * @return void
     */
    private function ensureAreaCodeInitialized(): void
    {
        if ($this->appState === null) {
            return;
        }

        try {
            $this->appState->getAreaCode();
        } catch (LocalizedException) {
            $this->appState->setAreaCode(Area::AREA_CRONTAB);
        }
    }

    /**
     * Determine whether any resolved partition maps to an active numeric store ID.
     *
     * @param array $partitions
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @return bool
     */
    private function hasEmulatableStore(array $partitions): bool
    {
        foreach ($partitions as $partition) {
            if ($partition['id'] !== null && $partition['id'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Locate the primary partition index ("default" store view if present, otherwise first partition).
     *
     * @param array $partitions
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @return int
     */
    private function findPrimaryPartitionIndex(array $partitions): int
    {
        foreach ($partitions as $idx => $partition) {
            if ($partition['code'] === 'default') {
                return $idx;
            }
        }

        return 0;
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
     * @param int|null $storeId
     * @return array{total: int, indexed: int, failed: int}
     */
    private function indexFullCatalogIntoTargets(
        string $mainTarget,
        array $storeTargets,
        ?int $storeId = null
    ): array {
        $batchSize = $this->config->getBatchSize();
        $websiteId = $this->resolveCurrentWebsiteId($storeId);

        $collection = $this->productCollectionFactory->create();
        if ($storeId !== null && $storeId > 0) {
            $collection->addStoreFilter($storeId);
        }
        $collection->addAttributeToSelect('*')
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_BOTH,
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH
            ]])
            ->addAttributeToSort('entity_id', 'ASC')
            ->setFlag('has_stock_status_filter', true)
            ->setPageSize($batchSize);

        $totalProducts = (int) $collection->getSize();
        $indexedCount = 0;
        $failedCount = 0;

        $pages = (int) $collection->getLastPageNumber();

        for ($currentPage = 1; $currentPage <= $pages; $currentPage++) {
            $collection->setCurPage($currentPage)
                ->load()
                ->addMediaGalleryData()
                ->addTierPriceData()
                ->addCategoryIds();

            $pageProducts = [];
            $pageProductIds = [];
            $pageSkus = [];
            $pageIdToSku = [];
            foreach ($collection as $product) {
                $pageProducts[] = $product;
                $pid = (int) $product->getId();
                $sku = (string) $product->getSku();
                if ($pid > 0) {
                    $pageProductIds[] = $pid;
                    if ($sku !== '') {
                        $pageSkus[] = $sku;
                        $pageIdToSku[$pid] = $sku;
                    }
                }
            }

            if ($pageProductIds !== [] || $pageSkus !== []) {
                $this->mapper->prefetchForProducts($pageProductIds, $websiteId, $pageSkus, $pageIdToSku);
            }

            $batch = [];
            foreach ($pageProducts as $product) {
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

            unset($pageProducts, $batch);
            $collection->clear();
            $collection->setFlag('media_gallery_added', false);
            $collection->setFlag('tier_price_added', false);
            $collection->setFlag('category_ids_added', false);
            $this->mapper->resetBatchCaches();

            if ($currentPage % 10 === 0) {
                gc_collect_cycles();
            }
        }

        return [
            'total' => $totalProducts,
            'indexed' => $indexedCount,
            'failed' => $failedCount,
        ];
    }

    /**
     * Resolve website ID from explicit store ID or current StoreManager context, falling back to 1.
     *
     * @param int|null $storeId
     * @return int
     */
    private function resolveCurrentWebsiteId(?int $storeId = null): int
    {
        try {
            $store = ($storeId !== null && $storeId > 0)
                ? $this->storeManager->getStore($storeId)
                : $this->storeManager->getStore();
            $websiteId = (int) $store->getWebsiteId();
            return $websiteId > 0 ? $websiteId : 1;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Falling back to website ID 1: ' . $e->getMessage()
            );
            return 1;
        }
    }

    /**
     * Catch up product mutations, failures, and deletions that occurred during Blue-Green rebuild.
     *
     * @param string $startedAtDb
     * @param int|null $startClVersionId
     * @param string $mainCollection
     * @param array $partitions
     * @param array $targetMap
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @phpstan-param array<string, string> $targetMap
     * @return array
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    private function catchUpDeltasDuringRebuild(
        string $startedAtDb,
        ?int $startClVersionId,
        string $mainCollection,
        array $partitions,
        array $targetMap
    ): array {
        $deltaIds = $this->collectDeltaProductIdsSince($startedAtDb, $startClVersionId);
        if ($deltaIds === [] || $targetMap === []) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $parentIds = $this->resolveParentProductIds($deltaIds);
        $candidateIds = array_values(array_unique(array_merge($deltaIds, $parentIds)));

        $this->logger->info(sprintf(
            '[MageCopilot_EdgeSync] Applying %d delta candidate product(s) from rebuild window (since %s)',
            count($candidateIds),
            $startedAtDb
        ));

        return $this->syncPartitionsCandidateIds($candidateIds, $mainCollection, $partitions, $targetMap);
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
        $includeMain = $this->shouldIncludeMainCollection($targetStore);
        $targetMap = [];
        if ($includeMain) {
            $this->ensureCollection(false, $collectionName);
            $targetMap[$collectionName] = $collectionName;
        }

        $partitions = $this->resolveStorePartitions($targetStore);
        foreach ($partitions as $partition) {
            $col = $partition['collection'];
            $this->ensureCollection(false, $col);
            $targetMap[$col] = $col;
        }

        return $this->syncPartitionsCandidateIds($candidateIds, $collectionName, $partitions, $targetMap);
    }

    /**
     * Synchronize specific candidate IDs across target store partitions, using store emulation when wired.
     *
     * @param int[] $candidateIds
     * @param string $mainCollection
     * @param array $partitions
     * @param array $targetMap
     * @phpstan-param list<int> $candidateIds
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @phpstan-param array<string, string> $targetMap
     * @return array
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    private function syncPartitionsCandidateIds(
        array $candidateIds,
        string $mainCollection,
        array $partitions,
        array $targetMap
    ): array {
        $hasMainTarget = isset($targetMap[$mainCollection]);

        if ($this->appEmulation === null || !$this->hasEmulatableStore($partitions)) {
            $orderedTargets = $hasMainTarget ? [$targetMap[$mainCollection]] : [];
            foreach ($partitions as $partition) {
                $orderedTargets[] = $targetMap[$partition['collection']];
            }

            return $this->syncIdsIntoCollections($candidateIds, $orderedTargets);
        }

        $primaryIndex = $this->findPrimaryPartitionIndex($partitions);
        $primaryStats = ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        $extraFailures = 0;

        foreach ($partitions as $idx => $partition) {
            $isPrimary = ($idx === $primaryIndex);
            $partitionTargets = ($isPrimary && $hasMainTarget)
                ? [$targetMap[$mainCollection], $targetMap[$partition['collection']]]
                : [$targetMap[$partition['collection']]];

            $storeStats = $this->runInStoreEmulation(
                $partition['id'],
                fn(?int $emulatedStoreId): array => $this->syncIdsIntoCollections(
                    $candidateIds,
                    $partitionTargets,
                    $emulatedStoreId
                )
            );

            if ($isPrimary) {
                $primaryStats = $storeStats;
            } else {
                $extraFailures += $storeStats['failed'];
            }
        }

        $primaryStats['failed'] += $extraFailures;

        return $primaryStats;
    }

    /**
     * Upsert active products and purge deleted/disabled products across target collections.
     *
     * @param list<int> $candidateIds
     * @param list<string> $targetCollections Primary collection first, followed by store partitions
     * @param int|null $storeId
     * @return array{indexed: int, deleted: int, failed: int}
     */
    private function syncIdsIntoCollections(
        array $candidateIds,
        array $targetCollections,
        ?int $storeId = null
    ): array {
        if ($candidateIds === [] || $targetCollections === []) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $primaryCollection = $targetCollections[0];
        $secondaryCollections = array_slice($targetCollections, 1);
        $chunkSize = max(1, $this->config->getBatchSize());
        $websiteId = $this->resolveCurrentWebsiteId($storeId);

        $indexedCount = 0;
        $deletedCount = 0;
        $failedCount = 0;
        $purgedIds = [];

        foreach (array_chunk($candidateIds, $chunkSize) as $idChunk) {
            $collection = $this->productCollectionFactory->create();
            if ($storeId !== null && $storeId > 0) {
                $collection->addStoreFilter($storeId);
            }
            $collection->addAttributeToSelect('*');
            $collection->addFieldToFilter('entity_id', ['in' => $idChunk]);
            $collection->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED]);
            $collection->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_BOTH,
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH
            ]]);
            $collection->setFlag('has_stock_status_filter', true);
            $collection->load()
                ->addMediaGalleryData()
                ->addTierPriceData()
                ->addCategoryIds();

            $chunkProducts = [];
            $chunkProductIds = [];
            $chunkSkus = [];
            $chunkIdToSku = [];
            foreach ($collection as $product) {
                $chunkProducts[] = $product;
                $pid = (int) $product->getId();
                $sku = (string) $product->getSku();
                if ($pid > 0) {
                    $chunkProductIds[] = $pid;
                    if ($sku !== '') {
                        $chunkSkus[] = $sku;
                        $chunkIdToSku[$pid] = $sku;
                    }
                }
            }

            if ($chunkProductIds !== [] || $chunkSkus !== []) {
                $this->mapper->prefetchForProducts($chunkProductIds, $websiteId, $chunkSkus, $chunkIdToSku);
            }

            $batch = [];
            $foundActiveIds = [];

            foreach ($chunkProducts as $product) {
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

            unset($chunkProducts, $batch);
            $collection->clear();
            $this->mapper->resetBatchCaches();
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
