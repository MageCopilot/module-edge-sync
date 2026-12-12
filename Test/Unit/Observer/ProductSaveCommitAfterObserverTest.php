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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductSaveCommitAfterObserverTest extends TestCase
{
    private Config&MockObject $configMock;
    private IndexerService&MockObject $indexerServiceMock;
    private LoggerInterface $loggerStub;
    private PublisherInterface&MockObject $publisherMock;
    private ProductSaveCommitAfterObserver $observer;

    protected function setUp(): void
    {
        $this->configMock = $this->createMock(Config::class);
        $this->indexerServiceMock = $this->createMock(IndexerService::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);

        $this->observer = new ProductSaveCommitAfterObserver(
            $this->configMock,
            $this->indexerServiceMock,
            $this->loggerStub,
            $this->publisherMock
        );
    }

    public function testExecutePublishesProductUpsertMessageAfterCommit(): void
    {
        $this->configMock->method('isEnabled')->willReturn(true);

        $productMock = $this->createMock(Product::class);
        $productMock->method('getId')->willReturn(40028);
        $productMock->method('getSku')->willReturn('HYD-BST-4934-39934');

        $eventMock = $this->createMock(Event::class);
        $eventMock->method('getData')->with('product')->willReturn($productMock);

        $observerMock = $this->createMock(Observer::class);
        $observerMock->method('getEvent')->willReturn($eventMock);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(function (string $message): bool {
                    $payload = json_decode($message, true);
                    return is_array($payload)
                        && ($payload['action'] ?? '') === 'upsert'
                        && ($payload['ids'] ?? []) === [40028]
                        && ($payload['skus'] ?? []) === ['HYD-BST-4934-39934'];
                })
            );

        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $this->observer->execute($observerMock);
    }

    public function testExecuteFallsBackToDirectSyncWhenPublishFails(): void
    {
        $this->configMock->method('isEnabled')->willReturn(true);

        $productMock = $this->createMock(Product::class);
        $productMock->method('getId')->willReturn(40028);
        $productMock->method('getSku')->willReturn('HYD-BST-4934-39934');

        $eventMock = $this->createMock(Event::class);
        $eventMock->method('getData')->with('product')->willReturn($productMock);

        $observerMock = $this->createMock(Observer::class);
        $observerMock->method('getEvent')->willReturn($eventMock);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('Broker offline'));

        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([40028]);

        $this->observer->execute($observerMock);
    }

    public function testExecuteSkipsWhenEdgeSyncIsDisabled(): void
    {
        $this->configMock->method('isEnabled')->willReturn(false);
        $observerMock = $this->createMock(Observer::class);

        $this->publisherMock->expects($this->never())->method('publish');
        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $this->observer->execute($observerMock);
    }
}
