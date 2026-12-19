<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves active catalog rule prices from the catalogrule_product_price indexed table.
 */
class CatalogRulePriceResolver
{
    private const TABLE_NAME = 'catalogrule_product_price';

    /** @var array<string, float|null> */
    private array $priceCache = [];

    /**
     * @param ResourceConnection $resourceConnection
     * @param TimezoneInterface $timezone
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Get active catalog rule price for a product, website, and customer group.
     *
     * @param int $productId
     * @param int $websiteId
     * @param int $customerGroupId
     * @param string|null $ruleDate YYYY-MM-DD format (defaults to current store date)
     * @return float|null
     */
    public function getRulePrice(
        int $productId,
        int $websiteId,
        int $customerGroupId,
        ?string $ruleDate = null
    ): ?float {
        if ($ruleDate === null) {
            $ruleDate = $this->timezone->date()->format('Y-m-d');
        }

        $cacheKey = "{$productId}_{$websiteId}_{$customerGroupId}_{$ruleDate}";
        if (array_key_exists($cacheKey, $this->priceCache)) {
            return $this->priceCache[$cacheKey];
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $tableName = $this->resourceConnection->getTableName(self::TABLE_NAME);

            $select = $connection->select()
                ->from($tableName, ['rule_price'])
                ->where('product_id = ?', $productId)
                ->where('website_id = ?', $websiteId)
                ->where('customer_group_id = ?', $customerGroupId)
                ->where('rule_date = ?', $ruleDate)
                ->order('rule_price ASC')
                ->limit(1);

            $rulePrice = $connection->fetchOne($select);

            $result = is_numeric($rulePrice) ? (float) $rulePrice : null;
            return $this->priceCache[$cacheKey] = $result;
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed resolving catalog rule price: ' . $e->getMessage(),
                [
                    'product_id' => $productId,
                    'website_id' => $websiteId,
                    'group_id' => $customerGroupId
                ]
            );
            return $this->priceCache[$cacheKey] = null;
        }
    }

    /**
     * Batch-prefetch active catalog rule prices for multiple products and customer groups.
     *
     * @param array<int|string> $productIds
     * @param int $websiteId
     * @param array<int|string> $customerGroupIds
     * @param string|null $ruleDate YYYY-MM-DD format (defaults to current store date)
     * @return void
     */
    public function prefetchRulePrices(
        array $productIds,
        int $websiteId,
        array $customerGroupIds,
        ?string $ruleDate = null
    ): void {
        $cleanProductIds = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0
        )));
        $cleanGroupIds = array_values(array_unique(array_filter(
            array_map('intval', $customerGroupIds),
            static fn(int $id): bool => $id >= 0
        )));

        if ($cleanProductIds === [] || $cleanGroupIds === []) {
            return;
        }

        if ($ruleDate === null) {
            $ruleDate = $this->timezone->date()->format('Y-m-d');
        }

        $missingProductIds = [];
        foreach ($cleanProductIds as $productId) {
            $hasMissingGroup = false;
            foreach ($cleanGroupIds as $groupId) {
                $cacheKey = "{$productId}_{$websiteId}_{$groupId}_{$ruleDate}";
                if (!array_key_exists($cacheKey, $this->priceCache)) {
                    $this->priceCache[$cacheKey] = null;
                    $hasMissingGroup = true;
                }
            }
            if ($hasMissingGroup) {
                $missingProductIds[] = $productId;
            }
        }

        if ($missingProductIds === []) {
            return;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $tableName = $this->resourceConnection->getTableName(self::TABLE_NAME);

            $select = $connection->select()
                ->from(
                    $tableName,
                    [
                        'product_id',
                        'customer_group_id',
                        'min_rule_price' => new \Zend_Db_Expr('MIN(rule_price)'),
                    ]
                )
                ->where('product_id IN (?)', $missingProductIds)
                ->where('website_id = ?', $websiteId)
                ->where('customer_group_id IN (?)', $cleanGroupIds)
                ->where('rule_date = ?', $ruleDate)
                ->group(['product_id', 'customer_group_id']);

            $rows = $connection->fetchAll($select);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (isset($row['product_id'], $row['customer_group_id']) && is_numeric($row['min_rule_price'])) {
                    $pid = (int) $row['product_id'];
                    $gid = (int) $row['customer_group_id'];
                    $cacheKey = "{$pid}_{$websiteId}_{$gid}_{$ruleDate}";
                    $this->priceCache[$cacheKey] = (float) $row['min_rule_price'];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed batch-prefetching catalog rule prices: ' . $e->getMessage(),
                [
                    'product_count' => count($missingProductIds),
                    'website_id' => $websiteId,
                    'group_count' => count($cleanGroupIds),
                ]
            );
        }
    }

    /**
     * Reset in-memory rule price cache between independent delta batches in long-running consumers.
     */
    public function clearCache(): void
    {
        $this->priceCache = [];
    }
}
