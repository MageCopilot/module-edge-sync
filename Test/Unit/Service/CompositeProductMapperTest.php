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

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Service\ProductDataMapper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable as ConfigurableType;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable\Attribute as ConfigurableAttribute;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers configurable, bundle, and grouped product resolution through ProductDataMapper.
 */
class CompositeProductMapperTest extends TestCase
{
    public function testMapResolvesConfigurableOptionsVariantsAndSwatches(): void
    {
        $mapper = $this->createMapper();

        $eavColor = $this->createStub(AbstractAttribute::class);
        $eavColor->method('getAttributeCode')->willReturn('color');
        $eavColor->method('getData')->willReturn('Color');

        $configAttr = new class ($eavColor) extends ConfigurableAttribute {
            public function __construct(private readonly AbstractAttribute $attr)
            {
            }

            public function getProductAttribute(): AbstractAttribute
            {
                return $this->attr;
            }

            public function getAttributeId(): int
            {
                return 93;
            }

            public function getLabel(): string
            {
                return 'Color';
            }

            public function getPosition(): int
            {
                return 0;
            }
        };

        $child1 = $this->makeStubProduct(101, 'CONF-BLK', 'Hoodie Black', 'simple', 89.0, 75.0, ['color' => 55]);
        $child2 = $this->makeStubProduct(102, 'CONF-BLU', 'Hoodie Blue', 'simple', 99.0, null, ['color' => 56]);

        $typeInstance = $this->createStub(ConfigurableType::class);
        $typeInstance->method('getConfigurableAttributes')->willReturn([$configAttr]);
        $typeInstance->method('getUsedProducts')->willReturn([$child1, $child2]);

        $parent = $this->makeStubProduct(
            77,
            'CONF-PARENT',
            'Apex Hoodie',
            'configurable',
            0.0,
            null,
            [],
            $typeInstance
        );

        $doc = $mapper->map($parent);

        $this->assertSame('configurable', $doc['product_type']);
        $this->assertTrue($doc['is_in_stock']);
        $this->assertSame(16.0, $doc['salable_qty']);
        $this->assertSame(75.0, $doc['min_price']);
        $this->assertSame(99.0, $doc['max_price']);
        $this->assertSame(75.0, $doc['price']);
        $this->assertCount(1, $doc['configurable_options']);
        $this->assertSame('color', $doc['configurable_options'][0]['attribute_code']);
        $this->assertCount(2, $doc['configurable_options'][0]['values']);
        $this->assertCount(2, $doc['variants']);
        $this->assertSame('CONF-BLK', $doc['variants'][0]['sku']);
        $this->assertSame(75.0, $doc['variants'][0]['special_price']);
    }

    public function testMapResolvesBundleOptionsSelectionsRequiredStockAndBounds(): void
    {
        $mapper = $this->createMapper(
            static fn(string $table): array => $table === 'catalog_product_bundle_option'
                ? [
                    [
                        'option_id' => 10, 'title' => 'Base Kit', 'type' => 'select', 'required' => 1,
                        'position' => 1, 'selection_id' => 100, 'product_id' => 201, 'sku' => 'BUNDLE-CHILD-1',
                        'is_default' => 1, 'selection_price_value' => 50.0, 'selection_qty' => 2.0,
                        'selection_can_change_qty' => 0,
                    ],
                    [
                        'option_id' => 20, 'title' => 'Extra Pack', 'type' => 'checkbox', 'required' => 0,
                        'position' => 2, 'selection_id' => 200, 'product_id' => 202, 'sku' => 'BUNDLE-CHILD-2',
                        'is_default' => 0, 'selection_price_value' => 25.0, 'selection_qty' => 1.0,
                        'selection_can_change_qty' => 1,
                    ],
                ]
                : [],
            static fn(string $table, string $cond): string => match ($table) {
                'eav_attribute' => str_contains($cond, 'varchar') ? '71' : '75',
                'catalog_product_entity_varchar' => 'Bundle Component',
                default => '',
            }
        );

        $parent = $this->makeStubProduct(94, 'BND-PARENT', 'Starter Bundle', 'bundle', 100.0);
        $doc = $mapper->map($parent);

        $this->assertSame('bundle', $doc['product_type']);
        $this->assertTrue($doc['is_in_stock']);
        $this->assertSame(4.0, $doc['salable_qty']);
        $this->assertSame(150.0, $doc['min_price']);
        $this->assertSame(175.0, $doc['max_price']);
        $this->assertSame(150.0, $doc['price']);
        $this->assertCount(2, $doc['bundle_options']);
        $this->assertSame('Base Kit', $doc['bundle_options'][0]['title']);
        $this->assertSame(2.0, $doc['bundle_options'][0]['selections'][0]['qty']);
    }

    public function testMapResolvesGroupedItemsStockAndSpecialPriceBounds(): void
    {
        $mapper = $this->createMapper(
            function (string $table): array {
                if ($table === 'catalog_product_link') {
                    return [
                        ['link_id' => 1, 'linked_product_id' => 301, 'sku' => 'GRP-301'],
                        ['link_id' => 2, 'linked_product_id' => 302, 'sku' => 'GRP-302'],
                    ];
                }
                return [];
            },
            function (string $table, string $cond, mixed $value): int|string|bool {
                if ($table === 'eav_attribute') {
                    return match (true) {
                        str_contains($cond, '=name') => 71,
                        str_contains($cond, '=price') => 75,
                        str_contains($cond, '=special_price') => 76,
                        default => 77,
                    };
                }
                if ($table === 'catalog_product_entity_varchar' && str_contains($cond, '=71')) {
                    return str_contains($cond, '=301') ? 'Grouped Item One' : 'Grouped Item Two';
                }
                if ($table === 'catalog_product_entity_decimal') {
                    if (str_contains($cond, '=75')) {
                        return str_contains($cond, '=301') ? '40.00' : '75.00';
                    }
                    if (str_contains($cond, '=76')) {
                        return str_contains($cond, '=301') ? '30.00' : false;
                    }
                }
                return false;
            },
            fn(string $sku): array => $sku === 'GRP-301' ? [true, 5.0] : [true, 2.0]
        );

        $parent = $this->makeStubProduct(300, 'GRP-PARENT', 'Grouped Pack', 'grouped', 0.0);
        $doc = $mapper->map($parent);

        $this->assertSame('grouped', $doc['product_type']);
        $this->assertTrue($doc['is_in_stock']);
        $this->assertSame(7.0, $doc['salable_qty']);
        $this->assertSame(30.0, $doc['min_price']);
        $this->assertSame(75.0, $doc['max_price']);
        $this->assertSame(30.0, $doc['price']);
        $this->assertCount(2, $doc['grouped_items']);
        $this->assertSame('GRP-301', $doc['grouped_items'][0]['sku']);
        $this->assertSame(30.0, $doc['grouped_items'][0]['special_price']);
        $this->assertNull($doc['grouped_items'][1]['special_price']);
    }

    /**
     * @param callable(string): array<int, array<string, mixed>>|null $fetchAllHandler
     * @param callable(string, string, mixed): mixed|null $fetchOneHandler
     * @param callable(string): array{0: bool, 1: float}|null $stockHandler
     */
    private function createMapper(
        ?callable $fetchAllHandler = null,
        ?callable $fetchOneHandler = null,
        ?callable $stockHandler = null
    ): ProductDataMapper {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn('default');
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getBaseUrl')->willReturn('https://example.com/media/');

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $storeManager->method('getStores')->willReturn([$store]);

        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $catFactory = $this->createStub(CategoryCollectionFactory::class);
        $catFactory->method('create')->willReturn($categoryCollection);

        $stockRegistry = $this->createStub(StockRegistryInterface::class);
        $isSalable = $this->createStub(IsProductSalableInterface::class);
        $salableQty = $this->createStub(GetProductSalableQtyInterface::class);

        $isSalable->method('execute')->willReturnCallback(
            static fn(string $sku): bool => $stockHandler !== null ? $stockHandler($sku)[0] : true
        );
        $salableQty->method('execute')->willReturnCallback(
            static fn(string $sku): float => $stockHandler !== null ? $stockHandler($sku)[1] : 8.0
        );

        $stockItem = $this->createStub(StockItemInterface::class);
        $stockItem->method('getIsInStock')->willReturn(true);
        $stockItem->method('getQty')->willReturn(8.0);
        $stockRegistry->method('getStockItem')->willReturn($stockItem);

        $resourceConnection = null;
        if ($fetchAllHandler !== null || $fetchOneHandler !== null) {
            $state = (object) ['table' => '', 'wheres' => [], 'val' => null];
            $select = $this->createStub(Select::class);
            $select->method('from')->willReturnCallback(
                static function (mixed $name) use ($select, $state): Select {
                    $state->table = is_string($name) ? $name : (string) reset($name);
                    return $select;
                }
            );
            $select->method('join')->willReturnSelf();
            $select->method('where')->willReturnCallback(
                static function (string $cond, mixed $val = null) use ($select, $state): Select {
                    $t = $state->table;
                    $encoded = is_scalar($val) ? (string) $val : json_encode($val);
                    $state->wheres[$t] = ($state->wheres[$t] ?? '') . ' ' . $cond . '=' . $encoded;
                    $state->val = $val;
                    return $select;
                }
            );
            $select->method('order')->willReturnSelf();
            $select->method('limit')->willReturnSelf();

            $conn = $this->createStub(AdapterInterface::class);
            $conn->method('select')->willReturn($select);
            $conn->method('isTableExists')->willReturn(false);
            $conn->method('fetchAll')->willReturnCallback(
                static fn(): array => $fetchAllHandler !== null ? $fetchAllHandler($state->table) : []
            );
            $conn->method('fetchOne')->willReturnCallback(
                static function () use ($state, $fetchOneHandler): mixed {
                    $t = $state->table;
                    $cond = $state->wheres[$t] ?? '';
                    $state->wheres[$t] = '';
                    return $fetchOneHandler !== null ? $fetchOneHandler($t, $cond, $state->val) : false;
                }
            );

            $resourceConnection = $this->createStub(ResourceConnection::class);
            $resourceConnection->method('getConnection')->willReturn($conn);
            $resourceConnection->method('getTableName')->willReturnArgument(0);
        }

        return new ProductDataMapper(
            $catFactory,
            $stockRegistry,
            $isSalable,
            $salableQty,
            $storeManager,
            $this->createStub(LoggerInterface::class),
            $resourceConnection
        );
    }

    /**
     * @param array<string, mixed> $extraData
     */
    private function makeStubProduct(
        int $id,
        string $sku,
        string $name,
        string $typeId,
        float $price,
        ?float $specialPrice = null,
        array $extraData = [],
        ?ConfigurableType $typeInstance = null
    ): Product {
        $payload = array_merge($extraData, [
            'entity_id' => $id,
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'type_id' => $typeId,
            'price' => $price,
            'special_price' => $specialPrice,
            'url_key' => strtolower($sku),
            'visibility' => 4,
            'image' => '/a/b/img.jpg',
            'created_at' => '2026-01-01 00:00:00',
            'type_instance' => $typeInstance,
        ]);

        return new class ($payload) extends Product {
            /**
             * @param array<string, mixed> $payload
             */
            public function __construct(array $payload)
            {
                $this->_data = $payload;
            }

            public function getSku(): string
            {
                return (string) $this->_data['sku'];
            }

            public function getPrice(): float
            {
                return (float) $this->_data['price'];
            }

            public function getImage(): string
            {
                return (string) $this->_data['image'];
            }

            public function getTypeInstance(): mixed
            {
                return $this->_data['type_instance'];
            }

            /**
             * @return array<int>
             */
            public function getWebsiteIds(): array
            {
                return [1];
            }

            /**
             * @return array<int>
             */
            public function getCategoryIds(): array
            {
                return [];
            }

            /**
             * @return array<int, mixed>
             */
            public function getTierPrices(): array
            {
                return [];
            }

            /**
             * @return array<int, mixed>
             */
            public function getMediaGalleryEntries(): array
            {
                return [];
            }
        };
    }
}
