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

namespace MageCopilot\EdgeSync\Service\Indexer;

use MageCopilot\EdgeSync\Service\ProductDataMapper;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves multi-store Typesense partition targets and manages frontend store emulation scopes.
 */
class StorePartitionManager
{
    /**
     * @param StoreManagerInterface $storeManager
     * @param ProductDataMapper     $mapper
     * @param LoggerInterface       $logger
     * @param Emulation|null        $appEmulation
     * @param State|null            $appState
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ProductDataMapper $mapper,
        private readonly LoggerInterface $logger,
        private readonly ?Emulation $appEmulation = null,
        private readonly ?State $appState = null
    ) {
    }

    /**
     * Resolve active store views with store IDs and logical partition names.
     *
     * @param string|null $targetStore
     * @return array
     * @phpstan-return list<array{code: string, id: int|null, collection: string}>
     */
    public function resolveStorePartitions(?string $targetStore): array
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
     * @param  string|null $targetStore
     * @return bool
     */
    public function shouldIncludeMainCollection(?string $targetStore): bool
    {
        return $targetStore === null || $targetStore === '' || $targetStore === 'default';
    }

    /**
     * Run full-catalog indexing across store partitions, emulating each active store when wired.
     *
     * @param string   $mainCollection
     * @param array    $partitions
     * @param array    $targetMap
     * @param callable $indexTargetFn
     * @return array
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @phpstan-param array<string, string> $targetMap
     * @phpstan-param callable(string, list<string>, int|null): array{total:int,indexed:int,failed:int} $indexTargetFn
     * @phpstan-return array{total: int, indexed: int, failed: int}
     */
    public function runAcrossPartitionsFull(
        string $mainCollection,
        array $partitions,
        array $targetMap,
        callable $indexTargetFn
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

            return $indexTargetFn($primaryTarget, $secondaryTargets, null);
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
                static fn(?int $emulatedStoreId): array => $indexTargetFn(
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
     * Synchronize specific candidate IDs across target store partitions with optional emulation.
     *
     * @param string   $mainCollection
     * @param array    $partitions
     * @param array    $targetMap
     * @param callable $syncTargetFn
     * @return array
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
     * @phpstan-param array<string, string> $targetMap
     * @phpstan-param callable(list<string>, int|null): array{indexed: int, deleted: int, failed: int} $syncTargetFn
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    public function runAcrossPartitionsDelta(
        string $mainCollection,
        array $partitions,
        array $targetMap,
        callable $syncTargetFn
    ): array {
        $hasMainTarget = isset($targetMap[$mainCollection]);

        if ($this->appEmulation === null || !$this->hasEmulatableStore($partitions)) {
            $orderedTargets = $hasMainTarget ? [$targetMap[$mainCollection]] : [];
            foreach ($partitions as $partition) {
                $orderedTargets[] = $targetMap[$partition['collection']];
            }

            return $syncTargetFn($orderedTargets, null);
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
                static fn(?int $emulatedStoreId): array => $syncTargetFn($partitionTargets, $emulatedStoreId)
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
     * Resolve website ID from explicit store ID or active StoreManager context.
     *
     * @param  int|null $storeId
     * @return int
     */
    public function resolveCurrentWebsiteId(?int $storeId = null): int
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
     * Execute callback inside Magento store frontend emulation and clear mapper caches around passes.
     *
     * @template T
     * @param int|null $storeId
     * @param callable $callback
     * @return mixed
     * @phpstan-param callable(int|null): T $callback
     * @phpstan-return T
     */
    private function runInStoreEmulation(?int $storeId, callable $callback): mixed
    {
        $this->mapper->resetRuntimeCache();

        if ($this->appEmulation === null || $storeId === null || $storeId <= 0) {
            return $callback(null);
        }

        if ($this->appState !== null) {
            try {
                $this->appState->getAreaCode();
            } catch (LocalizedException) {
                $this->appState->setAreaCode(Area::AREA_CRONTAB);
            }
        }

        $this->appEmulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return $callback($storeId);
        } finally {
            $this->appEmulation->stopEnvironmentEmulation();
            $this->mapper->resetRuntimeCache();
        }
    }

    /**
     * Determine whether any partition maps to an active numeric store ID.
     *
     * @param array $partitions
     * @return bool
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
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
     * Locate primary partition index ("default" if present, otherwise first partition).
     *
     * @param array $partitions
     * @return int
     * @phpstan-param list<array{code: string, id: int|null, collection: string}> $partitions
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
}
