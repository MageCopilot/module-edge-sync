<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Schema;

use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use MageCopilot\EdgeSync\Service\DynamicAttributeResolver;
use PHPUnit\Framework\TestCase;

class ProductSchemaTest extends TestCase
{
    private ProductSchema $schema;

    protected function setUp(): void
    {
        $this->schema = new ProductSchema();
    }

    public function testGetSchemaReturnsExpectedStructure(): void
    {
        $result = $this->schema->getSchema('custom_products');

        $this->assertSame('custom_products', $result['name']);
        $this->assertSame('created_at', $result['default_sorting_field']);
        $this->assertIsArray($result['fields']);

        $fieldNames = array_column($result['fields'], 'name');
        $this->assertContains('id', $fieldNames);
        $this->assertContains('sku', $fieldNames);
        $this->assertContains('name', $fieldNames);
        $this->assertContains('price', $fieldNames);
        $this->assertContains('price_group_0', $fieldNames);
        $this->assertContains('price_group_*', $fieldNames);
        $this->assertContains('updated_at_ms', $fieldNames);
        $this->assertNotContains('price_group_1', $fieldNames);
        $this->assertNotContains('price_group_2', $fieldNames);
        $this->assertNotContains('price_group_3', $fieldNames);
        $this->assertNotContains('group_prices', $fieldNames);
        $this->assertContains('is_in_stock', $fieldNames);
        $this->assertContains('salable_qty', $fieldNames);
        $this->assertContains('visibility', $fieldNames);
        $this->assertContains('category_ids', $fieldNames);
        $this->assertContains('category_slugs', $fieldNames);
        $this->assertContains('cat_pos_.*', $fieldNames);

        $fieldsByName = array_column($result['fields'], null, 'name');
        $this->assertSame('int32', $fieldsByName['visibility']['type']);
        $this->assertTrue($fieldsByName['visibility']['facet']);
        $this->assertSame('int32', $fieldsByName['cat_pos_.*']['type']);
        $this->assertTrue($fieldsByName['cat_pos_.*']['optional']);
        $this->assertArrayHasKey('attr_.*', $fieldsByName);
        $this->assertSame('auto', $fieldsByName['attr_.*']['type']);
        $this->assertTrue($fieldsByName['attr_.*']['facet']);
        $this->assertTrue($fieldsByName['attr_.*']['optional']);
    }

    public function testGetSchemaAppendsTypedDynamicAttributeFieldsWhenResolverInjected(): void
    {
        $resolverStub = $this->createStub(DynamicAttributeResolver::class);
        $resolverStub->method('getAttributeSchemaFields')->willReturn([
            ['name' => 'attr_material', 'type' => 'string[]', 'facet' => true, 'optional' => true],
            ['name' => 'attr_is_organic', 'type' => 'bool', 'facet' => true, 'optional' => true],
            // Collision with core field should be ignored safely
            ['name' => 'color', 'type' => 'string[]', 'facet' => true, 'optional' => true],
        ]);

        $schemaWithResolver = new ProductSchema($resolverStub);
        $result = $schemaWithResolver->getSchema('products');
        $fieldsByName = array_column($result['fields'], null, 'name');

        $this->assertArrayHasKey('attr_material', $fieldsByName);
        $this->assertSame('string[]', $fieldsByName['attr_material']['type']);
        $this->assertArrayHasKey('attr_is_organic', $fieldsByName);
        $this->assertSame('bool', $fieldsByName['attr_is_organic']['type']);
        $this->assertSame('string', $fieldsByName['color']['type']);
        $this->assertArrayHasKey('attr_.*', $fieldsByName);
        $this->assertSame('string', $fieldsByName['url_path']['type']);
        $this->assertTrue($fieldsByName['url_path']['optional']);
        $this->assertSame('int32', $fieldsByName['tax_class_id']['type']);
        $this->assertTrue($fieldsByName['tax_class_id']['optional']);
        $this->assertSame('float', $fieldsByName['price_incl_tax']['type']);
        $this->assertTrue($fieldsByName['price_incl_tax']['facet']);
        $this->assertSame('float', $fieldsByName['special_price_incl_tax']['type']);
        $this->assertTrue($fieldsByName['special_price_incl_tax']['facet']);
        $this->assertSame('int32[]', $fieldsByName['allowed_customer_groups']['type']);
        $this->assertTrue($fieldsByName['allowed_customer_groups']['optional']);
        $this->assertTrue($fieldsByName['allowed_customer_groups']['facet']);
    }
}
