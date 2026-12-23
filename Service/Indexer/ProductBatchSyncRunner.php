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
use MageCopilot\EdgeSync\Service\ProductDataMapper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Psr\Log\LoggerInterface;

/**
 * Hydrates Magento product batches, prefetches relational metadata, and upserts/purges documents in Typesense.
 */
class ProductBatchSyncRunner
{
    /**
     * @param TypesenseClient          $client
     * @param ProductDataMapper        $mapper
     * @param ProductCollectionFactory $productCollectionFactory
     * @param Config                   $config
     * @param LoggerInterface          $logger
     * @param StorePartitionManager    $partitionManager
     */
    public function __construct(
        private readonly TypesenseClient $client,
        private readonly ProductDataMapper $mapper,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly StorePartitionManager $partitionManager
    ) {
    }

    /**
     * Index all enabled and visible products in paginated chunks into physical target collections.
     *
     * @param string   $mainTarget
     * @param array    $storeTargets
     * @param int|null $storeId
     * @return array
     * @phpstan-param list<string> $storeTargets
     * @phpstan-return array{total: int, indexed: int, failed: int}
     */
    public function indexFullCatalogIntoTargets(
        string $mainTarget,
        array $storeTargets,
        ?int $storeId = null
    ): array {
        $batchSize = $this->config->getBatchSize();
        $websiteId = $this->partitionManager->resolveCurrentWebsiteId($storeId);

        $collection = $this->createBaseCatalogCollection($storeId);
        $collection->addAttributeToSort('entity_id', 'ASC')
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

            $mapped = $this->mapCollectionPage($collection, $websiteId);
            $failedCount += $mapped['failed_count'];

            if ($mapped['documents'] !== []) {
                $res = $this->client->importDocuments($mainTarget, $mapped['documents'], 'upsert');
                $indexedCount += $res['success_count'];
                $failedCount += $res['failed_count'];

                foreach ($storeTargets as $storeTarget) {
                    $this->client->importDocuments($storeTarget, $mapped['documents'], 'upsert');
                }
            }

            unset($mapped);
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
     * Upsert active products and purge deleted/disabled products across target collections.
     *
     * @param array    $candidateIds
     * @param array    $targetCollections
     * @param int|null $storeId
     * @return array
     * @phpstan-param list<int> $candidateIds
     * @phpstan-param list<string> $targetCollections
     * @phpstan-return array{indexed: int, deleted: int, failed: int}
     */
    public function syncIdsIntoCollections(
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
        $websiteId = $this->partitionManager->resolveCurrentWebsiteId($storeId);

        $indexedCount = 0;
        $deletedCount = 0;
        $failedCount = 0;
        $purgedIds = [];

        foreach (array_chunk($candidateIds, $chunkSize) as $idChunk) {
            $collection = $this->createBaseCatalogCollection($storeId);
            $collection->addFieldToFilter('entity_id', ['in' => $idChunk]);
            $collection->load()
                ->addMediaGalleryData()
                ->addTierPriceData()
                ->addCategoryIds();

            $mapped = $this->mapCollectionPage($collection, $websiteId);
            $failedCount += $mapped['failed_count'];

            if ($mapped['documents'] !== []) {
                $res = $this->client->importDocuments($primaryCollection, $mapped['documents'], 'upsert');
                $indexedCount += $res['success_count'];
                $failedCount += $res['failed_count'];

                foreach ($secondaryCollections as $col) {
                    $this->client->importDocuments($col, $mapped['documents'], 'upsert');
                }
            }

            $idsToDelete = array_diff($idChunk, $mapped['active_ids']);
            foreach ($idsToDelete as $delId) {
                $this->client->deleteDocument($primaryCollection, (string) $delId);
                foreach ($secondaryCollections as $col) {
                    $this->client->deleteDocument($col, (string) $delId);
                }
                $deletedCount++;
                $purgedIds[] = $delId;
            }

            unset($mapped);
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

    /**
     * Build enabled/visible catalog collection with store filter when provided.
     *
     * @param  int|null $storeId
     * @return ProductCollection
     */
    private function createBaseCatalogCollection(?int $storeId): ProductCollection
    {
        $collection = $this->productCollectionFactory->create();
        if ($storeId !== null && $storeId > 0) {
            $collection->addStoreFilter($storeId);
        }
        $collection->addAttributeToSelect('*')
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_BOTH,
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_IN_SEARCH,
            ]])
            ->setFlag('has_stock_status_filter', true);

        return $collection;
    }

    /**
     * Prefetch relational batch caches and map a loaded collection page into Typesense documents.
     *
     * @param ProductCollection $collection
     * @param int               $websiteId
     * @return array
     * @phpstan-return array{
     *     documents: list<array<string, mixed>>,
     *     active_ids: list<int>,
     *     failed_count: int
     * }
     */
    private function mapCollectionPage(ProductCollection $collection, int $websiteId): array
    {
        $pageProducts = [];
        $pageProductIds = [];
        $pageSkus = [];
        $pageIdToSku = [];

        foreach ($collection as $product) {
            if (!$product instanceof Product) {
                continue;
            }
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

        $documents = [];
        $activeIds = [];
        $failedCount = 0;

        foreach ($pageProducts as $product) {
            try {
                $documents[] = $this->mapper->map($product);
                $activeIds[] = (int) $product->getId();
            } catch (\Throwable $e) {
                $this->logger->error(sprintf(
                    '[MageCopilot_EdgeSync] Error mapping product ID %s: %s',
                    (string) $product->getId(),
                    $e->getMessage()
                ));
                $failedCount++;
            }
        }

        return [
            'documents' => $documents,
            'active_ids' => $activeIds,
            'failed_count' => $failedCount,
        ];
    }
}
