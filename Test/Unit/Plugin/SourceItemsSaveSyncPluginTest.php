<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Plugin;

use MageCopilot\EdgeSync\Model\Queue\Publisher;
use MageCopilot\EdgeSync\Plugin\SourceItemsSaveSyncPlugin;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SourceItemsSaveSyncPluginTest extends TestCase
{
    private Publisher $publisherMock;
    private LoggerInterface $loggerMock;
    private SourceItemsSaveSyncPlugin $plugin;

    protected function setUp(): void
    {
        $this->publisherMock = $this->createMock(Publisher::class);
        $this->loggerMock = $this->createStub(LoggerInterface::class);

        $this->plugin = new SourceItemsSaveSyncPlugin(
            $this->publisherMock,
            $this->loggerMock
        );
    }

    public function testAfterExecutePublishesAffectedSkus(): void
    {
        $subject = $this->createStub(SourceItemsSaveInterface::class);

        $item1 = $this->createStub(SourceItemInterface::class);
        $item1->method('getSku')->willReturn('SKU-100');

        $item2 = $this->createStub(SourceItemInterface::class);
        $item2->method('getSku')->willReturn('SKU-200');

        $itemDuplicate = $this->createStub(SourceItemInterface::class);
        $itemDuplicate->method('getSku')->willReturn('SKU-100');

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with($this->callback(function (array $payload) {
                return $payload['type'] === 'stock_delta_update'
                    && $payload['skus'] === ['SKU-100', 'SKU-200']
                    && isset($payload['timestamp'])
                    && isset($payload['updated_at_ms'])
                    && is_int($payload['updated_at_ms']);
            }));

        $this->plugin->afterExecute(
            $subject,
            null,
            [$item1, $item2, $itemDuplicate]
        );
    }

    public function testAfterExecuteDoesNothingWhenNoItems(): void
    {
        $subject = $this->createStub(SourceItemsSaveInterface::class);

        $this->publisherMock->expects($this->never())
            ->method('publish');

        $this->plugin->afterExecute($subject, null, []);
    }

    public function testAfterExecuteSuppressesDuplicateBurstViaCoalescer(): void
    {
        $subject = $this->createStub(SourceItemsSaveInterface::class);
        $item = $this->createStub(SourceItemInterface::class);
        $item->method('getSku')->willReturn('SKU-ERP');

        $coalescerMock = $this->createMock(StockUpdateCoalescer::class);
        $coalescerMock->expects($this->exactly(2))
            ->method('filterSkusForPublish')
            ->with(['SKU-ERP'], 1)
            ->willReturnOnConsecutiveCalls(['SKU-ERP'], []);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with($this->callback(static fn (array $payload): bool => $payload['skus'] === ['SKU-ERP']));

        $plugin = new SourceItemsSaveSyncPlugin(
            $this->publisherMock,
            $this->loggerMock,
            $coalescerMock
        );

        $plugin->afterExecute($subject, null, [$item]);
        $plugin->afterExecute($subject, null, [$item]);
    }
}

