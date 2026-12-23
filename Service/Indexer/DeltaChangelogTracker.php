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

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Psr\Log\LoggerInterface;

/**
 * Tracks Blue-Green rebuild mview changelog watermarks and resolves parent/delta product IDs.
 */
class DeltaChangelogTracker
{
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
     * Capture the current max version_id of typesense_products_cl before rebuild starts.
     *
     * @return int|null
     */
    public function getMaxChangelogVersionId(): ?int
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
                $connection->select()->from($clTable, ['max_v' => new Expression('COALESCE(MAX(version_id), 0)')])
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
     * @param string   $startedAtDb
     * @param int|null $startClVersionId
     * @return array
     * @phpstan-return list<int>
     */
    public function collectDeltaProductIdsSince(string $startedAtDb, ?int $startClVersionId): array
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
     * Resolve parent configurable, bundle, and grouped product IDs for given child product IDs.
     *
     * @param  int[] $childIds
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
            $superLinkTable = $this->resourceConnection->getTableName('catalog_product_super_link');
            $selectSuper = $connection->select()
                ->from($superLinkTable, ['parent_id'])
                ->where('product_id IN (?)', $childIds);
            foreach ($connection->fetchCol($selectSuper) as $pId) {
                $parentIds[] = (int) $pId;
            }

            $bundleTable = $this->resourceConnection->getTableName('catalog_product_bundle_selection');
            $selectBundle = $connection->select()
                ->from($bundleTable, ['parent_product_id'])
                ->where('product_id IN (?)', $childIds);
            foreach ($connection->fetchCol($selectBundle) as $pId) {
                $parentIds[] = (int) $pId;
            }

            $linkTable = $this->resourceConnection->getTableName('catalog_product_link');
            $selectGrouped = $connection->select()
                ->from($linkTable, ['product_id'])
                ->where('linked_product_id IN (?)', $childIds)
                ->where('link_type_id = ?', 3);
            foreach ($connection->fetchCol($selectGrouped) as $pId) {
                $parentIds[] = (int) $pId;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[MageCopilot_EdgeSync] Error resolving parent product IDs: ' . $e->getMessage());
        }

        return array_values(array_unique(array_filter($parentIds)));
    }
}
