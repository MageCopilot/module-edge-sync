<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Mview\View\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Ensures the typesense_products Mview subscription and SQL changelog triggers remain active.
 */
class MviewSubscriptionManager
{
    public const VIEW_ID = 'typesense_products';
    public const CHANGELOG_TABLE = 'typesense_products_cl';

    public function __construct(
        private readonly IndexerRegistry $indexerRegistry,
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Ensure typesense_products indexer is subscribed to Mview and its changelog table exists.
     *
     * @return bool True when subscription and changelog table are active
     */
    public function ensureSubscribed(): bool
    {
        try {
            $indexer = $this->indexerRegistry->get(self::VIEW_ID);
            if (!$indexer->isScheduled()) {
                $indexer->setScheduled(true);
                $this->logger->info(
                    '[MageCopilot_EdgeSync] Switched typesense_products indexer to Update by Schedule (Mview active).'
                );
            }

            $connection = $this->resourceConnection->getConnection();
            $clTable = $this->resourceConnection->getTableName(self::CHANGELOG_TABLE);
            $view = $indexer->getView();

            if (
                $view->getState()->getMode() !== StateInterface::MODE_ENABLED
                || !$connection->isTableExists($clTable)
            ) {
                $view->subscribe();
                $this->logger->info(
                    '[MageCopilot_EdgeSync] Re-subscribed Mview triggers for typesense_products_cl.'
                );
            }

            return $connection->isTableExists($clTable);
        } catch (\Throwable $e) {
            $this->logger->error(
                '[MageCopilot_EdgeSync] Failed to ensure Mview subscription: ' . $e->getMessage()
            );
            return false;
        }
    }

    /**
     * Check whether the typesense_products_cl changelog table exists in MariaDB/MySQL.
     *
     * @return bool
     */
    public function isChangelogTableReady(): bool
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $clTable = $this->resourceConnection->getTableName(self::CHANGELOG_TABLE);
            return $connection->isTableExists($clTable);
        } catch (\Throwable) {
            return false;
        }
    }
}
