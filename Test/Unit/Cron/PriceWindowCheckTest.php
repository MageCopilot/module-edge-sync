<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Cron;

use MageCopilot\EdgeSync\Cron\PriceWindowCheck;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\FlagManager;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class PriceWindowCheckTest extends TestCase
{
    private ProductCollectionFactory $collectionFactoryMock;
    private TimezoneInterface $timezoneMock;
    private LoggerInterface $loggerMock;
    private PublisherInterface $publisherMock;
    private IndexerService $indexerServiceMock;

    protected function setUp(): void
    {
        $this->collectionFactoryMock = $this->createStub(ProductCollectionFactory::class);
        $this->timezoneMock = $this->createStub(TimezoneInterface::class);
        $this->loggerMock = $this->createStub(LoggerInterface::class);
        $this->publisherMock = $this->createMock(PublisherInterface::class);
        $this->indexerServiceMock = $this->createMock(IndexerService::class);

        $now = new \DateTimeImmutable('2026-11-09 12:00:00', new \DateTimeZone('UTC'));
        $this->timezoneMock->method('date')->willReturn($now);
        $this->timezoneMock->method('getConfigTimezone')->willReturn('UTC');
    }

    public function testExecutePublishesToRabbitMqWhenProductsFound(): void
    {
        $product1 = $this->createStub(Product::class);
        $product1->method('getId')->willReturn(101);
        $product1->method('getSku')->willReturn('SKU-PROMO-1');

        $collection = $this->createStub(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product1]));

        $this->collectionFactoryMock->method('create')->willReturn($collection);

        $this->publisherMock->expects($this->once())
            ->method('publish')
            ->with(
                PriceWindowCheck::TOPIC_NAME,
                $this->callback(function (string $json) {
                    $data = json_decode($json, true);
                    return $data['ids'] === [101]
                        && $data['skus'] === ['SKU-PROMO-1']
                        && $data['transition_date'] === '2026-11-09';
                })
            );

        $cron = new PriceWindowCheck(
            $this->collectionFactoryMock,
            $this->timezoneMock,
            $this->loggerMock,
            $this->publisherMock,
            $this->indexerServiceMock
        );

        $cron->execute();
    }

    public function testExecuteDoesNothingWhenNoTransitions(): void
    {
        $collection = $this->createStub(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $this->collectionFactoryMock->method('create')->willReturn($collection);

        $this->publisherMock->expects($this->never())->method('publish');
        $this->indexerServiceMock->expects($this->never())->method('reindexList');

        $cron = new PriceWindowCheck(
            $this->collectionFactoryMock,
            $this->timezoneMock,
            $this->loggerMock,
            $this->publisherMock,
            $this->indexerServiceMock
        );

        $cron->execute();
    }

    public function testExecuteFallsBackToDirectReindexWhenQueueFails(): void
    {
        $product1 = $this->createStub(Product::class);
        $product1->method('getId')->willReturn(102);
        $product1->method('getSku')->willReturn('SKU-FALLBACK-1');

        $collection = $this->createStub(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product1]));

        $this->collectionFactoryMock->method('create')->willReturn($collection);

        $this->publisherMock->method('publish')
            ->willThrowException(new \RuntimeException('Connection to RabbitMQ lost'));

        $this->indexerServiceMock->expects($this->once())
            ->method('reindexList')
            ->with([102])
            ->willReturn(['indexed' => 1, 'deleted' => 0, 'failed' => 0]);

        $cron = new PriceWindowCheck(
            $this->collectionFactoryMock,
            $this->timezoneMock,
            $this->loggerMock,
            $this->publisherMock,
            $this->indexerServiceMock
        );

        $cron->execute();
    }

    public function testExecuteSkipsWhenEdgeSyncDisabled(): void
    {
        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(false);

        $dispatcherMock = $this->createMock(ProductDeltaDispatcher::class);
        $dispatcherMock->expects($this->never())->method('dispatchIds');

        $cron = new PriceWindowCheck(
            $this->collectionFactoryMock,
            $this->timezoneMock,
            $this->loggerMock,
            $this->publisherMock,
            $this->indexerServiceMock,
            null,
            $configStub,
            $dispatcherMock
        );

        $cron->execute();
    }

    public function testExecuteTracksMultipleStoreTimezonesAndDispatchesViaDeltaDispatcher(): void
    {
        $configStub = $this->createStub(Config::class);
        $configStub->method('isEnabled')->willReturn(true);

        $storeEu = $this->createStub(StoreInterface::class);
        $storeEu->method('getId')->willReturn(1);
        $storeUs = $this->createStub(StoreInterface::class);
        $storeUs->method('getId')->willReturn(2);

        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStores')->with(false)->willReturn([$storeEu, $storeUs]);

        $timezoneStub = $this->createStub(TimezoneInterface::class);
        $timezoneStub->method('date')->willReturn(new \DateTimeImmutable('2026-11-09 23:05:00', new \DateTimeZone('UTC')));
        $timezoneStub->method('getConfigTimezone')->willReturnCallback(
            static fn(?string $scope = null, ?string $storeId = null): string => match ($storeId) {
                '1' => 'Europe/Madrid',
                '2' => 'America/New_York',
                default => 'UTC',
            }
        );

        $product1 = $this->createStub(Product::class);
        $product1->method('getId')->willReturn(305);
        $product1->method('getSku')->willReturn('PROMO-TZ-1');

        $collection = $this->createStub(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$product1]));
        $this->collectionFactoryMock->method('create')->willReturn($collection);

        // Europe/Madrid is already 2026-11-10 at 23:05 UTC; America/New_York is already processed for 2026-11-09
        $flagManagerMock = $this->createMock(FlagManager::class);
        $flagManagerMock->method('getFlagData')
            ->with(PriceWindowCheck::FLAG_PRICE_WINDOW_TZ_DATES)
            ->willReturn(json_encode(['America/New_York' => '2026-11-09']));
        $flagManagerMock->expects($this->once())
            ->method('saveFlag')
            ->with(
                PriceWindowCheck::FLAG_PRICE_WINDOW_TZ_DATES,
                $this->callback(function (string $json): bool {
                    $decoded = json_decode($json, true);
                    return is_array($decoded)
                        && ($decoded['America/New_York'] ?? '') === '2026-11-09'
                        && ($decoded['Europe/Madrid'] ?? '') === '2026-11-10';
                })
            );

        $dispatcherMock = $this->createMock(ProductDeltaDispatcher::class);
        $dispatcherMock->expects($this->once())
            ->method('dispatchIds')
            ->with([305], 'price_window_check', ['transition_date' => '2026-11-09'])
            ->willReturn([
                'status' => 'ok',
                'total' => 1,
                'published_chunks' => 1,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ]);

        $cron = new PriceWindowCheck(
            $this->collectionFactoryMock,
            $timezoneStub,
            $this->loggerMock,
            null,
            null,
            null,
            $configStub,
            $dispatcherMock,
            $storeManagerStub,
            $flagManagerMock
        );

        $cron->execute();
    }

    public function testExecuteUsesUtcForIntradaySpecialPriceWindow(): void
    {
        $timezoneStub = $this->createStub(TimezoneInterface::class);
        $timezoneStub->method('date')->willReturn(
            new \DateTimeImmutable('2026-11-09 09:05:00', new \DateTimeZone('America/Argentina/Buenos_Aires'))
        );
        $timezoneStub->method('getConfigTimezone')->willReturn('America/Argentina/Buenos_Aires');

        $capturedFilters = [];
        $collection = $this->createStub(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (array $filters) use (&$capturedFilters, $collection) {
                $capturedFilters = $filters;
                return $collection;
            }
        );
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->collectionFactoryMock->method('create')->willReturn($collection);

        $cron = new PriceWindowCheck(
            $this->collectionFactoryMock,
            $timezoneStub,
            $this->loggerMock
        );

        $cron->execute();

        $this->assertSame('special_from_date', $capturedFilters[0]['attribute'] ?? null);
        $this->assertSame('2026-11-09 11:00:00', $capturedFilters[0]['from'] ?? null);
        $this->assertSame('2026-11-09 12:05:00', $capturedFilters[0]['to'] ?? null);
        $this->assertSame('special_to_date', $capturedFilters[1]['attribute'] ?? null);
        $this->assertSame('2026-11-09 11:00:00', $capturedFilters[1]['from'] ?? null);
        $this->assertSame('2026-11-09 12:05:00', $capturedFilters[1]['to'] ?? null);
    }
}

