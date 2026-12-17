<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Shared chunked CDC delta dispatcher for product entity IDs across observers, plugins, and cron jobs.
 */
class ProductDeltaDispatcher
{
    /**
     * @param Config $config
     * @param LoggerInterface $logger
     * @param PublisherInterface|null $publisher
     * @param IndexerService|null $indexerService
     * @param TransientBufferInterface|null $transientBuffer
     * @param ResourceConnection|null $resourceConnection
     * @param MviewSubscriptionManager|null $mviewSubscriptionManager
     */
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly ?PublisherInterface $publisher = null,
        private readonly ?IndexerService $indexerService = null,
        private readonly ?TransientBufferInterface $transientBuffer = null,
        private readonly ?ResourceConnection $resourceConnection = null,
        private readonly ?MviewSubscriptionManager $mviewSubscriptionManager = null
    ) {
    }

    /**
     * Deduplicate, sort, chunk, and dispatch product IDs to RabbitMQ with safe massive-batch fallback.
     *
     * @param list<int|string> $productIds
     * @param string $reason
     * @param array $extraPayload
     * @param bool $allowStaggeredFallback
     * @phpstan-param array<string, mixed> $extraPayload
     * @return array{
     *     status: string,
     *     total: int,
     *     published_chunks: int,
     *     direct_synced: int,
     *     buffered: int,
     *     staggered: int
     * }
     */
    public function dispatchIds(
        array $productIds,
        string $reason,
        array $extraPayload = [],
        bool $allowStaggeredFallback = true
    ): array {
        $uniqueIds = $this->normalizeIds($productIds);
        $total = count($uniqueIds);

        if ($total === 0) {
            return [
                'status' => 'empty',
                'total' => 0,
                'published_chunks' => 0,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ];
        }

        $chunkSize = max(1, $this->config->getMviewChunkSize());
        $massiveThreshold = max(1, $this->config->getMassiveBatchThreshold());
        $isMassive = $allowStaggeredFallback && ($total > $massiveThreshold);

        if ($isMassive) {
            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Massive CDC batch (%d product IDs, reason=%s, threshold=%d); '
                . 'dispatching ordered chunks of %d via AMQP.',
                $total,
                $reason,
                $massiveThreshold,
                $chunkSize
            ));
        }

        $chunks = array_chunk($uniqueIds, $chunkSize);
        $baseExtra = $extraPayload;
        unset(
            $baseExtra['updated_at_ms'],
            $baseExtra['timestamp'],
            $baseExtra['action'],
            $baseExtra['reason'],
            $baseExtra['ids']
        );
        $publishedChunks = 0;
        $remainingIds = [];
        $amqpFailed = false;

        if ($this->publisher !== null) {
            foreach ($chunks as $index => $chunk) {
                if ($amqpFailed) {
                    foreach ($chunk as $id) {
                        $remainingIds[] = $id;
                    }
                    continue;
                }

                try {
                    $nowMs = (int) round(microtime(true) * 1000);
                    // Put timestamps first so truncated RabbitMQ Management peek payloads preserve message age.
                    $payload = [
                        'updated_at_ms' => $nowMs,
                        'timestamp' => (int) floor($nowMs / 1000),
                        'action' => 'upsert',
                        'reason' => $reason,
                    ] + $baseExtra + [
                        'ids' => $chunk,
                    ];
                    $this->publisher->publish(
                        Consumer::TOPIC_PRODUCT_SYNC,
                        json_encode($payload, JSON_THROW_ON_ERROR)
                    );
                    $publishedChunks++;
                } catch (\Throwable $e) {
                    $amqpFailed = true;
                    $this->logger->warning(sprintf(
                        '[MageCopilot_EdgeSync] RabbitMQ publish failed at chunk %d/%d (reason=%s, total=%d): %s',
                        $index + 1,
                        count($chunks),
                        $reason,
                        $total,
                        $e->getMessage()
                    ));
                    foreach ($chunk as $id) {
                        $remainingIds[] = $id;
                    }
                }
            }
        } else {
            $remainingIds = $uniqueIds;
        }

        if ($remainingIds === []) {
            return [
                'status' => 'ok',
                'total' => $total,
                'published_chunks' => $publishedChunks,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => 0,
            ];
        }

        if ($allowStaggeredFallback && ($isMassive || count($remainingIds) > $massiveThreshold)) {
            $staggered = $this->enqueueStaggeredMviewChangelog($remainingIds, $reason);
            $status = $staggered === count($remainingIds) ? 'staggered' : 'partial_failure';
            return [
                'status' => $status,
                'total' => $total,
                'published_chunks' => $publishedChunks,
                'direct_synced' => 0,
                'buffered' => 0,
                'staggered' => $staggered,
            ];
        }

        return $this->dispatchSmallFallback($remainingIds, $reason, $total, $publishedChunks);
    }

    /**
     * Normalize, deduplicate, filter positive IDs, and sort deterministically.
     *
     * @param list<int|string> $productIds
     * @return list<int>
     */
    private function normalizeIds(array $productIds): array
    {
        $map = [];
        foreach ($productIds as $rawId) {
            if (is_numeric($rawId)) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $map[$id] = true;
                }
            }
        }

        $ids = array_keys($map);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Execute synchronous reindex fallback (with TransientBuffer on Typesense failure) for bounded batches.
     *
     * @param list<int> $remainingIds
     * @param string $reason
     * @param int $total
     * @param int $publishedChunks
     * @return array{
     *     status: string,
     *     total: int,
     *     published_chunks: int,
     *     direct_synced: int,
     *     buffered: int,
     *     staggered: int
     * }
     */
    private function dispatchSmallFallback(
        array $remainingIds,
        string $reason,
        int $total,
        int $publishedChunks
    ): array {
        $directSynced = 0;
        $buffered = 0;
        $failed = false;

        $chunkSize = max(1, $this->config->getMviewChunkSize());
        foreach (array_chunk($remainingIds, $chunkSize) as $chunk) {
            if ($this->indexerService !== null) {
                try {
                    $this->indexerService->reindexList($chunk);
                    $directSynced += count($chunk);
                    continue;
                } catch (\Throwable $e) {
                    $this->logger->warning(sprintf(
                        '[MageCopilot_EdgeSync] Direct fallback sync failed (reason=%s, count=%d): %s',
                        $reason,
                        count($chunk),
                        $e->getMessage()
                    ));
                    if ($this->transientBuffer !== null
                        && $this->transientBuffer->bufferProductIds($chunk, $e->getMessage())
                    ) {
                        $buffered += count($chunk);
                        continue;
                    }
                    $failed = true;
                    continue;
                }
            }

            if ($this->transientBuffer !== null
                && $this->transientBuffer->bufferProductIds($chunk, 'AMQP publisher unavailable: ' . $reason)
            ) {
                $buffered += count($chunk);
            } else {
                $failed = true;
            }
        }

        return [
            'status' => $failed ? 'partial_failure' : 'ok',
            'total' => $total,
            'published_chunks' => $publishedChunks,
            'direct_synced' => $directSynced,
            'buffered' => $buffered,
            'staggered' => 0,
        ];
    }

    /**
     * Defer massive fallback batches to typesense_products_cl without opening the circuit breaker.
     *
     * @param list<int> $remainingIds
     * @param string $reason
     * @return int Number of product IDs queued in changelog
     */
    private function enqueueStaggeredMviewChangelog(array $remainingIds, string $reason): int
    {
        if ($this->resourceConnection === null) {
            $this->logger->error(sprintf(
                '[MageCopilot_EdgeSync] Cannot stagger %d IDs (reason=%s): ResourceConnection unavailable.',
                count($remainingIds),
                $reason
            ));
            return 0;
        }

        try {
            if ($this->mviewSubscriptionManager !== null && !$this->mviewSubscriptionManager->isChangelogTableReady()) {
                $this->mviewSubscriptionManager->ensureSubscribed();
            }

            $connection = $this->resourceConnection->getConnection();
            $clTable = $this->resourceConnection->getTableName(MviewSubscriptionManager::CHANGELOG_TABLE);
            if (!$connection->isTableExists($clTable)) {
                $this->logger->error(sprintf(
                    '[MageCopilot_EdgeSync] Changelog table "%s" missing for staggered CDC batch (reason=%s).',
                    $clTable,
                    $reason
                ));
                return 0;
            }

            $inserted = 0;
            foreach (array_chunk($remainingIds, 500) as $dbChunk) {
                $rows = array_map(
                    static fn(int $id): array => ['entity_id' => $id],
                    $dbChunk
                );
                $connection->insertArray($clTable, ['entity_id'], $rows);
                $inserted += count($dbChunk);
            }

            $this->logger->warning(sprintf(
                '[MageCopilot_EdgeSync] Staggered %d product IDs into %s for gradual Mview drain (reason=%s).',
                $inserted,
                $clTable,
                $reason
            ));

            return $inserted;
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[MageCopilot_EdgeSync] Failed staggering massive CDC batch into Mview changelog (reason=%s): %s',
                $reason,
                $e->getMessage()
            ));
            return 0;
        }
    }
}
