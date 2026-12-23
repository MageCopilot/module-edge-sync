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

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\Mapper\CompositeBundleGroupedResolver;
use MageCopilot\EdgeSync\Service\Mapper\ConfigurableVariantResolver;
use MageCopilot\EdgeSync\Service\Mapper\DynamicAttributeMapper;
use MageCopilot\EdgeSync\Service\Mapper\ProductAttributeHelper;
use MageCopilot\EdgeSync\Service\Mapper\ProductCatalogContextResolver;
use MageCopilot\EdgeSync\Service\Mapper\ProductDocumentBuilder;
use MageCopilot\EdgeSync\Service\Mapper\ProductEngagementResolver;
use MageCopilot\EdgeSync\Service\Mapper\ProductPricingResolver;
use MageCopilot\EdgeSync\Service\Mapper\ProductScalarContextExtractor;
use MageCopilot\EdgeSync\Service\Mapper\ProductStockResolver;
use MageCopilot\EdgeSync\Service\Mapper\ProductUrlAndGroupContext;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Coordinates page batch prefetching and maps Magento Product models into Typesense schemas.
 */
class ProductDataMapper
{
    /** @var ProductAttributeHelper */
    private ProductAttributeHelper $attributeHelper;

    /** @var ProductStockResolver */
    private ProductStockResolver $stockResolver;

    /** @var ProductPricingResolver */
    private ProductPricingResolver $pricingResolver;

    /** @var ProductCatalogContextResolver */
    private ProductCatalogContextResolver $catalogContextResolver;

    /** @var ProductUrlAndGroupContext */
    private ProductUrlAndGroupContext $urlAndGroupContext;

    /** @var ProductEngagementResolver */
    private ProductEngagementResolver $engagementResolver;

    /** @var DynamicAttributeMapper */
    private DynamicAttributeMapper $dynamicAttributeMapper;

    /** @var ProductDocumentBuilder */
    private ProductDocumentBuilder $documentBuilder;

    /** @var ProductScalarContextExtractor */
    private ProductScalarContextExtractor $scalarContextExtractor;

    /**
     * @param CategoryCollectionFactory           $categoryCollectionFactory
     * @param StockRegistryInterface              $stockRegistry
     * @param IsProductSalableInterface|null      $isSalable
     * @param GetProductSalableQtyInterface|null  $salableQty
     * @param StoreManagerInterface               $storeManager
     * @param LoggerInterface                     $logger
     * @param ResourceConnection|null             $resourceConnection
     * @param EmbeddingService|null               $embeddingService
     * @param Config|null                         $config
     * @param CurrencyRateResolver|null           $currencyRateResolver
     * @param CatalogRulePriceResolver|null       $catalogRulePriceResolver
     * @param GroupRepositoryInterface|null       $groupRepository
     * @param SearchCriteriaBuilder|null          $searchCriteriaBuilder
     * @param StockResolverInterface|null         $stockResolver
     * @param DynamicAttributeResolver|null       $dynamicAttributeResolver
     * @param StoreTaxRateResolver|null           $taxRateResolver
     * @param ProductAttributeHelper|null         $attributeHelper
     * @param ProductStockResolver|null           $productStockResolver
     * @param ProductPricingResolver|null         $pricingResolver
     * @param ProductCatalogContextResolver|null  $catalogContextResolver
     * @param ProductUrlAndGroupContext|null      $urlAndGroupContext
     * @param ProductEngagementResolver|null      $engagementResolver
     * @param DynamicAttributeMapper|null         $dynamicAttributeMapper
     * @param ConfigurableVariantResolver|null    $configurableResolver
     * @param CompositeBundleGroupedResolver|null $compositeResolver
     * @param ProductDocumentBuilder|null         $documentBuilder
     * @param ProductScalarContextExtractor|null  $scalarContextExtractor
     */
    public function __construct(
        CategoryCollectionFactory $categoryCollectionFactory,
        StockRegistryInterface $stockRegistry,
        ?IsProductSalableInterface $isSalable,
        ?GetProductSalableQtyInterface $salableQty,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        ?ResourceConnection $resourceConnection = null,
        ?EmbeddingService $embeddingService = null,
        ?Config $config = null,
        ?CurrencyRateResolver $currencyRateResolver = null,
        ?CatalogRulePriceResolver $catalogRulePriceResolver = null,
        ?GroupRepositoryInterface $groupRepository = null,
        ?SearchCriteriaBuilder $searchCriteriaBuilder = null,
        ?StockResolverInterface $stockResolver = null,
        ?DynamicAttributeResolver $dynamicAttributeResolver = null,
        ?StoreTaxRateResolver $taxRateResolver = null,
        ?ProductAttributeHelper $attributeHelper = null,
        ?ProductStockResolver $productStockResolver = null,
        ?ProductPricingResolver $pricingResolver = null,
        ?ProductCatalogContextResolver $catalogContextResolver = null,
        ?ProductUrlAndGroupContext $urlAndGroupContext = null,
        ?ProductEngagementResolver $engagementResolver = null,
        ?DynamicAttributeMapper $dynamicAttributeMapper = null,
        ?ConfigurableVariantResolver $configurableResolver = null,
        ?CompositeBundleGroupedResolver $compositeResolver = null,
        ?ProductDocumentBuilder $documentBuilder = null,
        ?ProductScalarContextExtractor $scalarContextExtractor = null
    ) {
        $this->attributeHelper = $attributeHelper ?? new ProductAttributeHelper(
            $storeManager,
            $logger,
            $resourceConnection
        );
        $this->stockResolver = $productStockResolver ?? new ProductStockResolver(
            $stockRegistry,
            $isSalable,
            $salableQty,
            $storeManager,
            $logger,
            $resourceConnection,
            $stockResolver
        );
        $this->pricingResolver = $pricingResolver ?? new ProductPricingResolver(
            $storeManager,
            $logger,
            $currencyRateResolver,
            $catalogRulePriceResolver,
            $groupRepository,
            $searchCriteriaBuilder,
            $taxRateResolver
        );
        $this->catalogContextResolver = $catalogContextResolver ?? new ProductCatalogContextResolver(
            $categoryCollectionFactory,
            $storeManager,
            $this->attributeHelper,
            $logger,
            $resourceConnection
        );
        $this->urlAndGroupContext = $urlAndGroupContext ?? new ProductUrlAndGroupContext(
            $this->attributeHelper,
            $logger,
            $resourceConnection
        );
        $this->engagementResolver = $engagementResolver ?? new ProductEngagementResolver(
            $this->attributeHelper,
            $logger,
            $resourceConnection
        );
        $this->dynamicAttributeMapper = $dynamicAttributeMapper ?? new DynamicAttributeMapper(
            $this->attributeHelper,
            $logger,
            $dynamicAttributeResolver
        );
        $resolvedConfigurableResolver = $configurableResolver ?? new ConfigurableVariantResolver(
            $this->stockResolver,
            $this->pricingResolver,
            $this->attributeHelper,
            $logger
        );
        $resolvedCompositeResolver = $compositeResolver ?? new CompositeBundleGroupedResolver(
            $this->stockResolver,
            $this->attributeHelper,
            $logger,
            $resourceConnection
        );
        $this->documentBuilder = $documentBuilder ?? new ProductDocumentBuilder(
            $this->attributeHelper,
            $this->pricingResolver,
            $this->urlAndGroupContext,
            $this->engagementResolver,
            $this->dynamicAttributeMapper,
            $logger,
            $embeddingService,
            $config
        );
        $this->scalarContextExtractor = $scalarContextExtractor ?? new ProductScalarContextExtractor(
            $storeManager,
            $this->stockResolver,
            $resolvedConfigurableResolver,
            $resolvedCompositeResolver
        );
    }

    /**
     * Batch-prefetch catalog rule prices, review summaries, linked products, and stock for a page of products.
     *
     * @param array $productIds
     * @param int   $websiteId
     * @param array $skus
     * @param array $idToSku
     * @return void
     * @phpstan-param array<int|string> $productIds
     * @phpstan-param array<int|string> $skus
     * @phpstan-param array<int, string> $idToSku
     */
    public function prefetchForProducts(
        array $productIds,
        int $websiteId = 1,
        array $skus = [],
        array $idToSku = []
    ): void {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            static fn(int $id): bool => $id > 0
        )));

        if ($cleanIds !== []) {
            $this->pricingResolver->prefetchRulePrices($cleanIds, $websiteId);
            $this->engagementResolver->prefetchReviewSummaries($cleanIds);
            $this->engagementResolver->prefetchLinkedProducts($cleanIds);
            $this->catalogContextResolver->prefetchCategoryIndex($cleanIds);
            $this->urlAndGroupContext->prefetchUrlRewrites($cleanIds);
        }

        if ($skus !== [] || $idToSku !== []) {
            $targetSkus = $skus !== [] ? $skus : array_values($idToSku);
            $this->prefetchStockForSkus($targetSkus, $websiteId, $idToSku);
            $this->urlAndGroupContext->prefetchSharedCatalogGroups($targetSkus);
        }
    }

    /**
     * Clear per-page/per-batch in-memory caches whose size scales with the product catalog.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->attributeHelper->resetBatchCaches();
        $this->engagementResolver->resetBatchCaches();
        $this->catalogContextResolver->resetBatchCaches();
        $this->urlAndGroupContext->resetBatchCaches();
        $this->stockResolver->resetBatchCaches();
        $this->pricingResolver->resetBatchCaches();
    }

    /**
     * Clear all runtime in-memory caches so long-running consumers observe category and rule updates.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->attributeHelper->resetRuntimeCache();
        $this->engagementResolver->resetBatchCaches();
        $this->catalogContextResolver->resetRuntimeCache();
        $this->urlAndGroupContext->resetRuntimeCache();
        $this->stockResolver->resetRuntimeCache();
        $this->pricingResolver->resetRuntimeCache();
        $this->dynamicAttributeMapper->resetRuntimeCache();
    }

    /**
     * Batch-prefetch stock status and salable quantities for a page or composite children.
     *
     * @param array $skus
     * @param int   $websiteId
     * @param array $idToSku
     * @return void
     * @phpstan-param array<int|string> $skus
     * @phpstan-param array<int, string> $idToSku
     */
    public function prefetchStockForSkus(array $skus, int $websiteId = 1, array $idToSku = []): void
    {
        $this->stockResolver->prefetchStockForSkus($skus, $websiteId, $idToSku);
    }

    /**
     * Map a Magento Product model to Typesense schema format.
     *
     * @param Product $product
     * @return array
     * @phpstan-return array<string, mixed>
     */
    public function map(Product $product): array
    {
        $this->catalogContextResolver->ensureCategoriesLoaded();
        $mediaBaseUrl = $this->attributeHelper->getMediaBaseUrl();

        $sku = (string) $product->getSku();
        $productId = (int) $product->getId();
        $price = (float) $product->getPrice();
        $specialPrice = $this->scalarContextExtractor->resolveValidSpecialPrice($product);
        $typeIdRaw = $product->getTypeId();
        $typeId = is_array($typeIdRaw) ? (string) reset($typeIdRaw) : (string) ($typeIdRaw ?: 'simple');

        $websiteId = $this->scalarContextExtractor->resolveActiveWebsiteId();
        $rulePrice = $this->pricingResolver->getGuestRulePrice($productId, $websiteId);
        $candidates = array_filter([$price, $specialPrice, $rulePrice], static fn($p): bool => $p !== null && $p > 0);
        $effectivePrice = !empty($candidates) ? (float) min($candidates) : $price;

        $resolvedGroupPrices = $this->pricingResolver->resolveCustomerGroupPrices(
            $product,
            $effectivePrice,
            $productId,
            $websiteId
        );
        $categoryData = $this->catalogContextResolver->resolveCategoryData($product);
        [$imageUrl, $galleryImages] = $this->scalarContextExtractor->extractProductImages($product, $mediaBaseUrl);
        [$storeIds, $storeCodes] = $this->scalarContextExtractor->resolveAssignedStores($product, $websiteId);

        [$price, $isInStock, $qty, $compositeFields] =
            $this->scalarContextExtractor->resolveInventoryAndCompositeFields(
                $product,
                $typeId,
                $sku,
                $productId,
                $websiteId,
                $price,
                $imageUrl
            );

        $resolvedEffectivePrice = ($compositeFields['min_price'] !== null && $compositeFields['min_price'] > 0)
            ? $price
            : $effectivePrice;

        return $this->documentBuilder->build(
            $product,
            $typeId,
            $price,
            $specialPrice,
            $resolvedEffectivePrice,
            $resolvedGroupPrices,
            $categoryData,
            $isInStock,
            $qty,
            $imageUrl,
            $galleryImages,
            $storeIds,
            $storeCodes,
            $compositeFields
        );
    }
}
