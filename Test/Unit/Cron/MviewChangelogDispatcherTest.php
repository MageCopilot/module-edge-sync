<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Cron;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Cron\MviewChangelogDispatcher;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\MviewSubscriptionManager;
use MageCopilot\EdgeSync\Service\Stock\WatermarkStockDispatcher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class MviewChangelogDispatcherTest extends TestCase
{
    private Config&Stub $configStub;
    private ResourceConnection&MockObject $resourceConnectionMock;
    private FlagManager&MockObject $flagManagerMock;
    private MviewSubscriptionManager&Stub $subscriptionManagerStub;
    private IndexerService&MockObject $indexerServiceMock;
    private TransientBufferInterface&MockObject $transientBufferMock;
    private LoggerInterface $loggerStub;
    private PublisherInterface&MockObject $publisherMock;
    private MviewChangelogDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->resourceConnectionMock = $this->createMock(ResourceConnection::class);
        $this->flagManagerMock = $this->createMock(FlagManager::class);
        $this->subscriptionManagerStub = $this->createStub(MviewSubscriptionManager::class);
        $this->indexerServiceMock = $this->createMock(IndexerService::class);
        $this->transientBufferMock = $this->createMock(TransientBufferInterface::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);

        $this->configStub->method('getMviewDispatchLimit')->willReturn(500);
        $this->configStub->method('getMviewChunkSize')->willReturn(2);

        $this->dispatcher = new MviewChangelogDispatcher(
            $this->configStub,
            $this->resourceConnectionMock,
            $this->flagManagerMock,
            $this->subscriptionManagerStub,
            $this->indexerServiceMock,
            $this->transientBufferMock,
            $this->loggerStub,
            $this->publisherMock
        );
    }

    public function testExecuteSkipsWhenDisabled(): void
    {
        $this->configStub->method('isEnabled')->willReturn(false);
        $this->resourceConnectionMock->expects($this->never())->method('getConnection');

        $result = $this->dispatcher->execute();
        $this->assertSame('disabled', $result['status']);
        $this->assertSame(0, $result['unique_ids']);
    }

    public function testExecuteDispatchesDeduplicatedChunksAcrossMviewAndMsiTables(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->configStub->method('isMviewSafetyNetEnabled')->willReturn(true);
        $this->subscriptionManagerStub->method('isChangelogTableReady')->willReturn(true);

        $connectionMock = $this->createConnectionWithSelectSupport();
        $connectionMock->method('isTableExists')->willReturn(true);

        $this->flagManagerMock->method('getFlagData')
            ->willReturnMap([
                [MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION, '10'],
                [MviewChangelogDispatcher::FLAG_INVENTORY_CL_VERSION, '20'],
                [MviewChangelogDispatcher::FLAG_RESERVATION_ID, '30'],
            ]);

        // 1) typesense_products_cl -> IDs 101, 102
        // 2) inventory_cl -> ID 102 (duplicate), 103
        // 3) inventory_reservation -> ID 104
        $connectionMock->method('fetchAll')
            ->willReturnOnConsecutiveCalls(
                [
                    ['version_id' => '11', 'entity_id' => '101'],
                    ['version_id' => '12', 'entity_id' => '102'],
                ],
                [
                    ['version_id' => '21', 'product_id' => '102'],
                    ['version_id' => '22', 'product_id' => '103'],
                ],
                [
                    ['reservation_id' => '31', 'product_id' => '104'],
                ]
            );

        $publishedPayloads = [];
        $this->publisherMock->expects($this->exactly(2))
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(function (string $raw) use (&$publishedPayloads): bool {
                    $decoded = json_decode($raw, true);
                    $publishedPayloads[] = $decoded;
                    return is_array($decoded)
                        && ($decoded['reason'] ?? '') === 'mview_safety_net'
                        && isset($decoded['updated_at_ms'])
                        && is_int($decoded['updated_at_ms']);
                })
            );

        $savedFlags = [];
        $this->flagManagerMock->expects($this->exactly(3))
            ->method('saveFlag')
            ->willReturnCallback(function (string $flag, string $val) use (&$savedFlags): bool {
                $savedFlags[$flag] = $val;
                return true;
            });

        $result = $this->dispatcher->execute();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(4, $result['unique_ids']);
        $this->assertSame(2, $result['published_chunks']);
        $this->assertSame([101, 102], $publishedPayloads[0]['ids']);
        $this->assertSame([103, 104], $publishedPayloads[1]['ids']);
        $this->assertSame([
            MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION => '12',
            MviewChangelogDispatcher::FLAG_INVENTORY_CL_VERSION => '22',
            MviewChangelogDispatcher::FLAG_RESERVATION_ID => '31',
        ], $savedFlags);
    }

    public function testExecuteFallsBackToDirectReindexAndTransientBufferWithoutAdvancingFailedWatermark(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->configStub->method('isMviewSafetyNetEnabled')->willReturn(true);
        $this->subscriptionManagerStub->method('isChangelogTableReady')->willReturn(true);

        $connectionMock = $this->createConnectionWithSelectSupport();
        $connectionMock->method('isTableExists')
            ->willReturnCallback(static fn(string $t): bool => $t === 'typesense_products_cl');

        $this->flagManagerMock->method('getFlagData')
            ->with(MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION)
            ->willReturn('5');

        $connectionMock->method('fetchAll')->willReturn([
            ['version_id' => '6', 'entity_id' => '201'],
        ]);

        // 1) RabbitMQ fails
        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('AMQP unreachable'));

        // 2) Direct sync fails
        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([201])
            ->willThrowException(new \RuntimeException('Typesense unreachable'));

        // 3) Buffer fails -> watermark must NOT advance
        $this->transientBufferMock->expects($this->once())
            ->method('bufferProductIds')
            ->with([201], 'Typesense unreachable')
            ->willReturn(false);

        $this->flagManagerMock->expects($this->never())->method('saveFlag');

        $result = $this->dispatcher->execute();
        $this->assertSame('partial_failure', $result['status']);
        $this->assertSame(1, $result['unique_ids']);
    }

    public function testExecuteSkipsTypesenseClWhenMviewStateIsWorkingAndAdvancesIdleMviewState(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->configStub->method('isMviewSafetyNetEnabled')->willReturn(true);
        $this->subscriptionManagerStub->method('isChangelogTableReady')->willReturn(true);

        $connectionMock = $this->createConnectionWithSelectSupport();
        $connectionMock->method('isTableExists')->willReturn(true);

        // Run 1: mview_state.status === 'working' -> skips typesense_products_cl, still checks inventory_cl/res
        // Run 2: mview_state.status === 'idle', version_id = 15 (> stored 10) -> skips 11..15, reads 16 -> advances mview_state to 16
        $connectionMock->method('fetchRow')
            ->willReturnOnConsecutiveCalls(
                ['status' => 'working', 'version_id' => '10'],
                ['status' => 'idle', 'version_id' => '15']
            );

        $this->flagManagerMock->method('getFlagData')
            ->willReturnMap([
                [MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION, '10'],
                [MviewChangelogDispatcher::FLAG_INVENTORY_CL_VERSION, '20'],
                [MviewChangelogDispatcher::FLAG_RESERVATION_ID, '30'],
            ]);

        $connectionMock->method('fetchAll')
            ->willReturnOnConsecutiveCalls(
                [], // Run 1 inventory_cl
                [], // Run 1 inventory_reservation
                [['version_id' => '16', 'entity_id' => '501']], // Run 2 typesense_products_cl (> 15)
                [], // Run 2 inventory_cl
                []  // Run 2 inventory_reservation
            );

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(static function (string $raw): bool {
                    $decoded = json_decode($raw, true);
                    return is_array($decoded) && ($decoded['ids'] ?? []) === [501];
                })
            );

        $connectionMock->expects($this->once())
            ->method('update')
            ->with(
                'mview_state',
                $this->callback(static fn(array $data): bool => ($data['version_id'] ?? 0) === 16),
                [
                    'view_id = ?' => MviewSubscriptionManager::VIEW_ID,
                    'status = ?' => 'idle',
                    'version_id < ?' => 16,
                ]
            );

        $run1 = $this->dispatcher->execute();
        $this->assertSame(0, $run1['unique_ids']);

        $run2 = $this->dispatcher->execute();
        $this->assertSame(1, $run2['unique_ids']);
        $this->assertSame(1, $run2['published_chunks']);
    }

    private function createConnectionWithSelectSupport(): AdapterInterface&MockObject
    {
        $connectionMock = $this->createMock(AdapterInterface::class);
        $this->resourceConnectionMock->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionMock->method('getTableName')->willReturnArgument(0);

        $selectMock = $this->createStub(Select::class);
        $selectMock->method('from')->willReturnSelf();
        $selectMock->method('joinLeft')->willReturnSelf();
        $selectMock->method('where')->willReturnSelf();
        $selectMock->method('order')->willReturnSelf();
        $selectMock->method('limit')->willReturnSelf();
        $connectionMock->method('select')->willReturn($selectMock);

        return $connectionMock;
    }

    public function testExecuteRoutesPureInventoryDeltasToStockQueueWhileKeepingCatalogOnProductQueue(): void
    {
        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(true);
        $configStub->method('isMviewSafetyNetEnabled')->willReturn(true);
        $configStub->method('getMviewDispatchLimit')->willReturn(500);
        $configStub->method('getMviewChunkSize')->willReturn(100);

        $this->subscriptionManagerStub->method('isChangelogTableReady')->willReturn(true);
        $connectionMock = $this->createConnectionWithSelectSupport();
        $connectionMock->method('isTableExists')->willReturn(true);
        $connectionMock->method('fetchRow')->willReturn(['status' => 'idle', 'version_id' => '10']);

        $this->flagManagerMock->method('getFlagData')
            ->willReturnMap([
                [MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION, '10'],
                [MviewChangelogDispatcher::FLAG_INVENTORY_CL_VERSION, '20'],
                [MviewChangelogDispatcher::FLAG_RESERVATION_ID, '30'],
            ]);

        $connectionMock->method('fetchAll')->willReturn([
            ['version_id' => '12', 'entity_id' => '101'],
        ]);

        $stockDispatcherMock = $this->createMock(WatermarkStockDispatcher::class);
        $stockDispatcherMock->expects($this->once())->method('isRoutingEnabled')->willReturn(true);
        $stockDispatcherMock->expects($this->once())
            ->method('dispatchChangelogDeltas')
            ->with(
                $connectionMock,
                20,
                30,
                'inventory_cl',
                'inventory_source_item',
                'inventory_source_stock_link',
                'inventory_reservation',
                500
            )
            ->willReturn([
                'status' => 'ok',
                'total_skus' => 2,
                'skipped_fresh' => 0,
                'published_chunks' => 1,
                'new_inv_version' => 25,
                'new_res_id' => 35,
            ]);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(static fn (string $raw): bool => (json_decode($raw, true)['ids'] ?? []) === [101])
            );

        $savedFlags = [];
        $this->flagManagerMock->expects($this->exactly(3))
            ->method('saveFlag')
            ->willReturnCallback(static function (string $code, string $val) use (&$savedFlags): void {
                $savedFlags[$code] = $val;
            });

        $dispatcher = new MviewChangelogDispatcher(
            $configStub,
            $this->resourceConnectionMock,
            $this->flagManagerMock,
            $this->subscriptionManagerStub,
            $this->indexerServiceMock,
            $this->transientBufferMock,
            $this->loggerStub,
            $this->publisherMock,
            null,
            $stockDispatcherMock
        );

        $result = $dispatcher->execute();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(1, $result['unique_ids']);
        $this->assertSame(2, $result['stock_skus']);
        $this->assertSame(2, $result['published_chunks']);
        $this->assertSame([
            MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION => '12',
            MviewChangelogDispatcher::FLAG_INVENTORY_CL_VERSION => '25',
            MviewChangelogDispatcher::FLAG_RESERVATION_ID => '35',
        ], $savedFlags);
    }

    public function testExecuteDoesNotAdvanceInventoryWatermarksWhenStockDispatchFails(): void
    {
        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(true);
        $configStub->method('isMviewSafetyNetEnabled')->willReturn(true);
        $configStub->method('getMviewDispatchLimit')->willReturn(500);
        $configStub->method('getMviewChunkSize')->willReturn(100);

        $this->subscriptionManagerStub->method('isChangelogTableReady')->willReturn(true);
        $connectionMock = $this->createConnectionWithSelectSupport();
        $connectionMock->method('isTableExists')->willReturn(true);
        $connectionMock->method('fetchRow')->willReturn(['status' => 'idle', 'version_id' => '10']);

        $this->flagManagerMock->method('getFlagData')
            ->willReturnMap([
                [MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION, '10'],
                [MviewChangelogDispatcher::FLAG_INVENTORY_CL_VERSION, '20'],
                [MviewChangelogDispatcher::FLAG_RESERVATION_ID, '30'],
            ]);

        $connectionMock->method('fetchAll')->willReturn([
            ['version_id' => '11', 'entity_id' => '101'],
        ]);

        $stockDispatcherStub = $this->createStub(WatermarkStockDispatcher::class);
        $stockDispatcherStub->method('isRoutingEnabled')->willReturn(true);
        $stockDispatcherStub->method('dispatchChangelogDeltas')
            ->willReturn([
                'status' => 'error',
                'total_skus' => 1,
                'skipped_fresh' => 0,
                'published_chunks' => 0,
                'new_inv_version' => 25,
                'new_res_id' => 30,
            ]);

        $this->publisherMock->expects($this->once())->method('publish');

        $savedFlags = [];
        $this->flagManagerMock->expects($this->once())
            ->method('saveFlag')
            ->with(MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION, '11')
            ->willReturnCallback(static function (string $code, string $val) use (&$savedFlags): void {
                $savedFlags[$code] = $val;
            });

        $dispatcher = new MviewChangelogDispatcher(
            $configStub,
            $this->resourceConnectionMock,
            $this->flagManagerMock,
            $this->subscriptionManagerStub,
            $this->indexerServiceMock,
            $this->transientBufferMock,
            $this->loggerStub,
            $this->publisherMock,
            null,
            $stockDispatcherStub
        );

        $result = $dispatcher->execute();

        $this->assertSame('partial_failure', $result['status']);
        $this->assertSame(1, $result['stock_skus']);
        $this->assertSame([MviewChangelogDispatcher::FLAG_MVIEW_CL_VERSION => '11'], $savedFlags);
    }
}
