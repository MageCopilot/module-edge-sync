<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model\Indexer;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Indexer\ProductIndexer;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Service\IndexerService;
use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductIndexerTest extends TestCase
{
    private IndexerService&MockObject $indexerServiceMock;
    private PublisherInterface&MockObject $publisherMock;
    private LoggerInterface $loggerStub;
    private Config $configStub;
    private TransientBufferInterface $transientBufferStub;
    private ProductIndexer $indexer;

    protected function setUp(): void
    {
        $this->indexerServiceMock = $this->createMock(IndexerService::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->configStub = $this->createStub(Config::class);
        $this->transientBufferStub = $this->createStub(TransientBufferInterface::class);

        $this->configStub->method('getMviewChunkSize')->willReturn(2);

        $this->indexer = new ProductIndexer(
            $this->indexerServiceMock,
            $this->publisherMock,
            $this->loggerStub,
            $this->configStub,
            $this->transientBufferStub
        );
    }

    public function testExecuteDispatchesMviewBatchesToRabbitMq(): void
    {
        $chunks = [];
        $this->publisherMock->expects($this->exactly(2))
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(function (string $raw) use (&$chunks): bool {
                    $payload = json_decode($raw, true);
                    $chunks[] = $payload['ids'] ?? [];
                    return is_array($payload)
                        && ($payload['reason'] ?? '') === 'mview_indexer'
                        && isset($payload['updated_at_ms'])
                        && is_int($payload['updated_at_ms']);
                })
            );

        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $this->indexer->execute([10, 10, 20, 30, 0, -1]);
        $this->assertSame([[10, 20], [30]], $chunks);
    }

    public function testExecuteFallsBackToSynchronousReindexOnPublishFailure(): void
    {
        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('Broker offline'));

        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([10, 20]);

        $this->indexer->execute([10, 20]);
    }

    public function testExecuteListAndFullRemainSynchronous(): void
    {
        $this->publisherMock->expects($this->never())->method('publish');
        $this->indexerServiceMock->expects($this->once())->method('reindexList')->with([5, 6]);
        $this->indexerServiceMock->expects($this->once())->method('reindexAll')->with(false);

        $this->indexer->executeList([5, 6]);
        $this->indexer->executeFull();
    }
}
