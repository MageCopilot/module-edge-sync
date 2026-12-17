<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Plugin;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Plugin\CatalogRuleApplyPlugin;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\CatalogRule\Model\Indexer\IndexBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CatalogRuleApplyPluginTest extends TestCase
{
    private Config&Stub $configStub;
    private ResourceConnection&Stub $resourceConnectionStub;
    private AdapterInterface&Stub $connectionStub;
    private ProductDeltaDispatcher&MockObject $deltaDispatcherMock;
    private LoggerInterface $loggerStub;
    private IndexBuilder $indexBuilderStub;
    private CatalogRuleApplyPlugin $plugin;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->resourceConnectionStub = $this->createStub(ResourceConnection::class);
        $this->connectionStub = $this->createStub(AdapterInterface::class);
        $this->deltaDispatcherMock = $this->createMock(ProductDeltaDispatcher::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->indexBuilderStub = $this->createStub(IndexBuilder::class);

        $this->resourceConnectionStub->method('getConnection')->willReturn($this->connectionStub);
        $this->resourceConnectionStub->method('getTableName')->willReturnArgument(0);

        $this->plugin = new CatalogRuleApplyPlugin(
            $this->configStub,
            $this->resourceConnectionStub,
            $this->deltaDispatcherMock,
            $this->loggerStub
        );
    }

    public function testAroundReindexFullDispatchesUnionOfBeforeAndAfterRuleProducts(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->connectionStub->method('isTableExists')->willReturn(true);

        $selectBefore = $this->createStub(Select::class);
        $selectBefore->method('distinct')->willReturnSelf();
        $selectBefore->method('from')->willReturnSelf();

        $selectAfter = $this->createStub(Select::class);
        $selectAfter->method('distinct')->willReturnSelf();
        $selectAfter->method('from')->willReturnSelf();

        $this->connectionStub->method('select')
            ->willReturnOnConsecutiveCalls($selectBefore, $selectAfter);
        $this->connectionStub->method('fetchCol')
            ->willReturnOnConsecutiveCalls(['10', '20'], ['20', '30']);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([10, 20, 20, 30], 'catalogrule_full_apply')
            ->willReturn([
                'status' => 'ok',
                'total' => 3,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $proceedCalled = false;
        $this->plugin->aroundReindexFull($this->indexBuilderStub, function () use (&$proceedCalled) {
            $proceedCalled = true;
            return 'done';
        });

        $this->assertTrue($proceedCalled);
    }

    public function testAfterReindexByIdsDispatchesPartialIds(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([55, 77], 'catalogrule_partial_apply')
            ->willReturn([
                'status' => 'ok',
                'total' => 2,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $result = $this->plugin->afterReindexByIds($this->indexBuilderStub, null, [55, 77]);
        $this->assertNull($result);
    }

    public function testAfterReindexByIdDispatchesSingleProductId(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([88], 'catalogrule_single_apply')
            ->willReturn([
                'status' => 'ok',
                'total' => 1,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $result = $this->plugin->afterReindexById($this->indexBuilderStub, null, 88);
        $this->assertNull($result);
    }

    public function testPluginSkipsDispatchWhenEdgeSyncDisabled(): void
    {
        $this->configStub->method('isEnabled')->willReturn(false);
        $this->deltaDispatcherMock->expects($this->never())->method('dispatchIds');

        $this->plugin->aroundReindexFull($this->indexBuilderStub, static fn(): string => 'ok');
        $this->plugin->afterReindexByIds($this->indexBuilderStub, null, [55]);
        $this->plugin->afterReindexById($this->indexBuilderStub, null, 88);
    }
}
