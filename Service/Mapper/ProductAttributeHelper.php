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
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves EAV attribute text/scalars, swatches, media base URLs, and store scoping.
 */
class ProductAttributeHelper
{
    /** @var string|null */
    private ?string $mediaBaseUrl = null;

    /** @var array<int, string> */
    private array $swatchCache = [];

    /** @var array<string, string> */
    private array $productNameCache = [];

    /** @var array<string, int> */
    private array $attributeIdCache = [];

    /**
     * @param StoreManagerInterface   $storeManager
     * @param LoggerInterface         $logger
     * @param ResourceConnection|null $resourceConnection
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
        private readonly ?ResourceConnection $resourceConnection = null
    ) {
    }

    /**
     * Clear per-batch attribute caches.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->productNameCache = [];
    }

    /**
     * Clear runtime caches across store/emulation boundaries.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->resetBatchCaches();
        $this->swatchCache = [];
        $this->mediaBaseUrl = null;
    }

    /**
     * Resolve the active store ID from StoreManager with safe fallback to store ID 1.
     *
     * @return int
     */
    public function resolveCurrentStoreId(): int
    {
        try {
            $storeId = (int) $this->storeManager->getStore()->getId();
            if ($storeId > 0) {
                return $storeId;
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Falling back to store ID 1: ' . $e->getMessage()
            );
        }

        return 1;
    }

    /**
     * Build ordered list of global (0) + active store ID for EAV/review/swatch fallback queries.
     *
     * @return array
     * @phpstan-return list<int>
     */
    public function resolveScopedStoreIds(): array
    {
        return array_values(array_unique([0, $this->resolveCurrentStoreId()]));
    }

    /**
     * Resolve and cache media base URL for the active store.
     *
     * @return string
     */
    public function getMediaBaseUrl(): string
    {
        if ($this->mediaBaseUrl !== null) {
            return $this->mediaBaseUrl;
        }

        try {
            $store = $this->storeManager->getStore();
            $this->mediaBaseUrl = ($store instanceof Store)
                ? $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA)
                : '/media/';
        } catch (\Throwable) {
            $this->mediaBaseUrl = '/media/';
        }

        return $this->mediaBaseUrl;
    }

    /**
     * Read scalar attribute label or raw data fallback from a loaded Product.
     *
     * @param  Product $product
     * @param  string  $attributeCode
     * @return string|null
     */
    public function getAttributeText(Product $product, string $attributeCode): ?string
    {
        try {
            $val = $product->getAttributeText($attributeCode);
            if (is_array($val)) {
                return implode(', ', $val);
            }
            if ($val !== false && $val !== null && $val !== '') {
                return (string) $val;
            }
            $raw = $product->getData($attributeCode);
            return ($raw !== null && $raw !== '') ? (string) $raw : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolve hex color or label swatch value for a configurable option.
     *
     * @param  int    $optionId
     * @param  string $label
     * @param  string $attributeCode
     * @return string
     */
    public function resolveSwatchValue(int $optionId, string $label, string $attributeCode): string
    {
        if ($attributeCode !== 'color') {
            return $label;
        }

        if (isset($this->swatchCache[$optionId])) {
            return $this->swatchCache[$optionId];
        }

        if ($this->resourceConnection !== null && $optionId > 0) {
            try {
                $conn = $this->resourceConnection->getConnection();
                $tableName = $this->resourceConnection->getTableName('eav_attribute_option_swatch');
                $select = $conn->select()
                    ->from($tableName, ['value', 'type'])
                    ->where('option_id = ?', $optionId)
                    ->where('store_id IN (?)', $this->resolveScopedStoreIds())
                    ->order('store_id DESC')
                    ->limit(1);
                $row = $conn->fetchRow($select);
                if (is_array($row) && !empty($row['value'])) {
                    $swatchVal = (string) $row['value'];
                    if (str_starts_with($swatchVal, '#')) {
                        return $this->swatchCache[$optionId] = $swatchVal;
                    }
                    if ((int) ($row['type'] ?? 0) === 1 && preg_match('/^[a-f0-9]{3,6}$/i', $swatchVal)) {
                        return $this->swatchCache[$optionId] = '#' . $swatchVal;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->debug('[MageCopilot_EdgeSync] Swatch query fallback: ' . $e->getMessage());
            }
        }

        $colorMap = [
            'black' => '#111827',
            'white' => '#f8fafc',
            'navy' => '#1e3a8a',
            'blue' => '#2563eb',
            'olive' => '#365314',
            'green' => '#15803d',
            'red' => '#dc2626',
            'crimson' => '#991b1b',
            'grey' => '#64748b',
            'gray' => '#64748b',
            'amber' => '#d97706',
            'yellow' => '#eab308',
            'purple' => '#7c3aed',
            'orange' => '#ea580c',
        ];

        $cleanLabel = strtolower(trim($label));
        foreach ($colorMap as $k => $hex) {
            if (str_contains($cleanLabel, $k)) {
                return $this->swatchCache[$optionId] = $hex;
            }
        }

        return $this->swatchCache[$optionId] = '#4b5563';
    }

    /**
     * Resolve child product name dynamically from catalog EAV tables with SKU fallback.
     *
     * @param  int    $productId
     * @param  string $sku
     * @return string
     */
    public function resolveProductName(int $productId, string $sku): string
    {
        if (isset($this->productNameCache[$sku])) {
            return $this->productNameCache[$sku];
        }

        $name = $this->getProductVarcharAttribute($productId, 'name');
        if ($name !== null && trim($name) !== '') {
            return $this->productNameCache[$sku] = trim($name);
        }

        return $this->productNameCache[$sku] = $sku;
    }

    /**
     * Resolve product image URL from catalog EAV tables.
     *
     * @param  int    $productId
     * @param  string $fallbackUrl
     * @return string
     */
    public function resolveProductImage(int $productId, string $fallbackUrl = ''): string
    {
        $imageFile = $this->getProductVarcharAttribute($productId, 'image');
        if ($imageFile !== null && $imageFile !== 'no_selection') {
            return $this->getMediaBaseUrl() . 'catalog/product' . $imageFile;
        }
        return $fallbackUrl;
    }

    /**
     * Fetch numeric product attribute value from catalog_product_entity_decimal.
     *
     * @param  int    $productId
     * @param  string $attributeCode
     * @return float|null
     */
    public function getProductDecimalAttribute(int $productId, string $attributeCode): ?float
    {
        $val = $this->fetchScopedEavValue($productId, $attributeCode, 'decimal', 'catalog_product_entity_decimal');
        return is_numeric($val) ? (float) $val : null;
    }

    /**
     * Fetch varchar product attribute value from catalog_product_entity_varchar.
     *
     * @param  int    $productId
     * @param  string $attributeCode
     * @return string|null
     */
    private function getProductVarcharAttribute(int $productId, string $attributeCode): ?string
    {
        $val = $this->fetchScopedEavValue($productId, $attributeCode, 'varchar', 'catalog_product_entity_varchar');
        return (is_string($val) && $val !== '' && $val !== 'no_selection') ? $val : null;
    }

    /**
     * Look up EAV attribute ID and fetch store-scoped attribute value.
     *
     * @param int    $productId
     * @param string $attributeCode
     * @param string $backendType
     * @param string $eavTable
     * @return mixed
     */
    private function fetchScopedEavValue(
        int $productId,
        string $attributeCode,
        string $backendType,
        string $eavTable
    ): mixed {
        $key = "{$attributeCode}_{$backendType}";
        if (!isset($this->attributeIdCache[$key]) && $this->resourceConnection !== null) {
            try {
                $conn = $this->resourceConnection->getConnection();
                $select = $conn->select()
                    ->from($this->resourceConnection->getTableName('eav_attribute'), ['attribute_id'])
                    ->where('attribute_code = ?', $attributeCode)
                    ->where('backend_type = ?', $backendType)
                    ->where('entity_type_id = ?', 4)
                    ->limit(1);
                $attrId = $conn->fetchOne($select);
                if (is_numeric($attrId) && (int) $attrId > 0) {
                    $this->attributeIdCache[$key] = (int) $attrId;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        $attrId = $this->attributeIdCache[$key] ?? null;
        if (!$attrId || $this->resourceConnection === null) {
            return null;
        }

        try {
            $conn = $this->resourceConnection->getConnection();
            $select = $conn->select()
                ->from($this->resourceConnection->getTableName($eavTable), ['value'])
                ->where('entity_id = ?', $productId)
                ->where('attribute_id = ?', $attrId)
                ->where('store_id IN (?)', $this->resolveScopedStoreIds())
                ->order('store_id DESC')
                ->limit(1);
            return $conn->fetchOne($select);
        } catch (\Throwable) {
            return null;
        }
    }
}
