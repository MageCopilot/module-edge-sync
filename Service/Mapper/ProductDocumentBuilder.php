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

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\EmbeddingService;
use Magento\Catalog\Model\Product;
use Psr\Log\LoggerInterface;

/**
 * Assembles the final Typesense document payload from resolved prices, stock, composites, and engagements.
 */
class ProductDocumentBuilder
{
    /**
     * @param ProductAttributeHelper    $attributeHelper
     * @param ProductPricingResolver    $pricingResolver
     * @param ProductUrlAndGroupContext $urlAndGroupContext
     * @param ProductEngagementResolver $engagementResolver
     * @param DynamicAttributeMapper    $dynamicAttributeMapper
     * @param LoggerInterface           $logger
     * @param EmbeddingService|null     $embeddingService
     * @param Config|null               $config
     */
    public function __construct(
        private readonly ProductAttributeHelper $attributeHelper,
        private readonly ProductPricingResolver $pricingResolver,
        private readonly ProductUrlAndGroupContext $urlAndGroupContext,
        private readonly ProductEngagementResolver $engagementResolver,
        private readonly DynamicAttributeMapper $dynamicAttributeMapper,
        private readonly LoggerInterface $logger,
        private readonly ?EmbeddingService $embeddingService = null,
        private readonly ?Config $config = null
    ) {
    }

    /**
     * Build Typesense document payload from pre-resolved scalar, stock, price, and composite data.
     *
     * @param Product     $product
     * @param string      $typeId
     * @param float       $price
     * @param float|null  $specialPrice
     * @param float       $effectivePrice
     * @param array       $resolvedGroupPrices
     * @param array       $categoryData
     * @param bool        $isInStock
     * @param float       $qty
     * @param string      $imageUrl
     * @param array       $galleryImages
     * @param array       $storeIds
     * @param array       $storeCodes
     * @param array       $compositeFields
     * @return array
     * @phpstan-param array{
     *     map: array<int, float>,
     *     list: array<int, array{group_id: int, price: float}>
     * } $resolvedGroupPrices
     * @phpstan-param array{
     *     category_ids: list<int>,
     *     category_names: list<string>,
     *     category_slugs: list<string>,
     *     positions: array<int, int>
     * } $categoryData
     * @phpstan-param list<string> $galleryImages
     * @phpstan-param list<int> $storeIds
     * @phpstan-param list<string> $storeCodes
     * @phpstan-param array<string, mixed> $compositeFields
     * @phpstan-return array<string, mixed>
     */
    public function build(
        Product $product,
        string $typeId,
        float $price,
        ?float $specialPrice,
        float $effectivePrice,
        array $resolvedGroupPrices,
        array $categoryData,
        bool $isInStock,
        float $qty,
        string $imageUrl,
        array $galleryImages,
        array $storeIds,
        array $storeCodes,
        array $compositeFields
    ): array {
        $productId = (int) $product->getId();
        $sku = (string) $product->getSku();
        $rates = $this->pricingResolver->resolveCurrencyRates();
        $groupPrices = $resolvedGroupPrices['map'];
        $urlKey = (string) (
            $product->getUrlKey()
            ?: strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', (string) $product->getName()))
        );
        $taxClassId = (int) ($product->getData('tax_class_id') ?: 0);

        $doc = [
            'id' => (string) $productId,
            'sku' => $sku,
            'name' => (string) $product->getName(),
            'product_type' => $typeId,
            'description' => (string) ($product->getData('description') ?: ''),
            'short_description' => (string) ($product->getData('short_description') ?: ''),
            'description_en' => (string) (
                $product->getData('description_en')
                ?: $product->getData('description')
                ?: ''
            ),
            'description_es' => (string) ($product->getData('description_es') ?: ''),
            'description_pt' => (string) ($product->getData('description_pt') ?: ''),
            'short_description_en' => (string) (
                $product->getData('short_description_en')
                ?: $product->getData('short_description')
                ?: ''
            ),
            'short_description_es' => (string) ($product->getData('short_description_es') ?: ''),
            'short_description_pt' => (string) ($product->getData('short_description_pt') ?: ''),
            'price' => $price,
            'special_price' => $specialPrice,
            'price_usd' => (float) $price,
            'price_eur' => (float) round($price * $rates['eur'], 2),
            'price_gbp' => (float) round($price * $rates['gbp'], 2),
            'price_brl' => (float) round($price * $rates['brl'], 2),
            'special_price_usd' => $specialPrice !== null ? (float) $specialPrice : null,
            'special_price_eur' => $specialPrice !== null ? (float) round($specialPrice * $rates['eur'], 2) : null,
            'special_price_gbp' => $specialPrice !== null ? (float) round($specialPrice * $rates['gbp'], 2) : null,
            'special_price_brl' => $specialPrice !== null ? (float) round($specialPrice * $rates['brl'], 2) : null,
            'group_prices' => $resolvedGroupPrices['list'],
            'price_group_0' => $groupPrices[0] ?? $effectivePrice,
            'price_group_1' => $groupPrices[1] ?? $effectivePrice,
            'price_group_2' => $groupPrices[2] ?? $effectivePrice,
            'price_group_3' => $groupPrices[3] ?? $effectivePrice,
            'store_ids' => $storeIds,
            'stores' => $storeCodes,
            'visibility' => (int) ($product->getVisibility() ?: 4),
            'category_ids' => $categoryData['category_ids'],
            'category_names' => $categoryData['category_names'],
            'category_slugs' => $categoryData['category_slugs'],
            'is_in_stock' => $isInStock,
            'salable_qty' => (float) $qty,
            'image_url' => $imageUrl,
            'images' => $galleryImages,
            'url_key' => $urlKey,
            'url_path' => $this->urlAndGroupContext->resolveUrlPath($productId, $urlKey),
            'tax_class_id' => $taxClassId,
            'color' => $this->attributeHelper->getAttributeText($product, 'color'),
            'size' => $this->attributeHelper->getAttributeText($product, 'size'),
            'brand' => $this->attributeHelper->getAttributeText($product, 'manufacturer')
                ?: $this->attributeHelper->getAttributeText($product, 'brand'),
            'created_at' => strtotime((string) $product->getCreatedAt()) ?: time(),
            'updated_at_ms' => (int) round(microtime(true) * 1000),
        ];

        foreach ($groupPrices as $gId => $gPrice) {
            $doc["price_group_{$gId}"] = (float) round($gPrice, 2);
        }

        $taxPrices = $this->pricingResolver->calculateTaxInclusivePrices(
            $price,
            $specialPrice,
            $taxClassId,
            $this->attributeHelper->resolveCurrentStoreId()
        );
        if ($taxPrices !== null) {
            $doc['price_incl_tax'] = $taxPrices['price_incl_tax'];
            $doc['special_price_incl_tax'] = $taxPrices['special_price_incl_tax'];
        }

        $exportedPositions = 0;
        foreach ($categoryData['positions'] as $catId => $pos) {
            if ($exportedPositions >= ProductCatalogContextResolver::MAX_CATEGORY_POSITIONS) {
                break;
            }
            $doc["cat_pos_{$catId}"] = (int) $pos;
            $exportedPositions++;
        }

        $doc = $this->dynamicAttributeMapper->append($product, $doc);

        $allowedGroups = $this->urlAndGroupContext->getAllowedCustomerGroups($sku);
        if ($allowedGroups !== []) {
            $doc['allowed_customer_groups'] = $allowedGroups;
        }

        $tierPrices = $this->pricingResolver->formatTierPrices($product);
        if ($tierPrices !== []) {
            $doc['tier_prices'] = $tierPrices;
        }

        foreach ($compositeFields as $field => $value) {
            if ($value !== null) {
                $doc[$field] = $value;
            }
        }

        $linked = $this->engagementResolver->resolveLinkedProducts($product);
        if (!empty($linked['cross_sell_skus'])) {
            $doc['cross_sell_skus'] = $linked['cross_sell_skus'];
        }
        if (!empty($linked['up_sell_skus'])) {
            $doc['up_sell_skus'] = $linked['up_sell_skus'];
        }

        $reviewsData = $this->engagementResolver->resolveReviews($product);
        $doc['rating_summary'] = $reviewsData['rating_summary'];
        $doc['reviews_count'] = $reviewsData['reviews_count'];
        if (!empty($reviewsData['reviews'])) {
            $doc['reviews'] = $reviewsData['reviews'];
        }

        if ($this->embeddingService !== null && ($this->config === null || $this->config->isEmbeddingEnabled())) {
            try {
                $embeddingText = $this->embeddingService->buildEmbeddingText($doc);
                $doc['embedding'] = $this->embeddingService->generateEmbedding($embeddingText);
            } catch (\Throwable $e) {
                $this->logger->warning(
                    '[ProductDataMapper] Failed to generate embedding for ' . $sku . ': ' . $e->getMessage()
                );
            }
        }

        return $doc;
    }
}
