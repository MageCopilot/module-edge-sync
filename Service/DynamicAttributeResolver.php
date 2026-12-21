<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Discovers and caches catalog EAV attributes (filterable, searchable, extra facets) per store view.
 */
class DynamicAttributeResolver
{
    private const CATALOG_PRODUCT_ENTITY_TYPE_ID = 4;

    private const DEDICATED_TOP_LEVEL_CODES = [
        'color',
        'size',
        'brand',
    ];

    private const INTERNAL_RESERVED_CODES = [
        'entity_id',
        'attribute_set_id',
        'type_id',
        'category_ids',
        'quantity_and_stock_status',
    ];

    /**
     * Per-store cache of discovered attribute metadata.
     *
     * @var array<int, list<array{
     *   attribute_code: string,
     *   field_name: string,
     *   frontend_input: string,
     *   typesense_type: string,
     *   is_filterable: int,
     *   is_searchable: bool,
     *   search_weight: int,
     *   store_label: string
     * }>>
     */
    private array $attributesByStoreCache = [];

    /**
     * @param ResourceConnection|null $resourceConnection
     * @param StoreManagerInterface|null $storeManager
     * @param Config|null $config
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        private ?ResourceConnection $resourceConnection = null,
        private ?StoreManagerInterface $storeManager = null,
        private ?Config $config = null,
        private ?LoggerInterface $logger = null
    ) {
    }

    /**
     * Resolve dynamic EAV attributes eligible for indexing in the target store view.
     *
     * @param int|null $storeId
     * @return list<array{
     *   attribute_code: string,
     *   field_name: string,
     *   frontend_input: string,
     *   typesense_type: string,
     *   is_filterable: int,
     *   is_searchable: bool,
     *   search_weight: int,
     *   store_label: string
     * }>
     */
    public function resolveAttributes(?int $storeId = null): array
    {
        $resolvedStoreId = $storeId ?? $this->resolveCurrentStoreId();
        if (isset($this->attributesByStoreCache[$resolvedStoreId])) {
            return $this->attributesByStoreCache[$resolvedStoreId];
        }

        if ($this->resourceConnection === null) {
            return $this->attributesByStoreCache[$resolvedStoreId] = [];
        }

        $autoDiscover = $this->config === null || $this->config->isAutoDiscoverAttributesEnabled($resolvedStoreId);
        $extraCodes = $this->config !== null ? $this->config->getExtraFacetAttributes($resolvedStoreId) : [];

        if (!$autoDiscover && $extraCodes === []) {
            return $this->attributesByStoreCache[$resolvedStoreId] = [];
        }

        $excludedCodes = $this->resolveExcludedCodes($resolvedStoreId);

        try {
            $connection = $this->resourceConnection->getConnection();
            $eavAttrTable = $this->resourceConnection->getTableName('eav_attribute');
            $catalogEavTable = $this->resourceConnection->getTableName('catalog_eav_attribute');

            if (!$connection->isTableExists($eavAttrTable) || !$connection->isTableExists($catalogEavTable)) {
                return $this->attributesByStoreCache[$resolvedStoreId] = [];
            }

            $select = $connection->select()
                ->from(
                    ['ea' => $eavAttrTable],
                    ['attribute_id', 'attribute_code', 'frontend_input', 'frontend_label']
                )
                ->join(
                    ['cea' => $catalogEavTable],
                    'ea.attribute_id = cea.attribute_id',
                    ['is_filterable', 'is_searchable', 'search_weight']
                )
                ->where('ea.entity_type_id = ?', self::CATALOG_PRODUCT_ENTITY_TYPE_ID);

            $labelTable = $this->resourceConnection->getTableName('eav_attribute_label');
            if ($connection->isTableExists($labelTable)) {
                $select->joinLeft(
                    ['eal' => $labelTable],
                    $connection->quoteInto(
                        'ea.attribute_id = eal.attribute_id AND eal.store_id = ?',
                        $resolvedStoreId
                    ),
                    ['store_label' => 'value']
                );
            }

            if ($autoDiscover && $extraCodes !== []) {
                $extraCondition = $connection->quoteInto('ea.attribute_code IN (?)', $extraCodes);
                $select->where('(cea.is_filterable IN (1, 2) OR cea.is_searchable = 1 OR ' . $extraCondition . ')');
            } elseif ($autoDiscover) {
                $select->where('(cea.is_filterable IN (1, 2) OR cea.is_searchable = 1)');
            } else {
                $select->where('ea.attribute_code IN (?)', $extraCodes);
            }

            $select->order('ea.attribute_code ASC');

            $rows = $connection->fetchAll($select);
            $attributes = [];
            $seenCodes = [];

            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['attribute_code'])) {
                    continue;
                }

                $code = strtolower(trim((string) $row['attribute_code']));
                if (!$this->isEligibleAttributeCode($code, $excludedCodes, $seenCodes)) {
                    continue;
                }

                $frontendInput = strtolower(trim((string) ($row['frontend_input'] ?? '')));
                $typesenseType = $this->mapTypesenseType($frontendInput);
                if ($typesenseType === null) {
                    continue;
                }

                $rawStoreLabel = isset($row['store_label']) ? trim((string) $row['store_label']) : '';
                $rawFrontendLabel = isset($row['frontend_label']) ? trim((string) $row['frontend_label']) : '';
                $storeLabel = $rawStoreLabel !== ''
                    ? $rawStoreLabel
                    : ($rawFrontendLabel !== '' ? $rawFrontendLabel : ucwords(str_replace('_', ' ', $code)));

                $seenCodes[$code] = true;
                $attributes[] = [
                    'attribute_code' => $code,
                    'field_name' => 'attr_' . $code,
                    'frontend_input' => $frontendInput,
                    'typesense_type' => $typesenseType,
                    'is_filterable' => (int) ($row['is_filterable'] ?? 0),
                    'is_searchable' => (bool) ($row['is_searchable'] ?? false),
                    'search_weight' => max(1, (int) ($row['search_weight'] ?? 1)),
                    'store_label' => $storeLabel,
                ];
            }

            return $this->attributesByStoreCache[$resolvedStoreId] = $attributes;
        } catch (\Throwable $e) {
            $this->logger?->warning(
                '[MageCopilot_EdgeSync] Failed resolving dynamic EAV attributes: ' . $e->getMessage()
            );
            return $this->attributesByStoreCache[$resolvedStoreId] = [];
        }
    }

    /**
     * Build typed Typesense schema field definitions for resolved dynamic EAV attributes.
     *
     * @param int|null $storeId
     * @return list<array{name: string, type: string, facet: bool, optional: bool}>
     */
    public function getAttributeSchemaFields(?int $storeId = null): array
    {
        $resolvedStoreId = $storeId ?? $this->resolveCurrentStoreId();
        $extraCodes = $this->config !== null ? $this->config->getExtraFacetAttributes($resolvedStoreId) : [];
        $fields = [];

        foreach ($this->resolveAttributes($resolvedStoreId) as $attr) {
            if (in_array($attr['attribute_code'], self::DEDICATED_TOP_LEVEL_CODES, true)) {
                continue;
            }

            $isFacetable = $attr['is_filterable'] > 0
                || in_array($attr['attribute_code'], $extraCodes, true)
                || $attr['typesense_type'] !== 'string';

            $fields[] = [
                'name' => $attr['field_name'],
                'type' => $attr['typesense_type'],
                'facet' => $isFacetable,
                'optional' => true,
            ];
        }

        return $fields;
    }

    /**
     * Return translated facet labels and search weights for storefront/SearchIsland consumption.
     *
     * @param int|null $storeId
     * @return list<array{
     *   field: string,
     *   code: string,
     *   label: string,
     *   type: string,
     *   is_filterable: int,
     *   is_searchable: bool,
     *   search_weight: int
     * }>
     */
    public function getFacetMetadata(?int $storeId = null): array
    {
        $metadata = [];
        foreach ($this->resolveAttributes($storeId) as $attr) {
            $field = in_array($attr['attribute_code'], self::DEDICATED_TOP_LEVEL_CODES, true)
                ? $attr['attribute_code']
                : $attr['field_name'];

            $metadata[] = [
                'field' => $field,
                'code' => $attr['attribute_code'],
                'label' => $attr['store_label'],
                'type' => $attr['typesense_type'],
                'is_filterable' => $attr['is_filterable'],
                'is_searchable' => $attr['is_searchable'],
                'search_weight' => $attr['search_weight'],
            ];
        }

        return $metadata;
    }

    /**
     * Clear per-store cached attribute metadata.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->attributesByStoreCache = [];
    }

    /**
     * Map Magento frontend_input type to a native Typesense field type.
     *
     * @param string $frontendInput
     * @return string|null
     */
    private function mapTypesenseType(string $frontendInput): ?string
    {
        return match ($frontendInput) {
            'select', 'multiselect', 'swatch_visual', 'swatch_text' => 'string[]',
            'boolean' => 'bool',
            'price', 'decimal' => 'float',
            'text', 'textarea', 'date' => 'string',
            default => null,
        };
    }

    /**
     * Resolve active store ID with safe fallback to store ID 1.
     *
     * @return int
     */
    private function resolveCurrentStoreId(): int
    {
        if ($this->storeManager === null) {
            return 1;
        }

        try {
            $storeId = (int) $this->storeManager->getStore()->getId();
            if ($storeId > 0) {
                return $storeId;
            }
        } catch (\Throwable $e) {
            $this->logger?->debug(
                '[MageCopilot_EdgeSync] Falling back to store ID 1 in DynamicAttributeResolver: ' . $e->getMessage()
            );
        }

        return 1;
    }

    /**
     * Resolve merged list of configured excluded codes and internal reserved codes.
     *
     * @param int $storeId
     * @return list<string>
     */
    private function resolveExcludedCodes(int $storeId): array
    {
        $configured = $this->config !== null
            ? $this->config->getExcludedAttributes($storeId)
            : Config::DEFAULT_EXCLUDED_ATTRIBUTES;

        return array_values(array_unique(array_merge($configured, self::INTERNAL_RESERVED_CODES)));
    }

    /**
     * Check whether an attribute code is valid, unique, and not excluded.
     *
     * @param string $code
     * @param array $excludedCodes
     * @param array $seenCodes
     * @phpstan-param list<string> $excludedCodes
     * @phpstan-param array<string, bool> $seenCodes
     * @return bool
     */
    private function isEligibleAttributeCode(string $code, array $excludedCodes, array $seenCodes): bool
    {
        return $code !== ''
            && preg_match('/^[a-z][a-z0-9_]*$/', $code) === 1
            && !isset($seenCodes[$code])
            && !in_array($code, $excludedCodes, true);
    }
}
