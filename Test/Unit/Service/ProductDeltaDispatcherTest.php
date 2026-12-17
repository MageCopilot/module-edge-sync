<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\MviewSubscriptionManager;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ProductDeltaDispatcherTest extends TestCase
{
    private Config&Stub $configStub;
    private LoggerInterface $loggerStub;
    private PublisherInterface&MockObject $publisherMock;
    private IndexerService&MockObject $indexerServiceMock;
    private TransientBufferInterface&Stub $transientBufferStub;
    private ResourceConnection&Stub $resourceConnectionStub;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);
        $this->indexerServiceMock = $this->createMock(IndexerService::class);
        $this->transientBufferStub = $this->createStub(TransientBufferInterface::class);
        $this->resourceConnectionStub = $this->createStub(ResourceConnection::class);

        $this->configStub->method('getMviewChunkSize')->willReturn(2);
        $this->configStub->method('getMassiveBatchThreshold')->willReturn(5);
    }

    public function testDispatchIdsDeduplicatesSortsAndChunksViaAmqp(): void
    {
        $publishedChunks = [];

        $this->publisherMock->expects($this->exactly(2))
            ->method('publish')
            ->with(
                Consumer::TOPIC_PRODUCT_SYNC,
                $this->callback(function (string $raw) use (&$publishedChunks): bool {
                    $payload = json_decode($raw, true);
                    if (!is_array($payload)) {
                        return false;
                    }
                    $publishedChunks[] = $payload['ids'] ?? [];
                    return array_key_first($payload) === 'updated_at_ms'
                        && ($payload['action'] ?? '') === 'upsert'
                        && ($payload['reason'] ?? '') === 'category_save'
                        && ($payload['category_id'] ?? null) === 42
                        && isset($payload['updated_at_ms'])
                        && is_int($payload['updated_at_ms']);
                })
            );

        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $dispatcher = new ProductDeltaDispatcher(
            $this->configStub,
            $this->loggerStub,
            $this->publisherMock,
            $this->indexerServiceMock,
            $this->transientBufferStub,
            $this->resourceConnectionStub
        );

        $res = $dispatcher->dispatchIds([30, 10, -5, 0, 20, 10], 'category_save', ['category_id' => 42]);

        $this->assertSame('ok', $res['status']);
        $this->assertSame(3, $res['total']);
        $this->assertSame(2, $res['published_chunks']);
        $this->assertSame([[10, 20], [30]], $publishedChunks);
    }

    public function testDispatchIdsFallsBackToDirectSyncForBoundedBatchWhenAmqpFails(): void
    {
        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('Broker offline'));

        $this->indexerServiceMock->expects($this->exactly(2))
            ->method('reindexList')
            ->willReturnOnConsecutiveCalls(
                ['indexed' => 2, 'deleted' => 0, 'failed' => 0],
                ['indexed' => 1, 'deleted' => 0, 'failed' => 0]
            );

        $transientBufferMock = $this->createMock(TransientBufferInterface::class);
        $transientBufferMock->expects($this->never())->method('bufferProductIds');

        $dispatcher = new ProductDeltaDispatcher(
            $this->configStub,
            $this->loggerStub,
            $this->publisherMock,
            $this->indexerServiceMock,
            $transientBufferMock,
            $this->resourceConnectionStub
        );

        $res = $dispatcher->dispatchIds([1, 2, 3], 'catalogrule_partial_apply');

        $this->assertSame('ok', $res['status']);
        $this->assertSame(3, $res['direct_synced']);
        $this->assertSame(0, $res['staggered']);
    }

    public function testDispatchIdsStaggersMassiveBatchToMviewChangelogWithoutOpeningCircuitBreaker(): void
    {
        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->willThrowException(new \RuntimeException('AMQP connection refused'));

        $this->indexerServiceMock->expects($this->never())->method('reindexList');
        $transientBufferMock = $this->createMock(TransientBufferInterface::class);
        $transientBufferMock->expects($this->never())->method('bufferProductIds');

        $connectionMock = $this->createMock(AdapterInterface::class);
        $connectionMock->method('isTableExists')->willReturn(true);
        $connectionMock->expects($this->once())
            ->method('insertArray')
            ->with(
                MviewSubscriptionManager::CHANGELOG_TABLE,
                ['entity_id'],
                [
                    ['entity_id' => 1],
                    ['entity_id' => 2],
                    ['entity_id' => 3],
                    ['entity_id' => 4],
                    ['entity_id' => 5],
                    ['entity_id' => 6],
                ]
            );

        $this->resourceConnectionStub->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionStub->method('getTableName')->willReturnArgument(0);

        $dispatcher = new ProductDeltaDispatcher(
            $this->configStub,
            $this->loggerStub,
            $this->publisherMock,
            $this->indexerServiceMock,
            $transientBufferMock,
            $this->resourceConnectionStub
        );

        $res = $dispatcher->dispatchIds([6, 5, 4, 3, 2, 1], 'catalogrule_full_apply');

        $this->assertSame('staggered', $res['status']);
        $this->assertSame(6, $res['staggered']);
        $this->assertSame(0, $res['direct_synced']);
        $this->assertSame(0, $res['buffered']);
    }
}
