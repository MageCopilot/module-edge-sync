<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Observer;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Observer\ProductSaveCommitAfterObserver;
use MageCopilot\EdgeSync\Service\IndexerService;
use Magento\Catalog\Model\Product;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductSaveCommitAfterObserverTest extends TestCase
{
    private Config&Stub $configStub;
    private IndexerService&MockObject $indexerServiceMock;
    private LoggerInterface $loggerStub;
    private PublisherInterface&MockObject $publisherMock;
    private ProductSaveCommitAfterObserver $observer;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->indexerServiceMock = $this->createMock(IndexerService::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);

        $this->observer = new ProductSaveCommitAfterObserver(
            $this->configStub,
            $this->indexerServiceMock,
            $this->loggerStub,
            $this->publisherMock
        );
    }

    public function testExecutePublishesProductUpsertMessageAfterCommit(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);

        $productStub = $this->createStub(Product::class);
        $productStub->method('getId')->willReturn(40028);
        $productStub->method('getSku')->willReturn('HYD-BST-4934-39934');

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getData')->with('product')->willReturn($productStub);

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $beforeMs = (int) round(microtime(true) * 1000) - 5;

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(function (string $message) use ($beforeMs): bool {
                    $payload = json_decode($message, true);
                    $afterMs = (int) round(microtime(true) * 1000) + 5;
                    return is_array($payload)
                        && ($payload['action'] ?? '') === 'upsert'
                        && ($payload['ids'] ?? []) === [40028]
                        && ($payload['skus'] ?? []) === ['HYD-BST-4934-39934']
                        && isset($payload['updated_at_ms'])
                        && is_int($payload['updated_at_ms'])
                        && $payload['updated_at_ms'] >= $beforeMs
                        && $payload['updated_at_ms'] <= $afterMs;
                })
            );

        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $this->observer->execute($observerStub);
    }

    public function testExecuteFallsBackToDirectSyncWhenPublishFails(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);

        $productStub = $this->createStub(Product::class);
        $productStub->method('getId')->willReturn(40028);
        $productStub->method('getSku')->willReturn('HYD-BST-4934-39934');

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getData')->with('product')->willReturn($productStub);

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('Broker offline'));

        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([40028]);

        $this->observer->execute($observerStub);
    }

    public function testExecuteSkipsWhenEdgeSyncIsDisabled(): void
    {
        $this->configStub->method('isEnabled')->willReturn(false);
        $observerStub = $this->createStub(Observer::class);

        $this->publisherMock->expects($this->never())->method('publish');
        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $this->observer->execute($observerStub);
    }
}
