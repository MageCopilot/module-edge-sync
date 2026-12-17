<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Cron;

use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Hourly multi-timezone cron job to detect products crossing special price or catalog rule boundaries
 * and queue chunked atomic delta reindexing into Typesense.
 */
class PriceWindowCheck
{
    public const TOPIC_NAME = 'magecopilot.edgesync.product';
    public const FLAG_PRICE_WINDOW_TZ_DATES = 'magecopilot_edgesync_price_window_tz_dates';
    private const INTRADAY_LOOKBACK_SECONDS = 3900;

    /**
     * @param ProductCollectionFactory $productCollectionFactory
     * @param TimezoneInterface $timezone
     * @param LoggerInterface $logger
     * @param PublisherInterface|null $publisher
     * @param IndexerService|null $indexerService
     * @param ResourceConnection|null $resourceConnection
     * @param Config|null $config
     * @param ProductDeltaDispatcher|null $deltaDispatcher
     * @param StoreManagerInterface|null $storeManager
     * @param FlagManager|null $flagManager
     */
    public function __construct(
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger,
        private readonly ?PublisherInterface $publisher = null,
        private readonly ?IndexerService $indexerService = null,
        private readonly ?ResourceConnection $resourceConnection = null,
        private readonly ?Config $config = null,
        private readonly ?ProductDeltaDispatcher $deltaDispatcher = null,
        private readonly ?StoreManagerInterface $storeManager = null,
        private readonly ?FlagManager $flagManager = null
    ) {
    }

    /**
     * Execute multi-timezone price window verification and dispatch affected product deltas.
     */
    public function execute(): void
    {
        if ($this->config !== null && !$this->config->isEnabled()) {
            return;
        }

        $this->logger->info('[MageCopilot_EdgeSync] Running scheduled price window check');

        try {
            $baseNow = $this->toImmutable($this->timezone->date());
            $timezones = $this->resolveStoreTimezones();
            $storedTzDates = $this->loadProcessedTimezoneDates();

            $pendingDateByTz = [];
            $ruleDatesToCheck = [];
            $specialDateBounds = [];

            foreach ($timezones as $tzName) {
                $tzNow = $this->convertTimezone($baseNow, $tzName);
                $todayDate = $tzNow->format('Y-m-d');

                if ($this->flagManager === null || ($storedTzDates[$tzName] ?? null) !== $todayDate) {
                    $pendingDateByTz[$tzName] = $todayDate;
                    $yesterday = $tzNow->modify('-1 day');
                    $yesterdayDate = $yesterday->format('Y-m-d');

                    $ruleDatesToCheck[$todayDate] = true;
                    $ruleDatesToCheck[$yesterdayDate] = true;
                    $specialDateBounds[] = [
                        'today_start' => $todayDate . ' 00:00:00',
                        'today_end' => $todayDate . ' 23:59:59',
                        'yesterday_start' => $yesterdayDate . ' 00:00:00',
                    ];
                }
            }

            $ids = [];
            $skus = [];

            $this->collectSpecialPriceTransitionProducts(
                $baseNow,
                $specialDateBounds,
                $ids,
                $skus
            );

            if ($ruleDatesToCheck !== [] && $this->resourceConnection !== null) {
                $this->collectCatalogRuleTransitionProducts(
                    array_keys($ruleDatesToCheck),
                    $ids,
                    $skus
                );
            }

            $uniqueIds = array_values(array_unique(array_filter(
                $ids,
                static fn(int $id): bool => $id > 0
            )));
            $uniqueSkus = array_values(array_unique(array_filter(
                $skus,
                static fn(string $sku): bool => $sku !== ''
            )));

            $count = count($uniqueIds);
            $primaryDate = $baseNow->format('Y-m-d');

            if ($count === 0) {
                $this->persistProcessedTimezoneDates($storedTzDates, $pendingDateByTz);
                $this->logger->info(
                    '[MageCopilot_EdgeSync] Price window check complete: 0 products transitioning'
                );
                return;
            }

            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Detected %d products with active/expired price window transitions',
                $count
            ));

            $dispatchedCleanly = $this->dispatchTransitions($uniqueIds, $uniqueSkus, $primaryDate);
            if ($dispatchedCleanly) {
                $this->persistProcessedTimezoneDates($storedTzDates, $pendingDateByTz);
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                '[MageCopilot_EdgeSync] Error executing PriceWindowCheck: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Query products whose special_from_date or special_to_date falls in pending midnight windows or last 65m.
     *
     * @param \DateTimeImmutable $baseNow
     * @param array $specialDateBounds
     * @phpstan-param list<array{today_start: string, today_end: string, yesterday_start: string}> $specialDateBounds
     * @param list<int> $ids
     * @param list<string> $skus
     * @return void
     */
    private function collectSpecialPriceTransitionProducts(
        \DateTimeImmutable $baseNow,
        array $specialDateBounds,
        array &$ids,
        array &$skus
    ): void {
        // Magento stores catalog EAV special_from_date/special_to_date in UTC.
        $utcNow = $this->convertTimezone($baseNow, 'UTC');
        $windowEnd = $utcNow->format('Y-m-d H:i:s');
        $windowStart = $utcNow->modify('-' . self::INTRADAY_LOOKBACK_SECONDS . ' seconds')->format('Y-m-d H:i:s');

        $filters = [
            [
                'attribute' => 'special_from_date',
                'from' => $windowStart,
                'to' => $windowEnd,
                'date' => true,
            ],
            [
                'attribute' => 'special_to_date',
                'from' => $windowStart,
                'to' => $windowEnd,
                'date' => true,
            ],
        ];

        foreach ($specialDateBounds as $bounds) {
            $filters[] = [
                'attribute' => 'special_from_date',
                'from' => $bounds['today_start'],
                'to' => $bounds['today_end'],
                'date' => true,
            ];
            $filters[] = [
                'attribute' => 'special_to_date',
                'from' => $bounds['yesterday_start'],
                'to' => $bounds['today_end'],
                'date' => true,
            ];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect(['sku', 'special_price', 'special_from_date', 'special_to_date']);
        $collection->addAttributeToFilter($filters);

        foreach ($collection as $product) {
            $skus[] = (string) $product->getSku();
            $ids[] = (int) $product->getId();
        }
    }

    /**
     * Detect catalog rule transitions from catalogrule_product_price for the pending rule dates.
     *
     * @param list<string> $ruleDates
     * @param list<int> $ids
     * @param list<string> $skus
     * @return void
     */
    private function collectCatalogRuleTransitionProducts(
        array $ruleDates,
        array &$ids,
        array &$skus
    ): void {
        if ($this->resourceConnection === null || $ruleDates === []) {
            return;
        }

        try {
            $conn = $this->resourceConnection->getConnection();
            $ruleTable = $this->resourceConnection->getTableName('catalogrule_product_price');
            $entityTable = $this->resourceConnection->getTableName('catalog_product_entity');

            $select = $conn->select()
                ->from(['cr' => $ruleTable], ['product_id'])
                ->join(['p' => $entityTable], 'cr.product_id = p.entity_id', ['sku'])
                ->where('cr.rule_date IN (?)', $ruleDates)
                ->distinct(true);

            foreach ($conn->fetchAll($select) as $row) {
                $ids[] = (int) $row['product_id'];
                $skus[] = (string) $row['sku'];
            }
        } catch (\Throwable $ruleEx) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Failed checking catalog rule price transitions: ' . $ruleEx->getMessage()
            );
        }
    }

    /**
     * Dispatch product transitions via shared ProductDeltaDispatcher or direct publisher/indexer fallback.
     *
     * @param list<int> $uniqueIds
     * @param list<string> $uniqueSkus
     * @param string $transitionDate
     * @return bool
     */
    private function dispatchTransitions(array $uniqueIds, array $uniqueSkus, string $transitionDate): bool
    {
        if ($this->deltaDispatcher !== null) {
            $result = $this->deltaDispatcher->dispatchIds(
                $uniqueIds,
                'price_window_check',
                ['transition_date' => $transitionDate]
            );
            return in_array($result['status'], ['ok', 'staggered'], true);
        }

        $nowMs = (int) round(microtime(true) * 1000);
        $payload = json_encode([
            'updated_at_ms' => $nowMs,
            'timestamp' => (int) floor($nowMs / 1000),
            'action' => 'upsert',
            'reason' => 'price_window_check',
            'transition_date' => $transitionDate,
            'skus' => $uniqueSkus,
            'ids' => $uniqueIds,
        ], JSON_THROW_ON_ERROR);

        if ($this->publisher !== null) {
            try {
                $this->publisher->publish(self::TOPIC_NAME, $payload);
                $this->logger->info(sprintf(
                    '[MageCopilot_EdgeSync] Dispatched %d product IDs to RabbitMQ topic "%s"',
                    count($uniqueIds),
                    self::TOPIC_NAME
                ));
                return true;
            } catch (\Throwable $queueEx) {
                $this->logger->warning(
                    '[MageCopilot_EdgeSync] RabbitMQ publish failed, attempting fallback direct reindex: '
                    . $queueEx->getMessage()
                );
            }
        }

        if ($this->indexerService !== null) {
            $res = $this->indexerService->reindexList($uniqueIds);
            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Fallback direct reindex completed: %d indexed, %d failed',
                $res['indexed'],
                $res['failed']
            ));
            return $res['failed'] === 0;
        }

        return false;
    }

    /**
     * Resolve unique store/website timezone identifiers configured in Magento.
     *
     * @return list<string>
     */
    private function resolveStoreTimezones(): array
    {
        $zones = [];

        if ($this->storeManager !== null) {
            try {
                foreach ($this->storeManager->getStores(false) as $store) {
                    $tz = $this->timezone->getConfigTimezone(
                        ScopeInterface::SCOPE_STORE,
                        (string) $store->getId()
                    );
                    if (is_string($tz) && $tz !== '') {
                        $zones[$tz] = true;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->debug(
                    '[MageCopilot_EdgeSync] Store timezone lookup failed, using default timezone: '
                    . $e->getMessage()
                );
            }
        }

        if ($zones === []) {
            $defaultTz = $this->timezone->getConfigTimezone();
            if (is_string($defaultTz) && $defaultTz !== '') {
                $zones[$defaultTz] = true;
            } else {
                $zones['UTC'] = true;
            }
        }

        return array_keys($zones);
    }

    /**
     * Load persisted per-timezone last processed dates from FlagManager.
     *
     * @return array<string, string>
     */
    private function loadProcessedTimezoneDates(): array
    {
        if ($this->flagManager === null) {
            return [];
        }

        $raw = $this->flagManager->getFlagData(self::FLAG_PRICE_WINDOW_TZ_DATES);
        if (is_array($raw)) {
            return array_filter($raw, static fn($v, $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH);
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_filter(
                    $decoded,
                    static fn($v, $k): bool => is_string($k) && is_string($v),
                    ARRAY_FILTER_USE_BOTH
                );
            }
        }

        return [];
    }

    /**
     * Persist updated per-timezone processed dates after successful verification and dispatch.
     *
     * @param array $existing
     * @param array $updates
     * @phpstan-param array<string, string> $existing
     * @phpstan-param array<string, string> $updates
     * @return void
     */
    private function persistProcessedTimezoneDates(array $existing, array $updates): void
    {
        if ($this->flagManager === null || $updates === []) {
            return;
        }

        $merged = array_merge($existing, $updates);
        $this->flagManager->saveFlag(
            self::FLAG_PRICE_WINDOW_TZ_DATES,
            json_encode($merged, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Normalize DateTimeInterface to DateTimeImmutable.
     *
     * @param \DateTimeInterface $date
     * @return \DateTimeImmutable
     */
    private function toImmutable(\DateTimeInterface $date): \DateTimeImmutable
    {
        if ($date instanceof \DateTimeImmutable) {
            return $date;
        }

        return \DateTimeImmutable::createFromInterface($date);
    }

    /**
     * Convert a timestamp safely to the target timezone identifier.
     *
     * @param \DateTimeImmutable $date
     * @param string $tzName
     * @return \DateTimeImmutable
     */
    private function convertTimezone(\DateTimeImmutable $date, string $tzName): \DateTimeImmutable
    {
        try {
            return $date->setTimezone(new \DateTimeZone($tzName));
        } catch (\Throwable) {
            return $date;
        }
    }
}
