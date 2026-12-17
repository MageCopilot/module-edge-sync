<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Schema\ProductSchema;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\ProductDataMapper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class IndexerServiceTest extends TestCase
{
    private TypesenseClient&MockObject $clientMock;
    private ProductSchema&Stub $schemaStub;
    private ProductDataMapper&Stub $mapperMock;
    private ProductCollectionFactory&MockObject $collectionFactoryMock;
    private Config&Stub $configStub;
    private LoggerInterface $loggerStub;
    private StoreManagerInterface $storeManagerStub;
    private ResourceConnection&Stub $resourceConnectionMock;
    private IndexerService $service;

    protected function setUp(): void
    {
        $this->clientMock = $this->createMock(TypesenseClient::class);
        $this->schemaStub = $this->createStub(ProductSchema::class);
        $this->mapperMock = $this->createStub(ProductDataMapper::class);
        $this->collectionFactoryMock = $this->createMock(ProductCollectionFactory::class);
        $this->configStub = $this->createStub(Config::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $this->resourceConnectionMock = $this->createStub(ResourceConnection::class);

        $this->configStub->method('getCollectionName')->willReturn('products');
        $this->configStub->method('getBatchSize')->willReturn(250);

        $defaultStore = $this->createStub(StoreInterface::class);
        $defaultStore->method('getCode')->willReturn('default');
        $this->storeManagerStub->method('getStores')->willReturn([$defaultStore]);

        $this->service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $this->mapperMock,
            $this->collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $this->storeManagerStub,
            $this->resourceConnectionMock
        );
    }

    public function testReindexListReturnsZeroOnEmptyArray(): void
    {
        $result = $this->service->reindexList([]);
        $this->assertSame(['indexed' => 0, 'deleted' => 0, 'failed' => 0], $result);
    }

    public function testReindexIdsCallsReindexList(): void
    {
        $result = $this->service->reindexIds([]);
        $this->assertSame(['indexed' => 0, 'deleted' => 0, 'failed' => 0], $result);
    }

    public function testReindexListPurgesDeletedOrDisabledProductsFromTypesense(): void
    {
        // Setup empty collection returning 0 products for requested ID 99 (simulating deletion/disablement)
        $collectionMock = $this->createProductCollectionStub([]);
        $this->collectionFactoryMock->method('create')->willReturn($collectionMock);

        $this->clientMock->method('collectionExists')->willReturn(true);

        // Expect deleteDocument called for ID 99 on 'products' and 'products_default'
        $this->clientMock->expects($this->exactly(2))
            ->method('deleteDocument')
            ->with($this->logicalOr('products', 'products_default'), '99')
            ->willReturn(true);

        $result = $this->service->reindexList([99]);

        $this->assertSame(0, $result['indexed']);
        $this->assertSame(1, $result['deleted']);
        $this->assertSame(0, $result['failed']);
    }

    public function testResolveParentProductIdsQueriesRelations(): void
    {
        $connectionMock = $this->createStub(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);

        $selectMock = $this->createStub(Select::class);
        $selectMock->method('from')->willReturnSelf();
        $selectMock->method('where')->willReturnSelf();

        $connectionMock->method('select')->willReturn($selectMock);
        $connectionMock->method('fetchCol')
            ->willReturnOnConsecutiveCalls(
                ['10', '11'], // super link parents
                ['20'],       // bundle parents
                ['30']        // grouped parents
            );

        $parentIds = $this->service->resolveParentProductIds([1, 2]);

        $this->assertEquals([10, 11, 20, 30], $parentIds);
    }

    public function testSwapAliasSafelySwapsExistingAliasAndDeletesOldPhysical(): void
    {
        $events = [];

        $this->clientMock->expects($this->once())
            ->method('getAlias')
            ->with('products')
            ->willReturn(['name' => 'products', 'collection_name' => 'products_100']);

        $this->clientMock->expects($this->once())
            ->method('copyCollectionRules')
            ->with('products_100', 'products_200')
            ->willReturnCallback(function () use (&$events): array {
                $events[] = 'copyRules';
                return ['synonyms' => 1, 'overrides' => 1];
            });

        $this->clientMock->expects($this->once())
            ->method('upsertAlias')
            ->with('products', 'products_200')
            ->willReturnCallback(function () use (&$events): array {
                $events[] = 'upsertAlias';
                return ['name' => 'products', 'collection_name' => 'products_200'];
            });

        $this->clientMock->expects($this->once())
            ->method('deleteCollection')
            ->with('products_100')
            ->willReturnCallback(function () use (&$events): bool {
                $events[] = 'deleteOld';
                return true;
            });

        $this->service->swapAliasSafely('products', 'products_200');
        $this->assertSame(['copyRules', 'upsertAlias', 'deleteOld'], $events);
    }

    public function testSwapAliasSafelyMigratesLegacyPhysicalCollectionWithoutAlias(): void
    {
        $events = [];

        $this->clientMock->expects($this->once())
            ->method('getAlias')
            ->with('products')
            ->willReturn(null);

        $this->clientMock->expects($this->once())
            ->method('collectionExists')
            ->with('products')
            ->willReturn(true);

        $this->clientMock->expects($this->once())
            ->method('copyCollectionRules')
            ->with('products', 'products_200')
            ->willReturnCallback(function () use (&$events): array {
                $events[] = 'copyRules';
                return ['synonyms' => 2, 'overrides' => 0];
            });

        $this->clientMock->expects($this->once())
            ->method('deleteCollection')
            ->with('products')
            ->willReturnCallback(function () use (&$events): bool {
                $events[] = 'deleteLegacy';
                return true;
            });

        $this->clientMock->expects($this->once())
            ->method('upsertAlias')
            ->with('products', 'products_200')
            ->willReturnCallback(function () use (&$events): array {
                $events[] = 'upsertAlias';
                return ['name' => 'products', 'collection_name' => 'products_200'];
            });

        $this->service->swapAliasSafely('products', 'products_200');
        $this->assertSame(['copyRules', 'deleteLegacy', 'upsertAlias'], $events);
    }

    public function testSwapAliasSafelyBootstrapsAliasWhenNothingExists(): void
    {
        $this->clientMock->expects($this->once())
            ->method('getAlias')
            ->with('products')
            ->willReturn(null);

        $this->clientMock->expects($this->once())
            ->method('collectionExists')
            ->with('products')
            ->willReturn(false);

        $this->clientMock->expects($this->never())->method('copyCollectionRules');
        $this->clientMock->expects($this->never())->method('deleteCollection');
        $this->clientMock->expects($this->once())
            ->method('upsertAlias')
            ->with('products', 'products_200')
            ->willReturn(['name' => 'products', 'collection_name' => 'products_200']);

        $this->service->swapAliasSafely('products', 'products_200');
    }

    public function testReindexAllRecreateAppliesDeltaCatchUpAndSwapsAtomically(): void
    {
        $connectionMock = $this->createStub(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(true);

        $selectMock = $this->createStub(Select::class);
        $selectMock->method('from')->willReturnSelf();
        $selectMock->method('where')->willReturnSelf();
        $selectMock->method('distinct')->willReturnSelf();
        $connectionMock->method('select')->willReturn($selectMock);

        // Initial max version_id in typesense_products_cl = 50
        $connectionMock->method('fetchOne')->willReturn('50');

        $capturedWhereParams = [];
        $selectMock->method('where')->willReturnCallback(
            function (string $cond, mixed $value = null) use ($selectMock, &$capturedWhereParams): Select {
                $capturedWhereParams[] = [$cond, $value];
                return $selectMock;
            }
        );

        // Delta queries:
        // 1) catalog_product_entity updated_at >= $startedAtDb -> [12]
        // 2) typesense_products_cl version_id > 50 -> [13] (deleted/disabled mid-rebuild)
        // 3) magecopilot_edgesync_failure updated_at >= $startedAtDb -> [14]
        // 4..6) resolveParentProductIds([12, 13, 14]) -> [], [], []
        $connectionMock->method('fetchCol')
            ->willReturnOnConsecutiveCalls(
                ['12'],
                ['13'],
                ['14'],
                [],
                [],
                []
            );

        $p10 = $this->createProductStub(10, 'SKU-10');
        $p12 = $this->createProductStub(12, 'SKU-12');
        $p14 = $this->createProductStub(14, 'SKU-14');

        $fullCollection = $this->createProductCollectionStub([$p10], 1);
        $deltaCollection = $this->createProductCollectionStub([$p12, $p14], 2);

        $this->collectionFactoryMock->expects($this->exactly(2))
            ->method('create')
            ->willReturnOnConsecutiveCalls($fullCollection, $deltaCollection);

        $this->mapperMock->method('map')
            ->willReturnCallback(static fn(Product $p): array => [
                'id' => (string) $p->getId(),
                'sku' => (string) $p->getSku(),
            ]);

        $this->schemaStub->method('getSchema')
            ->willReturnCallback(static fn(string $name): array => ['name' => $name, 'fields' => []]);

        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnMap([
                ['products', 'products_100'],
                ['products_default', 'products_default_100'],
            ]);
        $this->clientMock->method('collectionExists')->willReturn(false);

        $createdCollections = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('createCollection')
            ->willReturnCallback(function (array $schema) use (&$createdCollections): array {
                $createdCollections[] = (string) $schema['name'];
                return $schema;
            });

        $importedInto = [];
        $this->clientMock->expects($this->exactly(4))
            ->method('importDocuments')
            ->willReturnCallback(function (string $col, array $docs) use (&$importedInto): array {
                $importedInto[] = [$col, array_column($docs, 'id')];
                return ['success' => true, 'success_count' => count($docs), 'failed_count' => 0, 'items' => []];
            });

        // Product 13 was disabled/deleted mid-rebuild -> must be deleted from both new physical collections
        $deletedFrom = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('deleteDocument')
            ->willReturnCallback(function (string $col, string $id) use (&$deletedFrom): bool {
                $deletedFrom[] = [$col, $id];
                return true;
            });

        $this->clientMock->method('getAlias')
            ->willReturnMap([
                ['products', ['name' => 'products', 'collection_name' => 'products_100']],
                ['products_default', ['name' => 'products_default', 'collection_name' => 'products_default_100']],
            ]);

        $this->clientMock->expects($this->exactly(2))
            ->method('copyCollectionRules')
            ->willReturn(['synonyms' => 0, 'overrides' => 0]);

        $swappedAliases = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('upsertAlias')
            ->willReturnCallback(function (string $alias, string $target) use (&$swappedAliases): array {
                $swappedAliases[$alias] = $target;
                return ['name' => $alias, 'collection_name' => $target];
            });

        $deletedCollections = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('deleteCollection')
            ->willReturnCallback(function (string $col) use (&$deletedCollections): bool {
                $deletedCollections[] = $col;
                return true;
            });

        $result = $this->service->reindexAll(true);

        $this->assertSame(1, $result['total']);
        $this->assertSame(3, $result['indexed']); // 1 full + 2 delta active
        $this->assertSame(0, $result['failed']);

        $this->assertCount(2, $createdCollections);
        $this->assertStringStartsWith('products_', $createdCollections[0]);
        $this->assertStringStartsWith('products_default_', $createdCollections[1]);

        $this->assertSame($createdCollections[0], $swappedAliases['products']);
        $this->assertSame($createdCollections[1], $swappedAliases['products_default']);
        $this->assertSame(['products_100', 'products_default_100'], $deletedCollections);

        // Verify delta catch-up pushed [12, 14] and purged 13 from new physical targets
        $this->assertSame([$createdCollections[0], ['10']], $importedInto[0]);
        $this->assertSame([$createdCollections[1], ['10']], $importedInto[1]);
        $this->assertSame([$createdCollections[0], ['12', '14']], $importedInto[2]);
        $this->assertSame([$createdCollections[1], ['12', '14']], $importedInto[3]);
        $this->assertSame([[$createdCollections[0], '13'], [$createdCollections[1], '13']], $deletedFrom);

        // Verify updated_at >= $startedAtDb filter was issued
        $updatedAtConditionFound = false;
        foreach ($capturedWhereParams as [$cond, $val]) {
            if ($cond === 'updated_at >= ?'
                && is_string($val)
                && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $val)
            ) {
                $updatedAtConditionFound = true;
                break;
            }
        }
        $this->assertTrue($updatedAtConditionFound);
    }

    public function testReindexAllAbortsBeforeSwapAndPreservesLiveCollectionOnFailure(): void
    {
        $connectionMock = $this->createStub(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $p10 = $this->createProductStub(10, 'SKU-10');
        $p11 = $this->createProductStub(11, 'SKU-11');
        $fullCollection = $this->createProductCollectionStub([$p10, $p11], 2);
        $this->collectionFactoryMock->method('create')->willReturn($fullCollection);

        // Mapping throws on every product -> total=2, indexed=0, failed=2 (> threshold)
        $this->mapperMock->method('map')->willThrowException(new \RuntimeException('Mapper error'));

        $this->schemaStub->method('getSchema')
            ->willReturnCallback(static fn(string $name): array => ['name' => $name, 'fields' => []]);
        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnMap([
                ['products', 'products_100'],
                ['products_default', 'products_default_100'],
            ]);
        $this->clientMock->method('collectionExists')->willReturn(false);

        $createdTemp = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('createCollection')
            ->willReturnCallback(function (array $schema) use (&$createdTemp): array {
                $createdTemp[] = (string) $schema['name'];
                return $schema;
            });

        // Must NEVER swap aliases
        $this->clientMock->expects($this->never())->method('upsertAlias');

        // Must clean up ONLY the newly created temporary collections (preserving live products_100)
        $cleanedUp = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('deleteCollection')
            ->willReturnCallback(function (string $col) use (&$cleanedUp): bool {
                $cleanedUp[] = $col;
                return true;
            });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Blue-Green rebuild aborted before alias swap');

        try {
            $this->service->reindexAll(true);
        } finally {
            $this->assertSame($createdTemp, $cleanedUp);
        }
    }

    public function testReindexAllIncrementalWithoutRecreateUsesResolvedPhysicalCollections(): void
    {
        $connectionMock = $this->createStub(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $p10 = $this->createProductStub(10, 'SKU-10');
        $fullCollection = $this->createProductCollectionStub([$p10], 1);
        $this->collectionFactoryMock->method('create')->willReturn($fullCollection);
        $this->mapperMock->method('map')->willReturn(['id' => '10', 'sku' => 'SKU-10']);

        $this->clientMock->method('collectionExists')->willReturn(true);
        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnMap([
                ['products', 'products_100'],
                ['products_default', 'products_default_100'],
            ]);

        $this->clientMock->expects($this->never())->method('createCollection');
        $this->clientMock->expects($this->never())->method('upsertAlias');
        $this->clientMock->expects($this->never())->method('deleteCollection');

        $importedCols = [];
        $this->clientMock->expects($this->exactly(2))
            ->method('importDocuments')
            ->willReturnCallback(function (string $col, array $docs) use (&$importedCols): array {
                $importedCols[] = $col;
                return ['success' => true, 'success_count' => count($docs), 'failed_count' => 0, 'items' => []];
            });

        $result = $this->service->reindexAll(false);
        $this->assertSame(1, $result['indexed']);
        $this->assertSame(['products_100', 'products_default_100'], $importedCols);
    }

    public function testReindexAllSwapsAllMultiStoreAliasesBeforeDeletingOldCollections(): void
    {
        $esStore = $this->createStub(StoreInterface::class);
        $esStore->method('getCode')->willReturn('es');
        $defaultStore = $this->createStub(StoreInterface::class);
        $defaultStore->method('getCode')->willReturn('default');

        $storeManagerMulti = $this->createStub(StoreManagerInterface::class);
        $storeManagerMulti->method('getStores')->willReturn([$defaultStore, $esStore]);

        $lockManagerMock = $this->createMock(LockManagerInterface::class);
        $lockManagerMock->expects($this->once())
            ->method('lock')
            ->with(IndexerService::REBUILD_LOCK_NAME, 0)
            ->willReturn(true);
        $lockManagerMock->expects($this->once())
            ->method('unlock')
            ->with(IndexerService::REBUILD_LOCK_NAME)
            ->willReturn(true);

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $this->mapperMock,
            $this->collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $storeManagerMulti,
            $this->resourceConnectionMock,
            $lockManagerMock
        );

        $connectionMock = $this->createStub(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $p10 = $this->createProductStub(10, 'SKU-10');
        $fullCollection = $this->createProductCollectionStub([$p10], 1);
        $this->collectionFactoryMock->method('create')->willReturn($fullCollection);
        $this->mapperMock->method('map')->willReturn(['id' => '10', 'sku' => 'SKU-10']);

        $this->schemaStub->method('getSchema')
            ->willReturnCallback(static fn(string $name): array => ['name' => $name, 'fields' => []]);
        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnMap([
                ['products', 'products_100'],
                ['products_default', 'products_default_100'],
                ['products_es', 'products_es_100'],
            ]);
        $this->clientMock->method('collectionExists')->willReturn(false);
        $this->clientMock->method('createCollection')->willReturn([]);
        $this->clientMock->method('importDocuments')
            ->willReturn(['success' => true, 'success_count' => 1, 'failed_count' => 0, 'items' => []]);
        $this->clientMock->method('getAlias')
            ->willReturnMap([
                ['products', ['name' => 'products', 'collection_name' => 'products_100']],
                ['products_default', ['name' => 'products_default', 'collection_name' => 'products_default_100']],
                ['products_es', ['name' => 'products_es', 'collection_name' => 'products_es_100']],
            ]);
        $this->clientMock->method('copyCollectionRules')->willReturn(['synonyms' => 0, 'overrides' => 0]);

        $callSequence = [];
        $this->clientMock->expects($this->exactly(3))
            ->method('upsertAlias')
            ->willReturnCallback(function (string $alias, string $target) use (&$callSequence): array {
                $callSequence[] = 'upsert:' . $alias;
                return ['name' => $alias, 'collection_name' => $target];
            });

        $this->clientMock->expects($this->exactly(3))
            ->method('deleteCollection')
            ->willReturnCallback(function (string $col) use (&$callSequence): bool {
                $callSequence[] = 'delete:' . $col;
                return true;
            });

        $service->reindexAll(true);

        // All 3 aliases must flip back-to-back BEFORE any old physical collection is deleted
        $this->assertSame([
            'upsert:products',
            'upsert:products_default',
            'upsert:products_es',
            'delete:products_100',
            'delete:products_default_100',
            'delete:products_es_100',
        ], $callSequence);
    }

    public function testReindexAllAbortsImmediatelyWhenDistributedLockIsHeld(): void
    {
        $lockManagerMock = $this->createMock(LockManagerInterface::class);
        $lockManagerMock->expects($this->once())
            ->method('lock')
            ->with(IndexerService::REBUILD_LOCK_NAME, 0)
            ->willReturn(false);
        $lockManagerMock->expects($this->never())->method('unlock');

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $this->mapperMock,
            $this->collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $this->storeManagerStub,
            $this->resourceConnectionMock,
            $lockManagerMock
        );

        $connectionMock = $this->createStub(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $this->clientMock->expects($this->never())->method('createCollection');
        $this->clientMock->expects($this->never())->method('upsertAlias');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Another Blue-Green Typesense rebuild is already in progress');
        $service->reindexAll(true);
    }

    public function testReindexListResetsMapperRuntimeCacheBeforeMapping(): void
    {
        $mapperMock = $this->createMock(ProductDataMapper::class);
        $mapperMock->expects($this->once())->method('resetRuntimeCache');
        $mapperMock->method('map')->willReturn(['id' => '99', 'sku' => 'SKU-99']);

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $mapperMock,
            $this->collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $this->storeManagerStub,
            $this->resourceConnectionMock
        );

        $this->clientMock->method('collectionExists')->willReturn(true);
        $this->clientMock->method('importDocuments')->willReturn([
            'success' => true,
            'success_count' => 1,
            'failed_count' => 0,
            'items' => [],
        ]);

        $product = $this->createProductStub(99, 'SKU-99');
        $collection = $this->createProductCollectionStub([$product]);
        $this->collectionFactoryMock->method('create')->willReturn($collection);

        $res = $service->reindexList([99]);
        $this->assertSame(1, $res['indexed']);
    }

    /**
     * @param list<Product> $items
     * @param int|null $size
     */
    private function createProductCollectionStub(array $items, ?int $size = null): ProductCollection
    {
        $collectionStub = $this->createStub(ProductCollection::class);
        $collectionStub->method('addAttributeToSelect')->willReturnSelf();
        $collectionStub->method('addFieldToFilter')->willReturnSelf();
        $collectionStub->method('addAttributeToFilter')->willReturnSelf();
        $collectionStub->method('addMediaGalleryData')->willReturnSelf();
        $collectionStub->method('addTierPriceData')->willReturnSelf();
        $collectionStub->method('setPageSize')->willReturnSelf();
        $collectionStub->method('setCurPage')->willReturnSelf();
        $collectionStub->method('load')->willReturnSelf();
        $collectionStub->method('clear')->willReturnSelf();
        $collectionStub->method('getSize')->willReturn($size ?? count($items));
        $collectionStub->method('getLastPageNumber')->willReturn(1);
        $collectionStub->method('getIterator')->willReturn(new \ArrayIterator($items));

        return $collectionStub;
    }

    private function createProductStub(int $id, string $sku): Product
    {
        $productStub = $this->createStub(Product::class);
        $productStub->method('getId')->willReturn($id);
        $productStub->method('getSku')->willReturn($sku);

        return $productStub;
    }
}
