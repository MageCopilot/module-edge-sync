<?php

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Queue;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Exception\PoisonMessageException;
use MageCopilot\EdgeSync\Exception\TransientSyncException;
use MageCopilot\EdgeSync\Model\Client\TypesenseClient;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Service\FailureRecorder;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\RelationResolver;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class ConsumerTest extends TestCase
{
    private TypesenseClient&MockObject $typesenseClientMock;
    private Config&Stub $configStub;
    private RelationResolver&MockObject $relationResolverMock;
    private Publisher&MockObject $publisherMock;
    private FailureRecorder&MockObject $failureRecorderMock;
    private TransientBufferInterface&MockObject $transientBufferMock;
    private IsProductSalableInterface&MockObject $isSalableMock;
    private GetProductSalableQtyInterface&MockObject $salableQtyMock;
    private LoggerInterface&MockObject $loggerMock;
    private IndexerService&MockObject $indexerServiceMock;
    private StockResolverInterface&MockObject $stockResolverMock;
    private Consumer $consumer;

    protected function setUp(): void
    {
        $this->typesenseClientMock = $this->createMock(TypesenseClient::class);
        $this->configStub = $this->createStub(Config::class);
        $this->configStub->method('getCollectionName')->willReturn('products');

        $this->relationResolverMock = $this->createMock(RelationResolver::class);
        $this->publisherMock = $this->createMock(Publisher::class);
        $this->failureRecorderMock = $this->createMock(FailureRecorder::class);
        $this->transientBufferMock = $this->createMock(TransientBufferInterface::class);
        $this->isSalableMock = $this->createMock(IsProductSalableInterface::class);
        $this->salableQtyMock = $this->createMock(GetProductSalableQtyInterface::class);
        $this->loggerMock = $this->createMock(LoggerInterface::class);
        $this->indexerServiceMock = $this->createMock(IndexerService::class);
        $this->stockResolverMock = $this->createMock(StockResolverInterface::class);

        $this->consumer = $this->createConsumer($this->indexerServiceMock, $this->stockResolverMock);
    }

    private function createConsumer(
        ?IndexerService $indexerService,
        ?StockResolverInterface $stockResolver,
        ?StoreManagerInterface $storeManager = null
    ): Consumer {
        return new Consumer(
            $this->typesenseClientMock,
            $this->configStub,
            $this->relationResolverMock,
            $this->publisherMock,
            $this->failureRecorderMock,
            $this->transientBufferMock,
            $this->isSalableMock,
            $this->salableQtyMock,
            $this->loggerMock,
            $indexerService,
            $stockResolver,
            $storeManager
        );
    }

    public function testBatchOf500SkusExecutesTwoResolutionQueriesAndOneUpdateAndCoalescesParents(): void
    {
        $skus = [];
        $skuMap = [];
        $childIds = [];
        for ($i = 1; $i <= 500; $i++) {
            $sku = 'SKU-' . $i;
            $skus[] = $sku;
            $skuMap[$sku] = $i;
            $childIds[] = $i;
        }

        $stockMock = $this->createStub(StockInterface::class);
        $stockMock->method('getStockId')->willReturn(3);
        $this->stockResolverMock->expects($this->once())
            ->method('execute')
            ->with(SalesChannelInterface::TYPE_WEBSITE, 'eu_store')
            ->willReturn($stockMock);

        $this->relationResolverMock->expects($this->once())
            ->method('resolveIds')
            ->with($skus)
            ->willReturn($skuMap);

        $this->relationResolverMock->expects($this->once())
            ->method('resolveParentIds')
            ->with($childIds)
            ->willReturn([9001, 9002]);

        $this->isSalableMock->expects($this->exactly(500))
            ->method('execute')
            ->with($this->callback(static fn (mixed $v): bool => is_string($v)), 3)
            ->willReturn(true);
        $this->salableQtyMock->expects($this->exactly(500))
            ->method('execute')
            ->with($this->callback(static fn (mixed $v): bool => is_string($v)), 3)
            ->willReturn(12.0);

        $beforeMs = (int) round(microtime(true) * 1000) - 5;
        $this->typesenseClientMock->expects($this->once())
            ->method('updateDocuments')
            ->with(
                'products',
                $this->callback(function (array $docs) use ($beforeMs): bool {
                    return count($docs) === 500
                        && $docs[0]['id'] === '1'
                        && $docs[0]['sku'] === 'SKU-1'
                        && $docs[0]['updated_at_ms'] >= $beforeMs;
                })
            )
            ->willReturn([
                'success' => true,
                'success_count' => 500,
                'failed_count' => 0,
                'items' => [],
            ]);

        $this->publisherMock->expects($this->once())
            ->method('publishProductSync')
            ->with($this->callback(static function (array $payload): bool {
                return ($payload['parent_ids'] ?? null) === [9001, 9002]
                    && ($payload['reason'] ?? null) === 'child_stock_change'
                    && isset($payload['updated_at_ms'])
                    && is_int($payload['updated_at_ms']);
            }));

        $this->indexerServiceMock->expects($this->never())->method('reindexList');
        $this->loggerMock->expects($this->once())->method('debug');

        $payload = json_encode([
            'skus' => $skus,
            'sales_channel_type' => SalesChannelInterface::TYPE_WEBSITE,
            'sales_channel_code' => 'eu_store',
            'updated_at_ms' => 1000, // stale payload timestamp must be ignored (H8)
        ], JSON_THROW_ON_ERROR);

        $this->consumer->processMessage($payload);
    }

    public function testMalformedPayloadRecordsFailureAndThrowsPoisonMessageException(): void
    {
        $raw = '{"bad": true}';

        $this->failureRecorderMock->expects($this->once())
            ->method('record')
            ->with(
                Consumer::TOPIC_STOCK_UPDATE,
                FailureRecorder::ERROR_CLASS_POISON,
                PoisonMessageException::CODE_MALFORMED_PAYLOAD,
                null,
                null,
                $this->callback(static fn (mixed $v): bool => is_string($v)),
                $raw
            );

        $this->expectException(PoisonMessageException::class);
        $this->consumer->processMessage($raw);
    }

    public function testPartialTypesenseImportFailureRecordsNFailuresWithoutThrowing(): void
    {
        $raw = '{"skus":["SKU-1","SKU-2","SKU-3"]}';

        $this->relationResolverMock->method('resolveIds')->willReturn([
            'SKU-1' => 10,
            'SKU-2' => 20,
            'SKU-3' => 30,
        ]);
        $this->relationResolverMock->method('resolveParentIds')->willReturn([]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(5.0);

        $this->typesenseClientMock->expects($this->once())
            ->method('updateDocuments')
            ->willReturn([
                'success' => false,
                'success_count' => 1,
                'failed_count' => 2,
                'items' => [
                    ['success' => true],
                    ['success' => false, 'error' => 'Field salable_qty must be float'],
                    ['success' => false, 'error' => 'Document id 30 not found'],
                ],
            ]);

        $recordedSkus = [];
        $this->failureRecorderMock->expects($this->exactly(2))
            ->method('record')
            ->willReturnCallback(function (
                string $topic,
                string $class,
                string $code,
                ?string $sku,
                ?int $entityId,
                string $detail,
                string $payload
            ) use (&$recordedSkus, $raw): void {
                $this->assertSame(Consumer::TOPIC_STOCK_UPDATE, $topic);
                $this->assertSame(FailureRecorder::ERROR_CLASS_POISON, $class);
                $this->assertSame(PoisonMessageException::CODE_TYPESENSE_DOC_REJECTED, $code);
                $this->assertSame($raw, $payload);
                $recordedSkus[$sku ?? ''] = $entityId;
            });

        $this->consumer->processMessage($raw);
        $this->assertSame(['SKU-2' => 20, 'SKU-3' => 30], $recordedSkus);
    }

    public function testTotalTypesenseImportFailureRecordsFailuresAndThrowsPoisonMessageException(): void
    {
        $raw = '{"skus":["SKU-1"]}';

        $this->relationResolverMock->method('resolveIds')->willReturn(['SKU-1' => 10]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(5.0);

        $this->typesenseClientMock->method('updateDocuments')->willReturn([
            'success' => false,
            'success_count' => 0,
            'failed_count' => 1,
            'items' => [
                ['success' => false, 'error' => 'Schema mismatch'],
            ],
        ]);

        $this->failureRecorderMock->expects($this->once())
            ->method('record')
            ->with(
                Consumer::TOPIC_STOCK_UPDATE,
                FailureRecorder::ERROR_CLASS_POISON,
                PoisonMessageException::CODE_TYPESENSE_DOC_REJECTED,
                'SKU-1',
                10,
                'Schema mismatch',
                $raw
            );

        $this->expectException(PoisonMessageException::class);
        $this->consumer->processMessage($raw);
    }

    public function testNetworkFailureBuffersMutationAndAcknowledgesWhenCoreIsInstalled(): void
    {
        $raw = '{"skus":["SKU-1"]}';

        $this->relationResolverMock->method('resolveIds')->willReturn(['SKU-1' => 10]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(5.0);

        $this->typesenseClientMock->method('updateDocuments')
            ->willThrowException(new TransientSyncException(__('Connection refused')));

        $this->transientBufferMock->expects($this->once())
            ->method('bufferStockDocuments')
            ->with(
                $this->callback(fn (array $docs): bool => count($docs) === 1 && $docs[0]['sku'] === 'SKU-1'),
                'Connection refused'
            )
            ->willReturn(true);

        $this->publisherMock->expects($this->never())->method('publishProductSync');

        $this->consumer->processMessage($raw);
    }

    public function testNetworkFailureThrowsTransientSyncExceptionWhenBufferReturnsFalse(): void
    {
        $raw = '{"skus":["SKU-1"]}';

        $this->relationResolverMock->method('resolveIds')->willReturn(['SKU-1' => 10]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(5.0);

        $this->typesenseClientMock->method('updateDocuments')
            ->willThrowException(new TransientSyncException(__('Typesense timeout')));

        $this->transientBufferMock->expects($this->once())
            ->method('bufferStockDocuments')
            ->willReturn(false);

        $this->expectException(TransientSyncException::class);
        $this->consumer->processMessage($raw);
    }

    public function testNullIndexerServiceWithParentsThrowsPoisonIndexerUnavailable(): void
    {
        $consumer = $this->createConsumer(null, $this->stockResolverMock);

        $this->relationResolverMock->method('resolveIds')->willReturn(['CHILD-1' => 10]);
        $this->relationResolverMock->method('resolveParentIds')->willReturn([99]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(5.0);
        $this->typesenseClientMock->method('updateDocuments')->willReturn([
            'success' => true,
            'success_count' => 1,
            'failed_count' => 0,
            'items' => [],
        ]);

        try {
            $consumer->processMessage('{"skus":["CHILD-1"]}');
            $this->fail('Expected PoisonMessageException');
        } catch (PoisonMessageException $e) {
            $this->assertSame(PoisonMessageException::CODE_INDEXER_UNAVAILABLE, $e->getErrorCode());
        }
    }

    public function testPhpErrorIsWrappedInPoisonMessageException(): void
    {
        $this->relationResolverMock->method('resolveIds')
            ->willThrowException(new \TypeError('Unexpected type mismatch'));

        $this->failureRecorderMock->expects($this->once())
            ->method('record')
            ->with(
                Consumer::TOPIC_STOCK_UPDATE,
                FailureRecorder::ERROR_CLASS_POISON,
                PoisonMessageException::CODE_UNHANDLED_ERROR,
                null,
                null,
                'Unexpected type mismatch',
                '{"skus":["SKU-1"]}'
            );

        $this->expectException(PoisonMessageException::class);
        $this->consumer->processMessage('{"skus":["SKU-1"]}');
    }

    public function testProcessProductMessageResolvesSkusInBatchAndReindexes(): void
    {
        $this->relationResolverMock->expects($this->once())
            ->method('resolveIds')
            ->with(['SKU-A', 'SKU-B'])
            ->willReturn(['SKU-A' => 101, 'SKU-B' => 102]);

        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([101, 102])
            ->willReturn(['indexed' => 2, 'deleted' => 0, 'failed' => 0]);

        $this->consumer->processProductMessage('{"skus":["SKU-A","SKU-B"]}');
    }

    public function testProcessProductMessageLogsCdcLatencyWhenEventTimestampPresent(): void
    {
        $eventTsMs = (int) round(microtime(true) * 1000) - 120;

        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([55])
            ->willReturn(['indexed' => 1, 'deleted' => 0, 'failed' => 0]);

        $this->loggerMock->expects($this->once())
            ->method('info')
            ->with($this->callback(function (string $msg) use ($eventTsMs): bool {
                return str_contains($msg, 'event_ts_ms=' . $eventTsMs)
                    && str_contains($msg, 'cdc_latency_ms=')
                    && !str_contains($msg, 'cdc_latency_ms=n/a');
            }));

        $payload = json_encode([
            'action' => 'upsert',
            'ids' => [55],
            'updated_at_ms' => $eventTsMs,
        ], JSON_THROW_ON_ERROR);

        $this->consumer->processProductMessage($payload);
    }

    public function testStockMessagePropagatesUpdatesToAllStorePartitionsWhenStoreManagerProvided(): void
    {
        $defaultStore = $this->createStub(StoreInterface::class);
        $defaultStore->method('getCode')->willReturn('default');
        $esStore = $this->createStub(StoreInterface::class);
        $esStore->method('getCode')->willReturn('es');
        $ptStore = $this->createStub(StoreInterface::class);
        $ptStore->method('getCode')->willReturn('pt');

        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStores')->willReturn([$defaultStore, $esStore, $ptStore]);

        $consumer = $this->createConsumer($this->indexerServiceMock, $this->stockResolverMock, $storeManagerStub);

        $this->relationResolverMock->method('resolveIds')->willReturn(['SKU-1' => 10]);
        $this->relationResolverMock->method('resolveParentIds')->willReturn([]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(8.0);

        $updatedCollections = [];
        $this->typesenseClientMock->expects($this->exactly(4))
            ->method('updateDocuments')
            ->willReturnCallback(function (string $col, array $docs) use (&$updatedCollections): array {
                $updatedCollections[] = $col;
                return ['success' => true, 'success_count' => count($docs), 'failed_count' => 0, 'items' => []];
            });

        $consumer->processMessage('{"skus":["SKU-1"]}');
        $this->assertSame(['products', 'products_default', 'products_es', 'products_pt'], $updatedCollections);
    }

    public function testConsumersPersistLastProcessedMsAndLatencyToCache(): void
    {
        $cacheMock = $this->createMock(\Magento\Framework\App\CacheInterface::class);
        $savedKeys = [];
        $cacheMock->expects($this->exactly(4))
            ->method('save')
            ->willReturnCallback(function (string $data, string $id) use (&$savedKeys): bool {
                $savedKeys[$id] = $data;
                return true;
            });

        $this->relationResolverMock->method('resolveIds')->with(['SKU-CACHE'])->willReturn(['SKU-CACHE' => 55]);
        $this->relationResolverMock->method('resolveParentIds')->willReturn([]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(5.0);
        $this->typesenseClientMock->method('updateDocuments')->willReturn([
            'success' => true,
            'success_count' => 1,
            'failed_count' => 0,
            'items' => [],
        ]);
        $this->indexerServiceMock->method('reindexList')->willReturn([
            'indexed' => 1,
            'deleted' => 0,
            'failed' => 0,
        ]);

        $consumer = new Consumer(
            $this->typesenseClientMock,
            $this->configStub,
            $this->relationResolverMock,
            $this->publisherMock,
            $this->failureRecorderMock,
            $this->transientBufferMock,
            $this->isSalableMock,
            $this->salableQtyMock,
            $this->loggerMock,
            $this->indexerServiceMock,
            $this->stockResolverMock,
            null,
            $cacheMock
        );

        $eventTsMs = (int) round(microtime(true) * 1000) - 120;
        $consumer->processMessage(json_encode(['skus' => ['SKU-CACHE'], 'updated_at_ms' => $eventTsMs], JSON_THROW_ON_ERROR));
        $consumer->processProductMessage(json_encode(['ids' => [55], 'updated_at_ms' => $eventTsMs], JSON_THROW_ON_ERROR));

        $this->assertArrayHasKey(Consumer::CACHE_LAST_PROCESSED_MS_STOCK, $savedKeys);
        $this->assertArrayHasKey(Consumer::CACHE_LAST_CDC_LATENCY_MS_STOCK, $savedKeys);
        $this->assertArrayHasKey(Consumer::CACHE_LAST_PROCESSED_MS_PRODUCT, $savedKeys);
        $this->assertArrayHasKey(Consumer::CACHE_LAST_CDC_LATENCY_MS_PRODUCT, $savedKeys);
    }

    public function testStaleStockMessageIsSkippedCleanlyWithoutPoisonFailure(): void
    {
        $coalescerMock = $this->createMock(StockUpdateCoalescer::class);
        $coalescerMock->expects($this->once())
            ->method('filterStaleSkusForConsumer')
            ->with(['SKU-STALE'], 1, 1_700_000_000_000)
            ->willReturn([]);

        $this->relationResolverMock->expects($this->never())->method('resolveIds');
        $this->typesenseClientMock->expects($this->never())->method('updateDocuments');
        $this->failureRecorderMock->expects($this->never())->method('record');

        $consumer = new Consumer(
            $this->typesenseClientMock,
            $this->configStub,
            $this->relationResolverMock,
            $this->publisherMock,
            $this->failureRecorderMock,
            $this->transientBufferMock,
            $this->isSalableMock,
            $this->salableQtyMock,
            $this->loggerMock,
            $this->indexerServiceMock,
            $this->stockResolverMock,
            null,
            null,
            $coalescerMock
        );

        $consumer->processMessage(json_encode([
            'skus' => ['SKU-STALE'],
            'updated_at_ms' => 1_700_000_000_000,
        ], JSON_THROW_ON_ERROR));
    }

    public function testPartialTypesenseFailureOnlyRecordsSucceededSkusAndCoalescesParents(): void
    {
        $coalescerMock = $this->createMock(StockUpdateCoalescer::class);
        $coalescerMock->expects($this->once())
            ->method('filterStaleSkusForConsumer')
            ->willReturn(['SKU-OK', 'SKU-FAIL']);
        $coalescerMock->expects($this->once())
            ->method('recordProcessedSkus')
            ->with(['SKU-OK'], 1, $this->isInt());
        $coalescerMock->expects($this->once())
            ->method('filterParentsForReindex')
            ->with([9001, 9002])
            ->willReturn([]);

        $this->relationResolverMock->method('resolveIds')->willReturn(['SKU-OK' => 11, 'SKU-FAIL' => 12]);
        $this->relationResolverMock->method('resolveParentIds')->with([11, 12])->willReturn([9001, 9002]);
        $this->isSalableMock->method('execute')->willReturn(true);
        $this->salableQtyMock->method('execute')->willReturn(4.0);
        $this->typesenseClientMock->method('updateDocuments')->willReturn([
            'success' => false,
            'success_count' => 1,
            'failed_count' => 1,
            'items' => [
                ['success' => true],
                ['success' => false, 'error' => 'rejected'],
            ],
        ]);
        $this->publisherMock->expects($this->never())->method('publishProductSync');

        $consumer = new Consumer(
            $this->typesenseClientMock,
            $this->configStub,
            $this->relationResolverMock,
            $this->publisherMock,
            $this->failureRecorderMock,
            $this->transientBufferMock,
            $this->isSalableMock,
            $this->salableQtyMock,
            $this->loggerMock,
            $this->indexerServiceMock,
            $this->stockResolverMock,
            null,
            null,
            $coalescerMock
        );

        $consumer->processMessage(json_encode([
            'skus' => ['SKU-OK', 'SKU-FAIL'],
            'updated_at_ms' => 1_700_000_000_000,
        ], JSON_THROW_ON_ERROR));
    }

    public function testExplicitStockIdInPayloadBypassesStockResolver(): void
    {
        $this->stockResolverMock->expects($this->never())->method('execute');
        $this->relationResolverMock->method('resolveIds')->with(['SKU-EU'])->willReturn(['SKU-EU' => 77]);
        $this->relationResolverMock->method('resolveParentIds')->willReturn([]);
        $this->isSalableMock->expects($this->once())->method('execute')->with('SKU-EU', 4)->willReturn(true);
        $this->salableQtyMock->expects($this->once())->method('execute')->with('SKU-EU', 4)->willReturn(9.0);
        $this->typesenseClientMock->method('updateDocuments')->willReturn([
            'success' => true,
            'success_count' => 1,
            'failed_count' => 0,
            'items' => [],
        ]);

        $coalescerMock = $this->createMock(StockUpdateCoalescer::class);
        $coalescerMock->expects($this->once())
            ->method('filterStaleSkusForConsumer')
            ->with(['SKU-EU'], 4, 1_700_000_000_000)
            ->willReturn(['SKU-EU']);
        $coalescerMock->expects($this->once())
            ->method('recordProcessedSkus')
            ->with(['SKU-EU'], 4, $this->isInt());

        $consumer = new Consumer(
            $this->typesenseClientMock,
            $this->configStub,
            $this->relationResolverMock,
            $this->publisherMock,
            $this->failureRecorderMock,
            $this->transientBufferMock,
            $this->isSalableMock,
            $this->salableQtyMock,
            $this->loggerMock,
            $this->indexerServiceMock,
            $this->stockResolverMock,
            null,
            null,
            $coalescerMock
        );

        $consumer->processMessage(json_encode([
            'stock_id' => 4,
            'skus' => ['SKU-EU'],
            'updated_at_ms' => 1_700_000_000_000,
        ], JSON_THROW_ON_ERROR));
    }
}
