<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Plugin;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\CatalogRule\Model\Indexer\IndexBuilder;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Captures Catalog Price Rule reindex executions (full, partial, single) and dispatches Typesense deltas.
 */
class CatalogRuleApplyPlugin
{
    private const RULE_PRICE_TABLE = 'catalogrule_product_price';

    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param ProductDeltaDispatcher $deltaDispatcher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly ProductDeltaDispatcher $deltaDispatcher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Capture products with active rule prices before and after full CatalogRule rebuild (including removed rules).
     *
     * @param IndexBuilder $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundReindexFull(IndexBuilder $subject, callable $proceed): mixed
    {
        if (!$this->config->isEnabled()) {
            return $proceed();
        }

        $beforeIds = $this->fetchIndexedRuleProductIds();
        $result = $proceed();
        $afterIds = $this->fetchIndexedRuleProductIds();

        $affectedIds = array_merge($beforeIds, $afterIds);
        $this->dispatchSafely($affectedIds, 'catalogrule_full_apply');

        return $result;
    }

    /**
     * Dispatch product delta sync after partial CatalogRule reindex by product ID list.
     *
     * @param IndexBuilder $subject
     * @param mixed $result
     * @param array<int|string> $ids
     * @return mixed
     */
    public function afterReindexByIds(IndexBuilder $subject, mixed $result, array $ids): mixed
    {
        if ($this->config->isEnabled() && $ids !== []) {
            $this->dispatchSafely(array_values($ids), 'catalogrule_partial_apply');
        }

        return $result;
    }

    /**
     * Dispatch product delta sync after single-product CatalogRule reindex.
     *
     * @param IndexBuilder $subject
     * @param mixed $result
     * @param int|string $id
     * @return mixed
     */
    public function afterReindexById(IndexBuilder $subject, mixed $result, mixed $id): mixed
    {
        if ($this->config->isEnabled() && is_numeric($id) && (int) $id > 0) {
            $this->dispatchSafely([(int) $id], 'catalogrule_single_apply');
        }

        return $result;
    }

    /**
     * Fetch all distinct product IDs currently present in catalogrule_product_price.
     *
     * @return list<int>
     */
    private function fetchIndexedRuleProductIds(): array
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $tableName = $this->resourceConnection->getTableName(self::RULE_PRICE_TABLE);
            if (!$connection->isTableExists($tableName)) {
                return [];
            }

            $select = $connection->select()
                ->distinct(true)
                ->from($tableName, ['product_id']);

            $ids = [];
            foreach ($connection->fetchCol($select) as $rawId) {
                if (is_numeric($rawId) && (int) $rawId > 0) {
                    $ids[] = (int) $rawId;
                }
            }

            return $ids;
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed querying catalogrule_product_price IDs: ' . $e->getMessage()
            );
            return [];
        }
    }

    /**
     * Dispatch affected product IDs without allowing telemetry/queue errors to abort CatalogRule indexing.
     *
     * @param list<int|string> $productIds
     * @param string $reason
     * @return void
     */
    private function dispatchSafely(array $productIds, string $reason): void
    {
        if ($productIds === []) {
            return;
        }

        try {
            $res = $this->deltaDispatcher->dispatchIds($productIds, $reason);
            if ($res['total'] > 0) {
                $this->logger->info(sprintf(
                    '[MageCopilot_EdgeSync] CatalogRule CDC dispatched '
                    . '(reason=%s, unique_products=%d, published_chunks=%d, direct=%d, staggered=%d)',
                    $reason,
                    $res['total'],
                    $res['published_chunks'],
                    $res['direct_synced'],
                    $res['staggered']
                ));
            }
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[MageCopilot_EdgeSync] CatalogRule CDC dispatch failed (reason=%s): %s',
                $reason,
                $e->getMessage()
            ));
        }
    }
}
