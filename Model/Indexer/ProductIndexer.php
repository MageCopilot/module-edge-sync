<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model\Indexer;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Model\Queue\Consumer;
use MageCopilot\EdgeSync\Service\IndexerService;
use Magento\Framework\Indexer\ActionInterface as IndexerActionInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Mview\ActionInterface as MviewActionInterface;
use Psr\Log\LoggerInterface;

/**
 * Product Indexer for Typesense EdgeSync.
 */
class ProductIndexer implements IndexerActionInterface, MviewActionInterface
{
    public function __construct(
        private IndexerService $indexerService,
        private ?PublisherInterface $publisher = null,
        private ?LoggerInterface $logger = null,
        private ?Config $config = null,
        private ?TransientBufferInterface $transientBuffer = null
    ) {
    }

    /**
     * Execute from Mview scheduled cron by dispatching chunked deltas to RabbitMQ.
     *
     * @param int[] $ids
     * @return void
     */
    public function execute($ids): void
    {
        $uniqueIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $ids),
            static fn(int $id): bool => $id > 0
        )));
        if ($uniqueIds === []) {
            return;
        }

        if ($this->publisher === null) {
            $this->executeList($uniqueIds);
            return;
        }

        $chunkSize = $this->config !== null ? $this->config->getMviewChunkSize() : 100;
        foreach (array_chunk($uniqueIds, max(1, $chunkSize)) as $chunk) {
            try {
                $nowMs = (int) round(microtime(true) * 1000);
                $payload = [
                    'updated_at_ms' => $nowMs,
                    'timestamp' => (int) floor($nowMs / 1000),
                    'action' => 'upsert',
                    'reason' => 'mview_indexer',
                    'ids' => $chunk,
                ];
                $this->publisher->publish(
                    Consumer::TOPIC_PRODUCT_SYNC,
                    json_encode($payload, JSON_THROW_ON_ERROR)
                );
            } catch (\Throwable $e) {
                $this->logger?->warning(sprintf(
                    '[MageCopilot_EdgeSync] ProductIndexer AMQP publish failed (%d IDs), falling back to direct sync: %s',
                    count($chunk),
                    $e->getMessage()
                ));
                try {
                    $this->executeList($chunk);
                } catch (\Throwable $syncException) {
                    $this->transientBuffer?->bufferProductIds($chunk, $syncException->getMessage());
                    $this->logger?->error(
                        '[MageCopilot_EdgeSync] ProductIndexer direct sync fallback failed: '
                        . $syncException->getMessage()
                    );
                }
            }
        }
    }

    /**
     * Execute full indexation: bin/magento indexer:reindex typesense_products.
     *
     * @return void
     */
    public function executeFull(): void
    {
        $this->indexerService->reindexAll(false);
    }

    /**
     * Execute list of product IDs synchronously (CLI / direct callers).
     *
     * @param int[] $ids
     * @return void
     */
    public function executeList(array $ids): void
    {
        $this->indexerService->reindexList(array_values($ids));
    }

    /**
     * Execute single product ID synchronously.
     *
     * @param int|string $id
     * @return void
     */
    public function executeRow($id): void
    {
        $this->executeList([(int) $id]);
    }
}
