<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Model;

use MageCopilot\EdgeSync\Model\StockSyncConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class StockSyncConfigTest extends TestCase
{
    public function testDefaultsAreReturnedWhenUnset(): void
    {
        $defaultsConfig = new StockSyncConfig($this->createStub(ScopeConfigInterface::class));

        $this->assertSame(3, $defaultsConfig->getStockCoalesceWindowSec());
        $this->assertSame(5, $defaultsConfig->getParentCoalesceWindowSec());
        $this->assertSame(100, $defaultsConfig->getStockChunkSize());
        $this->assertTrue($defaultsConfig->isRouteInventoryWatermarksToStockQueueEnabled());
    }

    public function testConfiguredValuesAreClampedAndZeroDisablesCoalescing(): void
    {
        $scopeConfigMock = $this->createMock(ScopeConfigInterface::class);
        $scopeConfigMock->expects($this->exactly(7))
            ->method('getValue')
            ->with(
                $this->callback(
                    static fn (string $path): bool => str_starts_with($path, 'magecopilot_edgesync/mview/')
                ),
                ScopeInterface::SCOPE_STORE,
                null
            )
            ->willReturnOnConsecutiveCalls('0', '-5', '999', '0', '999', '0', '0');

        $config = new StockSyncConfig($scopeConfigMock);

        $this->assertSame(0, $config->getStockCoalesceWindowSec());
        $this->assertSame(0, $config->getStockCoalesceWindowSec());
        $this->assertSame(60, $config->getStockCoalesceWindowSec());
        $this->assertSame(0, $config->getParentCoalesceWindowSec());
        $this->assertSame(120, $config->getParentCoalesceWindowSec());
        $this->assertSame(1, $config->getStockChunkSize());
        $this->assertFalse($config->isRouteInventoryWatermarksToStockQueueEnabled());
    }
}
