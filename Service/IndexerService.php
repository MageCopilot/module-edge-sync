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

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use MageCopilot\EdgeSync\Service\Indexer\CollectionAliasManager;
use MageCopilot\EdgeSync\Service\Indexer\DeltaChangelogTracker;
use MageCopilot\EdgeSync\Service\Indexer\ProductBatchSyncRunner;
use MageCopilot\EdgeSync\Service\Indexer\StorePartitionManager;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Coordinates Typesense catalog indexing, Blue-Green alias swaps, and delta synchronization.
 */
class IndexerService
{
    public const REBUILD_LOCK_NAME = 'magecopilot_edgesync_bluegreen_rebuild';

    /**
     * @var CollectionAliasManager
     */
    private CollectionAliasManager $aliasManager;

    /**
     * @var StorePartitionManager
     */
    private StorePartitionManager $partitionManager;

    /**
     * @var DeltaChangelogTracker
     */
    private DeltaChangelogTracker $deltaTracker;

    /**
     * @var ProductBatchSyncRunner
     */
    private ProductBatchSyncRunner $batchRunner;

    /**
     * @param TypesenseClient             $client
     * @param ProductSchema               $schema
     * @param ProductDataMapper           $mapper
     * @param ProductCollectionFactory    $productCollectionFactory
     * @param Config                      $config
     * @param LoggerInterface             $logger
     * @param StoreManagerInterface       $storeManager
     * @param ResourceConnection|null     $resourceConnection
     * @param LockManagerInterface|null   $lockManager
     * @param Emulation|null              $appEmulation
     * @param State|null                  $appState
     * @param CategoryIndexerService|null $categoryIndexerService
     * @param CollectionAliasManager|null $aliasManager
     * @param StorePartitionManager|null  $partitionManager
     * @param DeltaChangelogTracker|null  $deltaTracker
     * @param ProductBatchSyncRunner|null $batchRunner
     */
    public function __construct(
        TypesenseClient $client,
        ProductSchema $schema,
        private ProductDataMapper $mapper,
        ProductCollectionFactory $productCollectionFactory,
        private Config $config,
        private LoggerInterface $logger,
        StoreManagerInterface $storeManager,
        ?ResourceConnection $resourceConnection = null,
        private ?LockManagerInterface $lockManager = null,
        ?Emulation $appEmulation = null,
        ?State $appState = null,
        private ?CategoryIndexerService $categoryIndexerService = null,
        ?CollectionAliasManager $aliasManager = null,
        ?StorePartitionManager $partitionManager = null,
        ?DeltaChangelogTracker $deltaTracker = null,
        ?ProductBatchSyncRunner $batchRunner = null
    ) {
        $this->aliasManager = $aliasManager ?? new CollectionAliasManager($client, $schema, $config, $logger);
        $this->partitionManager = $partitionManager ?? new StorePartitionManager(
            $storeManager,
            $mapper,
            $logger,
            $appEmulation,
            $appState
        );
        $this->deltaTracker = $deltaTracker ?? new DeltaChangelogTracker($logger, $resourceConnection);
        $this->batchRunner = $batchRunner ?? new ProductBatchSyncRunner(
            $client,
            $mapper,
            $productCollectionFactory,
            $config,
            $logger,
            $this->partitionManager
        );
    }

    /**
     * Ensure collection (and alias) exists in Typesense with current schema.
     *
     * @param  bool        $recreate
     * @param  string|null $customCollectionName
     * @return void
     */
    public function ensureCollection(bool $recreate = false, ?string $customCollectionName = null): void
    {
        $this->aliasManager->ensureCollection($recreate, $customCollectionName);
    }

    /**
     * Atomically swap a Typesense alias to a newly built physical collection.
     *
     * @param  string $aliasName
     * @param  string $newPhysicalCollection
     * @return void
     */
    public function swapAliasSafely(string $aliasName, string $newPhysicalCollection): void
    {
        $this->aliasManager->swapAliasSafely($aliasName, $newPhysicalCollection);
    }

    /**
     * Reindex all catalog products to Typesense with zero-downtime Blue-Green alias swaps.
     *
     * @param bool        $recreateCollection
     * @param string|null $targetStore
     * @return array
     * @phpstan-return array{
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
        $startClVersionId = $this->deltaTracker->getMaxChangelogVersionId();

        $mainCollection = $this->config->getCollectionName();
        $partitions = $this->partitionManager->resolveStorePartitions($targetStore);
        $targetStores = array_map(
            static fn(array $partition): string => $partition['collection'],
            $partitions
        );
        $includeMain = $this->partitionManager->shouldIncludeMainCollection($targetStore);
        $logicalTargets = $includeMain
            ? array_merge([$mainCollection], $targetStores)
            : $targetStores;

        $useBlueGreen = $recreateCollection || !$this->aliasManager->allCollectionsExist($logicalTargets);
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
            try {
                $physicalMap = $this->aliasManager->createVersionedTargets(
                    $logicalTargets,
                    $timestamp,
                    $unswappedPhysical
                );

                $stats = $this->partitionManager->runAcrossPartitionsFull(
                    $mainCollection,
                    $partitions,
                    $physicalMap,
                    fn(string $primary, array $secondary, ?int $storeId): array =>
                        $this->batchRunner->indexFullCatalogIntoTargets($primary, $secondary, $storeId)
                );

                if ($stats['total'] > 0 && ($stats['failed'] > $stats['indexed'] || $stats['indexed'] === 0)) {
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

                $swapTiming = $this->aliasManager->swapAllAliasesAtomically($physicalMap, $unswappedPhysical);
                $aliasSwapMs = $swapTiming['alias_swap_ms'];
                $cleanupMs = $swapTiming['cleanup_ms'];
            } catch (\Throwable $e) {
                $this->aliasManager->cleanupPhysicalCollections(array_values($unswappedPhysical));
                throw $e;
            } finally {
                if ($lockAcquired && $this->lockManager !== null) {
                    $this->lockManager->unlock(self::REBUILD_LOCK_NAME);
                }
            }
        } else {
            $physicalMap = $this->aliasManager->resolveExistingTargets($logicalTargets);
            $stats = $this->partitionManager->runAcrossPartitionsFull(
                $mainCollection,
                $partitions,
                $physicalMap,
                fn(string $primary, array $secondary, ?int $storeId): array =>
                    $this->batchRunner->indexFullCatalogIntoTargets($primary, $secondary, $storeId)
            );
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

        return [
            'total' => $stats['total'],
            'indexed' => $stats['indexed'],
            'failed' => $stats['failed'],
            'duration_seconds' => round(microtime(true) - $startTime, 2),
            'alias_swap_ms' => $aliasSwapMs,
            'cleanup_ms' => $cleanupMs,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
        ];
    }

    /**
     * Resolve parent configurable, bundle, and grouped product IDs for given child product IDs.
     *
     * @param  int[] $childIds
     * @return int[]
     */
    public function resolveParentProductIds(array $childIds): array
    {
        return $this->deltaTracker->resolveParentProductIds($childIds);
    }

    /**
     * Reindex product IDs (alias for reindexList).
     *
     * @param array       $ids
     * @param string|null $targetStore
     * @return array
     * @phpstan-param list<int|string> $ids
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    public function reindexIds(array $ids, ?string $targetStore = null): array
    {
        return $this->reindexList($ids, $targetStore);
    }

    /**
     * Reindex a specific list of product IDs or SKUs across all or specific store collections.
     *
     * @param array       $ids
     * @param string|null $targetStore
     * @return array
     * @phpstan-param list<int|string> $ids
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    public function reindexList(array $ids, ?string $targetStore = null): array
    {
        if (empty($ids)) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $this->mapper->resetRuntimeCache();
        $numericIds = array_values(array_unique(array_map('intval', $ids)));
        $parentIds = $this->deltaTracker->resolveParentProductIds($numericIds);
        $candidateIds = array_values(array_unique(array_merge($numericIds, $parentIds)));

        $collectionName = $this->config->getCollectionName();
        $includeMain = $this->partitionManager->shouldIncludeMainCollection($targetStore);
        $targetMap = [];
        if ($includeMain) {
            $this->ensureCollection(false, $collectionName);
            $targetMap[$collectionName] = $collectionName;
        }

        $partitions = $this->partitionManager->resolveStorePartitions($targetStore);
        foreach ($partitions as $partition) {
            $col = $partition['collection'];
            $this->ensureCollection(false, $col);
            $targetMap[$col] = $col;
        }

        return $this->partitionManager->runAcrossPartitionsDelta(
            $collectionName,
            $partitions,
            $targetMap,
            fn(array $targets, ?int $storeId): array =>
                $this->batchRunner->syncIdsIntoCollections($candidateIds, $targets, $storeId)
        );
    }

    /**
     * Catch up product mutations, failures, and deletions that occurred during Blue-Green rebuild.
     *
     * @param string   $startedAtDb
     * @param int|null $startClVersionId
     * @param string   $mainCollection
     * @param array    $partitions
     * @param array    $targetMap
     * @return array
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @phpstan-param array<string, string> $targetMap
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    private function catchUpDeltasDuringRebuild(
        string $startedAtDb,
        ?int $startClVersionId,
        string $mainCollection,
        array $partitions,
        array $targetMap
    ): array {
        $deltaIds = $this->deltaTracker->collectDeltaProductIdsSince($startedAtDb, $startClVersionId);
        if ($deltaIds === [] || $targetMap === []) {
            return ['indexed' => 0, 'deleted' => 0, 'failed' => 0];
        }

        $parentIds = $this->deltaTracker->resolveParentProductIds($deltaIds);
        $candidateIds = array_values(array_unique(array_merge($deltaIds, $parentIds)));

        $this->logger->info(sprintf(
            '[MageCopilot_EdgeSync] Applying %d delta candidate product(s) from rebuild window (since %s)',
            count($candidateIds),
            $startedAtDb
        ));

        return $this->partitionManager->runAcrossPartitionsDelta(
            $mainCollection,
            $partitions,
            $targetMap,
            fn(array $targets, ?int $storeId): array =>
                $this->batchRunner->syncIdsIntoCollections($candidateIds, $targets, $storeId)
        );
    }
}
