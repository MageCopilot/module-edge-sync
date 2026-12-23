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
 * Resolves Bundle options/selections and Grouped child items, stock availability, and min/max price bounds.
 */
class CompositeBundleGroupedResolver
{
    /**
     * @param ProductStockResolver    $stockResolver
     * @param ProductAttributeHelper  $attributeHelper
     * @param LoggerInterface         $logger
     * @param ResourceConnection|null $resourceConnection
     */
    public function __construct(
        private readonly ProductStockResolver $stockResolver,
        private readonly ProductAttributeHelper $attributeHelper,
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resourceConnection = null
    ) {
    }

    /**
     * Resolve bundle options, selections, stock availability, and min/max price bounds.
     *
     * @param Product $product
     * @param int     $websiteId
     * @param string  $parentImageUrl
     * @return array|null
     * @phpstan-return array<string, mixed>|null
     */
    public function resolveBundle(Product $product, int $websiteId = 1, string $parentImageUrl = ''): ?array
    {
        if ($this->resourceConnection === null) {
            return null;
        }

        try {
            $conn = $this->resourceConnection->getConnection();
            $parentId = (int) $product->getId();

            $optionTable = $this->resourceConnection->getTableName('catalog_product_bundle_option');
            $optionValTable = $this->resourceConnection->getTableName('catalog_product_bundle_option_value');
            $selectionTable = $this->resourceConnection->getTableName('catalog_product_bundle_selection');
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');

            $select = $conn->select()
                ->from(['o' => $optionTable], ['option_id', 'type', 'required', 'position'])
                ->join(['ov' => $optionValTable], 'o.option_id = ov.option_id AND ov.store_id = 0', ['title'])
                ->join(
                    ['s' => $selectionTable],
                    'o.option_id = s.option_id',
                    [
                        'selection_id',
                        'product_id',
                        'is_default',
                        'selection_price_value',
                        'selection_qty',
                        'selection_can_change_qty',
                    ]
                )
                ->join(['p' => $entityTable], 's.product_id = p.entity_id', ['sku'])
                ->where('o.parent_id = ?', $parentId)
                ->order(['o.position ASC', 's.position ASC']);

            $rows = $conn->fetchAll($select);
            if (empty($rows)) {
                return null;
            }

            $bundleChildIdToSku = [];
            foreach ($rows as $row) {
                $cid = (int) ($row['product_id'] ?? 0);
                $csku = (string) ($row['sku'] ?? '');
                if ($cid > 0 && $csku !== '') {
                    $bundleChildIdToSku[$cid] = $csku;
                }
            }
            if ($bundleChildIdToSku !== []) {
                $this->stockResolver->prefetchStockForSkus(
                    array_values($bundleChildIdToSku),
                    $websiteId,
                    $bundleChildIdToSku
                );
            }

            $optionsMap = [];
            $requiredOptionsSalable = [];
            $optionMaxUnits = [];

            foreach ($rows as $r) {
                $optId = (int) $r['option_id'];
                $isRequired = (bool) $r['required'];

                if (!isset($optionsMap[$optId])) {
                    $optionsMap[$optId] = [
                        'option_id' => $optId,
                        'title' => (string) $r['title'],
                        'type' => (string) $r['type'],
                        'required' => $isRequired,
                        'position' => (int) $r['position'],
                        'selections' => [],
                    ];
                    if ($isRequired) {
                        $requiredOptionsSalable[$optId] = false;
                        $optionMaxUnits[$optId] = 0.0;
                    }
                }

                $childId = (int) $r['product_id'];
                $childSku = (string) $r['sku'];
                $childName = $this->attributeHelper->resolveProductName($childId, $childSku);
                $selectionQty = (float) ($r['selection_qty'] ?: 1.0);

                [$childInStock, $childQty] = $this->stockResolver->resolveStock($childSku, $childId, $websiteId);
                $isSelectionSalable = ($childInStock && $childQty >= $selectionQty);

                if ($isRequired && $isSelectionSalable) {
                    $requiredOptionsSalable[$optId] = true;
                    $unitsForSelection = floor($childQty / max(1.0, $selectionQty));
                    $optionMaxUnits[$optId] = max($optionMaxUnits[$optId], $unitsForSelection);
                }

                $optionsMap[$optId]['selections'][] = [
                    'selection_id' => (int) $r['selection_id'],
                    'product_id' => $childId,
                    'sku' => $childSku,
                    'name' => $childName,
                    'price' => (float) $r['selection_price_value'],
                    'qty' => $selectionQty,
                    'can_change_qty' => (bool) $r['selection_can_change_qty'],
                    'is_default' => (bool) $r['is_default'],
                    'is_in_stock' => $childInStock,
                    'salable_qty' => (float) $childQty,
                    'image_url' => $this->attributeHelper->resolveProductImage($childId, $parentImageUrl),
                ];
            }

            $bundleInStock = !in_array(false, $requiredOptionsSalable, true);
            $bundleSalableQty = 0.0;
            if ($bundleInStock) {
                $bundleSalableQty = !empty($optionMaxUnits) ? (float) min(array_values($optionMaxUnits)) : 100.0;
            }

            $basePrice = (float) $product->getPrice();
            $minPrice = $basePrice;
            $maxPrice = $basePrice;

            foreach ($optionsMap as $opt) {
                $prices = array_map(static fn(array $s): float => (float) $s['price'], $opt['selections']);
                $minSel = min($prices);
                $maxSel = max($prices);
                if ($opt['required']) {
                    $minPrice += $minSel;
                }
                $maxPrice += $maxSel;
            }

            return [
                'bundle_options' => array_values($optionsMap),
                'is_in_stock' => $bundleInStock,
                'salable_qty' => $bundleSalableQty,
                'min_price' => (float) round($minPrice, 2),
                'max_price' => (float) round($maxPrice, 2),
            ];
        } catch (\Throwable $e) {
            $this->logger->error('[MageCopilot_EdgeSync] Error resolving bundle data: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Resolve grouped product items, stock availability, and min/max price bounds.
     *
     * @param Product $product
     * @param int     $websiteId
     * @param string  $parentImageUrl
     * @return array|null
     * @phpstan-return array<string, mixed>|null
     */
    public function resolveGrouped(Product $product, int $websiteId = 1, string $parentImageUrl = ''): ?array
    {
        if ($this->resourceConnection === null) {
            return null;
        }

        try {
            $conn = $this->resourceConnection->getConnection();
            $parentId = (int) $product->getId();

            $linkTable = $this->resourceConnection->getTableName('catalog_product_link');
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');

            $select = $conn->select()
                ->from(['l' => $linkTable], ['link_id', 'linked_product_id'])
                ->join(['p' => $entityTable], 'l.linked_product_id = p.entity_id', ['sku'])
                ->where('l.product_id = ?', $parentId)
                ->where('l.link_type_id = ?', 3)
                ->order('l.link_id ASC');

            $rows = $conn->fetchAll($select);
            if (empty($rows)) {
                return null;
            }

            $groupedChildIdToSku = [];
            foreach ($rows as $row) {
                $cid = (int) ($row['linked_product_id'] ?? 0);
                $csku = (string) ($row['sku'] ?? '');
                if ($cid > 0 && $csku !== '') {
                    $groupedChildIdToSku[$cid] = $csku;
                }
            }
            if ($groupedChildIdToSku !== []) {
                $this->stockResolver->prefetchStockForSkus(
                    array_values($groupedChildIdToSku),
                    $websiteId,
                    $groupedChildIdToSku
                );
            }

            $groupedItems = [];
            $hasSalableStock = false;
            $totalSalableQty = 0.0;
            $minPrice = 0.0;
            $maxPrice = 0.0;

            foreach ($rows as $row) {
                $childId = (int) $row['linked_product_id'];
                $childSku = (string) $row['sku'];
                $childName = $this->attributeHelper->resolveProductName($childId, $childSku);

                [$childInStock, $childQty] = $this->stockResolver->resolveStock($childSku, $childId, $websiteId);
                if ($childInStock && $childQty > 0) {
                    $hasSalableStock = true;
                    $totalSalableQty += $childQty;
                }

                $childPrice = $this->attributeHelper->getProductDecimalAttribute($childId, 'price') ?? 0.0;
                $childSpecialPrice = $this->attributeHelper->getProductDecimalAttribute($childId, 'special_price');
                $effectiveChildPrice = (
                    $childSpecialPrice !== null
                    && $childSpecialPrice > 0
                    && $childSpecialPrice < $childPrice
                )
                    ? $childSpecialPrice
                    : $childPrice;

                if ($effectiveChildPrice > 0) {
                    if ($minPrice <= 0 || $effectiveChildPrice < $minPrice) {
                        $minPrice = $effectiveChildPrice;
                    }
                    if ($effectiveChildPrice > $maxPrice) {
                        $maxPrice = $effectiveChildPrice;
                    }
                }

                $groupedItems[] = [
                    'id' => (string) $childId,
                    'sku' => $childSku,
                    'name' => $childName,
                    'price' => (float) $childPrice,
                    'special_price' => $childSpecialPrice !== null ? (float) $childSpecialPrice : null,
                    'is_in_stock' => $childInStock,
                    'salable_qty' => (float) $childQty,
                    'image_url' => $this->attributeHelper->resolveProductImage($childId, $parentImageUrl),
                ];
            }

            return [
                'grouped_items' => $groupedItems,
                'is_in_stock' => $hasSalableStock,
                'salable_qty' => $totalSalableQty,
                'min_price' => $minPrice,
                'max_price' => $maxPrice > 0 ? $maxPrice : $minPrice,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('[MageCopilot_EdgeSync] Error resolving grouped data: ' . $e->getMessage());
            return null;
        }
    }
}
