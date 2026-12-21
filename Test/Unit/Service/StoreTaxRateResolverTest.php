<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Test\Unit\Service;

use MageCopilot\EdgeSync\Service\StoreTaxRateResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Api\TaxCalculationInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class StoreTaxRateResolverTest extends TestCase
{
    public function testCalculatePriceInclTaxAppliesRateWhenPricesExcludeTaxAndCachesRate(): void
    {
        $scopeConfigStub = $this->createStub(ScopeConfigInterface::class);
        $scopeConfigStub->method('isSetFlag')->willReturnMap([
            ['tax/calculation/price_includes_tax', ScopeInterface::SCOPE_STORE, 1, false],
        ]);

        $taxCalculationMock = $this->createMock(TaxCalculationInterface::class);
        $taxCalculationMock->expects($this->exactly(2))
            ->method('getDefaultCalculatedRate')
            ->with(2, null, '1')
            ->willReturn(21.0);

        $storeStub = $this->createStub(StoreInterface::class);
        $storeStub->method('getId')->willReturn(1);
        $storeManagerStub = $this->createStub(StoreManagerInterface::class);
        $storeManagerStub->method('getStore')->willReturn($storeStub);

        $resolver = new StoreTaxRateResolver(
            $scopeConfigStub,
            $taxCalculationMock,
            $storeManagerStub,
            $this->createStub(LoggerInterface::class)
        );

        // First call computes 100.0 * 1.21 = 121.0; second call hits rateCache without re-querying
        $this->assertSame(121.0, $resolver->calculatePriceInclTax(100.0, 2, 1));
        $this->assertSame(60.5, $resolver->calculatePriceInclTax(50.0, 2, 1));

        // Resetting runtime cache clears rateCache so next call re-queries TaxCalculationInterface
        $resolver->resetRuntimeCache();
        $this->assertSame(242.0, $resolver->calculatePriceInclTax(200.0, 2, 1));
    }

    public function testCalculatePriceInclTaxPreservesCatalogPriceWhenPricesAlreadyIncludeTax(): void
    {
        $scopeConfigStub = $this->createStub(ScopeConfigInterface::class);
        $scopeConfigStub->method('isSetFlag')->willReturnMap([
            ['tax/calculation/price_includes_tax', ScopeInterface::SCOPE_STORE, 1, true],
        ]);

        $taxCalculationMock = $this->createMock(TaxCalculationInterface::class);
        $taxCalculationMock->expects($this->never())->method('getDefaultCalculatedRate');

        $resolver = new StoreTaxRateResolver($scopeConfigStub, $taxCalculationMock);

        $this->assertSame(121.0, $resolver->calculatePriceInclTax(121.0, 2, 1));
    }

    public function testGetPriceDisplayModeMapsTaxDisplayType(): void
    {
        $scopeConfigStub = $this->createStub(ScopeConfigInterface::class);
        $scopeConfigStub->method('getValue')->willReturnMap([
            ['tax/display/type', ScopeInterface::SCOPE_STORE, 1, 1],
            ['tax/display/type', ScopeInterface::SCOPE_STORE, 2, 2],
            ['tax/display/type', ScopeInterface::SCOPE_STORE, 3, 3],
        ]);

        $resolver = new StoreTaxRateResolver($scopeConfigStub);

        $this->assertSame('excl', $resolver->getPriceDisplayMode(1));
        $this->assertSame('incl', $resolver->getPriceDisplayMode(2));
        $this->assertSame('incl', $resolver->getPriceDisplayMode(3));
    }
}
