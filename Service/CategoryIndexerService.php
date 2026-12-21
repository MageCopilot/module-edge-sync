<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Schema\CategorySchema;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Synchronizes active catalog categories (level >= 2) into the lightweight Typesense categories collection.
 */
class CategoryIndexerService
{
    public const COLLECTION_NAME = 'categories';
    private const XML_PATH_CATEGORY_URL_SUFFIX = 'catalog/seo/category_url_suffix';
    private const REQUIRED_SCOPED_KEY_FIELDS = ['store_ids', 'is_in_stock'];

    /** @var list<int>|null */
    private ?array $sharedCatalogGroupsCache = null;

    /**
     * @param TypesenseClient $client
     * @param CategorySchema $categorySchema
     * @param CategoryCollectionFactory $categoryCollectionFactory
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param ResourceConnection|null $resourceConnection
     * @param ScopeConfigInterface|null $scopeConfig
     */
    public function __construct(
        private TypesenseClient $client,
        private CategorySchema $categorySchema,
        private CategoryCollectionFactory $categoryCollectionFactory,
        private StoreManagerInterface $storeManager,
        private LoggerInterface $logger,
        private ?ResourceConnection $resourceConnection = null,
        private ?ScopeConfigInterface $scopeConfig = null
    ) {
    }

    /**
     * Ensure the lightweight categories collection exists in Typesense with Scoped Key fields.
     *
     * @param bool $recreate
     * @return void
     */
    public function ensureCollection(bool $recreate = false): void
    {
        if (!$this->client->collectionExists(self::COLLECTION_NAME)) {
            $this->client->createCollection($this->categorySchema->getSchema(self::COLLECTION_NAME));
            return;
        }

        $needsRecreation = $recreate;
        if (!$needsRecreation) {
            $existing = $this->client->getCollection(self::COLLECTION_NAME);
            if (is_array($existing) && is_array($existing['fields'] ?? null)) {
                $fieldNames = array_column($existing['fields'], 'name');
                foreach (self::REQUIRED_SCOPED_KEY_FIELDS as $requiredField) {
                    if (!in_array($requiredField, $fieldNames, true)) {
                        $needsRecreation = true;
                        break;
                    }
                }
            }
        }

        if ($needsRecreation) {
            $this->client->deleteCollection(self::COLLECTION_NAME);
            $this->client->createCollection($this->categorySchema->getSchema(self::COLLECTION_NAME));
        }
    }

    /**
     * Synchronize active categories across all active store views (or a single target store code).
     *
     * @param string|null $targetStoreCode
     * @param bool $recreate
     * @return array{indexed: int, failed: int}
     */
    public function syncAllStores(?string $targetStoreCode = null, bool $recreate = false): array
    {
        $this->ensureCollection($recreate);

        $stores = $this->resolveTargetStores($targetStoreCode);
        $indexed = 0;
        $failed = 0;

        foreach ($stores as $storeId) {
            $docs = $this->buildStoreCategoryDocuments($storeId);
            if ($docs === []) {
                continue;
            }
            $res = $this->client->importDocuments(self::COLLECTION_NAME, $docs, 'upsert');
            $indexed += $res['success_count'];
            $failed += $res['failed_count'];
        }

        return [
            'indexed' => $indexed,
            'failed' => $failed,
        ];
    }

    /**
     * Synchronize or purge a single saved/moved category in Typesense.
     *
     * @param Category $category
     * @return void
     */
    public function syncCategory(Category $category): void
    {
        $categoryId = (int) $category->getId();
        if ($categoryId <= 0) {
            return;
        }

        $this->ensureCollection(false);

        $categoryStoreId = (int) $category->getStoreId();
        $targetStoreIds = $categoryStoreId > 0 ? [$categoryStoreId] : $this->resolveTargetStores(null);

        $isActive = (bool) $category->getIsActive();
        $level = (int) $category->getLevel();

        if (!$isActive || $level < 2) {
            foreach ($targetStoreIds as $storeId) {
                $this->client->deleteDocument(self::COLLECTION_NAME, "{$storeId}_{$categoryId}");
            }
            return;
        }

        $name = trim((string) $category->getName());
        if ($name === '') {
            return;
        }

        $sharedGroups = $this->resolveSharedCatalogCustomerGroups();
        $docs = [];
        foreach ($targetStoreIds as $storeId) {
            $productCounts = $this->fetchProductCounts($storeId, [$categoryId]);
            $urlRewrites = $this->prefetchCategoryUrlRewrites($storeId, [$categoryId]);
            $urlSuffix = $this->resolveCategoryUrlSuffix($storeId);

            $doc = [
                'id' => "{$storeId}_{$categoryId}",
                'category_id' => $categoryId,
                'name' => $name,
                'url_path' => $this->resolveCategoryUrlPath($category, $urlRewrites, $urlSuffix),
                'parent_id' => (int) $category->getParentId(),
                'level' => $level,
                'product_count' => $productCounts[$categoryId] ?? 0,
                'store_id' => $storeId,
                'store_ids' => [$storeId],
                'is_active' => true,
                'is_in_stock' => true,
                'path_names' => [$name],
            ];
            if ($sharedGroups !== null) {
                $doc['allowed_customer_groups'] = $sharedGroups;
            }
            $docs[] = $doc;
        }

        if ($docs !== []) {
            $this->client->importDocuments(self::COLLECTION_NAME, $docs, 'upsert');
        }
    }

    /**
     * Build Typesense documents for all active level >= 2 categories in a store view.
     *
     * @param int $storeId
     * @return list<array<string, mixed>>
     */
    private function buildStoreCategoryDocuments(int $storeId): array
    {
        $collection = $this->categoryCollectionFactory->create();
        $collection->setStoreId($storeId);
        $collection->addAttributeToSelect(['name', 'url_path', 'url_key', 'is_active', 'parent_id', 'level', 'path']);

        $allCategoriesById = [];
        $activeCategories = [];
        $activeIds = [];

        foreach ($collection as $category) {
            if (!$category instanceof Category) {
                continue;
            }
            $catId = (int) $category->getId();
            if ($catId <= 0) {
                continue;
            }
            $allCategoriesById[$catId] = [
                'name' => trim((string) $category->getName()),
                'level' => (int) $category->getLevel(),
            ];

            if ((bool) $category->getIsActive() && (int) $category->getLevel() >= 2) {
                $activeCategories[] = $category;
                $activeIds[] = $catId;
            }
        }

        if ($activeCategories === []) {
            return [];
        }

        $productCounts = $this->fetchProductCounts($storeId, $activeIds);
        $urlRewrites = $this->prefetchCategoryUrlRewrites($storeId, $activeIds);
        $urlSuffix = $this->resolveCategoryUrlSuffix($storeId);
        $sharedGroups = $this->resolveSharedCatalogCustomerGroups();
        $docs = [];

        foreach ($activeCategories as $category) {
            $catId = (int) $category->getId();
            $name = trim((string) $category->getName());
            if ($name === '') {
                continue;
            }

            $doc = [
                'id' => "{$storeId}_{$catId}",
                'category_id' => $catId,
                'name' => $name,
                'url_path' => $this->resolveCategoryUrlPath($category, $urlRewrites, $urlSuffix),
                'parent_id' => (int) $category->getParentId(),
                'level' => (int) $category->getLevel(),
                'product_count' => $productCounts[$catId] ?? 0,
                'store_id' => $storeId,
                'store_ids' => [$storeId],
                'is_active' => true,
                'is_in_stock' => true,
                'path_names' => $this->resolvePathNames($category, $allCategoriesById, $name),
            ];
            if ($sharedGroups !== null) {
                $doc['allowed_customer_groups'] = $sharedGroups;
            }
            $docs[] = $doc;
        }

        return $docs;
    }

    /**
     * Resolve ancestor category names from the category path string.
     *
     * @param Category $category
     * @param array $categoriesById
     * @param string $fallbackName
     * @phpstan-param array<int, array{name: string, level: int}> $categoriesById
     * @return list<string>
     */
    private function resolvePathNames(Category $category, array $categoriesById, string $fallbackName): array
    {
        $rawPath = trim((string) $category->getPath());
        if ($rawPath === '') {
            return [$fallbackName];
        }

        $names = [];
        foreach (explode('/', $rawPath) as $rawId) {
            $id = (int) $rawId;
            if ($id <= 1 || !isset($categoriesById[$id])) {
                continue;
            }
            if ($categoriesById[$id]['level'] < 2 || $categoriesById[$id]['name'] === '') {
                continue;
            }
            $names[] = $categoriesById[$id]['name'];
        }

        return $names !== [] ? $names : [$fallbackName];
    }

    /**
     * Resolve relative category URL path using Magento url_rewrite table first, then suffix fallback.
     *
     * @param Category $category
     * @param array $urlRewrites
     * @phpstan-param array<int, string> $urlRewrites
     * @param string $urlSuffix
     * @return string
     */
    private function resolveCategoryUrlPath(Category $category, array $urlRewrites, string $urlSuffix): string
    {
        $categoryId = (int) $category->getId();
        if ($categoryId > 0 && isset($urlRewrites[$categoryId]) && $urlRewrites[$categoryId] !== '') {
            return ltrim($urlRewrites[$categoryId], '/');
        }

        $urlPath = ltrim(trim((string) $category->getData('url_path')), '/');
        if ($urlPath !== '') {
            return $this->appendSuffixIfNeeded($urlPath, $urlSuffix);
        }

        $urlKey = ltrim(trim((string) $category->getUrlKey()), '/');
        if ($urlKey !== '') {
            return $this->appendSuffixIfNeeded($urlKey, $urlSuffix);
        }

        return 'catalog/category/view/id/' . $categoryId;
    }

    /**
     * Append category URL suffix unless already present or path already has an extension.
     *
     * @param string $path
     * @param string $urlSuffix
     * @return string
     */
    private function appendSuffixIfNeeded(string $path, string $urlSuffix): string
    {
        if ($urlSuffix === '' || str_ends_with($path, $urlSuffix) || preg_match('/\.[a-z0-9]{1,6}$/i', $path) === 1) {
            return $path;
        }

        return $path . $urlSuffix;
    }

    /**
     * Resolve configured category URL suffix for the store view.
     *
     * @param int $storeId
     * @return string
     */
    private function resolveCategoryUrlSuffix(int $storeId): string
    {
        if ($this->scopeConfig === null) {
            return '.html';
        }

        $raw = $this->scopeConfig->getValue(
            self::XML_PATH_CATEGORY_URL_SUFFIX,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $raw === null ? '.html' : trim((string) $raw);
    }

    /**
     * Batch-prefetch canonical category request_path values from Magento url_rewrite table.
     *
     * @param int $storeId
     * @param array $categoryIds
     * @phpstan-param list<int> $categoryIds
     * @return array<int, string>
     */
    private function prefetchCategoryUrlRewrites(int $storeId, array $categoryIds): array
    {
        if ($this->resourceConnection === null || $categoryIds === []) {
            return [];
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $rewriteTable = $this->resourceConnection->getTableName('url_rewrite');
            if (!$connection->isTableExists($rewriteTable)) {
                return [];
            }

            $select = $connection->select()
                ->from($rewriteTable, ['entity_id', 'request_path'])
                ->where('entity_type = ?', 'category')
                ->where('entity_id IN (?)', $categoryIds)
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->order('url_rewrite_id ASC');

            $paths = [];
            foreach ($connection->fetchAll($select) as $row) {
                if (!is_array($row) || !isset($row['entity_id'], $row['request_path'])) {
                    continue;
                }
                $entityId = (int) $row['entity_id'];
                $requestPath = ltrim(trim((string) $row['request_path']), '/');
                if ($entityId > 0 && $requestPath !== '' && !isset($paths[$entityId])) {
                    $paths[$entityId] = $requestPath;
                }
            }

            return $paths;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Failed batch-prefetching category url_rewrite paths: ' . $e->getMessage()
            );
            return [];
        }
    }

    /**
     * Resolve customer group IDs when Adobe Commerce Shared Catalog tables exist.
     *
     * Ensures multi_search category queries pass Scoped Key allowed_customer_groups filters.
     *
     * @return list<int>|null
     */
    private function resolveSharedCatalogCustomerGroups(): ?array
    {
        if ($this->sharedCatalogGroupsCache !== null) {
            return $this->sharedCatalogGroupsCache !== [] ? $this->sharedCatalogGroupsCache : null;
        }

        if ($this->resourceConnection === null) {
            $this->sharedCatalogGroupsCache = [];
            return null;
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $scTable = $this->resourceConnection->getTableName('shared_catalog');
            $groupTable = $this->resourceConnection->getTableName('customer_group');
            if (!$connection->isTableExists($scTable)) {
                $this->sharedCatalogGroupsCache = [];
                return null;
            }

            $groupMap = [0 => 0];
            foreach ($connection->fetchAll($connection->select()->from($scTable, ['customer_group_id'])) as $row) {
                if (is_array($row) && isset($row['customer_group_id'])) {
                    $gid = (int) $row['customer_group_id'];
                    if ($gid >= 0) {
                        $groupMap[$gid] = $gid;
                    }
                }
            }

            if ($connection->isTableExists($groupTable)) {
                $select = $connection->select()->from($groupTable, ['customer_group_id']);
                foreach ($connection->fetchAll($select) as $row) {
                    if (is_array($row) && isset($row['customer_group_id'])) {
                        $gid = (int) $row['customer_group_id'];
                        if ($gid >= 0) {
                            $groupMap[$gid] = $gid;
                        }
                    }
                }
            }

            $groups = array_values($groupMap);
            sort($groups, SORT_NUMERIC);
            $this->sharedCatalogGroupsCache = $groups;
            return $groups;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Failed resolving shared catalog customer groups: ' . $e->getMessage()
            );
            $this->sharedCatalogGroupsCache = [];
            return null;
        }
    }

    /**
     * Batch-fetch product counts per category ID from category-product index or relation table.
     *
     * @param int $storeId
     * @param array $categoryIds
     * @phpstan-param list<int> $categoryIds
     * @return array<int, int>
     */
    private function fetchProductCounts(int $storeId, array $categoryIds): array
    {
        if ($this->resourceConnection === null || $categoryIds === []) {
            return [];
        }

        try {
            $connection = $this->resourceConnection->getConnection();
            $indexTable = $this->resourceConnection->getTableName('catalog_category_product_index_store' . $storeId);
            $fallbackTable = $this->resourceConnection->getTableName('catalog_category_product');

            if ($connection->isTableExists($indexTable)) {
                $select = $connection->select()
                    ->from($indexTable, ['category_id', 'cnt' => new \Zend_Db_Expr('COUNT(DISTINCT product_id)')])
                    ->where('category_id IN (?)', $categoryIds)
                    ->where('store_id = ?', $storeId)
                    ->group('category_id');
            } elseif ($connection->isTableExists($fallbackTable)) {
                $select = $connection->select()
                    ->from($fallbackTable, ['category_id', 'cnt' => new \Zend_Db_Expr('COUNT(DISTINCT product_id)')])
                    ->where('category_id IN (?)', $categoryIds)
                    ->group('category_id');
            } else {
                return [];
            }

            $counts = [];
            foreach ($connection->fetchAll($select) as $row) {
                if (is_array($row) && isset($row['category_id'])) {
                    $counts[(int) $row['category_id']] = (int) ($row['cnt'] ?? 0);
                }
            }

            return $counts;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Failed fetching category product counts: ' . $e->getMessage()
            );
            return [];
        }
    }

    /**
     * Resolve active store IDs to synchronize, optionally filtered by target store code.
     *
     * @param string|null $targetStoreCode
     * @return list<int>
     */
    private function resolveTargetStores(?string $targetStoreCode): array
    {
        $storeIds = [];
        try {
            foreach ($this->storeManager->getStores(false) as $store) {
                if (!$store instanceof StoreInterface) {
                    continue;
                }
                $id = (int) $store->getId();
                if ($id <= 0) {
                    continue;
                }
                if ($targetStoreCode !== null && $targetStoreCode !== '' && $store->getCode() !== $targetStoreCode) {
                    continue;
                }
                $storeIds[] = $id;
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Unable to list stores for category sync: ' . $e->getMessage()
            );
        }

        return $storeIds !== [] ? array_values(array_unique($storeIds)) : [1];
    }
}
