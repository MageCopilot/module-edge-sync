<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\DynamicAttributeResolver;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DynamicAttributeResolverTest extends TestCase
{
    public function testResolveAttributesDiscoversTypesExcludesReservedAndCachesUntilReset(): void
    {
        $selectStub = $this->createStub(Select::class);
        $selectStub->method('from')->willReturnSelf();
        $selectStub->method('join')->willReturnSelf();
        $selectStub->method('joinLeft')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();

        $firstPassRows = [
            [
                'attribute_id' => 10,
                'attribute_code' => 'status',
                'frontend_input' => 'select',
                'frontend_label' => 'Status',
                'store_label' => null,
                'is_filterable' => 1,
                'is_searchable' => 0,
                'search_weight' => 1,
            ],
            [
                'attribute_id' => 11,
                'attribute_code' => 'price',
                'frontend_input' => 'price',
                'frontend_label' => 'Price',
                'store_label' => null,
                'is_filterable' => 1,
                'is_searchable' => 0,
                'search_weight' => 1,
            ],
            [
                'attribute_id' => 12,
                'attribute_code' => 'entity_id',
                'frontend_input' => 'text',
                'frontend_label' => 'ID',
                'store_label' => null,
                'is_filterable' => 0,
                'is_searchable' => 1,
                'search_weight' => 1,
            ],
            [
                'attribute_id' => 21,
                'attribute_code' => 'material',
                'frontend_input' => 'multiselect',
                'frontend_label' => 'Material',
                'store_label' => 'Material (EN)',
                'is_filterable' => 1,
                'is_searchable' => 1,
                'search_weight' => 4,
            ],
            [
                'attribute_id' => 22,
                'attribute_code' => 'fit_type',
                'frontend_input' => 'select',
                'frontend_label' => 'Fit Type',
                'store_label' => '',
                'is_filterable' => 2,
                'is_searchable' => 0,
                'search_weight' => 2,
            ],
            [
                'attribute_id' => 23,
                'attribute_code' => 'is_organic',
                'frontend_input' => 'boolean',
                'frontend_label' => 'Organic',
                'store_label' => 'Organic Certified',
                'is_filterable' => 1,
                'is_searchable' => 0,
                'search_weight' => 1,
            ],
            [
                'attribute_id' => 24,
                'attribute_code' => 'voltage',
                'frontend_input' => 'decimal',
                'frontend_label' => 'Voltage',
                'store_label' => null,
                'is_filterable' => 1,
                'is_searchable' => 0,
                'search_weight' => 1,
            ],
            [
                'attribute_id' => 25,
                'attribute_code' => 'spec_summary',
                'frontend_input' => 'text',
                'frontend_label' => 'Spec Summary',
                'store_label' => null,
                'is_filterable' => 0,
                'is_searchable' => 1,
                'search_weight' => 3,
            ],
        ];

        $secondPassRows = [
            [
                'attribute_id' => 21,
                'attribute_code' => 'material',
                'frontend_input' => 'multiselect',
                'frontend_label' => 'Material',
                'store_label' => 'Material Reloaded',
                'is_filterable' => 1,
                'is_searchable' => 1,
                'search_weight' => 6,
            ],
        ];

        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->method('isTableExists')->willReturn(true);
        $connectionMock->method('quoteInto')->willReturnArgument(0);
        $connectionMock->expects($this->exactly(2))
            ->method('fetchAll')
            ->willReturnOnConsecutiveCalls($firstPassRows, $secondPassRows);

        $resourceStub = $this->createStub(ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getId')->willReturn(2);
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);

        $configStub = $this->createStub(Config::class);
        $configStub->method('isAutoDiscoverAttributesEnabled')->willReturn(true);
        $configStub->method('getExtraFacetAttributes')->willReturn(['voltage']);
        $configStub->method('getExcludedAttributes')->willReturn(Config::DEFAULT_EXCLUDED_ATTRIBUTES);

        $resolver = new DynamicAttributeResolver(
            $resourceStub,
            $storeManagerStub,
            $configStub,
            $this->createStub(LoggerInterface::class)
        );

        $resolved = $resolver->resolveAttributes();
        // Second call must hit cache (fetchAll stays 2 total including post-reset call)
        $resolvedCached = $resolver->resolveAttributes();
        $this->assertSame($resolved, $resolvedCached);

        $byCode = array_column($resolved, null, 'attribute_code');
        $this->assertArrayNotHasKey('status', $byCode);
        $this->assertArrayNotHasKey('price', $byCode);
        $this->assertArrayNotHasKey('entity_id', $byCode);

        $this->assertSame('attr_material', $byCode['material']['field_name']);
        $this->assertSame('string[]', $byCode['material']['typesense_type']);
        $this->assertSame('Material (EN)', $byCode['material']['store_label']);
        $this->assertSame(4, $byCode['material']['search_weight']);

        $this->assertSame('string[]', $byCode['fit_type']['typesense_type']);
        $this->assertSame('Fit Type', $byCode['fit_type']['store_label']);

        $this->assertSame('bool', $byCode['is_organic']['typesense_type']);
        $this->assertSame('float', $byCode['voltage']['typesense_type']);
        $this->assertSame('string', $byCode['spec_summary']['typesense_type']);

        $schemaFields = array_column($resolver->getAttributeSchemaFields(), null, 'name');
        $this->assertSame('string[]', $schemaFields['attr_material']['type']);
        $this->assertTrue($schemaFields['attr_material']['facet']);
        $this->assertSame('bool', $schemaFields['attr_is_organic']['type']);
        $this->assertFalse($schemaFields['attr_spec_summary']['facet']);

        $metadata = array_column($resolver->getFacetMetadata(), null, 'code');
        $this->assertSame('attr_material', $metadata['material']['field']);
        $this->assertSame(4, $metadata['material']['search_weight']);

        $resolver->resetRuntimeCache();
        $afterReset = $resolver->resolveAttributes();
        $this->assertCount(1, $afterReset);
        $this->assertSame('Material Reloaded', $afterReset[0]['store_label']);
        $this->assertSame(6, $afterReset[0]['search_weight']);
    }

    public function testResolveAttributesReturnsEmptyWhenAutoDiscoverDisabledAndNoExtras(): void
    {
        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->expects($this->never())->method('fetchAll');

        $resourceStub = $this->createStub(ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);

        $configStub = $this->createStub(Config::class);
        $configStub->method('isAutoDiscoverAttributesEnabled')->willReturn(false);
        $configStub->method('getExtraFacetAttributes')->willReturn([]);

        $resolver = new DynamicAttributeResolver($resourceStub, null, $configStub);
        $this->assertSame([], $resolver->resolveAttributes(1));
    }
}
