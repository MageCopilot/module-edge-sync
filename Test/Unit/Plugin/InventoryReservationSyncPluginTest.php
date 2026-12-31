<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Plugin;

use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Plugin\InventoryReservationSyncPlugin;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventorySalesApi\Api\Data\ItemToSellInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\Data\SalesEventInterface;
use Magento\InventorySalesApi\Api\PlaceReservationsForSalesEventInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class InventoryReservationSyncPluginTest extends TestCase
{
    private Publisher&MockObject $publisherMock;
    private LoggerInterface $loggerStub;
    private PlaceReservationsForSalesEventInterface $subjectMock;
    private SalesChannelInterface $channelMock;
    private SalesEventInterface $eventMock;
    private InventoryReservationSyncPlugin $plugin;

    protected function setUp(): void
    {
        $this->publisherMock = $this->createMock(Publisher::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->subjectMock = $this->createStub(PlaceReservationsForSalesEventInterface::class);
        $this->channelMock = $this->createStub(SalesChannelInterface::class);
        $this->eventMock = $this->createStub(SalesEventInterface::class);

        $this->plugin = new InventoryReservationSyncPlugin(
            $this->publisherMock,
            $this->loggerStub
        );
    }

    public function testAfterExecutePublishesAffectedSkus(): void
    {
        $item1 = $this->createStub(ItemToSellInterface::class);
        $item1->method('getSku')->willReturn('SKU-001');

        $item2 = $this->createStub(ItemToSellInterface::class);
        $item2->method('getSku')->willReturn('SKU-002');

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with($this->callback(function (array $data) {
                return $data['type'] === 'stock_delta_update'
                    && $data['skus'] === ['SKU-001', 'SKU-002']
                    && isset($data['timestamp']);
            }));

        $this->plugin->afterExecute(
            $this->subjectMock,
            null,
            [$item1, $item2],
            $this->channelMock,
            $this->eventMock
        );
    }

    public function testAfterExecuteDoesNotPublishWhenNoItems(): void
    {
        $this->publisherMock->expects($this->never())
            ->method('publish');

        $this->plugin->afterExecute(
            $this->subjectMock,
            null,
            [],
            $this->channelMock,
            $this->eventMock
        );
    }

    public function testAfterExecuteCatchesExceptionAndLogsCritical(): void
    {
        $item1 = $this->createStub(ItemToSellInterface::class);
        $item1->method('getSku')->willReturn('SKU-ERR');

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('RabbitMQ connection lost'));

        $loggerMock = $this->createMock(LoggerInterface::class);
        $loggerMock->expects($this->once())
            ->method('critical')
            ->with($this->stringContains('RabbitMQ connection lost'));

        $pluginWithMockLogger = new InventoryReservationSyncPlugin(
            $this->publisherMock,
            $loggerMock
        );

        $pluginWithMockLogger->afterExecute(
            $this->subjectMock,
            null,
            [$item1],
            $this->channelMock,
            $this->eventMock
        );
    }

    public function testAfterExecuteSuppressesBurstViaCoalescerAndResolvesStockId(): void
    {
        $item = $this->createStub(ItemToSellInterface::class);
        $item->method('getSku')->willReturn('SKU-FLASH');

        $channel = $this->createStub(SalesChannelInterface::class);
        $channel->method('getType')->willReturn(SalesChannelInterface::TYPE_WEBSITE);
        $channel->method('getCode')->willReturn('eu_site');

        $stockStub = $this->createStub(StockInterface::class);
        $stockStub->method('getStockId')->willReturn(4);

        $stockResolverMock = $this->createMock(StockResolverInterface::class);
        $stockResolverMock->expects($this->exactly(2))
            ->method('execute')
            ->with(SalesChannelInterface::TYPE_WEBSITE, 'eu_site')
            ->willReturn($stockStub);

        $coalescerMock = $this->createMock(StockUpdateCoalescer::class);
        $coalescerMock->expects($this->exactly(2))
            ->method('filterSkusForPublish')
            ->with(['SKU-FLASH'], 4)
            ->willReturnOnConsecutiveCalls(['SKU-FLASH'], []);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with($this->callback(static fn (array $data): bool => $data['skus'] === ['SKU-FLASH'] && $data['stock_id'] === 4));

        $plugin = new InventoryReservationSyncPlugin(
            $this->publisherMock,
            $this->loggerStub,
            $coalescerMock,
            $stockResolverMock
        );

        $plugin->afterExecute($this->subjectMock, null, [$item], $channel, $this->eventMock);
        $plugin->afterExecute($this->subjectMock, null, [$item], $channel, $this->eventMock);
    }
}
