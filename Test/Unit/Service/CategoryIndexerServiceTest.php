<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Schema\CategorySchema;
use MageCopilot\EdgeSync\Service\CategoryIndexerService;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CategoryIndexerServiceTest extends TestCase
{
    public function testSyncAllStoresExportsUrlRewritesScopedKeyFieldsAndRebuildsLegacySchema(): void
    {
        $clientMock = $this->createMock(TypesenseClient::class);
        $clientMock->method('collectionExists')->with('categories')->willReturn(true);
        // Simulate legacy collection lacking store_ids and is_in_stock
        $clientMock->method('getCollection')->with('categories')->willReturn([
            'name' => 'categories',
            'fields' => [
                ['name' => 'id', 'type' => 'string'],
                ['name' => 'store_id', 'type' => 'int32'],
            ],
        ]);
        $clientMock->expects($this->once())->method('deleteCollection')->with('categories');
        $clientMock->expects($this->once())->method('createCollection')
            ->with($this->callback(static function (array $schema): bool {
                $names = array_column($schema['fields'] ?? [], 'name');
                return ($schema['name'] ?? '') === 'categories'
                    && in_array('store_ids', $names, true)
                    && in_array('is_in_stock', $names, true)
                    && in_array('allowed_customer_groups', $names, true);
            }));

        $importedDocs = [];
        $clientMock->expects($this->once())->method('importDocuments')
            ->with(
                'categories',
                $this->callback(static function (array $docs) use (&$importedDocs): bool {
                    $importedDocs = $docs;
                    return count($docs) === 2;
                }),
                'upsert'
            )
            ->willReturn(['success_count' => 2, 'failed_count' => 0]);

        $catRoot = $this->createStub(Category::class);
        $catRoot->method('getId')->willReturn(2);
        $catRoot->method('getName')->willReturn('Default Category');
        $catRoot->method('getLevel')->willReturn(1);
        $catRoot->method('getIsActive')->willReturn(true);

        $catMen = $this->createStub(Category::class);
        $catMen->method('getId')->willReturn(3);
        $catMen->method('getName')->willReturn('Men');
        $catMen->method('getParentId')->willReturn(2);
        $catMen->method('getLevel')->willReturn(2);
        $catMen->method('getIsActive')->willReturn(true);
        $catMen->method('getPath')->willReturn('1/2/3');
        $catMen->method('getData')->with('url_path')->willReturn('men-2');
        $catMen->method('getUrlKey')->willReturn('men-2');

        $catTops = $this->createStub(Category::class);
        $catTops->method('getId')->willReturn(4);
        $catTops->method('getName')->willReturn('Hoodies');
        $catTops->method('getParentId')->willReturn(3);
        $catTops->method('getLevel')->willReturn(3);
        $catTops->method('getIsActive')->willReturn(true);
        $catTops->method('getPath')->willReturn('1/2/3/4');
        $catTops->method('getData')->with('url_path')->willReturn('men-2/hoodies-3');
        $catTops->method('getUrlKey')->willReturn('hoodies-3');

        $catCollection = new class([$catRoot, $catMen, $catTops]) extends CategoryCollection {
            /** @var list<Category> */
            private array $itemsList;
            /** @param list<Category> $itemsList */
            public function __construct(array $itemsList)
            {
                $this->itemsList = $itemsList;
            }
            public function setStoreId($storeId)
            {
                return $this;
            }
            public function addAttributeToSelect($attribute, $joinType = false)
            {
                return $this;
            }
            public function getIterator(): \Traversable
            {
                return new \ArrayIterator($this->itemsList);
            }
        };

        $colFactory = $this->createStub(CategoryCollectionFactory::class);
        $colFactory->method('create')->willReturn($catCollection);

        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getId')->willReturn(1);
        $storeStub->method('getCode')->willReturn('default');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([$storeStub]);

        $queriedTables = [];
        $selectStub = $this->createStub(Select::class);
        $selectStub->method('from')->willReturnCallback(
            static function (mixed $name) use ($selectStub, &$queriedTables): Select {
                $queriedTables[] = is_string($name) ? $name : (string) reset($name);
                return $selectStub;
            }
        );
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('group')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($selectStub);
        $connection->method('isTableExists')->willReturnCallback(
            static fn(string $table): bool => in_array(
                $table,
                ['catalog_category_product_index_store1', 'url_rewrite', 'shared_catalog', 'customer_group'],
                true
            )
        );
        $connection->method('fetchAll')->willReturnCallback(
            static function () use (&$queriedTables): array {
                return match (end($queriedTables)) {
                    'catalog_category_product_index_store1' => [
                        ['category_id' => 3, 'cnt' => 42],
                        ['category_id' => 4, 'cnt' => 12],
                    ],
                    'url_rewrite' => [
                        // Category 3 has rewrite; category 4 intentionally omitted to verify .html suffix fallback
                        ['entity_id' => 3, 'request_path' => '/men-2.html'],
                    ],
                    'shared_catalog' => [['customer_group_id' => 4]],
                    'customer_group' => [['customer_group_id' => 0], ['customer_group_id' => 1]],
                    default => [],
                };
            }
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn('.html');

        $service = new CategoryIndexerService(
            $clientMock,
            new CategorySchema(),
            $colFactory,
            $storeManager,
            $this->createStub(LoggerInterface::class),
            $resourceConnection,
            $scopeConfig
        );

        $stats = $service->syncAllStores('default', false);

        $this->assertSame(['indexed' => 2, 'failed' => 0], $stats);
        $docsById = array_column($importedDocs, null, 'category_id');

        $this->assertSame('men-2.html', $docsById[3]['url_path']);
        $this->assertSame('men-2/hoodies-3.html', $docsById[4]['url_path']);
        $this->assertSame([1], $docsById[3]['store_ids']);
        $this->assertTrue($docsById[3]['is_in_stock']);
        $this->assertSame([0, 1, 4], $docsById[3]['allowed_customer_groups']);
        $this->assertSame(['Men', 'Hoodies'], $docsById[4]['path_names']);
    }
}
