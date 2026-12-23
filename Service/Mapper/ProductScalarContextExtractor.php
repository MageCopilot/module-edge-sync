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

use Magento\Bundle\Model\Product\Type as BundleType;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;
use Magento\GroupedProduct\Model\Product\Type\Grouped as GroupedType;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Resolves scalar product context, images, assigned stores, and composite/inventory dispatch.
 */
class ProductScalarContextExtractor
{
    /**
     * @param StoreManagerInterface               $storeManager
     * @param ProductStockResolver|null           $stockResolver
     * @param ConfigurableVariantResolver|null    $configurableResolver
     * @param CompositeBundleGroupedResolver|null $compositeResolver
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ?ProductStockResolver $stockResolver = null,
        private readonly ?ConfigurableVariantResolver $configurableResolver = null,
        private readonly ?CompositeBundleGroupedResolver $compositeResolver = null
    ) {
    }

    /**
     * Resolve stock and optional configurable/bundle/grouped variant payloads.
     *
     * @param Product $product
     * @param string  $typeId
     * @param string  $sku
     * @param int     $productId
     * @param int     $websiteId
     * @param float   $price
     * @param string  $imageUrl
     * @return array
     * @phpstan-return array{0: float, 1: bool, 2: float, 3: array<string, mixed>}
     */
    public function resolveInventoryAndCompositeFields(
        Product $product,
        string $typeId,
        string $sku,
        int $productId,
        int $websiteId,
        float $price,
        string $imageUrl
    ): array {
        $compositeFields = [
            'min_price' => null,
            'max_price' => null,
            'configurable_options' => null,
            'variants' => null,
            'bundle_options' => null,
            'grouped_items' => null,
        ];

        $compositeResult = match (true) {
            $typeId === ConfigurableType::TYPE_CODE && $this->configurableResolver !== null =>
                $this->configurableResolver->resolve($product, $websiteId, $imageUrl),
            $typeId === BundleType::TYPE_CODE && $this->compositeResolver !== null =>
                $this->compositeResolver->resolveBundle($product, $websiteId, $imageUrl),
            ($typeId === GroupedType::TYPE_CODE || $typeId === 'grouped') && $this->compositeResolver !== null =>
                $this->compositeResolver->resolveGrouped($product, $websiteId, $imageUrl),
            default => null,
        };

        if ($compositeResult !== null) {
            $minPrice = (float) ($compositeResult['min_price'] ?? 0.0);
            $maxPrice = (float) ($compositeResult['max_price'] ?? 0.0);
            if ($minPrice > 0) {
                $price = $minPrice;
            }
            $compositeFields['min_price'] = (float) round($minPrice, 2);
            $compositeFields['max_price'] = (float) round($maxPrice, 2);
            foreach (['configurable_options', 'variants', 'bundle_options', 'grouped_items'] as $key) {
                if (array_key_exists($key, $compositeResult)) {
                    $compositeFields[$key] = $compositeResult[$key];
                }
            }

            return [
                $price,
                (bool) $compositeResult['is_in_stock'],
                (float) $compositeResult['salable_qty'],
                $compositeFields,
            ];
        }

        [$isInStock, $qty] = $this->stockResolver !== null
            ? $this->stockResolver->resolveStock($sku, $productId, $websiteId)
            : [false, 0.0];

        return [$price, $isInStock, $qty, $compositeFields];
    }

    /**
     * Resolve active special_price only if within optional special_from_date and special_to_date bounds.
     *
     * @param  Product $product
     * @return float|null
     */
    public function resolveValidSpecialPrice(Product $product): ?float
    {
        $specialPriceRaw = $product->getSpecialPrice();
        if (!($specialPriceRaw > 0)) {
            return null;
        }

        $fromDate = $product->getSpecialFromDate();
        $toDate = $product->getSpecialToDate();
        $now = time();

        if ($fromDate && strtotime((string) $fromDate) > $now) {
            return null;
        }
        if ($toDate && (strtotime((string) $toDate) + 86400) < $now) {
            return null;
        }

        return (float) $specialPriceRaw;
    }

    /**
     * Resolve current website ID with safe fallback to 1.
     *
     * @return int
     */
    public function resolveActiveWebsiteId(): int
    {
        try {
            return (int) ($this->storeManager->getStore()->getWebsiteId() ?: 1);
        } catch (\Throwable) {
            return 1;
        }
    }

    /**
     * Extract primary and gallery media URLs preserving external http(s) links.
     *
     * @param Product $product
     * @param string  $mediaBaseUrl
     * @return array
     * @phpstan-return array{0: string, 1: list<string>}
     */
    public function extractProductImages(Product $product, string $mediaBaseUrl): array
    {
        $mainImage = $product->getImage();
        if ($mainImage && $mainImage !== 'no_selection') {
            $imageUrl = (str_starts_with($mainImage, 'http://') || str_starts_with($mainImage, 'https://'))
                ? $mainImage
                : $mediaBaseUrl . 'catalog/product' . $mainImage;
        } else {
            $imageUrl = '';
        }

        $galleryImages = [];
        $mediaEntries = $product->getMediaGalleryEntries();
        if (!empty($mediaEntries)) {
            foreach ($mediaEntries as $entry) {
                $file = $entry->getFile();
                if ($file) {
                    $galleryImages[] = (str_starts_with($file, 'http://') || str_starts_with($file, 'https://'))
                        ? $file
                        : $mediaBaseUrl . 'catalog/product' . $file;
                }
            }
        }
        if (empty($galleryImages) && $imageUrl !== '') {
            $galleryImages[] = $imageUrl;
        }

        return [$imageUrl, $galleryImages];
    }

    /**
     * Resolve unique store IDs and store codes assigned to a product's websites.
     *
     * @param Product $product
     * @param int     $fallbackWebsiteId
     * @return array
     * @phpstan-return array{0: list<int>, 1: list<string>}
     */
    public function resolveAssignedStores(Product $product, int $fallbackWebsiteId): array
    {
        $storeIds = [];
        $storeCodes = [];
        try {
            $websiteIds = array_map('intval', (array) $product->getWebsiteIds());
            if (empty($websiteIds)) {
                $websiteIds = [$fallbackWebsiteId];
            }
            foreach ($this->storeManager->getStores() as $store) {
                if (in_array((int) $store->getWebsiteId(), $websiteIds, true)) {
                    $storeIds[] = (int) $store->getId();
                    $storeCodes[] = (string) $store->getCode();
                }
            }
        } catch (\Throwable) {
            $storeIds = [1];
            $storeCodes = ['default'];
        }

        return [array_values(array_unique($storeIds)), array_values(array_unique($storeCodes))];
    }
}
