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
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;
use Psr\Log\LoggerInterface;

/**
 * Resolves configurable product options, swatches, child variants, pricing bounds, and stock aggregation.
 */
class ConfigurableVariantResolver
{
    /**
     * @param ProductStockResolver   $stockResolver
     * @param ProductPricingResolver $pricingResolver
     * @param ProductAttributeHelper $attributeHelper
     * @param LoggerInterface        $logger
     */
    public function __construct(
        private readonly ProductStockResolver $stockResolver,
        private readonly ProductPricingResolver $pricingResolver,
        private readonly ProductAttributeHelper $attributeHelper,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Extract configurable options, variants, stock, and price bounds for a configurable product.
     *
     * @param Product $product
     * @param int     $websiteId
     * @param string  $parentImageUrl
     * @return array|null
     * @phpstan-return array<string, mixed>|null
     */
    public function resolve(Product $product, int $websiteId = 1, string $parentImageUrl = ''): ?array
    {
        try {
            $typeInstance = $product->getTypeInstance();
            if (!$typeInstance instanceof ConfigurableType) {
                return null;
            }

            $attributes = $typeInstance->getConfigurableAttributes($product);
            $configurableOptions = [];

            foreach ($attributes as $attr) {
                $productAttr = $attr->getProductAttribute();
                $attrId = (int) $attr->getAttributeId();
                $code = (string) $productAttr->getAttributeCode();
                $label = (string) ($attr->getLabel() ?: $productAttr->getData('frontend_label') ?: $code);

                $configurableOptions[] = [
                    'id' => $code,
                    'attribute_id' => $attrId,
                    'attribute_code' => $code,
                    'label' => $label,
                    'position' => (int) $attr->getPosition(),
                    'values' => [],
                ];
            }

            $usedProducts = $typeInstance->getUsedProducts($product);
            if (!empty($usedProducts)) {
                $childIds = [];
                $childIdToSku = [];
                foreach ($usedProducts as $usedChild) {
                    $usedChildId = (int) $usedChild->getId();
                    $usedChildSku = (string) $usedChild->getSku();
                    if ($usedChildId > 0) {
                        $childIds[] = $usedChildId;
                        if ($usedChildSku !== '') {
                            $childIdToSku[$usedChildId] = $usedChildSku;
                        }
                    }
                }
                $this->pricingResolver->prefetchRulePrices($childIds, $websiteId);
                if ($childIdToSku !== []) {
                    $this->stockResolver->prefetchStockForSkus(array_values($childIdToSku), $websiteId, $childIdToSku);
                }
            }

            $variants = [];
            $hasSalableStock = false;
            $totalSalableQty = 0.0;
            $minPrice = 0.0;
            $maxPrice = 0.0;
            $optionValuesMap = [];
            $mediaBaseUrl = $this->attributeHelper->getMediaBaseUrl();

            foreach ($usedProducts as $child) {
                /** @var Product $child */
                $childSku = (string) $child->getSku();
                $childId = (int) $child->getId();
                [$childInStock, $childQty] = $this->stockResolver->resolveStock($childSku, $childId, $websiteId);

                if ($childInStock && $childQty > 0) {
                    $hasSalableStock = true;
                    $totalSalableQty += $childQty;
                }

                $childPrice = (float) ($child->getPrice() ?: $product->getPrice());
                $childSpecial = $child->getData('special_price') !== null
                    ? (float) $child->getData('special_price')
                    : null;
                $childEffective = ($childSpecial !== null && $childSpecial < $childPrice)
                    ? $childSpecial
                    : $childPrice;

                if ($childEffective > 0) {
                    if ($minPrice <= 0 || $childEffective < $minPrice) {
                        $minPrice = $childEffective;
                    }
                    if ($childEffective > $maxPrice) {
                        $maxPrice = $childEffective;
                    }
                }

                $childResolved = $this->pricingResolver->resolveCustomerGroupPrices(
                    $child,
                    $childEffective,
                    $childId,
                    $websiteId
                );
                $childGroupPrices = $childResolved['map'];

                $attributesMap = [];
                $attributeLabels = [];
                $selectedOptions = [];

                foreach ($configurableOptions as $opt) {
                    $optCode = $opt['attribute_code'];
                    $optAttrId = $opt['attribute_id'];
                    $rawVal = (int) $child->getData($optCode);
                    if ($rawVal > 0) {
                        $attributesMap[$optCode] = $rawVal;
                        $lbl = (string) ($this->attributeHelper->getAttributeText($child, $optCode) ?: '');
                        $attributeLabels[$optCode] = $lbl;
                        $selectedOptions[] = base64_encode("configurable/{$optAttrId}/{$rawVal}");

                        if (!isset($optionValuesMap[$optCode][$rawVal])) {
                            $optionValuesMap[$optCode][$rawVal] = [
                                'value_index' => $rawVal,
                                'label' => $lbl,
                                'swatch_value' => $this->attributeHelper->resolveSwatchValue($rawVal, $lbl, $optCode),
                                'uid' => base64_encode("configurable/{$optAttrId}/{$rawVal}"),
                            ];
                        }
                    }
                }

                $childImage = $child->getImage();
                $childImgUrl = ($childImage && $childImage !== 'no_selection')
                    ? $mediaBaseUrl . 'catalog/product' . $childImage
                    : $parentImageUrl;

                $childGallery = [];
                $childMediaEntries = $child->getMediaGalleryEntries();
                if (!empty($childMediaEntries)) {
                    foreach ($childMediaEntries as $entry) {
                        if ($entry->getFile()) {
                            $childGallery[] = $mediaBaseUrl . 'catalog/product' . $entry->getFile();
                        }
                    }
                }
                if (empty($childGallery) && !empty($childImgUrl)) {
                    $childGallery[] = $childImgUrl;
                }

                $variants[] = [
                    'id' => (string) $childId,
                    'sku' => $childSku,
                    'name' => (string) $child->getName(),
                    'price' => $childPrice,
                    'special_price' => $childSpecial,
                    'group_prices' => $childResolved['list'],
                    'price_group_0' => $childGroupPrices[0] ?? $childEffective,
                    'price_group_2' => $childGroupPrices[2] ?? $childEffective,
                    'is_in_stock' => $childInStock,
                    'salable_qty' => (float) $childQty,
                    'image_url' => $childImgUrl,
                    'images' => $childGallery,
                    'attributes' => $attributesMap,
                    'attribute_labels' => $attributeLabels,
                    'selected_options' => $selectedOptions,
                ];
            }

            foreach ($configurableOptions as &$opt) {
                $code = $opt['attribute_code'];
                if (isset($optionValuesMap[$code])) {
                    $opt['values'] = array_values($optionValuesMap[$code]);
                }
            }
            unset($opt);

            return [
                'configurable_options' => $configurableOptions,
                'variants' => $variants,
                'is_in_stock' => $hasSalableStock,
                'salable_qty' => $totalSalableQty,
                'min_price' => $minPrice,
                'max_price' => $maxPrice > 0 ? $maxPrice : $minPrice,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('[MageCopilot_EdgeSync] Error resolving configurable data: ' . $e->getMessage());
            return null;
        }
    }
}
