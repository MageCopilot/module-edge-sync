<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service\Stock;

use MageCopilot\EdgeSync\Model\StockSyncConfig;
use MageCopilot\EdgeSync\Service\Stock\StockUpdateCoalescer;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class StockUpdateCoalescerTest extends TestCase
{
    /**
     * Typed stock sync configuration double.
     *
     * @var StockSyncConfig&Stub
     */
    private StockSyncConfig $configStub;

    /**
     * PSR-3 logger double.
     *
     * @var LoggerInterface&Stub
     */
    private LoggerInterface $loggerStub;

    /**
     * In-memory cache storage.
     *
     * @var array<string, array{data: string, ttl: int|null}>
     */
    private array $cacheStorage = [];

    /**
     * In-memory Magento cache double.
     *
     * @var CacheInterface&Stub
     */
    private CacheInterface $cacheStub;

    protected function setUp(): void
    {
        $this->configStub = $this->createStub(StockSyncConfig::class);
        $this->loggerStub = $this->createStub(LoggerInterface::class);
        $this->cacheStorage = [];

        $this->cacheStub = $this->createStub(CacheInterface::class);
        $this->cacheStub->method('load')->willReturnCallback(function (string $id): string|false {
            return $this->cacheStorage[$id]['data'] ?? false;
        });
        $this->cacheStub->method('save')->willReturnCallback(
            function (string $data, string $id, array $tags = [], ?int $lifeTime = null): bool {
                $this->cacheStorage[$id] = ['data' => $data, 'ttl' => $lifeTime];
                return true;
            }
        );
        $this->cacheStub->method('remove')->willReturnCallback(function (string $id): bool {
            unset($this->cacheStorage[$id]);
            return true;
        });
    }

    public function testFilterSkusForPublishLeadingEdgeAndTrailingDirtyMarker(): void
    {
        $this->configStub->method('getStockCoalesceWindowSec')->willReturn(3);
        $coalescer = new StockUpdateCoalescer($this->cacheStub, $this->configStub, $this->loggerStub);

        $first = $coalescer->filterSkusForPublish([' SKU-A ', 'SKU-A', '', 'SKU-B'], 1);
        $this->assertSame(['SKU-A', 'SKU-B'], $first);

        $second = $coalescer->filterSkusForPublish(['SKU-A'], 1);
        $this->assertSame([], $second);

        $hashA = sha1('1|sku-a');
        $this->assertArrayHasKey('mc_es_stk_pub_' . $hashA, $this->cacheStorage);
        $this->assertSame(3, $this->cacheStorage['mc_es_stk_pub_' . $hashA]['ttl']);
        $this->assertArrayHasKey('mc_es_stk_dirty_' . $hashA, $this->cacheStorage);
        $this->assertSame(120, $this->cacheStorage['mc_es_stk_dirty_' . $hashA]['ttl']);
    }

    public function testFilterSkusForPublishBypassesCoalescingWhenWindowIsZero(): void
    {
        $this->configStub->method('getStockCoalesceWindowSec')->willReturn(0);
        $coalescer = new StockUpdateCoalescer($this->cacheStub, $this->configStub, $this->loggerStub);

        $this->assertSame(['SKU-A'], $coalescer->filterSkusForPublish(['SKU-A'], 1));
        $this->assertSame(['SKU-A'], $coalescer->filterSkusForPublish(['SKU-A'], 1));
        $this->assertSame([], $this->cacheStorage);
    }

    public function testFilterStaleSkusForConsumerSkipsSupersededAndKeepsDirtyOrNullTimestamp(): void
    {
        $coalescer = new StockUpdateCoalescer($this->cacheStub, $this->configStub, $this->loggerStub);
        $coalescer->recordProcessedSkus(['SKU-1', 'SKU-2'], 1, 2000);

        $this->assertSame(
            ['SKU-1', 'SKU-2'],
            $coalescer->filterStaleSkusForConsumer(['SKU-1', 'SKU-2'], 1, null)
        );

        $this->assertSame(
            [],
            $coalescer->filterStaleSkusForConsumer(['SKU-1'], 1, 1500)
        );
        $this->assertSame(
            ['SKU-1'],
            $coalescer->filterStaleSkusForConsumer(['SKU-1'], 1, 2500)
        );

        // Simulate a newer trailing dirty burst after lastProcessedMs (2200 > 2000)
        $hash1 = sha1('1|sku-1');
        $this->cacheStorage['mc_es_stk_dirty_' . $hash1] = ['data' => '2200', 'ttl' => 120];
        $this->assertSame(
            ['SKU-1'],
            $coalescer->filterStaleSkusForConsumer(['SKU-1'], 1, 1500)
        );
    }

    public function testRecordProcessedSkusClearsOlderDirtyMarkerOnly(): void
    {
        $coalescer = new StockUpdateCoalescer($this->cacheStub, $this->configStub, $this->loggerStub);

        $hash1 = sha1('1|sku-old');
        $hash2 = sha1('1|sku-new');
        $this->cacheStorage['mc_es_stk_dirty_' . $hash1] = ['data' => '1000', 'ttl' => 120];
        $this->cacheStorage['mc_es_stk_dirty_' . $hash2] = ['data' => '2000', 'ttl' => 120];

        $coalescer->recordProcessedSkus(['SKU-OLD', 'SKU-NEW'], 1, 1500);

        $this->assertArrayNotHasKey('mc_es_stk_dirty_' . $hash1, $this->cacheStorage);
        $this->assertArrayHasKey('mc_es_stk_dirty_' . $hash2, $this->cacheStorage);
    }

    public function testShouldDispatchWatermarkSkuHandlesDirtyFreshStaleAndUnknownSkus(): void
    {
        $coalescer = new StockUpdateCoalescer($this->cacheStub, $this->configStub, $this->loggerStub);
        $nowMs = 100_000;

        // Freshly processed 2s ago (< 10s window), no dirty marker -> skip
        $coalescer->recordProcessedSkus(['SKU-FRESH'], 1, $nowMs - 2000);
        $this->assertFalse($coalescer->shouldDispatchWatermarkSku('SKU-FRESH', 1, $nowMs));

        // Processed 15s ago (>= 10s window) -> dispatch
        $coalescer->recordProcessedSkus(['SKU-OLD'], 1, $nowMs - 15000);
        $this->assertTrue($coalescer->shouldDispatchWatermarkSku('SKU-OLD', 1, $nowMs));

        // Processed 1s ago, but has trailing dirty burst marker -> must dispatch
        $coalescer->recordProcessedSkus(['SKU-DIRTY'], 1, $nowMs - 1000);
        $this->cacheStorage['mc_es_stk_dirty_' . sha1('1|sku-dirty')] = [
            'data' => (string) ($nowMs - 500),
            'ttl' => 120,
        ];
        $this->assertTrue($coalescer->shouldDispatchWatermarkSku('SKU-DIRTY', 1, $nowMs));

        // Unknown SQL/ERP SKU never seen by plugins -> dispatch
        $this->assertTrue($coalescer->shouldDispatchWatermarkSku('SKU-ERP', 1, $nowMs));
    }

    public function testFilterParentsForReindexSuppressesDuplicatesAndRespectsZeroWindow(): void
    {
        $this->configStub->method('getParentCoalesceWindowSec')->willReturn(5);
        $coalescer = new StockUpdateCoalescer($this->cacheStub, $this->configStub, $this->loggerStub);

        $this->assertSame([10, 20], $coalescer->filterParentsForReindex([10, 10, 20, 0, -5]));
        $this->assertSame([30], $coalescer->filterParentsForReindex([10, 30]));

        $zeroConfigStub = $this->createStub(StockSyncConfig::class);
        $zeroConfigStub->method('getParentCoalesceWindowSec')->willReturn(0);
        $noWindowCoalescer = new StockUpdateCoalescer($this->cacheStub, $zeroConfigStub, $this->loggerStub);
        $this->assertSame([10, 30], $noWindowCoalescer->filterParentsForReindex([10, 30]));
    }

    public function testCacheExceptionsFailOpenSafely(): void
    {
        $failingCache = $this->createStub(CacheInterface::class);
        $failingCache->method('load')->willThrowException(new \RuntimeException('Redis down'));
        $failingCache->method('save')->willThrowException(new \RuntimeException('Redis down'));

        $this->configStub->method('getStockCoalesceWindowSec')->willReturn(3);
        $this->configStub->method('getParentCoalesceWindowSec')->willReturn(5);

        $coalescer = new StockUpdateCoalescer($failingCache, $this->configStub, $this->loggerStub);

        $this->assertSame(['SKU-X'], $coalescer->filterSkusForPublish(['SKU-X'], 1));
        $this->assertSame(['SKU-X'], $coalescer->filterStaleSkusForConsumer(['SKU-X'], 1, 1000));
        $coalescer->recordProcessedSkus(['SKU-X'], 1, 1000);
        $this->assertTrue($coalescer->shouldDispatchWatermarkSku('SKU-X', 1));
        $this->assertSame([99], $coalescer->filterParentsForReindex([99]));
    }
}
