<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Observer;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\CategoryIndexerService;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Catalog\Model\Category;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Psr\Log\LoggerInterface;

/**
 * Publishes product delta sync batches to RabbitMQ when categories are saved or moved.
 */
class CategorySaveCommitAfterObserver implements ObserverInterface
{
    private const INDEXABLE_ATTRIBUTES = [
        'name',
        'url_key',
        'url_path',
        'is_active',
        'is_anchor',
        'parent_id',
        'path',
    ];

    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param ProductDeltaDispatcher $deltaDispatcher
     * @param LoggerInterface $logger
     * @param CategoryIndexerService|null $categoryIndexerService
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly ProductDeltaDispatcher $deltaDispatcher,
        private readonly LoggerInterface $logger,
        private readonly ?CategoryIndexerService $categoryIndexerService = null
    ) {
    }

    /**
     * Dispatch product delta sync on category attribute, structure, or product assignment changes.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        $event = $observer->getEvent();
        $category = $event->getData('category') ?? $event->getData('data_object');
        if (!$category instanceof Category) {
            return;
        }

        $categoryId = (int) $category->getId();
        if ($categoryId <= 0) {
            return;
        }

        $eventName = (string) $event->getName();
        $isMove = ($eventName === 'catalog_category_move_after' || $event->getData('parent_id') !== null);
        $changedAttributes = $this->hasIndexableAttributeChanges($category);
        $changedProductIds = $this->extractChangedProductIds($category);

        if (!$isMove && !$changedAttributes && $changedProductIds === []) {
            return;
        }

        $reason = $isMove ? 'category_move' : 'category_save';
        $resolveTree = $isMove || $changedAttributes;
        $categoryPath = trim((string) $category->getPath());

        try {
            $connection = $this->resourceConnection->getConnection();
            if ($isMove && $connection->getTransactionLevel() > 0) {
                $resource = $category->getResource();
                if ($resource instanceof AbstractResource) {
                    $resource->addCommitCallback(function () use (
                        $category,
                        $categoryId,
                        $categoryPath,
                        $resolveTree,
                        $changedProductIds,
                        $reason
                    ): void {
                        $this->syncCategoryDocument($category);
                        $this->dispatchAffectedProducts(
                            $categoryId,
                            $categoryPath,
                            $resolveTree,
                            $changedProductIds,
                            $reason
                        );
                    });
                    return;
                }
            }

            if ($isMove || $changedAttributes) {
                $this->syncCategoryDocument($category);
            }

            $this->dispatchAffectedProducts(
                $categoryId,
                $categoryPath,
                $resolveTree,
                $changedProductIds,
                $reason
            );
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[MageCopilot_EdgeSync] Category CDC observer failed for category ID %d (%s): %s',
                $categoryId,
                $reason,
                $e->getMessage()
            ));
        }
    }

    /**
     * Synchronize category metadata document to the lightweight Typesense categories collection.
     *
     * @param Category $category
     * @return void
     */
    private function syncCategoryDocument(Category $category): void
    {
        if ($this->categoryIndexerService === null) {
            return;
        }

        try {
            $this->categoryIndexerService->syncCategory($category);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Category document sync failed for category ID %d: %s',
                (int) $category->getId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * Check whether any Typesense-relevant category attribute changed during save.
     *
     * @param Category $category
     * @return bool
     */
    private function hasIndexableAttributeChanges(Category $category): bool
    {
        foreach (self::INDEXABLE_ATTRIBUTES as $attribute) {
            if ($category->dataHasChangedFor($attribute)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract product IDs explicitly added to or removed from the category during save.
     *
     * @param Category $category
     * @return list<int>
     */
    private function extractChangedProductIds(Category $category): array
    {
        $ids = [];
        foreach (['changed_product_ids', 'affected_product_ids'] as $key) {
            $raw = $category->getData($key);
            if (is_array($raw)) {
                foreach ($raw as $val) {
                    if (is_numeric($val) && (int) $val > 0) {
                        $ids[] = (int) $val;
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Resolve descendant categories and assigned products, then dispatch chunked delta sync.
     *
     * @param int $categoryId
     * @param string $categoryPath
     * @param bool $resolveTree
     * @param list<int> $changedProductIds
     * @param string $reason
     * @return void
     */
    private function dispatchAffectedProducts(
        int $categoryId,
        string $categoryPath,
        bool $resolveTree,
        array $changedProductIds,
        string $reason
    ): void {
        try {
            $connection = $this->resourceConnection->getConnection();
            $productIds = $changedProductIds;

            if ($resolveTree) {
                $categoryIds = $this->resolveCategoryTreeIds($connection, $categoryId, $categoryPath);
                $assignedProductIds = $this->fetchAssignedProductIds($connection, $categoryIds);
                if ($assignedProductIds !== []) {
                    $productIds = array_merge($productIds, $assignedProductIds);
                }
            }

            if ($productIds === []) {
                return;
            }

            $result = $this->deltaDispatcher->dispatchIds(
                $productIds,
                $reason,
                ['category_id' => $categoryId]
            );

            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Category CDC dispatched for category ID %d '
                . '(reason=%s, unique_products=%d, published_chunks=%d, direct=%d, staggered=%d)',
                $categoryId,
                $reason,
                $result['total'],
                $result['published_chunks'],
                $result['direct_synced'],
                $result['staggered']
            ));
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[MageCopilot_EdgeSync] Failed dispatching category CDC for category ID %d (%s): %s',
                $categoryId,
                $reason,
                $e->getMessage()
            ));
        }
    }

    /**
     * Collect the category ID plus all descendant category IDs using escaped path prefix matching.
     *
     * @param AdapterInterface $connection
     * @param int $categoryId
     * @param string $categoryPath
     * @return list<int>
     */
    private function resolveCategoryTreeIds(
        AdapterInterface $connection,
        int $categoryId,
        string $categoryPath
    ): array {
        $categoryTable = $this->resourceConnection->getTableName('catalog_category_entity');

        if ($categoryPath === '') {
            $pathSelect = $connection->select()
                ->from($categoryTable, ['path'])
                ->where('entity_id = ?', $categoryId)
                ->limit(1);
            $loadedPath = $connection->fetchOne($pathSelect);
            $categoryPath = is_string($loadedPath) ? trim($loadedPath) : '';
        }

        $categoryIds = [$categoryId];
        if ($categoryPath === '') {
            return $categoryIds;
        }

        $escapedPath = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $categoryPath);
        $descendantSelect = $connection->select()
            ->from($categoryTable, ['entity_id'])
            ->where('path LIKE ?', $escapedPath . '/%');

        foreach ($connection->fetchCol($descendantSelect) as $childId) {
            if (is_numeric($childId) && (int) $childId > 0) {
                $categoryIds[] = (int) $childId;
            }
        }

        return array_values(array_unique($categoryIds));
    }

    /**
     * Fetch distinct product IDs assigned to the target categories.
     *
     * @param AdapterInterface $connection
     * @param list<int> $categoryIds
     * @return list<int>
     */
    private function fetchAssignedProductIds(AdapterInterface $connection, array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $relTable = $this->resourceConnection->getTableName('catalog_category_product');
        $select = $connection->select()
            ->distinct(true)
            ->from($relTable, ['product_id'])
            ->where('category_id IN (?)', $categoryIds);

        $productIds = [];
        foreach ($connection->fetchCol($select) as $productId) {
            if (is_numeric($productId) && (int) $productId > 0) {
                $productIds[] = (int) $productId;
            }
        }

        return $productIds;
    }
}
