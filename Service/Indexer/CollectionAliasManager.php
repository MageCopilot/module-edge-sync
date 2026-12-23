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

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use Psr\Log\LoggerInterface;

/**
 * Manages Typesense collections, versioned physical rebuild targets, and zero-downtime alias swaps.
 */
class CollectionAliasManager
{
    /**
     * @param TypesenseClient $client
     * @param ProductSchema   $schema
     * @param Config          $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly TypesenseClient $client,
        private readonly ProductSchema $schema,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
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
     * @param  string $aliasName
     * @param  string $newPhysicalCollection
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
     * Swap all aliases simultaneously first, then delete superseded physical collections.
     *
     * @param array $physicalMap       Logical alias => new physical collection
     * @param array $unswappedPhysical Tracked unswapped collections
     * @return array
     * @phpstan-param array<string, string> $physicalMap
     * @phpstan-param array<string, string> $unswappedPhysical
     * @phpstan-return array{alias_swap_ms: float, cleanup_ms: float}
     */
    public function swapAllAliasesAtomically(array $physicalMap, array &$unswappedPhysical): array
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
     * Check whether all logical collection names (or their aliases) exist in Typesense.
     *
     * @param array $logicalNames
     * @return bool
     * @phpstan-param list<string> $logicalNames
     */
    public function allCollectionsExist(array $logicalNames): bool
    {
        foreach ($logicalNames as $logicalName) {
            if (!$this->client->collectionExists($logicalName)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Create versioned physical collections for Blue-Green rebuild targets.
     *
     * @param array $logicalTargets
     * @param int   $timestamp
     * @param array $unswappedPhysical
     * @return array
     * @phpstan-param list<string> $logicalTargets
     * @phpstan-param array<string, string> $unswappedPhysical
     * @phpstan-return array<string, string>
     */
    public function createVersionedTargets(array $logicalTargets, int $timestamp, array &$unswappedPhysical): array
    {
        $physicalMap = [];
        foreach ($logicalTargets as $logicalName) {
            $physicalName = $this->buildVersionedCollectionName($logicalName, $timestamp);
            $physicalMap[$logicalName] = $physicalName;
        }

        foreach ($physicalMap as $logicalName => $physicalName) {
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Creating Blue-Green physical collection "%s" for alias "%s"',
                $physicalName,
                $logicalName
            ));
            $this->client->createCollection($this->schema->getSchema($physicalName));
            $unswappedPhysical[$logicalName] = $physicalName;
        }

        return $physicalMap;
    }

    /**
     * Resolve active physical collection names for incremental rebuilds.
     *
     * @param array $logicalTargets
     * @return array
     * @phpstan-param list<string> $logicalTargets
     * @phpstan-return array<string, string>
     */
    public function resolveExistingTargets(array $logicalTargets): array
    {
        $physicalMap = [];
        foreach ($logicalTargets as $logicalName) {
            $physicalMap[$logicalName] = $this->client->resolvePhysicalCollectionName($logicalName);
        }

        return $physicalMap;
    }

    /**
     * Delete temporary unswapped physical collections when a Blue-Green rebuild fails.
     *
     * @param array $physicalCollections
     * @return void
     * @phpstan-param list<string> $physicalCollections
     */
    public function cleanupPhysicalCollections(array $physicalCollections): void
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
     * Copy rules and atomically point an alias to a new physical collection.
     *
     * @param  string $aliasName
     * @param  string $newPhysicalCollection
     * @return string|null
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
     * Generate a non-colliding timestamped physical collection name.
     *
     * @param  string $logicalName
     * @param  int    $timestamp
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
}
