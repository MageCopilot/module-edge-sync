<?php

/**
 * MageCopilot - AI-Powered Store Operations Platform
 *
 * @category  MageCopilot
 * @package   MageCopilot_EdgeSync
 * @author    MageCopilot Team
 * @copyright Copyright (c) 2026 MageCopilot
 * @license   Proprietary
 */

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service\Mapper;

use MageCopilot\EdgeSync\Service\CatalogRulePriceResolver;
use MageCopilot\EdgeSync\Service\CurrencyRateResolver;
use MageCopilot\EdgeSync\Service\StoreTaxRateResolver;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolves customer group pricing, catalog price rules, tier prices, currency conversions, and tax-inclusive totals.
 */
class ProductPricingResolver
{
    /** @var int[]|null */
    private ?array $customerGroupIdsCache = null;

    /**
     * @param StoreManagerInterface         $storeManager
     * @param LoggerInterface               $logger
     * @param CurrencyRateResolver|null     $currencyRateResolver
     * @param CatalogRulePriceResolver|null $catalogRulePriceResolver
     * @param GroupRepositoryInterface|null $groupRepository
     * @param SearchCriteriaBuilder|null    $searchCriteriaBuilder
     * @param StoreTaxRateResolver|null     $taxRateResolver
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
        private readonly ?CurrencyRateResolver $currencyRateResolver = null,
        private readonly ?CatalogRulePriceResolver $catalogRulePriceResolver = null,
        private readonly ?GroupRepositoryInterface $groupRepository = null,
        private readonly ?SearchCriteriaBuilder $searchCriteriaBuilder = null,
        private readonly ?StoreTaxRateResolver $taxRateResolver = null
    ) {
    }

    /**
     * Clear per-batch rule price caches.
     *
     * @return void
     */
    public function resetBatchCaches(): void
    {
        $this->catalogRulePriceResolver?->clearCache();
    }

    /**
     * Clear runtime group and tax caches.
     *
     * @return void
     */
    public function resetRuntimeCache(): void
    {
        $this->resetBatchCaches();
        $this->customerGroupIdsCache = null;
        $this->taxRateResolver?->resetRuntimeCache();
    }

    /**
     * Resolve all configured customer group IDs from repository or fallback.
     *
     * @return int[]
     */
    public function getAvailableCustomerGroupIds(): array
    {
        if ($this->customerGroupIdsCache !== null) {
            return $this->customerGroupIdsCache;
        }

        $groupIds = [0, 1, 2, 3];
        if ($this->groupRepository !== null) {
            try {
                $criteria = $this->searchCriteriaBuilder
                    ? $this->searchCriteriaBuilder->create()
                    : new SearchCriteria();
                $groups = $this->groupRepository->getList($criteria)->getItems();
                foreach ($groups as $group) {
                    $groupIds[] = (int) $group->getId();
                }
                $groupIds = array_values(array_unique($groupIds));
            } catch (\Throwable $e) {
                $this->logger->warning('[MageCopilot_EdgeSync] Failed fetching customer groups: ' . $e->getMessage());
            }
        }

        return $this->customerGroupIdsCache = $groupIds;
    }

    /**
     * Prefetch catalog price rules for a batch of product IDs across all active customer groups.
     *
     * @param array $productIds
     * @param int   $websiteId
     * @return void
     * @phpstan-param list<int> $productIds
     */
    public function prefetchRulePrices(array $productIds, int $websiteId): void
    {
        if ($this->catalogRulePriceResolver !== null && $productIds !== []) {
            $this->catalogRulePriceResolver->prefetchRulePrices(
                $productIds,
                $websiteId,
                $this->getAvailableCustomerGroupIds()
            );
        }
    }

    /**
     * Resolve catalog price rule value for guest group (0).
     *
     * @param  int $productId
     * @param  int $websiteId
     * @return float|null
     */
    public function getGuestRulePrice(int $productId, int $websiteId): ?float
    {
        if ($this->catalogRulePriceResolver === null || $productId <= 0) {
            return null;
        }

        return $this->catalogRulePriceResolver->getRulePrice($productId, $websiteId, 0);
    }

    /**
     * Resolve prices per customer group including Catalog Rules, Tier Prices, and base price.
     *
     * @param ProductInterface|Product $product
     * @param float                    $defaultPrice
     * @param int|null                 $productId
     * @param int|null                 $websiteId
     * @return array
     * @phpstan-return array{map: array<int, float>, list: array<int, array{group_id: int, price: float}>}
     */
    public function resolveCustomerGroupPrices(
        ProductInterface|Product $product,
        float $defaultPrice,
        ?int $productId = null,
        ?int $websiteId = null
    ): array {
        $groupIds = $this->getAvailableCustomerGroupIds();
        $pId = $productId ?? (int) $product->getId();
        $wId = $websiteId ?? 1;

        $prices = [];
        foreach ($groupIds as $gId) {
            $priceForGroup = $defaultPrice;
            if ($this->catalogRulePriceResolver !== null && $pId > 0) {
                $rulePrice = $this->catalogRulePriceResolver->getRulePrice($pId, $wId, $gId);
                if ($rulePrice !== null && $rulePrice > 0) {
                    $priceForGroup = min($priceForGroup, $rulePrice);
                }
            }
            $prices[$gId] = $priceForGroup;
        }

        $tierPrices = $product->getTierPrices();
        if (!empty($tierPrices)) {
            foreach ($tierPrices as $tp) {
                $groupId = (int) $tp->getCustomerGroupId();
                $qty = (float) $tp->getQty();
                $val = (float) $tp->getValue();

                if ($qty <= 1.0 && $val > 0) {
                    if ($groupId === 32000) {
                        foreach ($prices as $k => $v) {
                            $prices[$k] = min($v, $val);
                        }
                    } elseif (isset($prices[$groupId])) {
                        $prices[$groupId] = min($prices[$groupId], $val);
                    }
                }
            }
        }

        $list = [];
        foreach ($prices as $gId => $prc) {
            $list[] = [
                'group_id' => (int) $gId,
                'price' => (float) round($prc, 2),
            ];
        }

        return [
            'map' => $prices,
            'list' => $list,
        ];
    }

    /**
     * Resolve EUR, GBP, and BRL conversion rates against active store base currency.
     *
     * @return array
     * @phpstan-return array{eur: float, gbp: float, brl: float}
     */
    public function resolveCurrencyRates(): array
    {
        $baseCurrency = 'USD';
        try {
            $store = $this->storeManager->getStore();
            if ($store instanceof Store) {
                $baseCurrency = (string) ($store->getBaseCurrencyCode() ?: 'USD');
            }
        // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock.DetectedCatch
        } catch (\Throwable) {
            // fallback
        }

        return [
            'eur' => $this->currencyRateResolver ? $this->currencyRateResolver->getRate($baseCurrency, 'EUR') : 0.92,
            'gbp' => $this->currencyRateResolver ? $this->currencyRateResolver->getRate($baseCurrency, 'GBP') : 0.78,
            'brl' => $this->currencyRateResolver ? $this->currencyRateResolver->getRate($baseCurrency, 'BRL') : 5.60,
        ];
    }

    /**
     * Format product tier_prices array for Typesense document export.
     *
     * @param Product $product
     * @return array
     * @phpstan-return list<array{customer_group_id: int, qty: float, value: float, percentage: float|null}>
     */
    public function formatTierPrices(Product $product): array
    {
        $rawTierPrices = $product->getTierPrices();
        if (!is_array($rawTierPrices) || empty($rawTierPrices)) {
            return [];
        }

        $formatted = [];
        foreach ($rawTierPrices as $tp) {
            $percentage = null;
            if ($tp instanceof DataObject && $tp->hasData('percentage')) {
                $percentage = (float) $tp->getData('percentage');
            }
            $formatted[] = [
                'customer_group_id' => (int) $tp->getCustomerGroupId(),
                'qty' => (float) $tp->getQty(),
                'value' => (float) $tp->getValue(),
                'percentage' => $percentage,
            ];
        }

        return $formatted;
    }

    /**
     * Calculate tax-inclusive prices when StoreTaxRateResolver is configured.
     *
     * @param float      $price
     * @param float|null $specialPrice
     * @param int        $taxClassId
     * @param int        $storeId
     * @return array|null
     * @phpstan-return array{price_incl_tax: float, special_price_incl_tax: float|null}|null
     */
    public function calculateTaxInclusivePrices(
        float $price,
        ?float $specialPrice,
        int $taxClassId,
        int $storeId
    ): ?array {
        if ($this->taxRateResolver === null) {
            return null;
        }

        return [
            'price_incl_tax' => $this->taxRateResolver->calculatePriceInclTax($price, $taxClassId, $storeId),
            'special_price_incl_tax' => $specialPrice !== null
                ? $this->taxRateResolver->calculatePriceInclTax($specialPrice, $taxClassId, $storeId)
                : null,
        ];
    }
}
