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
use Magento\Framework\App\Area;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\App\Emulation;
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
        $this->assertIsFloat($result['alias_swap_ms']);
        $this->assertGreaterThanOrEqual(0.0, $result['alias_swap_ms']);
        $this->assertIsFloat($result['cleanup_ms']);
        $this->assertGreaterThanOrEqual(0.0, $result['cleanup_ms']);
        $this->assertIsFloat($result['peak_memory_mb']);
        $this->assertGreaterThan(0.0, $result['peak_memory_mb']);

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
        $this->assertSame(0.0, $result['alias_swap_ms']);
        $this->assertSame(0.0, $result['cleanup_ms']);
        $this->assertGreaterThan(0.0, $result['peak_memory_mb']);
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

    public function testReindexAllPrefetchesEachPageResetsCollectionFlagsAndClearsBatchCaches(): void
    {
        $mapperMock = $this->createMock(ProductDataMapper::class);
        $mapperMock->expects($this->exactly(2))
            ->method('prefetchForProducts')
            ->willReturnCallback(function (array $ids, int $websiteId): void {
                $this->assertSame(1, $websiteId);
                $this->assertContains($ids[0], [10, 20]);
            });
        $mapperMock->expects($this->exactly(2))->method('resetBatchCaches');
        $mapperMock->expects($this->once())->method('resetRuntimeCache');
        $mapperMock->method('map')
            ->willReturnCallback(static fn(Product $p): array => [
                'id' => (string) $p->getId(),
                'sku' => (string) $p->getSku(),
            ]);

        $p10 = $this->createProductStub(10, 'SKU-10');
        $p20 = $this->createProductStub(20, 'SKU-20');

        $currentPage = 1;
        $setFlagCalls = [];
        $fullCollection = $this->createStub(ProductCollection::class);
        $fullCollection->method('addAttributeToSelect')->willReturnSelf();
        $fullCollection->method('addFieldToFilter')->willReturnSelf();
        $fullCollection->method('addAttributeToFilter')->willReturnSelf();
        $fullCollection->method('addAttributeToSort')->willReturnSelf();
        $fullCollection->method('setPageSize')->willReturnSelf();
        $fullCollection->method('setCurPage')->willReturnCallback(
            function (int $page) use ($fullCollection, &$currentPage): ProductCollection {
                $currentPage = $page;
                return $fullCollection;
            }
        );
        $fullCollection->method('load')->willReturnSelf();
        $fullCollection->method('addMediaGalleryData')->willReturnSelf();
        $fullCollection->method('addTierPriceData')->willReturnSelf();
        $fullCollection->method('addCategoryIds')->willReturnSelf();
        $fullCollection->method('clear')->willReturnSelf();
        $fullCollection->method('setFlag')->willReturnCallback(
            function (string $flag, mixed $value = null) use ($fullCollection, &$setFlagCalls): ProductCollection {
                $setFlagCalls[] = [$flag, $value];
                return $fullCollection;
            }
        );
        $fullCollection->method('getSize')->willReturn(2);
        $fullCollection->method('getLastPageNumber')->willReturn(2);
        $fullCollection->method('getIterator')->willReturnCallback(
            static function () use (&$currentPage, $p10, $p20): \ArrayIterator {
                return new \ArrayIterator($currentPage === 1 ? [$p10] : [$p20]);
            }
        );

        $collectionFactoryMock = $this->createMock(ProductCollectionFactory::class);
        $collectionFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($fullCollection);

        $connectionMock = $this->createStub(AdapterInterface::class);
        $resourceMock = $this->createStub(ResourceConnection::class);
        $resourceMock->method('getConnection')->willReturn($connectionMock);
        $resourceMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $storeStub = $this->createStub(\Magento\Store\Model\Store::class);
        $storeStub->method('getCode')->willReturn('default');
        $storeStub->method('getWebsiteId')->willReturn(1);
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);
        $storeManagerStub->method('getStores')->willReturn([$storeStub]);

        $this->schemaStub->method('getSchema')
            ->willReturnCallback(static fn(string $name): array => ['name' => $name, 'fields' => []]);
        $this->clientMock->method('resolvePhysicalCollectionName')->willReturn('products_100');
        $this->clientMock->method('collectionExists')->willReturn(false);
        $this->clientMock->method('createCollection')->willReturn([]);
        $this->clientMock->method('importDocuments')
            ->willReturn(['success' => true, 'success_count' => 1, 'failed_count' => 0, 'items' => []]);
        $this->clientMock->method('getAlias')->willReturn(null);
        $this->clientMock->method('upsertAlias')->willReturn([]);

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $mapperMock,
            $collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $storeManagerStub,
            $resourceMock
        );

        $res = $service->reindexAll(true);
        $this->assertSame(2, $res['total']);
        $this->assertSame(2, $res['indexed']);
        $this->assertSame([
            ['has_stock_status_filter', true],
            ['media_gallery_added', false],
            ['tier_price_added', false],
            ['category_ids_added', false],
            ['media_gallery_added', false],
            ['tier_price_added', false],
            ['category_ids_added', false],
        ], $setFlagCalls);
    }

    /**
     * @param list<Product> $items
     * @param int|null $size
     */
    private function createProductCollectionStub(array $items, ?int $size = null): ProductCollection
    {
        $collectionStub = $this->createStub(ProductCollection::class);
        $collectionStub->method('setStoreId')->willReturnSelf();
        $collectionStub->method('addStoreFilter')->willReturnSelf();
        $collectionStub->method('addAttributeToSelect')->willReturnSelf();
        $collectionStub->method('addFieldToFilter')->willReturnSelf();
        $collectionStub->method('addAttributeToFilter')->willReturnSelf();
        $collectionStub->method('addAttributeToSort')->willReturnSelf();
        $collectionStub->method('addMediaGalleryData')->willReturnSelf();
        $collectionStub->method('addTierPriceData')->willReturnSelf();
        $collectionStub->method('addCategoryIds')->willReturnSelf();
        $collectionStub->method('setFlag')->willReturnSelf();
        $collectionStub->method('setPageSize')->willReturnSelf();
        $collectionStub->method('setCurPage')->willReturnSelf();
        $collectionStub->method('load')->willReturnSelf();
        $collectionStub->method('clear')->willReturnSelf();
        $collectionStub->method('getSize')->willReturn($size ?? count($items));
        $collectionStub->method('getLastPageNumber')->willReturn(1);
        $collectionStub->method('getIterator')->willReturnCallback(
            static fn(): \ArrayIterator => new \ArrayIterator($items)
        );

        return $collectionStub;
    }

    private function createProductStub(int $id, string $sku): Product
    {
        $productStub = $this->createStub(Product::class);
        $productStub->method('getId')->willReturn($id);
        $productStub->method('getSku')->willReturn($sku);

        return $productStub;
    }

    public function testReindexAllEmulatesEachActiveStorePartitionAndResetsMapperCaches(): void
    {
        $product = $this->createProductStub(55, 'MULTI-55');
        $activeStoreId = 1;
        $recordedStoreIds = [];

        $fullCollection = $this->createStub(ProductCollection::class);
        $fullCollection->method('setStoreId')->willReturnSelf();
        $fullCollection->method('addStoreFilter')->willReturnCallback(
            function (int $storeId) use ($fullCollection, &$activeStoreId, &$recordedStoreIds): ProductCollection {
                $activeStoreId = $storeId;
                $recordedStoreIds[] = $storeId;
                return $fullCollection;
            }
        );
        $fullCollection->method('addAttributeToSelect')->willReturnSelf();
        $fullCollection->method('addAttributeToFilter')->willReturnSelf();
        $fullCollection->method('addAttributeToSort')->willReturnSelf();
        $fullCollection->method('setPageSize')->willReturnSelf();
        $fullCollection->method('setCurPage')->willReturnSelf();
        $fullCollection->method('load')->willReturnSelf();
        $fullCollection->method('addMediaGalleryData')->willReturnSelf();
        $fullCollection->method('addTierPriceData')->willReturnSelf();
        $fullCollection->method('addCategoryIds')->willReturnSelf();
        $fullCollection->method('clear')->willReturnSelf();
        $fullCollection->method('setFlag')->willReturnSelf();
        $fullCollection->method('getSize')->willReturn(1);
        $fullCollection->method('getLastPageNumber')->willReturn(1);
        $fullCollection->method('getIterator')->willReturnCallback(
            static fn(): \ArrayIterator => new \ArrayIterator([$product])
        );

        $collectionFactoryMock = $this->createMock(ProductCollectionFactory::class);
        $collectionFactoryMock->expects($this->exactly(3))
            ->method('create')
            ->willReturn($fullCollection);

        $mapperMock = $this->createMock(ProductDataMapper::class);
        $mapperMock->expects($this->atLeast(6))->method('resetRuntimeCache');
        $mapperMock->expects($this->exactly(3))->method('prefetchForProducts');
        $mapperMock->expects($this->exactly(3))->method('resetBatchCaches');
        $mapperMock->method('map')->willReturnCallback(
            static function () use (&$activeStoreId): array {
                $name = match ($activeStoreId) {
                    2 => 'Producto ES',
                    3 => 'Produto PT',
                    default => 'Product EN',
                };
                return ['id' => '55', 'sku' => 'MULTI-55', 'name' => $name];
            }
        );

        $storeDefault = $this->createStub(StoreInterface::class);
        $storeDefault->method('getId')->willReturn(1);
        $storeDefault->method('getCode')->willReturn('default');
        $storeDefault->method('getWebsiteId')->willReturn(1);

        $storeEs = $this->createStub(StoreInterface::class);
        $storeEs->method('getId')->willReturn(2);
        $storeEs->method('getCode')->willReturn('es');
        $storeEs->method('getWebsiteId')->willReturn(1);

        $storePt = $this->createStub(StoreInterface::class);
        $storePt->method('getId')->willReturn(3);
        $storePt->method('getCode')->willReturn('pt');
        $storePt->method('getWebsiteId')->willReturn(1);

        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturnCallback(
            static fn(mixed $storeId = null): StoreInterface => match ($storeId) {
                2 => $storeEs,
                3 => $storePt,
                default => $storeDefault,
            }
        );
        $storeManagerStub->method('getStores')->willReturn([$storeDefault, $storeEs, $storePt]);

        $emulationSequence = [];
        $stopCount = 0;
        $emulationMock = $this->createMock(Emulation::class);
        $emulationMock->expects($this->exactly(3))
            ->method('startEnvironmentEmulation')
            ->willReturnCallback(
                static function (int $storeId, string $area, bool $force) use (&$emulationSequence): void {
                    $emulationSequence[] = [$storeId, $area, $force];
                }
            );
        $emulationMock->expects($this->exactly(3))
            ->method('stopEnvironmentEmulation')
            ->willReturnCallback(static function () use (&$stopCount): void {
                $stopCount++;
            });

        $connectionMock = $this->createStub(AdapterInterface::class);
        $resourceMock = $this->createStub(ResourceConnection::class);
        $resourceMock->method('getConnection')->willReturn($connectionMock);
        $resourceMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $this->schemaStub->method('getSchema')
            ->willReturnCallback(static fn(string $name): array => ['name' => $name, 'fields' => []]);
        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnCallback(static fn(string $name): string => $name);
        $this->clientMock->method('collectionExists')->willReturn(true);

        $writtenDocsByCollection = [];
        $this->clientMock->expects($this->exactly(4))
            ->method('importDocuments')
            ->willReturnCallback(
                static function (string $collectionName, array $batch) use (&$writtenDocsByCollection): array {
                    $writtenDocsByCollection[$collectionName] = $batch[0]['name'] ?? null;
                    return ['success' => true, 'success_count' => 1, 'failed_count' => 0, 'items' => []];
                }
            );

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $mapperMock,
            $collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $storeManagerStub,
            $resourceMock,
            null,
            $emulationMock
        );

        $res = $service->reindexAll(false);
        $this->assertSame(1, $res['total']);
        $this->assertSame(1, $res['indexed']);
        $this->assertSame(0, $res['failed']);
        $this->assertSame(3, $stopCount);
        $this->assertSame([1, 2, 3], $recordedStoreIds);
        $this->assertSame([
            [1, Area::AREA_FRONTEND, true],
            [2, Area::AREA_FRONTEND, true],
            [3, Area::AREA_FRONTEND, true],
        ], $emulationSequence);
        $this->assertSame('Product EN', $writtenDocsByCollection['products'] ?? null);
        $this->assertSame('Product EN', $writtenDocsByCollection['products_default'] ?? null);
        $this->assertSame('Producto ES', $writtenDocsByCollection['products_es'] ?? null);
        $this->assertSame('Produto PT', $writtenDocsByCollection['products_pt'] ?? null);
    }

    public function testReindexAllTargetedNonDefaultStoreUpdatesOnlyStorePartition(): void
    {
        $product = $this->createProductStub(77, 'ES-ONLY-77');
        $filteredStoreIds = [];

        $fullCollection = $this->createStub(ProductCollection::class);
        $fullCollection->method('setStoreId')->willReturnSelf();
        $fullCollection->method('addStoreFilter')->willReturnCallback(
            static function (int $storeId) use ($fullCollection, &$filteredStoreIds): ProductCollection {
                $filteredStoreIds[] = $storeId;
                return $fullCollection;
            }
        );
        $fullCollection->method('addAttributeToSelect')->willReturnSelf();
        $fullCollection->method('addAttributeToFilter')->willReturnSelf();
        $fullCollection->method('addAttributeToSort')->willReturnSelf();
        $fullCollection->method('setPageSize')->willReturnSelf();
        $fullCollection->method('setCurPage')->willReturnSelf();
        $fullCollection->method('load')->willReturnSelf();
        $fullCollection->method('addMediaGalleryData')->willReturnSelf();
        $fullCollection->method('addTierPriceData')->willReturnSelf();
        $fullCollection->method('addCategoryIds')->willReturnSelf();
        $fullCollection->method('clear')->willReturnSelf();
        $fullCollection->method('setFlag')->willReturnSelf();
        $fullCollection->method('getSize')->willReturn(1);
        $fullCollection->method('getLastPageNumber')->willReturn(1);
        $fullCollection->method('getIterator')->willReturnCallback(
            static fn(): \ArrayIterator => new \ArrayIterator([$product])
        );

        $collectionFactoryMock = $this->createMock(ProductCollectionFactory::class);
        $collectionFactoryMock->expects($this->once())->method('create')->willReturn($fullCollection);

        $mapperMock = $this->createStub(ProductDataMapper::class);
        $mapperMock->method('map')->willReturn(['id' => '77', 'sku' => 'ES-ONLY-77', 'name' => 'Producto ES']);

        $storeDefault = $this->createStub(StoreInterface::class);
        $storeDefault->method('getId')->willReturn(1);
        $storeDefault->method('getCode')->willReturn('default');
        $storeDefault->method('getWebsiteId')->willReturn(1);

        $storeEs = $this->createStub(StoreInterface::class);
        $storeEs->method('getId')->willReturn(2);
        $storeEs->method('getCode')->willReturn('es');
        $storeEs->method('getWebsiteId')->willReturn(1);

        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturnCallback(
            static fn(mixed $storeId = null): StoreInterface => $storeId === 2 ? $storeEs : $storeDefault
        );
        $storeManagerStub->method('getStores')->willReturn([$storeDefault, $storeEs]);

        $emulationMock = $this->createMock(Emulation::class);
        $emulationMock->expects($this->once())
            ->method('startEnvironmentEmulation')
            ->with(2, Area::AREA_FRONTEND, true);
        $emulationMock->expects($this->once())->method('stopEnvironmentEmulation');

        $connectionMock = $this->createStub(AdapterInterface::class);
        $resourceMock = $this->createStub(ResourceConnection::class);
        $resourceMock->method('getConnection')->willReturn($connectionMock);
        $resourceMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $this->schemaStub->method('getSchema')
            ->willReturnCallback(static fn(string $name): array => ['name' => $name, 'fields' => []]);
        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnMap([['products_es', 'products_es_100']]);
        $this->clientMock->method('collectionExists')->willReturn(false);

        $createdCols = [];
        $this->clientMock->expects($this->once())
            ->method('createCollection')
            ->willReturnCallback(static function (array $schema) use (&$createdCols): array {
                $createdCols[] = (string) $schema['name'];
                return $schema;
            });

        $importedCols = [];
        $this->clientMock->expects($this->once())
            ->method('importDocuments')
            ->willReturnCallback(static function (string $col) use (&$importedCols): array {
                $importedCols[] = $col;
                return ['success' => true, 'success_count' => 1, 'failed_count' => 0, 'items' => []];
            });

        $swappedAliases = [];
        $this->clientMock->method('getAlias')
            ->willReturnMap([
                ['products_es', ['name' => 'products_es', 'collection_name' => 'products_es_100']],
            ]);
        $this->clientMock->method('copyCollectionRules')->willReturn(['synonyms' => 0, 'overrides' => 0]);
        $this->clientMock->expects($this->once())
            ->method('upsertAlias')
            ->willReturnCallback(static function (string $alias, string $target) use (&$swappedAliases): array {
                $swappedAliases[$alias] = $target;
                return ['name' => $alias, 'collection_name' => $target];
            });
        $this->clientMock->expects($this->once())
            ->method('deleteCollection')
            ->with('products_es_100')
            ->willReturn(true);

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $mapperMock,
            $collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $storeManagerStub,
            $resourceMock,
            null,
            $emulationMock
        );

        $res = $service->reindexAll(true, 'es');
        $this->assertSame(1, $res['indexed']);
        $this->assertSame([2], $filteredStoreIds);
        $this->assertCount(1, $createdCols);
        $this->assertStringStartsWith('products_es_', $createdCols[0]);
        $this->assertSame($createdCols[0], $importedCols[0]);
        $this->assertArrayNotHasKey('products', $swappedAliases);
        $this->assertSame($createdCols[0], $swappedAliases['products_es'] ?? null);
    }

    public function testReindexAllRespectsMultiWebsiteStoreIsolation(): void
    {
        $product = $this->createProductStub(88, 'MULTI-WEB-88');
        $fullCollection = $this->createProductCollectionStub([$product], 1);

        $collectionFactoryMock = $this->createStub(ProductCollectionFactory::class);
        $collectionFactoryMock->method('create')->willReturn($fullCollection);

        $prefetchedWebsites = [];
        $mapperMock = $this->createMock(ProductDataMapper::class);
        $mapperMock->expects($this->exactly(2))
            ->method('prefetchForProducts')
            ->willReturnCallback(
                static function (array $ids, int $websiteId) use (&$prefetchedWebsites): void {
                    $prefetchedWebsites[] = $websiteId;
                }
            );
        $mapperMock->method('map')->willReturn(['id' => '88', 'sku' => 'MULTI-WEB-88', 'name' => 'Multi Web']);

        $storeB2c = $this->createStub(StoreInterface::class);
        $storeB2c->method('getId')->willReturn(1);
        $storeB2c->method('getCode')->willReturn('default');
        $storeB2c->method('getWebsiteId')->willReturn(1);

        $storeB2b = $this->createStub(StoreInterface::class);
        $storeB2b->method('getId')->willReturn(4);
        $storeB2b->method('getCode')->willReturn('b2b');
        $storeB2b->method('getWebsiteId')->willReturn(2);

        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturnCallback(
            static fn(mixed $storeId = null): StoreInterface => $storeId === 4 ? $storeB2b : $storeB2c
        );
        $storeManagerStub->method('getStores')->willReturn([$storeB2c, $storeB2b]);

        $emulationMock = $this->createStub(Emulation::class);
        $connectionMock = $this->createStub(AdapterInterface::class);
        $resourceMock = $this->createStub(ResourceConnection::class);
        $resourceMock->method('getConnection')->willReturn($connectionMock);
        $resourceMock->method('getTableName')->willReturnArgument(0);
        $connectionMock->method('isTableExists')->willReturn(false);

        $this->clientMock->method('resolvePhysicalCollectionName')
            ->willReturnCallback(static fn(string $name): string => $name);
        $this->clientMock->method('collectionExists')->willReturn(true);
        $this->clientMock->method('importDocuments')
            ->willReturn(['success' => true, 'success_count' => 1, 'failed_count' => 0, 'items' => []]);

        $service = new IndexerService(
            $this->clientMock,
            $this->schemaStub,
            $mapperMock,
            $collectionFactoryMock,
            $this->configStub,
            $this->loggerStub,
            $storeManagerStub,
            $resourceMock,
            null,
            $emulationMock
        );

        $service->reindexAll(false);
        $this->assertSame([1, 2], $prefetchedWebsites);
    }
}
