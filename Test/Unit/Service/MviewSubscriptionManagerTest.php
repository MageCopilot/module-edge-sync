<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Service\MviewSubscriptionManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Mview\View\StateInterface;
use Magento\Framework\Mview\ViewInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MviewSubscriptionManagerTest extends TestCase
{
    private IndexerRegistry&MockObject $indexerRegistryMock;
    private ResourceConnection&Stub $resourceConnectionStub;
    private LoggerInterface $loggerStub;
    private MviewSubscriptionManager $manager;

    protected function setUp(): void
    {
        $this->indexerRegistryMock = $this->createMock(IndexerRegistry::class);
        $this->resourceConnectionStub = $this->createStub(ResourceConnection::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);

        $this->manager = new MviewSubscriptionManager(
            $this->indexerRegistryMock,
            $this->resourceConnectionStub,
            $this->loggerStub
        );
    }

    public function testEnsureSubscribedSwitchesRealtimeIndexerToScheduledAndSubscribes(): void
    {
        $stateMock = $this->createStub(StateInterface::class);
        $stateMock->method('getMode')->willReturn(StateInterface::MODE_DISABLED);

        $viewMock = $this->createMock(ViewInterface::class);
        $viewMock->method('getState')->willReturn($stateMock);
        $viewMock->expects($this->once())->method('subscribe')->willReturnSelf();

        $indexerMock = $this->createMock(IndexerInterface::class);
        $indexerMock->method('isScheduled')->willReturn(false);
        $indexerMock->expects($this->once())->method('setScheduled')->with(true);
        $indexerMock->method('getView')->willReturn($viewMock);

        $this->indexerRegistryMock->expects($this->once())
            ->method('get')
            ->with(MviewSubscriptionManager::VIEW_ID)
            ->willReturn($indexerMock);

        $connectionMock = $this->createMock(AdapterInterface::class);
        $this->resourceConnectionStub->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionStub->method('getTableName')->willReturnArgument(0);
        $connectionMock->expects($this->once())
            ->method('isTableExists')
            ->with(MviewSubscriptionManager::CHANGELOG_TABLE)
            ->willReturn(true);

        $this->assertTrue($this->manager->ensureSubscribed());
    }

    public function testEnsureSubscribedRepairsMissingChangelogTableEvenWhenModeEnabled(): void
    {
        $stateMock = $this->createStub(StateInterface::class);
        $stateMock->method('getMode')->willReturn(StateInterface::MODE_ENABLED);

        $viewMock = $this->createMock(ViewInterface::class);
        $viewMock->method('getState')->willReturn($stateMock);
        $viewMock->expects($this->once())->method('subscribe')->willReturnSelf();

        $indexerMock = $this->createMock(IndexerInterface::class);
        $indexerMock->method('isScheduled')->willReturn(true);
        $indexerMock->expects($this->never())->method('setScheduled');
        $indexerMock->method('getView')->willReturn($viewMock);

        $this->indexerRegistryMock->expects($this->once())->method('get')->willReturn($indexerMock);

        $connectionMock = $this->createMock(AdapterInterface::class);
        $this->resourceConnectionStub->method('getConnection')->willReturn($connectionMock);
        $this->resourceConnectionStub->method('getTableName')->willReturnArgument(0);
        $connectionMock->expects($this->exactly(2))
            ->method('isTableExists')
            ->with(MviewSubscriptionManager::CHANGELOG_TABLE)
            ->willReturnOnConsecutiveCalls(false, true);

        $this->assertTrue($this->manager->ensureSubscribed());
    }
}
