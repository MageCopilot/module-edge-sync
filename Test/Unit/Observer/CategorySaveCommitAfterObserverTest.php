<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Observer;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Observer\CategorySaveCommitAfterObserver;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Catalog\Model\Category;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CategorySaveCommitAfterObserverTest extends TestCase
{
    private Config&Stub $configStub;
    private ResourceConnection&Stub $resourceConnectionStub;
    private AdapterInterface&Stub $connectionStub;
    private ProductDeltaDispatcher&MockObject $deltaDispatcherMock;
    private LoggerInterface $loggerStub;
    private CategorySaveCommitAfterObserver $observer;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(Config::class);
        $this->resourceConnectionStub = $this->createStub(ResourceConnection::class);
        $this->connectionStub = $this->createStub(AdapterInterface::class);
        $this->deltaDispatcherMock = $this->createMock(ProductDeltaDispatcher::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);

        $this->resourceConnectionStub->method('getConnection')->willReturn($this->connectionStub);
        $this->resourceConnectionStub->method('getTableName')->willReturnArgument(0);

        $this->observer = new CategorySaveCommitAfterObserver(
            $this->configStub,
            $this->resourceConnectionStub,
            $this->deltaDispatcherMock,
            $this->loggerStub
        );
    }

    public function testExecuteDispatchesCategoryAndDescendantProductsOnNameChange(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->connectionStub->method('getTransactionLevel')->willReturn(0);

        $categoryStub = $this->createStub(Category::class);
        $categoryStub->method('getId')->willReturn(15);
        $categoryStub->method('getPath')->willReturn('1/2/15');
        $categoryStub->method('dataHasChangedFor')->willReturnCallback(
            static fn(string $field): bool => $field === 'name'
        );
        $categoryStub->method('getData')->willReturn(null);

        $descendantSelectStub = $this->createStub(Select::class);
        $descendantSelectStub->method('from')->willReturnSelf();
        $descendantSelectStub->method('where')->willReturnSelf();

        $relSelectStub = $this->createStub(Select::class);
        $relSelectStub->method('distinct')->willReturnSelf();
        $relSelectStub->method('from')->willReturnSelf();
        $relSelectStub->method('where')->willReturnSelf();

        $this->connectionStub->method('select')
            ->willReturnOnConsecutiveCalls($descendantSelectStub, $relSelectStub);
        $this->connectionStub->method('fetchCol')
            ->willReturnOnConsecutiveCalls(['18', '22'], ['101', '102', '103']);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([101, 102, 103], 'category_save', ['category_id' => 15])
            ->willReturn([
                'status' => 'ok',
                'total' => 3,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('catalog_category_save_commit_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'category' ? $categoryStub : null
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->observer->execute($observerStub);
    }

    public function testExecuteSkipsWhenNoIndexableAttributeOrProductAssignmentChanged(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);

        $categoryStub = $this->createStub(Category::class);
        $categoryStub->method('getId')->willReturn(15);
        $categoryStub->method('dataHasChangedFor')->willReturn(false);
        $categoryStub->method('getData')->willReturn(null);

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('catalog_category_save_commit_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'category' ? $categoryStub : null
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->deltaDispatcherMock->expects($this->never())->method('dispatchIds');

        $this->observer->execute($observerStub);
    }

    public function testExecuteDispatchesCategoryMoveAndChangedProductIds(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->connectionStub->method('getTransactionLevel')->willReturn(0);

        $categoryStub = $this->createStub(Category::class);
        $categoryStub->method('getId')->willReturn(20);
        $categoryStub->method('getPath')->willReturn('1/2/5/20');
        $categoryStub->method('dataHasChangedFor')->willReturn(false);
        $categoryStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'changed_product_ids' ? [500] : null
        );

        $descendantSelectStub = $this->createStub(Select::class);
        $descendantSelectStub->method('from')->willReturnSelf();
        $descendantSelectStub->method('where')->willReturnSelf();

        $relSelectStub = $this->createStub(Select::class);
        $relSelectStub->method('distinct')->willReturnSelf();
        $relSelectStub->method('from')->willReturnSelf();
        $relSelectStub->method('where')->willReturnSelf();

        $this->connectionStub->method('select')
            ->willReturnOnConsecutiveCalls($descendantSelectStub, $relSelectStub);
        $this->connectionStub->method('fetchCol')
            ->willReturnOnConsecutiveCalls([], ['201']);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([500, 201], 'category_move', ['category_id' => 20])
            ->willReturn([
                'status' => 'ok',
                'total' => 2,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('catalog_category_move_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => match ($key) {
                'category' => $categoryStub,
                'parent_id' => 5,
                default => null,
            }
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->observer->execute($observerStub);
    }

    public function testExecuteDispatchesWhenIsAnchorChanges(): void
    {
        $this->configStub->method('isEnabled')->willReturn(true);
        $this->connectionStub->method('getTransactionLevel')->willReturn(0);

        $categoryStub = $this->createStub(Category::class);
        $categoryStub->method('getId')->willReturn(3);
        $categoryStub->method('getPath')->willReturn('1/2/3');
        $categoryStub->method('dataHasChangedFor')->willReturnCallback(
            static fn(string $field): bool => $field === 'is_anchor'
        );
        $categoryStub->method('getData')->willReturn(null);

        $descendantSelectStub = $this->createStub(Select::class);
        $descendantSelectStub->method('from')->willReturnSelf();
        $descendantSelectStub->method('where')->willReturnSelf();

        $relSelectStub = $this->createStub(Select::class);
        $relSelectStub->method('distinct')->willReturnSelf();
        $relSelectStub->method('from')->willReturnSelf();
        $relSelectStub->method('where')->willReturnSelf();

        $this->connectionStub->method('select')
            ->willReturnOnConsecutiveCalls($descendantSelectStub, $relSelectStub);
        $this->connectionStub->method('fetchCol')
            ->willReturnOnConsecutiveCalls(['5'], ['42']);

        $this->deltaDispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([42], 'category_save', ['category_id' => 3])
            ->willReturn([
                'status' => 'ok',
                'total' => 1,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $eventStub = $this->createStub(Event::class);
        $eventStub->method('getName')->willReturn('catalog_category_save_commit_after');
        $eventStub->method('getData')->willReturnCallback(
            static fn(string $key): mixed => $key === 'category' ? $categoryStub : null
        );

        $observerStub = $this->createStub(Observer::class);
        $observerStub->method('getEvent')->willReturn($eventStub);

        $this->observer->execute($observerStub);
    }
}
