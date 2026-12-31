<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service\Stock;

use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Model\StockSyncConfig;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use MageCopilot\EdgeSync\Service\Stock\WatermarkStockDispatcher;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class WatermarkStockDispatcherTest extends TestCase
{
    /**
     * Typed stock sync configuration double.
     *
     * @var StockSyncConfig&Stub
     */
    private StockSyncConfig $configStub;

    /**
     * AMQP message publisher double.
     *
     * @var PublisherInterface&MockObject
     */
    private PublisherInterface $publisherMock;

    /**
     * Stock coalescing service double.
     *
     * @var StockUpdateCoalescer&Stub
     */
    private StockUpdateCoalescer $coalescerStub;

    /**
     * PSR-3 logger double.
     *
     * @var LoggerInterface&Stub
     */
    private LoggerInterface $loggerStub;

    /**
     * Dispatcher under test.
     *
     * @var WatermarkStockDispatcher
     */
    private WatermarkStockDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(StockSyncConfig::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);
        $this->coalescerStub = $this->createStub(StockUpdateCoalescer::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);

        $this->dispatcher = new WatermarkStockDispatcher(
            $this->configStub,
            $this->publisherMock,
            $this->coalescerStub,
            $this->loggerStub
        );
    }

    public function testFetchInventoryClStockDeltaReturnsEmptyWhenSourceItemTableMissing(): void
    {
        $connectionStub = $this->createStub(AdapterInterface::class);
        $connectionStub->method('isTableExists')->willReturn(false);

        $result = $this->dispatcher->fetchInventoryClStockDelta(
            $connectionStub,
            'inventory_cl',
            'inventory_source_item',
            'inventory_source_stock_link',
            50,
            500
        );

        $this->assertSame([[], 50], $result);
    }

    public function testFetchInventoryClAndReservationStockDeltaGroupByStockId(): void
    {
        $connectionStub = $this->createStub(AdapterInterface::class);
        $connectionStub->method('isTableExists')->willReturn(true);

        $selectStub = $this->createStub(Select::class);
        $selectStub->method('from')->willReturnSelf();
        $selectStub->method('joinLeft')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();
        $selectStub->method('limit')->willReturnSelf();
        $connectionStub->method('select')->willReturn($selectStub);

        $connectionStub->method('fetchAll')
            ->willReturnOnConsecutiveCalls(
                [
                    ['version_id' => '21', 'sku' => 'SKU-1', 'stock_id' => '1'],
                    ['version_id' => '22', 'sku' => 'SKU-1', 'stock_id' => '1'],
                    ['version_id' => '23', 'sku' => 'SKU-2', 'stock_id' => '4'],
                ],
                [
                    ['reservation_id' => '41', 'sku' => 'SKU-3', 'stock_id' => '4'],
                    ['reservation_id' => '45', 'sku' => 'SKU-4', 'stock_id' => '1'],
                ]
            );

        $invDelta = $this->dispatcher->fetchInventoryClStockDelta(
            $connectionStub,
            'inventory_cl',
            'inventory_source_item',
            'inventory_source_stock_link',
            20,
            500
        );
        $resDelta = $this->dispatcher->fetchReservationStockDelta(
            $connectionStub,
            'inventory_reservation',
            40,
            500
        );

        $this->assertSame([[1 => ['SKU-1'], 4 => ['SKU-2']], 23], $invDelta);
        $this->assertSame([[4 => ['SKU-3'], 1 => ['SKU-4']], 45], $resDelta);
    }

    public function testDispatchStockMapSkipsFreshPerStockIdAndPublishesStockIdInPayload(): void
    {
        $this->configStub->method('getStockChunkSize')->willReturn(2);
        $this->coalescerStub->method('shouldDispatchWatermarkSku')
            ->willReturnMap([
                ['SKU-FRESH', 1, null, false],
                ['SKU-DIRTY', 1, null, true],
                ['SKU-SQL1', 1, null, true],
                ['SKU-EU', 4, null, true],
            ]);

        $publishedPayloads = [];
        $this->publisherMock->expects($this->exactly(2))
            ->method('publish')
            ->with(
                Publisher::TOPIC_NAME,
                $this->callback(function (string $raw) use (&$publishedPayloads): bool {
                    $decoded = json_decode($raw, true);
                    if (!is_array($decoded)) {
                        return false;
                    }
                    $publishedPayloads[] = $decoded;
                    return ($decoded['type'] ?? '') === 'stock_delta_update'
                        && ($decoded['reason'] ?? '') === 'mview_inventory_watermark'
                        && isset($decoded['stock_id'], $decoded['updated_at_ms'], $decoded['timestamp']);
                })
            );

        $result = $this->dispatcher->dispatchStockMap([
            1 => ['SKU-FRESH', 'SKU-DIRTY', 'SKU-SQL1', 'SKU-DIRTY'],
            4 => ['SKU-EU'],
        ]);

        $this->assertSame([
            'status' => 'ok',
            'total_skus' => 4,
            'skipped_fresh' => 1,
            'published_chunks' => 2,
        ], $result);
        $this->assertSame(1, $publishedPayloads[0]['stock_id']);
        $this->assertSame(['SKU-DIRTY', 'SKU-SQL1'], $publishedPayloads[0]['skus']);
        $this->assertSame(4, $publishedPayloads[1]['stock_id']);
        $this->assertSame(['SKU-EU'], $publishedPayloads[1]['skus']);
    }

    public function testDispatchChangelogDeltasMergesInventoryClAndReservationMaps(): void
    {
        $this->configStub->method('getStockChunkSize')->willReturn(100);
        $this->coalescerStub->method('shouldDispatchWatermarkSku')->willReturn(true);

        $connectionStub = $this->createStub(AdapterInterface::class);
        $connectionStub->method('isTableExists')->willReturn(true);

        $selectStub = $this->createStub(Select::class);
        $selectStub->method('from')->willReturnSelf();
        $selectStub->method('joinLeft')->willReturnSelf();
        $selectStub->method('where')->willReturnSelf();
        $selectStub->method('order')->willReturnSelf();
        $selectStub->method('limit')->willReturnSelf();
        $connectionStub->method('select')->willReturn($selectStub);

        $connectionStub->method('fetchAll')
            ->willReturnOnConsecutiveCalls(
                [['version_id' => '11', 'sku' => 'SKU-A', 'stock_id' => '4']],
                [['reservation_id' => '21', 'sku' => 'SKU-B', 'stock_id' => '4']]
            );

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with(
                Publisher::TOPIC_NAME,
                $this->callback(static function (string $raw): bool {
                    $decoded = json_decode($raw, true);
                    return is_array($decoded)
                        && ($decoded['stock_id'] ?? null) === 4
                        && ($decoded['skus'] ?? []) === ['SKU-A', 'SKU-B'];
                })
            );

        $result = $this->dispatcher->dispatchChangelogDeltas(
            $connectionStub,
            10,
            20,
            'inventory_cl',
            'inventory_source_item',
            'inventory_source_stock_link',
            'inventory_reservation',
            500
        );

        $this->assertSame([
            'status' => 'ok',
            'total_skus' => 2,
            'skipped_fresh' => 0,
            'published_chunks' => 1,
            'new_inv_version' => 11,
            'new_res_id' => 21,
        ], $result);
    }

    public function testDispatchSkusReturnsOkWithZeroChunksWhenAllSkusAreFresh(): void
    {
        $this->coalescerStub->method('shouldDispatchWatermarkSku')->willReturn(false);
        $this->publisherMock->expects($this->never())->method('publish');

        $result = $this->dispatcher->dispatchSkus(['SKU-1', 'SKU-2']);

        $this->assertSame([
            'status' => 'ok',
            'total_skus' => 2,
            'skipped_fresh' => 2,
            'published_chunks' => 0,
        ], $result);
    }

    public function testDispatchSkusReturnsErrorWhenPublisherThrows(): void
    {
        $this->configStub->method('getStockChunkSize')->willReturn(100);
        $this->coalescerStub->method('shouldDispatchWatermarkSku')->willReturn(true);
        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('AMQP connection down'));

        $result = $this->dispatcher->dispatchSkus(['SKU-ERR']);

        $this->assertSame([
            'status' => 'error',
            'total_skus' => 1,
            'skipped_fresh' => 0,
            'published_chunks' => 0,
        ], $result);
    }
}
