<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Service\ProductDataMapper;
use Magento\Catalog\Api\Data\ProductTierPriceInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\UrlInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductDataMapperTest extends TestCase
{
    private CategoryCollectionFactory $categoryCollectionFactoryStub;
    private StockRegistryInterface $stockRegistryStub;
    private IsProductSalableInterface $isSalableStub;
    private GetProductSalableQtyInterface $salableQtyStub;
    private StoreManagerInterface $storeManagerStub;
    private LoggerInterface $loggerStub;
    private ProductDataMapper $mapper;

    protected function setUp(): void
    {
        $this->categoryCollectionFactoryStub = $this->createStub(CategoryCollectionFactory::class);
        $this->stockRegistryStub = $this->createStub(StockRegistryInterface::class);
        $this->isSalableStub = $this->createStub(IsProductSalableInterface::class);
        $this->salableQtyStub = $this->createStub(GetProductSalableQtyInterface::class);
        $this->storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);

        $storeStub = $this->createStub(Store::class);
        $storeStub->method('getBaseUrl')
            ->willReturn('https://example.com/media/');
        $this->storeManagerStub->method('getStore')->willReturn($storeStub);

        $categoryCollectionStub = $this->createStub(CategoryCollection::class);
        $category1 = $this->createStub(Category::class);
        $category1->method('getId')->willReturn(14);
        $category1->method('getName')->willReturn('Electronics');
        $category1->method('getUrlKey')->willReturn('electronics');

        $categoryCollectionStub->method('getIterator')->willReturn(new \ArrayIterator([$category1]));
        $this->categoryCollectionFactoryStub->method('create')->willReturn($categoryCollectionStub);

        $this->mapper = new ProductDataMapper(
            $this->categoryCollectionFactoryStub,
            $this->stockRegistryStub,
            $this->isSalableStub,
            $this->salableQtyStub,
            $this->storeManagerStub,
            $this->loggerStub
        );
    }

    public function testMapProducesExpectedTypesenseDocument(): void
    {
        $tierPriceStub = $this->createStub(ProductTierPriceInterface::class);
        $tierPriceStub->method('getCustomerGroupId')->willReturn(2);
        $tierPriceStub->method('getQty')->willReturn(1.0);
        $tierPriceStub->method('getValue')->willReturn(90.00);

        $productStub = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 42;
            }
            public function getSku()
            {
                return 'TEST-SKU-001';
            }
            public function getName()
            {
                return 'Premium Test Headphones';
            }
            public function getDescription()
            {
                return '<p>Detailed description</p>';
            }
            public function getShortDescription()
            {
                return 'Short desc';
            }
            public function getPrice()
            {
                return 150.00;
            }
            public function getSpecialPrice()
            {
                return 120.00;
            }
            public function getSpecialFromDate()
            {
                return null;
            }
            public function getSpecialToDate()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [14];
            }
            public function getImage()
            {
                return '/t/e/test.jpg';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'premium-test-headphones';
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
            public function getTierPrices()
            {
                return $this->getData('tier_prices') ?: [];
            }
        };
        $productStub->setData('tier_prices', [$tierPriceStub]);

        // MSI Stock
        $this->isSalableStub->method('execute')->willReturn(true);
        $this->salableQtyStub->method('execute')->willReturn(75.0);

        $doc = $this->mapper->map($productStub);

        $this->assertSame('42', $doc['id']);
        $this->assertSame('TEST-SKU-001', $doc['sku']);
        $this->assertSame('Premium Test Headphones', $doc['name']);
        $this->assertSame(150.00, $doc['price']);
        $this->assertSame(120.00, $doc['special_price']);
        $this->assertSame(120.00, $doc['price_group_0']);
        $this->assertSame(90.00, $doc['price_group_2']); // B2B Wholesale price
        $this->assertTrue($doc['is_in_stock']);
        $this->assertSame(75.0, $doc['salable_qty']);
        $this->assertSame([14], $doc['category_ids']);
        $this->assertSame(['Electronics'], $doc['category_names']);
        $this->assertSame(['electronics'], $doc['category_slugs']);
        $this->assertSame('https://example.com/media/catalog/product/t/e/test.jpg', $doc['image_url']);
    }

    public function testMapFallsBackToLegacyStockItemWhenMsiUnavailable(): void
    {
        $mapperWithoutMsi = new ProductDataMapper(
            $this->categoryCollectionFactoryStub,
            $this->stockRegistryStub,
            null,
            null,
            $this->storeManagerStub,
            $this->loggerStub
        );

        $productStub = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 10;
            }
            public function getSku()
            {
                return 'LEGACY-SKU';
            }
            public function getName()
            {
                return 'Legacy Product';
            }
            public function getPrice()
            {
                return 50.00;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getDescription()
            {
                return '';
            }
            public function getShortDescription()
            {
                return '';
            }
            public function getImage()
            {
                return null;
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'legacy-product';
            }
            public function getCreatedAt()
            {
                return '2026-01-01';
            }
        };

        $stockItemStub = $this->createStub(StockItemInterface::class);
        $stockItemStub->method('getIsInStock')->willReturn(true);
        $stockItemStub->method('getQty')->willReturn(15.0);
        $this->stockRegistryStub->method('getStockItem')->willReturn($stockItemStub);

        $doc = $mapperWithoutMsi->map($productStub);

        $this->assertTrue($doc['is_in_stock']);
        $this->assertSame(15.0, $doc['salable_qty']);
        $this->assertIsArray($doc['group_prices']);
    }

    public function testMapResolvesMsiOutOfStockDeterministicallyWithoutFallingThrough(): void
    {
        $productStub = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 99;
            }
            public function getSku()
            {
                return 'OUT-OF-STOCK-SKU';
            }
            public function getName()
            {
                return 'OOS Product';
            }
            public function getPrice()
            {
                return 45.00;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getDescription()
            {
                return '';
            }
            public function getShortDescription()
            {
                return '';
            }
            public function getImage()
            {
                return null;
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'oos-product';
            }
            public function getCreatedAt()
            {
                return '2026-01-01';
            }
        };

        // MSI reports product is NOT salable
        $this->isSalableStub->method('execute')->willReturn(false);
        $this->salableQtyStub->method('execute')->willReturn(0.0);

        // Even if legacy stock registry says isInStock=true, MSI must take precedence!
        $legacyStockStub = $this->createStub(StockItemInterface::class);
        $legacyStockStub->method('getIsInStock')->willReturn(true);
        $legacyStockStub->method('getQty')->willReturn(999.0);
        $this->stockRegistryStub->method('getStockItem')->willReturn($legacyStockStub);

        $doc = $this->mapper->map($productStub);

        $this->assertFalse($doc['is_in_stock']);
        $this->assertSame(0.0, $doc['salable_qty']);
    }

    public function testMapResolvesMsiStockIdViaStockResolver(): void
    {
        $stockResolverMock = $this->createMock(\Magento\InventorySalesApi\Api\StockResolverInterface::class);
        $stockMock = $this->createStub(\Magento\InventoryApi\Api\Data\StockInterface::class);
        $stockMock->method('getStockId')->willReturn(3);

        $websiteMock = $this->createStub(\Magento\Store\Api\Data\WebsiteInterface::class);
        $websiteMock->method('getCode')->willReturn('b2b_website');

        $this->storeManagerStub->method('getWebsite')->willReturn($websiteMock);

        $stockResolverMock->expects($this->once())
            ->method('execute')
            ->with('website', 'b2b_website')
            ->willReturn($stockMock);

        $isSalableMock = $this->createMock(\Magento\InventorySalesApi\Api\IsProductSalableInterface::class);
        $isSalableMock->expects($this->once())
            ->method('execute')
            ->with('STOCK-RESOLVER-SKU', 3)
            ->willReturn(true);

        $customMapper = new ProductDataMapper(
            $this->categoryCollectionFactoryStub,
            $this->stockRegistryStub,
            $isSalableMock,
            $this->salableQtyStub,
            $this->storeManagerStub,
            $this->loggerStub,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $stockResolverMock
        );

        $productStub = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 55;
            }
            public function getSku()
            {
                return 'STOCK-RESOLVER-SKU';
            }
            public function getName()
            {
                return 'Stock Resolver Product';
            }
            public function getPrice()
            {
                return 80.00;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getDescription()
            {
                return '';
            }
            public function getShortDescription()
            {
                return '';
            }
            public function getImage()
            {
                return null;
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'stock-resolver-product';
            }
            public function getCreatedAt()
            {
                return '2026-01-01';
            }
        };

        $this->salableQtyStub->method('execute')->willReturn(25.0);

        $doc = $customMapper->map($productStub);

        $this->assertTrue($doc['is_in_stock']);
        $this->assertSame(25.0, $doc['salable_qty']);
    }

    public function testMapUsesDynamicCurrencyRatesAndCatalogRulesAndGroupPrices(): void
    {
        $currencyResolverStub = $this->createStub(\MageCopilot\EdgeSync\Service\CurrencyRateResolver::class);
        $currencyResolverStub->method('getRate')->willReturnCallback(function ($base, $target) {
            return match ($target) {
                'EUR' => 0.95,
                'GBP' => 0.82,
                'BRL' => 6.10,
                default => 1.0,
            };
        });

        $catalogRuleStub = $this->createStub(\MageCopilot\EdgeSync\Service\CatalogRulePriceResolver::class);
        $catalogRuleStub->method('getRulePrice')->willReturnCallback(function ($pid, $wid, $gid) {
            if ($gid === 2) {
                return 85.0; // B2B rule price
            }
            return 110.0;
        });

        $customMapper = new ProductDataMapper(
            $this->categoryCollectionFactoryStub,
            $this->stockRegistryStub,
            $this->isSalableStub,
            $this->salableQtyStub,
            $this->storeManagerStub,
            $this->loggerStub,
            null,
            null,
            null,
            $currencyResolverStub,
            $catalogRuleStub
        );

        $productStub = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 88;
            }
            public function getSku()
            {
                return 'DYNAMIC-FX-SKU';
            }
            public function getName()
            {
                return 'Dynamic FX Product';
            }
            public function getPrice()
            {
                return 200.00;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getDescription()
            {
                return '';
            }
            public function getShortDescription()
            {
                return '';
            }
            public function getImage()
            {
                return null;
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'dynamic-fx-sku';
            }
            public function getCreatedAt()
            {
                return '2026-01-01';
            }
        };

        $this->isSalableStub->method('execute')->willReturn(true);
        $this->salableQtyStub->method('execute')->willReturn(10.0);

        $doc = $customMapper->map($productStub);

        // Assert dynamic currency rates were applied
        $this->assertSame(190.0, $doc['price_eur']); // 200 * 0.95
        $this->assertSame(164.0, $doc['price_gbp']); // 200 * 0.82
        $this->assertSame(1220.0, $doc['price_brl']); // 200 * 6.10

        // Assert catalog rule price influenced group prices
        $this->assertSame(85.0, $doc['price_group_2']); // wholesale rule price

        // Assert nested group_prices structure
        $this->assertIsArray($doc['group_prices']);
        $groupIdsInDoc = array_column($doc['group_prices'], 'group_id');
        $this->assertContains(0, $groupIdsInDoc);
        $this->assertContains(2, $groupIdsInDoc);

        $group2Entry = null;
        foreach ($doc['group_prices'] as $gp) {
            if ($gp['group_id'] === 2) {
                $group2Entry = $gp;
                break;
            }
        }
        $this->assertNotNull($group2Entry);
        $this->assertSame(85.0, $group2Entry['price']);
    }

    public function testMapPreservesAbsoluteImageUrlsWithoutPrependingMediaBaseUrl(): void
    {
        $externalUrl = 'https://images.unsplash.com/photo-1581093588401-fbb62a02f120?auto=format&fit=crop&w=800&q=80';

        $productStub = new class($externalUrl) extends Product {
            public function __construct(private readonly string $extUrl)
            {
            }
            public function getId()
            {
                return '101';
            }
            public function getSku()
            {
                return 'EXT-IMG-001';
            }
            public function getName()
            {
                return 'External Image Product';
            }
            public function getDescription()
            {
                return 'Desc';
            }
            public function getShortDescription()
            {
                return 'Short';
            }
            public function getPrice()
            {
                return 99.00;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getSpecialFromDate()
            {
                return null;
            }
            public function getSpecialToDate()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [14];
            }
            public function getImage()
            {
                return $this->extUrl;
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'external-image-product';
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
            public function getTierPrices()
            {
                return [];
            }
        };

        $this->isSalableStub->method('execute')->willReturn(true);
        $this->salableQtyStub->method('execute')->willReturn(10.0);

        $doc = $this->mapper->map($productStub);

        $this->assertSame($externalUrl, $doc['image_url']);
        $this->assertSame([$externalUrl], $doc['images']);
    }

    public function testResetRuntimeCacheClearsCategoryAndCatalogRuleCaches(): void
    {
        $category1 = $this->createStub(Category::class);
        $category1->method('getId')->willReturn(14);
        $category1->method('getName')->willReturn('Old Category');
        $category1->method('getUrlKey')->willReturn('old-category');

        $category2 = $this->createStub(Category::class);
        $category2->method('getId')->willReturn(14);
        $category2->method('getName')->willReturn('Renamed Category');
        $category2->method('getUrlKey')->willReturn('renamed-category');

        $col1 = $this->createStub(CategoryCollection::class);
        $col1->method('getIterator')->willReturn(new \ArrayIterator([$category1]));
        $col2 = $this->createStub(CategoryCollection::class);
        $col2->method('getIterator')->willReturn(new \ArrayIterator([$category2]));

        $catFactoryStub = $this->createStub(CategoryCollectionFactory::class);
        $catFactoryStub->method('create')->willReturnOnConsecutiveCalls($col1, $col2);

        $ruleResolverMock = $this->createMock(\MageCopilot\EdgeSync\Service\CatalogRulePriceResolver::class);
        $ruleResolverMock->expects($this->once())->method('clearCache');
        $ruleResolverMock->method('getRulePrice')->willReturn(null);

        $this->isSalableStub->method('execute')->willReturn(true);
        $this->salableQtyStub->method('execute')->willReturn(5.0);

        $mapper = new ProductDataMapper(
            $catFactoryStub,
            $this->stockRegistryStub,
            $this->isSalableStub,
            $this->salableQtyStub,
            $this->storeManagerStub,
            $this->loggerStub,
            null,
            null,
            null,
            null,
            $ruleResolverMock
        );

        $productStub = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 77;
            }
            public function getSku()
            {
                return 'CACHE-SKU-1';
            }
            public function getName()
            {
                return 'Cached Product';
            }
            public function getPrice()
            {
                return 50.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [14];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'cached-product';
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
            public function getTierPrices()
            {
                return [];
            }
        };

        $docBefore = $mapper->map($productStub);
        $this->assertSame(['Old Category'], $docBefore['category_names']);

        $mapper->resetRuntimeCache();

        $docAfter = $mapper->map($productStub);
        $this->assertSame(['Renamed Category'], $docAfter['category_names']);
        $this->assertSame(['renamed-category'], $docAfter['category_slugs']);
    }

    public function testPrefetchForProductsBatchesRulePricesAndReviewsAndResetBatchCachesPreservesCategories(): void
    {
        $category1 = $this->createStub(Category::class);
        $category1->method('getId')->willReturn(14);
        $category1->method('getName')->willReturn('Electronics');
        $category1->method('getUrlKey')->willReturn('electronics');

        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('getIterator')->willReturn(new \ArrayIterator([$category1]));

        $catFactoryMock = $this->createMock(CategoryCollectionFactory::class);
        // Categories must load ONLY ONCE across resetBatchCaches()
        $catFactoryMock->expects($this->once())->method('create')->willReturn($categoryCollection);

        $ruleResolverMock = $this->createMock(\MageCopilot\EdgeSync\Service\CatalogRulePriceResolver::class);
        $ruleResolverMock->expects($this->exactly(2))
            ->method('prefetchRulePrices')
            ->with([42, 43], 1, [0, 1, 2, 3]);
        $ruleResolverMock->expects($this->once())->method('clearCache');
        $ruleResolverMock->method('getRulePrice')->willReturn(null);

        $queriedTables = [];
        $selectStub = $this->createStub(\Magento\Framework\DB\Select::class);
        $selectStub->method('from')->willReturnCallback(
            function (mixed $name) use ($selectStub, &$queriedTables): \Magento\Framework\DB\Select {
                if (is_string($name)) {
                    $queriedTables[] = $name;
                } elseif (is_array($name)) {
                    $queriedTables[] = (string) reset($name);
                }
                return $selectStub;
            }
        );
        $selectStub->method('join')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();
        $selectStub->method('limit')->willReturnSelf();

        $connectionMock = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        // 2 batch review_entity_summary queries + 2 batch catalog_product_link queries = 4 fetchAll total
        // (0 per-product catalog_product_link queries and 0 review/review_detail queries!)
        $connectionMock->expects($this->exactly(4))
            ->method('fetchAll')
            ->willReturnCallback(static function () use (&$queriedTables): array {
                $lastTable = end($queriedTables);
                if ($lastTable === 'review_entity_summary') {
                    return [
                        [
                            'entity_pk_value' => 42,
                            'store_id' => 0,
                            'rating_summary' => 60,
                            'reviews_count' => 0,
                        ],
                        [
                            'entity_pk_value' => 42,
                            'store_id' => 1,
                            'rating_summary' => 88,
                            'reviews_count' => 0,
                        ],
                    ];
                }
                if ($lastTable === 'catalog_product_link') {
                    return [
                        [
                            'product_id' => 42,
                            'link_type_id' => 5,
                            'sku' => 'CROSS-SKU-1',
                        ],
                        [
                            'product_id' => 42,
                            'link_type_id' => 4,
                            'sku' => 'UPSELL-SKU-1',
                        ],
                    ];
                }
                return [];
            });
        $connectionMock->expects($this->never())->method('fetchRow');

        $resourceStub = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $storeStub = $this->createStub(Store::class);
        $storeStub->method('getId')->willReturn(1);
        $storeStub->method('getWebsiteId')->willReturn(1);
        $storeStub->method('getBaseUrl')->willReturn('https://example.com/media/');
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);
        $storeManagerStub->method('getStores')->willReturn([$storeStub]);

        $this->isSalableStub->method('execute')->willReturn(true);
        $this->salableQtyStub->method('execute')->willReturn(10.0);

        $mapper = new ProductDataMapper(
            $catFactoryMock,
            $this->stockRegistryStub,
            $this->isSalableStub,
            $this->salableQtyStub,
            $storeManagerStub,
            $this->loggerStub,
            $resourceStub,
            null,
            null,
            null,
            $ruleResolverMock
        );

        $product42 = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 42;
            }
            public function getSku()
            {
                return 'BATCH-42';
            }
            public function getName()
            {
                return 'Batch Product 42';
            }
            public function getPrice()
            {
                return 100.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [14];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'batch-42';
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
            public function getTierPrices()
            {
                return [];
            }
        };

        $product43 = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 43;
            }
            public function getSku()
            {
                return 'BATCH-43';
            }
            public function getName()
            {
                return 'Batch Product 43';
            }
            public function getPrice()
            {
                return 50.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getCategoryIds()
            {
                return [14];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'batch-43';
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
            public function getTierPrices()
            {
                return [];
            }
        };

        $mapper->prefetchForProducts([42, 43], 1);
        $doc42 = $mapper->map($product42);
        $doc43 = $mapper->map($product43);

        $this->assertSame(88.0, $doc42['rating_summary']);
        $this->assertSame(0, $doc42['reviews_count']);
        $this->assertSame(['CROSS-SKU-1'], $doc42['cross_sell_skus']);
        $this->assertSame(['UPSELL-SKU-1'], $doc42['up_sell_skus']);
        $this->assertSame(0.0, $doc43['rating_summary']);
        $this->assertArrayNotHasKey('cross_sell_skus', $doc43);
        $this->assertSame(['Electronics'], $doc42['category_names']);

        // Reset batch caches: clears reviewSummaryCache, linkedProductsCache & rule cache, preserves categoryCache
        $mapper->resetBatchCaches();

        $mapper->prefetchForProducts([42, 43], 1);
        $doc42After = $mapper->map($product42);
        $this->assertSame(['Electronics'], $doc42After['category_names']);

        $tableCounts = array_count_values($queriedTables);
        $this->assertSame(2, $tableCounts['review_entity_summary'] ?? 0);
        $this->assertSame(2, $tableCounts['catalog_product_link'] ?? 0);
        $this->assertSame(0, $tableCounts['review'] ?? 0);
    }

    public function testPrefetchStockForSkusBatchesMsiTablesWithReservationsAndSkipsPerSkuCalls(): void
    {
        $queriedTables = [];
        $selectStub = $this->createStub(\Magento\Framework\DB\Select::class);
        $selectStub->method('from')->willReturnCallback(
            function (mixed $name) use ($selectStub, &$queriedTables): \Magento\Framework\DB\Select {
                if (is_string($name)) {
                    $queriedTables[] = $name;
                } elseif (is_array($name)) {
                    $queriedTables[] = (string) reset($name);
                }
                return $selectStub;
            }
        );
        $selectStub->method('join')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('group')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();
        $selectStub->method('limit')->willReturnSelf();

        $connectionMock = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->method('isTableExists')->willReturnCallback(
            static fn(string $table): bool => in_array(
                $table,
                ['inventory_stock_2', 'inventory_reservation', 'review_entity_summary', 'catalog_product_link'],
                true
            )
        );
        $connectionMock->expects($this->never())->method('fetchRow');
        $connectionMock->method('fetchAll')
            ->willReturnCallback(static function () use (&$queriedTables): array {
                $lastTable = end($queriedTables);
                if ($lastTable === 'inventory_stock_2') {
                    return [
                        ['sku' => 'MSI-1', 'quantity' => 10.0, 'is_salable' => 1],
                        ['sku' => 'MSI-2', 'quantity' => 5.0, 'is_salable' => 0],
                    ];
                }
                if ($lastTable === 'inventory_reservation') {
                    return [
                        ['sku' => 'MSI-1', 'reserved_qty' => -3.0],
                    ];
                }
                return [];
            });

        $resourceStub = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $websiteStub = $this->createStub(\Magento\Store\Api\Data\WebsiteInterface::class);
        $websiteStub->method('getCode')->willReturn('base');
        $storeStub = $this->createStub(Store::class);
        $storeStub->method('getId')->willReturn(1);
        $storeStub->method('getWebsiteId')->willReturn(1);
        $storeStub->method('getBaseUrl')->willReturn('https://example.com/media/');
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);
        $storeManagerStub->method('getStores')->willReturn([$storeStub]);
        $storeManagerStub->method('getWebsite')->willReturn($websiteStub);

        $stockStub = $this->createStub(\Magento\InventoryApi\Api\Data\StockInterface::class);
        $stockStub->method('getStockId')->willReturn(2);
        $stockResolverMock = $this->createMock(\Magento\InventorySalesApi\Api\StockResolverInterface::class);
        $stockResolverMock->expects($this->once())->method('execute')->willReturn($stockStub);

        $isSalableMock = $this->createMock(IsProductSalableInterface::class);
        $isSalableMock->expects($this->never())->method('execute');
        $salableQtyMock = $this->createMock(GetProductSalableQtyInterface::class);
        $salableQtyMock->expects($this->never())->method('execute');

        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $catFactoryStub = $this->createStub(CategoryCollectionFactory::class);
        $catFactoryStub->method('create')->willReturn($categoryCollection);

        $mapper = new ProductDataMapper(
            $catFactoryStub,
            $this->stockRegistryStub,
            $isSalableMock,
            $salableQtyMock,
            $storeManagerStub,
            $this->loggerStub,
            $resourceStub,
            null,
            null,
            null,
            null,
            null,
            null,
            $stockResolverMock
        );

        $makeProduct = static fn(int $id, string $sku): Product => new class($id, $sku) extends Product {
            public function __construct(private int $idVal, private string $skuVal)
            {
            }
            public function getId()
            {
                return $this->idVal;
            }
            public function getSku()
            {
                return $this->skuVal;
            }
            public function getName()
            {
                return 'MSI Product ' . $this->skuVal;
            }
            public function getPrice()
            {
                return 25.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getUrlKey()
            {
                return strtolower($this->skuVal);
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
        };

        $p1 = $makeProduct(101, 'MSI-1');
        $p2 = $makeProduct(102, 'MSI-2');
        $p3 = $makeProduct(103, 'MSI-3');

        $mapper->prefetchForProducts([101, 102, 103], 1, ['MSI-1', 'MSI-2', 'MSI-3']);
        $doc1 = $mapper->map($p1);
        $doc2 = $mapper->map($p2);
        $doc3 = $mapper->map($p3);

        $this->assertTrue($doc1['is_in_stock']);
        $this->assertSame(7.0, $doc1['salable_qty']);
        $this->assertFalse($doc2['is_in_stock']);
        $this->assertSame(0.0, $doc2['salable_qty']);
        $this->assertFalse($doc3['is_in_stock']);
        $this->assertSame(0.0, $doc3['salable_qty']);

        // Reset batch cache clears stockCache while keeping websiteStockIdCache
        $mapper->resetBatchCaches();
        $mapper->prefetchForProducts([101, 102], 1, ['MSI-1', 'MSI-2']);
        $doc1After = $mapper->map($p1);
        $this->assertSame(7.0, $doc1After['salable_qty']);

        $tableCounts = array_count_values($queriedTables);
        $this->assertSame(2, $tableCounts['inventory_stock_2'] ?? 0);
        $this->assertSame(2, $tableCounts['inventory_reservation'] ?? 0);
        $this->assertSame(2, $tableCounts['review_entity_summary'] ?? 0);
        $this->assertSame(2, $tableCounts['catalog_product_link'] ?? 0);
    }

    public function testPrefetchStockForSkusFallsBackToLegacyStockStatusTableWhenMsiAbsent(): void
    {
        $queriedTables = [];
        $selectStub = $this->createStub(\Magento\Framework\DB\Select::class);
        $selectStub->method('from')->willReturnCallback(
            function (mixed $name) use ($selectStub, &$queriedTables): \Magento\Framework\DB\Select {
                if (is_string($name)) {
                    $queriedTables[] = $name;
                } elseif (is_array($name)) {
                    $queriedTables[] = (string) reset($name);
                }
                return $selectStub;
            }
        );
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();

        $connectionMock = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->method('isTableExists')->willReturnCallback(
            static fn(string $table): bool => $table === 'cataloginventory_stock_status'
        );
        $connectionMock->expects($this->once())
            ->method('fetchAll')
            ->willReturn([
                ['product_id' => 201, 'website_id' => 0, 'qty' => 14.0, 'stock_status' => 1],
                ['product_id' => 202, 'website_id' => 1, 'qty' => 0.0, 'stock_status' => 0],
            ]);

        $resourceStub = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $stockRegistryMock = $this->createMock(StockRegistryInterface::class);
        $stockRegistryMock->expects($this->never())->method('getStockItem');

        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $catFactoryStub = $this->createStub(CategoryCollectionFactory::class);
        $catFactoryStub->method('create')->willReturn($categoryCollection);

        $mapper = new ProductDataMapper(
            $catFactoryStub,
            $stockRegistryMock,
            null,
            null,
            $this->storeManagerStub,
            $this->loggerStub,
            $resourceStub
        );

        $makeProduct = static fn(int $id, string $sku): Product => new class($id, $sku) extends Product {
            public function __construct(private int $idVal, private string $skuVal)
            {
            }
            public function getId()
            {
                return $this->idVal;
            }
            public function getSku()
            {
                return $this->skuVal;
            }
            public function getName()
            {
                return 'Legacy ' . $this->skuVal;
            }
            public function getPrice()
            {
                return 30.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getUrlKey()
            {
                return strtolower($this->skuVal);
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
        };

        $p1 = $makeProduct(201, 'LEG-201');
        $p2 = $makeProduct(202, 'LEG-202');

        $mapper->prefetchStockForSkus(['LEG-201', 'LEG-202'], 1, [201 => 'LEG-201', 202 => 'LEG-202']);
        $doc1 = $mapper->map($p1);
        $doc2 = $mapper->map($p2);

        $this->assertTrue($doc1['is_in_stock']);
        $this->assertSame(14.0, $doc1['salable_qty']);
        $this->assertFalse($doc2['is_in_stock']);
        $this->assertSame(0.0, $doc2['salable_qty']);
        $this->assertSame(1, array_count_values($queriedTables)['cataloginventory_stock_status'] ?? 0);
    }

    public function testPrefetchStockForSkusSubtractsMinQtyThresholdsAndRespectsPerSkuOverrides(): void
    {
        $queriedTables = [];
        $selectStub = $this->createStub(\Magento\Framework\DB\Select::class);
        $selectStub->method('from')->willReturnCallback(
            function (mixed $name) use ($selectStub, &$queriedTables): \Magento\Framework\DB\Select {
                if (is_string($name)) {
                    $queriedTables[] = $name;
                } elseif (is_array($name)) {
                    $queriedTables[] = (string) reset($name);
                }
                return $selectStub;
            }
        );
        $selectStub->method('join')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('group')->willReturnSelf();
        $selectStub->method('limit')->willReturnSelf();

        $connectionMock = $this->createStub(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->method('isTableExists')->willReturnCallback(
            static fn(string $table): bool => in_array(
                $table,
                ['inventory_stock_1', 'inventory_reservation', 'cataloginventory_stock_item', 'catalog_product_entity'],
                true
            )
        );
        $connectionMock->method('fetchAll')->willReturnCallback(
            static function () use (&$queriedTables): array {
                return match (end($queriedTables)) {
                    'inventory_stock_1' => [
                        ['sku' => 'MIN-CUSTOM', 'quantity' => 10.0, 'is_salable' => 1],
                        ['sku' => 'MIN-EXHAUSTED', 'quantity' => 3.0, 'is_salable' => 1],
                    ],
                    'inventory_reservation' => [
                        ['sku' => 'MIN-CUSTOM', 'reserved_qty' => -2.0],
                    ],
                    'cataloginventory_stock_item' => [
                        ['sku' => 'MIN-CUSTOM', 'min_qty' => 3.0, 'use_config_min_qty' => 0],
                        ['sku' => 'MIN-EXHAUSTED', 'min_qty' => 5.0, 'use_config_min_qty' => 0],
                    ],
                    default => [],
                };
            }
        );

        $resourceStub = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $isSalableMock = $this->createMock(IsProductSalableInterface::class);
        // Only MIN-EXHAUSTED drops to net <= 0 while is_salable=1 and falls back to authoritative MSI resolver
        $isSalableMock->expects($this->once())
            ->method('execute')
            ->with('MIN-EXHAUSTED', 1)
            ->willReturn(true);
        $salableQtyMock = $this->createMock(GetProductSalableQtyInterface::class);
        $salableQtyMock->expects($this->once())
            ->method('execute')
            ->with('MIN-EXHAUSTED', 1)
            ->willReturn(0.0);

        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $catFactoryStub = $this->createStub(CategoryCollectionFactory::class);
        $catFactoryStub->method('create')->willReturn($categoryCollection);

        $mapper = new ProductDataMapper(
            $catFactoryStub,
            $this->stockRegistryStub,
            $isSalableMock,
            $salableQtyMock,
            $this->storeManagerStub,
            $this->loggerStub,
            $resourceStub
        );

        $makeProduct = static fn(int $id, string $sku): Product => new class($id, $sku) extends Product {
            public function __construct(private int $idVal, private string $skuVal)
            {
            }
            public function getId()
            {
                return $this->idVal;
            }
            public function getSku()
            {
                return $this->skuVal;
            }
            public function getName()
            {
                return $this->skuVal;
            }
            public function getPrice()
            {
                return 20.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return strtolower($this->skuVal);
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
        };

        $mapper->prefetchForProducts(
            [301, 302],
            1,
            ['MIN-CUSTOM', 'MIN-EXHAUSTED'],
            [301 => 'MIN-CUSTOM', 302 => 'MIN-EXHAUSTED']
        );

        $docCustom = $mapper->map($makeProduct(301, 'MIN-CUSTOM'));
        $docExhausted = $mapper->map($makeProduct(302, 'MIN-EXHAUSTED'));

        // 10.0 raw - 2.0 reserved - 3.0 min_qty = 5.0 salable
        $this->assertTrue($docCustom['is_in_stock']);
        $this->assertSame(5.0, $docCustom['salable_qty']);
        // Deferred to authoritative MSI backorder check (salable=true, qty=0.0)
        $this->assertTrue($docExhausted['is_in_stock']);
        $this->assertSame(0.0, $docExhausted['salable_qty']);
    }

    public function testGroupedEavLookupsFilterByActiveStoreScope(): void
    {
        $queriedTables = [];
        $capturedWhere = [];
        $selectStub = $this->createStub(\Magento\Framework\DB\Select::class);
        $selectStub->method('from')->willReturnCallback(
            function (mixed $name) use ($selectStub, &$queriedTables): \Magento\Framework\DB\Select {
                $tbl = is_string($name) ? $name : (string) reset($name);
                $queriedTables[] = $tbl;
                return $selectStub;
            }
        );
        $selectStub->method('join')->willReturnSelf();
        $selectStub->method('where')->willReturnCallback(
            function (
                string $cond,
                mixed $value = null
            ) use (
                $selectStub,
                &$queriedTables,
                &$capturedWhere
            ): \Magento\Framework\DB\Select {
                $capturedWhere[] = [end($queriedTables), $cond, $value];
                return $selectStub;
            }
        );
        $selectStub->method('order')->willReturnSelf();
        $selectStub->method('limit')->willReturnSelf();

        $connectionMock = $this->createStub(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connectionMock->method('select')->willReturn($selectStub);
        $connectionMock->method('isTableExists')->willReturn(false);
        $connectionMock->method('fetchAll')->willReturnCallback(
            static function () use (&$queriedTables): array {
                return match (end($queriedTables)) {
                    'catalog_product_link' => [
                        ['link_id' => 1, 'linked_product_id' => 501, 'sku' => 'GRP-CHILD-501'],
                    ],
                    default => [],
                };
            }
        );
        $connectionMock->method('fetchOne')->willReturnCallback(
            static function () use (&$queriedTables): int|string|bool {
                return match (end($queriedTables)) {
                    'eav_attribute' => 73,
                    'catalog_product_entity_varchar' => 'Nombre ES',
                    'catalog_product_entity_decimal' => '42.50',
                    default => false,
                };
            }
        );

        $resourceStub = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resourceStub->method('getConnection')->willReturn($connectionMock);
        $resourceStub->method('getTableName')->willReturnArgument(0);

        $storeEs = $this->createStub(Store::class);
        $storeEs->method('getId')->willReturn(2);
        $storeEs->method('getWebsiteId')->willReturn(1);
        $storeEs->method('getBaseUrl')->willReturn('https://example.com/media/');

        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeEs);
        $storeManagerStub->method('getStores')->willReturn([$storeEs]);

        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $catFactoryStub = $this->createStub(CategoryCollectionFactory::class);
        $catFactoryStub->method('create')->willReturn($categoryCollection);

        $stockItemStub = $this->createStub(StockItemInterface::class);
        $stockItemStub->method('getManageStock')->willReturn(true);
        $stockItemStub->method('getIsInStock')->willReturn(true);
        $stockItemStub->method('getQty')->willReturn(10.0);
        $stockRegistryStub = $this->createStub(StockRegistryInterface::class);
        $stockRegistryStub->method('getStockItem')->willReturn($stockItemStub);

        $mapper = new ProductDataMapper(
            $catFactoryStub,
            $stockRegistryStub,
            null,
            null,
            $storeManagerStub,
            $this->loggerStub,
            $resourceStub
        );

        $groupedProduct = new class extends Product {
            public function __construct()
            {
            }
            public function getId()
            {
                return 500;
            }
            public function getSku()
            {
                return 'GRP-PARENT-500';
            }
            public function getTypeId()
            {
                return 'grouped';
            }
            public function getName()
            {
                return 'Pack ES';
            }
            public function getPrice()
            {
                return 0.0;
            }
            public function getSpecialPrice()
            {
                return null;
            }
            public function getTierPrices()
            {
                return [];
            }
            public function getCategoryIds()
            {
                return [];
            }
            public function getImage()
            {
                return '';
            }
            public function getMediaGalleryEntries()
            {
                return [];
            }
            public function getUrlKey()
            {
                return 'pack-es';
            }
            public function getCreatedAt()
            {
                return '2026-01-01 00:00:00';
            }
        };

        $doc = $mapper->map($groupedProduct);
        $this->assertSame('Nombre ES', $doc['grouped_items'][0]['name'] ?? null);

        $varcharScoped = false;
        $decimalScoped = false;
        foreach ($capturedWhere as [$tbl, $cond, $val]) {
            if ($tbl === 'catalog_product_entity_varchar' && $cond === 'store_id IN (?)' && $val === [0, 2]) {
                $varcharScoped = true;
            }
            if ($tbl === 'catalog_product_entity_decimal' && $cond === 'store_id IN (?)' && $val === [0, 2]) {
                $decimalScoped = true;
            }
        }
        $this->assertTrue($varcharScoped, 'catalog_product_entity_varchar must filter store_id IN [0, 2]');
        $this->assertTrue($decimalScoped, 'catalog_product_entity_decimal must filter store_id IN [0, 2]');
    }
}
