<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service\Stock;

use MageCopilot\EdgeSync\Model\StockSyncConfig;
use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Short-window coalescer for high-concurrency SKU stock updates and parent reindex triggers.
 *
 * Uses leading-edge immediate publishing plus trailing dirty markers so bursty flash-sale
 * mutations collapse into minimal queue traffic without ever dropping the final stock state.
 */
class StockUpdateCoalescer
{
    public const DEFAULT_WATERMARK_SKIP_WINDOW_SEC = 10;
    private const MARKER_TTL_SEC = 120;
    private const PREFIX_PUBLISH = 'mc_es_stk_pub_';
    private const PREFIX_DIRTY = 'mc_es_stk_dirty_';
    private const PREFIX_PROCESSED = 'mc_es_stk_proc_';
    private const PREFIX_PARENT_PUBLISH = 'mc_es_parent_pub_';

    /**
     * @param CacheInterface $cache
     * @param StockSyncConfig $config
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly StockSyncConfig $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Filter SKUs for immediate RabbitMQ publish using leading-edge coalescing and dirty markers.
     *
     * @param list<string> $skus
     * @param int $stockId
     * @return list<string>
     */
    public function filterSkusForPublish(array $skus, int $stockId = 1): array
    {
        $uniqueSkus = $this->normalizeSkus($skus);
        if ($uniqueSkus === []) {
            return [];
        }

        $windowSec = $this->config->getStockCoalesceWindowSec();
        if ($windowSec <= 0) {
            return $uniqueSkus;
        }

        $nowMs = $this->nowMs();
        $toPublish = [];

        try {
            foreach ($uniqueSkus as $sku) {
                $hash = $this->skuHash($stockId, $sku);
                $pubKey = self::PREFIX_PUBLISH . $hash;
                if ($this->readCachedInt($pubKey) === null) {
                    $this->cache->save((string) $nowMs, $pubKey, [], $windowSec);
                    $toPublish[] = $sku;
                } else {
                    $this->cache->save((string) $nowMs, self::PREFIX_DIRTY . $hash, [], self::MARKER_TTL_SEC);
                }
            }

            return $toPublish;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Coalescer publish filter failed open: ' . $e->getMessage()
            );
            return $uniqueSkus;
        }
    }

    /**
     * Skip queued SKUs already superseded by a newer Typesense sync when no newer dirty burst exists.
     *
     * @param list<string> $skus
     * @param int $stockId
     * @param int|null $eventTimestampMs
     * @return list<string>
     */
    public function filterStaleSkusForConsumer(array $skus, int $stockId, ?int $eventTimestampMs): array
    {
        $uniqueSkus = $this->normalizeSkus($skus);
        if ($uniqueSkus === [] || $eventTimestampMs === null) {
            return $uniqueSkus;
        }

        $kept = [];

        try {
            foreach ($uniqueSkus as $sku) {
                $hash = $this->skuHash($stockId, $sku);
                $lastProcessedMs = $this->readCachedInt(self::PREFIX_PROCESSED . $hash);
                $dirtyMs = $this->readCachedInt(self::PREFIX_DIRTY . $hash);

                $isSuperseded = $lastProcessedMs !== null
                    && $lastProcessedMs >= $eventTimestampMs
                    && ($dirtyMs === null || $dirtyMs <= $lastProcessedMs);

                if (!$isSuperseded) {
                    $kept[] = $sku;
                }
            }

            return $kept;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Coalescer consumer filter failed open: ' . $e->getMessage()
            );
            return $uniqueSkus;
        }
    }

    /**
     * Record processed timestamp for successfully synced SKUs and clear older dirty markers.
     *
     * @param list<string> $skus
     * @param int $stockId
     * @param int $processedAtMs
     * @return void
     */
    public function recordProcessedSkus(array $skus, int $stockId, int $processedAtMs): void
    {
        $uniqueSkus = $this->normalizeSkus($skus);
        if ($uniqueSkus === []) {
            return;
        }

        try {
            foreach ($uniqueSkus as $sku) {
                $hash = $this->skuHash($stockId, $sku);
                $this->cache->save((string) $processedAtMs, self::PREFIX_PROCESSED . $hash, [], self::MARKER_TTL_SEC);

                $dirtyKey = self::PREFIX_DIRTY . $hash;
                $dirtyMs = $this->readCachedInt($dirtyKey);
                if ($dirtyMs !== null && $dirtyMs <= $processedAtMs) {
                    $this->cache->remove($dirtyKey);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Coalescer recordProcessedSkus failed open: ' . $e->getMessage()
            );
        }
    }

    /**
     * Determine whether a watermark-discovered SKU should be dispatched to the stock update queue.
     *
     * @param string $sku
     * @param int $stockId
     * @param int|null $nowMs
     * @return bool
     */
    public function shouldDispatchWatermarkSku(string $sku, int $stockId = 1, ?int $nowMs = null): bool
    {
        $trimmed = trim($sku);
        if ($trimmed === '') {
            return false;
        }

        $now = $nowMs ?? $this->nowMs();

        try {
            $hash = $this->skuHash($stockId, $trimmed);
            if ($this->readCachedInt(self::PREFIX_DIRTY . $hash) !== null) {
                return true;
            }

            $lastProcessedMs = $this->readCachedInt(self::PREFIX_PROCESSED . $hash);
            if ($lastProcessedMs !== null
                && ($now - $lastProcessedMs) < (self::DEFAULT_WATERMARK_SKIP_WINDOW_SEC * 1000)
            ) {
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Coalescer watermark check failed open: ' . $e->getMessage()
            );
            return true;
        }
    }

    /**
     * Deduplicate and suppress repeated child_stock_change parent reindex requests within window.
     *
     * @param list<int> $parentIds
     * @return list<int>
     */
    public function filterParentsForReindex(array $parentIds): array
    {
        $uniqueIds = $this->normalizeIds($parentIds);
        if ($uniqueIds === []) {
            return [];
        }

        $windowSec = $this->config->getParentCoalesceWindowSec();
        if ($windowSec <= 0) {
            return $uniqueIds;
        }

        $nowMs = $this->nowMs();
        $toPublish = [];

        try {
            foreach ($uniqueIds as $parentId) {
                $key = self::PREFIX_PARENT_PUBLISH . $parentId;
                if ($this->readCachedInt($key) === null) {
                    $this->cache->save((string) $nowMs, $key, [], $windowSec);
                    $toPublish[] = $parentId;
                }
            }

            return $toPublish;
        } catch (\Throwable $e) {
            $this->logger->debug(
                '[MageCopilot_EdgeSync] Coalescer parent filter failed open: ' . $e->getMessage()
            );
            return $uniqueIds;
        }
    }

    /**
     * Normalize SKU list into unique non-empty trimmed strings.
     *
     * @param list<string> $skus
     * @return list<string>
     */
    private function normalizeSkus(array $skus): array
    {
        $normalized = [];
        foreach ($skus as $sku) {
            $trimmed = trim($sku);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Normalize parent IDs into unique positive integers.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $normalized[] = $id;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Compute deterministic cache key hash for a stock and SKU pair.
     *
     * @param int $stockId
     * @param string $sku
     * @return string
     */
    private function skuHash(int $stockId, string $sku): string
    {
        return sha1($stockId . '|' . strtolower($sku));
    }

    /**
     * Read and parse an integer timestamp from cache.
     *
     * @param string $key
     * @return int|null
     */
    private function readCachedInt(string $key): ?int
    {
        $raw = $this->cache->load($key);
        if (is_string($raw) && is_numeric($raw)) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * Return current wall-clock timestamp in milliseconds.
     *
     * @return int
     */
    private function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}
