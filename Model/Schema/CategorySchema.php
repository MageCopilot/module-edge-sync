<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model\Schema;

/**
 * Typesense collection schema definition for lightweight category command-palette search.
 */
class CategorySchema
{
    /**
     * Get Typesense collection schema definition for categories.
     *
     * @param string $collectionName
     * @return array<string, mixed>
     */
    public function getSchema(string $collectionName = 'categories'): array
    {
        return [
            'name' => $collectionName,
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'category_id', 'type' => 'int32', 'optional' => true, 'facet' => true],
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'url_path', 'type' => 'string'],
                ['name' => 'parent_id', 'type' => 'int32', 'facet' => true],
                ['name' => 'level', 'type' => 'int32', 'facet' => true],
                ['name' => 'product_count', 'type' => 'int32'],
                ['name' => 'store_id', 'type' => 'int32', 'facet' => true],
                ['name' => 'store_ids', 'type' => 'int32[]', 'facet' => true],
                ['name' => 'is_active', 'type' => 'bool', 'facet' => true],
                ['name' => 'is_in_stock', 'type' => 'bool', 'facet' => true],
                ['name' => 'allowed_customer_groups', 'type' => 'int32[]', 'optional' => true, 'facet' => true],
                ['name' => 'path_names', 'type' => 'string[]'],
            ],
            'default_sorting_field' => 'product_count',
        ];
    }
}
