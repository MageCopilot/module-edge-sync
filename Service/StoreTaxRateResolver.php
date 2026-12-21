<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Api\TaxCalculationInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves and caches store default tax rates and tax-inclusive product prices.
 */
class StoreTaxRateResolver
{
    private const XML_PATH_PRICE_INCLUDES_TAX = 'tax/calculation/price_includes_tax';
    private const XML_PATH_TAX_DISPLAY_TYPE = 'tax/display/type';

    /**
     * Cached tax rate percentage keyed by "{storeId}:{taxClassId}".
     *
     * @var array<string, float>
     */
    private array $rateCache = [];

    /**
     * Cached price_includes_tax flag keyed by store ID.
     *
     * @var array<int, bool>
     */
    private array $priceIncludesTaxCache = [];

    /**
     * @param ScopeConfigInterface|null $scopeConfig
     * @param TaxCalculationInterface|null $taxCalculation
     * @param StoreManagerInterface|null $storeManager
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        private ?ScopeConfigInterface $scopeConfig = null,
        private ?TaxCalculationInterface $taxCalculation = null,
        private ?StoreManagerInterface $storeManager = null,
        private ?LoggerInterface $logger = null
    ) {
    }

    /**
     * Resolve default tax rate percentage for a store and product tax class ID.
     *
     * @param int $taxClassId
     * @param int|null $storeId
     * @return float
     */
    public function getRate(int $taxClassId, ?int $storeId = null): float
    {
        if ($taxClassId <= 0) {
            return 0.0;
        }

        $resolvedStoreId = $storeId ?? $this->resolveCurrentStoreId();
        $cacheKey = "{$resolvedStoreId}:{$taxClassId}";

        if (array_key_exists($cacheKey, $this->rateCache)) {
            return $this->rateCache[$cacheKey];
        }

        $rate = 0.0;
        if ($this->taxCalculation !== null) {
            try {
                $rate = (float) $this->taxCalculation->getDefaultCalculatedRate(
                    $taxClassId,
                    null,
                    (string) $resolvedStoreId
                );
            } catch (\Throwable $e) {
                $this->logger?->warning(sprintf(
                    '[MageCopilot_EdgeSync] Failed calculating tax rate for store %d class %d: %s',
                    $resolvedStoreId,
                    $taxClassId,
                    $e->getMessage()
                ));
                $rate = 0.0;
            }
        }

        return $this->rateCache[$cacheKey] = max(0.0, $rate);
    }

    /**
     * Check whether catalog base prices in the store already include tax.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function doesPriceIncludeTax(?int $storeId = null): bool
    {
        $resolvedStoreId = $storeId ?? $this->resolveCurrentStoreId();
        if (array_key_exists($resolvedStoreId, $this->priceIncludesTaxCache)) {
            return $this->priceIncludesTaxCache[$resolvedStoreId];
        }

        $includesTax = false;
        if ($this->scopeConfig !== null) {
            $includesTax = $this->scopeConfig->isSetFlag(
                self::XML_PATH_PRICE_INCLUDES_TAX,
                ScopeInterface::SCOPE_STORE,
                $resolvedStoreId
            );
        }

        return $this->priceIncludesTaxCache[$resolvedStoreId] = $includesTax;
    }

    /**
     * Calculate the tax-inclusive price for a catalog price and tax class ID.
     *
     * @param float $price
     * @param int $taxClassId
     * @param int|null $storeId
     * @return float
     */
    public function calculatePriceInclTax(float $price, int $taxClassId, ?int $storeId = null): float
    {
        if ($price <= 0.0) {
            return 0.0;
        }

        $resolvedStoreId = $storeId ?? $this->resolveCurrentStoreId();
        if ($this->doesPriceIncludeTax($resolvedStoreId)) {
            return (float) round($price, 2);
        }

        $rate = $this->getRate($taxClassId, $resolvedStoreId);
        return (float) round($price * (1.0 + ($rate / 100.0)), 2);
    }

    /**
     * Resolve storefront tax display mode ('excl' or 'incl') from tax/display/type.
     *
     * @param int|null $storeId
     * @return string
     */
    public function getPriceDisplayMode(?int $storeId = null): string
    {
        if ($this->scopeConfig === null) {
            return 'excl';
        }

        $resolvedStoreId = $storeId ?? $this->resolveCurrentStoreId();
        $displayType = (int) $this->scopeConfig->getValue(
            self::XML_PATH_TAX_DISPLAY_TYPE,
            ScopeInterface::SCOPE_STORE,
            $resolvedStoreId
        );

        return in_array($displayType, [2, 3], true) ? 'incl' : 'excl';
    }

    /**
     * Clear cached tax rates and store tax settings.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->rateCache = [];
        $this->priceIncludesTaxCache = [];
    }

    /**
     * Resolve active store ID with safe fallback to store ID 1.
     *
     * @return int
     */
    private function resolveCurrentStoreId(): int
    {
        if ($this->storeManager === null) {
            return 1;
        }

        try {
            $storeId = (int) $this->storeManager->getStore()->getId();
            if ($storeId > 0) {
                return $storeId;
            }
        } catch (\Throwable $e) {
            $this->logger?->debug(
                '[MageCopilot_EdgeSync] Falling back to store ID 1 in StoreTaxRateResolver: ' . $e->getMessage()
            );
        }

        return 1;
    }
}
