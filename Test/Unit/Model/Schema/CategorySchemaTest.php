<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Schema;

use MageCopilot\EdgeSync\Model\Schema\CategorySchema;
use PHPUnit\Framework\TestCase;

class CategorySchemaTest extends TestCase
{
    public function testGetSchemaReturnsExpectedLightweightCategoryFields(): void
    {
        $schema = new CategorySchema();
        $result = $schema->getSchema('categories');

        $this->assertSame('categories', $result['name']);
        $this->assertSame('product_count', $result['default_sorting_field']);
        $this->assertIsArray($result['fields']);

        $fieldsByName = array_column($result['fields'], null, 'name');
        foreach ([
            'id',
            'name',
            'url_path',
            'parent_id',
            'level',
            'product_count',
            'store_id',
            'store_ids',
            'is_active',
            'is_in_stock',
            'allowed_customer_groups',
            'path_names',
        ] as $required) {
            $this->assertArrayHasKey($required, $fieldsByName);
        }

        $this->assertSame('int32', $fieldsByName['store_id']['type']);
        $this->assertTrue($fieldsByName['store_id']['facet']);
        $this->assertSame('int32[]', $fieldsByName['store_ids']['type']);
        $this->assertTrue($fieldsByName['store_ids']['facet']);
        $this->assertSame('bool', $fieldsByName['is_active']['type']);
        $this->assertTrue($fieldsByName['is_active']['facet']);
        $this->assertSame('bool', $fieldsByName['is_in_stock']['type']);
        $this->assertTrue($fieldsByName['is_in_stock']['facet']);
        $this->assertSame('int32[]', $fieldsByName['allowed_customer_groups']['type']);
        $this->assertTrue($fieldsByName['allowed_customer_groups']['optional']);
        $this->assertSame('string[]', $fieldsByName['path_names']['type']);
    }
}
