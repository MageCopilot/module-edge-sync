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

use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Batch-prefetches and resolves linked cross-sell/up-sell SKUs and approved product reviews.
 */
class ProductEngagementResolver
{
    /** @var array<int, array{rating_summary: float, reviews_count: int}> */
    private array $reviewSummaryCache = [];

    /** @var array<int, array{cross_sell_skus: list<string>, up_sell_skus: list<string>}> */
    private array $linkedProductsCache = [];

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
     * Clear per-batch engagement caches.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->reviewSummaryCache = [];
        $this->linkedProductsCache = [];
    }

    /**
     * Batch-prefetch cross-sell and up-sell linked SKUs for a page of product IDs.
     *
     * @param array $productIds
     * @return void
     * @phpstan-param list<int> $productIds
     */
    public function prefetchLinkedProducts(array $productIds): void
    {
        $missingIds = [];
        foreach ($productIds as $pid) {
            if (!array_key_exists($pid, $this->linkedProductsCache)) {
                $this->linkedProductsCache[$pid] = [
                    'cross_sell_skus' => [],
                    'up_sell_skus' => [],
                ];
                $missingIds[] = $pid;
            }
        }

        if ($missingIds === [] || $this->resourceConnection === null) {
            return;
        }

        try {
            $conn = $this->resourceConnection->getConnection();
            $linkTable = $this->resourceConnection->getTableName('catalog_product_link');
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');

            $select = $conn->select()
                ->from(['l' => $linkTable], ['product_id', 'link_type_id'])
                ->join(['p' => $entityTable], 'l.linked_product_id = p.entity_id', ['sku'])
                ->where('l.product_id IN (?)', $missingIds)
                ->where('l.link_type_id IN (?)', [4, 5]);

            foreach ($conn->fetchAll($select) as $row) {
                if (!is_array($row) || !isset($row['product_id'], $row['link_type_id'], $row['sku'])) {
                    continue;
                }
                $pid = (int) $row['product_id'];
                $sku = (string) $row['sku'];
                if ($pid <= 0 || $sku === '') {
                    continue;
                }
                $linkType = (int) $row['link_type_id'];
                if (!isset($this->linkedProductsCache[$pid])) {
                    $this->linkedProductsCache[$pid] = [
                        'cross_sell_skus' => [],
                        'up_sell_skus' => [],
                    ];
                }
                if ($linkType === 5 && !in_array($sku, $this->linkedProductsCache[$pid]['cross_sell_skus'], true)) {
                    $this->linkedProductsCache[$pid]['cross_sell_skus'][] = $sku;
                } elseif ($linkType === 4 && !in_array($sku, $this->linkedProductsCache[$pid]['up_sell_skus'], true)) {
                    $this->linkedProductsCache[$pid]['up_sell_skus'][] = $sku;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed batch-prefetching linked products: ' . $e->getMessage()
            );
        }
    }

    /**
     * Resolve cross-sell and up-sell linked SKUs for a product using batch cache when available.
     *
     * @param Product $product
     * @return array
     * @phpstan-return array{cross_sell_skus: list<string>, up_sell_skus: list<string>}
     */
    public function resolveLinkedProducts(Product $product): array
    {
        $productId = (int) $product->getId();
        if (array_key_exists($productId, $this->linkedProductsCache)) {
            return $this->linkedProductsCache[$productId];
        }

        if ($this->resourceConnection === null) {
            return ['cross_sell_skus' => [], 'up_sell_skus' => []];
        }

        $crossSellSkus = [];
        $upSellSkus = [];

        try {
            $conn = $this->resourceConnection->getConnection();
            $linkTable = $this->resourceConnection->getTableName('catalog_product_link');
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');

            $select = $conn->select()
                ->from(['l' => $linkTable], ['link_type_id'])
                ->join(['p' => $entityTable], 'l.linked_product_id = p.entity_id', ['sku'])
                ->where('l.product_id = ?', $productId);

            foreach ($conn->fetchAll($select) as $row) {
                if ((int) ($row['link_type_id'] ?? 0) === 5) {
                    $crossSellSkus[] = (string) $row['sku'];
                } elseif ((int) ($row['link_type_id'] ?? 0) === 4) {
                    $upSellSkus[] = (string) $row['sku'];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Failed resolving linked products for ID ' . $productId . ': '
                . $e->getMessage()
            );
        }

        return [
            'cross_sell_skus' => array_values(array_unique($crossSellSkus)),
            'up_sell_skus' => array_values(array_unique($upSellSkus)),
        ];
    }

    /**
     * Batch-prefetch review_entity_summary rows with negative caching for a product ID page.
     *
     * @param array $productIds
     * @return void
     * @phpstan-param list<int> $productIds
     */
    public function prefetchReviewSummaries(array $productIds): void
    {
        $missingIds = [];
        foreach ($productIds as $pid) {
            if (!array_key_exists($pid, $this->reviewSummaryCache)) {
                $this->reviewSummaryCache[$pid] = [
                    'rating_summary' => 0.0,
                    'reviews_count' => 0,
                ];
                $missingIds[] = $pid;
            }
        }

        if ($missingIds === [] || $this->resourceConnection === null) {
            return;
        }

        $storeIds = $this->attributeHelper->resolveScopedStoreIds();

        try {
            $connection = $this->resourceConnection->getConnection();
            $summaryTable = $this->resourceConnection->getTableName('review_entity_summary');

            $select = $connection->select()
                ->from($summaryTable, ['entity_pk_value', 'store_id', 'rating_summary', 'reviews_count'])
                ->where('entity_pk_value IN (?)', $missingIds)
                ->where('entity_type = ?', 1)
                ->where('store_id IN (?)', $storeIds)
                ->order('store_id ASC');

            foreach ($connection->fetchAll($select) as $row) {
                if (!is_array($row) || !isset($row['entity_pk_value'])) {
                    continue;
                }
                $pid = (int) $row['entity_pk_value'];
                if ($pid <= 0) {
                    continue;
                }
                $this->reviewSummaryCache[$pid] = [
                    'rating_summary' => (float) ($row['rating_summary'] ?? 0.0),
                    'reviews_count' => (int) ($row['reviews_count'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed batch-prefetching review summaries: ' . $e->getMessage()
            );
        }
    }

    /**
     * Resolve rating summary, count, and latest approved reviews for a product.
     *
     * @param Product $product
     * @return array
     * @phpstan-return array{rating_summary: float, reviews_count: int, reviews: list<array<string, mixed>>}
     */
    public function resolveReviews(Product $product): array
    {
        $productId = (int) $product->getId();
        $ratingSummary = 0.0;
        $reviewsCount = 0;
        $reviews = [];

        if ($this->resourceConnection === null) {
            return ['rating_summary' => 0.0, 'reviews_count' => 0, 'reviews' => []];
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            if (array_key_exists($productId, $this->reviewSummaryCache)) {
                $ratingSummary = $this->reviewSummaryCache[$productId]['rating_summary'];
                $reviewsCount = $this->reviewSummaryCache[$productId]['reviews_count'];
            } else {
                $summaryTable = $this->resourceConnection->getTableName('review_entity_summary');
                $selectSummary = $connection->select()
                    ->from($summaryTable, ['rating_summary', 'reviews_count'])
                    ->where('entity_pk_value = ?', $productId)
                    ->where('entity_type = ?', 1)
                    ->where('store_id IN (?)', $this->attributeHelper->resolveScopedStoreIds())
                    ->order('store_id DESC')
                    ->limit(1);

                $summaryRow = $connection->fetchRow($selectSummary);
                if ($summaryRow) {
                    $ratingSummary = (float) $summaryRow['rating_summary'];
                    $reviewsCount = (int) $summaryRow['reviews_count'];
                }
            }

            if ($reviewsCount === 0) {
                return ['rating_summary' => $ratingSummary, 'reviews_count' => 0, 'reviews' => []];
            }

            $reviewTable = $this->resourceConnection->getTableName('review');
            $detailTable = $this->resourceConnection->getTableName('review_detail');
            $voteTable = $this->resourceConnection->getTableName('rating_option_vote');

            $selectReviews = $connection->select()
                ->from(['r' => $reviewTable], ['review_id', 'created_at'])
                ->join(['d' => $detailTable], 'r.review_id = d.review_id', ['title', 'detail', 'nickname'])
                ->where('r.entity_pk_value = ?', $productId)
                ->where('r.status_id = ?', 1)
                ->order('r.created_at DESC')
                ->limit(10);

            foreach ($connection->fetchAll($selectReviews) as $row) {
                $selectVote = $connection->select()
                    ->from($voteTable, ['percent', 'value'])
                    ->where('review_id = ?', (int) $row['review_id'])
                    ->limit(1);
                $vote = $connection->fetchRow($selectVote);

                $reviews[] = [
                    'nickname' => (string) ($row['nickname'] ?: 'Verified Customer'),
                    'summary' => (string) ($row['title'] ?: 'Verified Review'),
                    'text' => (string) ($row['detail'] ?: ''),
                    'rating' => $vote ? (float) $vote['value'] : 5.0,
                    'created_at' => strtotime((string) $row['created_at']) ?: time(),
                ];
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[ProductDataMapper] Error resolving reviews for product ' . $productId . ': ' . $e->getMessage()
            );
        }

        return [
            'rating_summary' => $ratingSummary,
            'reviews_count' => $reviewsCount,
            'reviews' => $reviews,
        ];
    }
}
