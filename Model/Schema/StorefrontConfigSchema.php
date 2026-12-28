<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model\Schema;

/**
 * Typesense collection schema definition for storefront brand overrides.
 */
class StorefrontConfigSchema
{
    public const COLLECTION_NAME = 'storefront_config';

    /**
     * Get Typesense schema definition for remote storefront brand configuration.
     *
     * @param string $collectionName
     * @return array<string, mixed>
     */
    public function getSchema(string $collectionName = self::COLLECTION_NAME): array
    {
        return [
            'name' => $collectionName,
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'store_code', 'type' => 'string', 'facet' => true],
                ['name' => 'preset', 'type' => 'string', 'facet' => true],
                ['name' => 'brand_json', 'type' => 'string'],
                ['name' => 'updated_at_ms', 'type' => 'int64'],
            ],
            'default_sorting_field' => 'updated_at_ms',
        ];
    }
}
