<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Cron;

use MageCopilot\EdgeSync\Api\TransientBufferInterface;
use MageCopilot\EdgeSync\Model\Config;
use MageCopilot\EdgeSync\Service\IndexerService;
use MageCopilot\EdgeSync\Service\MviewSubscriptionManager;
use MageCopilot\EdgeSync\Service\ProductDeltaDispatcher;
use MageCopilot\EdgeSync\Service\Stock\WatermarkStockDispatcher;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Durable 1-minute Mview changelog safety-net dispatcher for SQL/ERP mutations.
 */
class MviewChangelogDispatcher
{
    public const FLAG_MVIEW_CL_VERSION = 'magecopilot_edgesync_mview_cl_version';
    public const FLAG_INVENTORY_CL_VERSION = 'magecopilot_edgesync_inventory_cl_version';
    public const FLAG_RESERVATION_ID = 'magecopilot_edgesync_inventory_res_id';

    /**
     * @var ProductDeltaDispatcher
     */
    private readonly ProductDeltaDispatcher $resolvedDeltaDispatcher;

    /**
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param FlagManager $flagManager
     * @param MviewSubscriptionManager $mviewSubscriptionManager
     * @param IndexerService $indexerService
     * @param TransientBufferInterface $transientBuffer
     * @param LoggerInterface $logger
     * @param PublisherInterface|null $publisher
     * @param ProductDeltaDispatcher|null $deltaDispatcher
     * @param WatermarkStockDispatcher|null $watermarkStockDispatcher
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly FlagManager $flagManager,
        private readonly MviewSubscriptionManager $mviewSubscriptionManager,
        IndexerService $indexerService,
        TransientBufferInterface $transientBuffer,
        private readonly LoggerInterface $logger,
        ?PublisherInterface $publisher = null,
        ?ProductDeltaDispatcher $deltaDispatcher = null,
        private readonly ?WatermarkStockDispatcher $watermarkStockDispatcher = null
    ) {
        $this->resolvedDeltaDispatcher = $deltaDispatcher ?? new ProductDeltaDispatcher(
            $config,
            $logger,
            $publisher,
            $indexerService,
            $transientBuffer
        );
    }

    /**
     * Read pending changelog rows across Mview and MSI tables and enqueue chunked deltas.
     *
     * @return array{
     *     status: string,
     *     unique_ids: int,
     *     stock_skus: int,
     *     published_chunks: int,
     *     direct_synced: int,
     *     buffered: int
     * }
     */
    public function execute(): array
    {
        if (!$this->config->isEnabled() || !$this->config->isMviewSafetyNetEnabled()) {
            return [
                'status' => 'disabled',
                'unique_ids' => 0,
                'stock_skus' => 0,
                'published_chunks' => 0,
                'direct_synced' => 0,
                'buffered' => 0,
            ];
        }

        if (!$this->mviewSubscriptionManager->isChangelogTableReady()) {
            $this->mviewSubscriptionManager->ensureSubscribed();
        }

        $connection = $this->resourceConnection->getConnection();
        $limit = $this->config->getMviewDispatchLimit();

        $allProductIds = [];
        $productWatermarks = [];
        $stockWatermarks = [];
        $routeStockSeparately = $this->watermarkStockDispatcher !== null
            && $this->watermarkStockDispatcher->isRoutingEnabled();

        // 1. Catalog / Price / Category / Rule / CatalogInventory Mview changelog
        // Coordinate with mview_state (used by indexer_update_all_views -> ProductIndexer) to avoid 2x enqueueing
        $clTable = $this->resourceConnection->getTableName(MviewSubscriptionManager::CHANGELOG_TABLE);
        $mviewState = $this->readMviewState($connection, MviewSubscriptionManager::VIEW_ID);
        $mviewStateStatus = $mviewState['status'] ?? null;
        $mviewStateVersion = $mviewState['version_id'] ?? null;
        $advanceMviewStateTo = null;

        if ($mviewStateStatus !== 'working') {
            $clWatermark = $this->readOrInitWatermark(
                $connection,
                self::FLAG_MVIEW_CL_VERSION,
                $clTable,
                'version_id',
                MviewSubscriptionManager::VIEW_ID
            );
            if ($clWatermark !== null) {
                $effectiveClWatermark = $mviewStateVersion !== null
                    ? max($clWatermark, $mviewStateVersion)
                    : $clWatermark;

                if ($effectiveClWatermark > $clWatermark) {
                    $productWatermarks[self::FLAG_MVIEW_CL_VERSION] = $effectiveClWatermark;
                }

                [$ids, $newClVersion] = $this->fetchChangelogDelta(
                    $connection,
                    $clTable,
                    'version_id',
                    'entity_id',
                    $effectiveClWatermark,
                    $limit
                );
                $allProductIds = array_merge($allProductIds, $ids);
                if ($newClVersion > $effectiveClWatermark) {
                    $productWatermarks[self::FLAG_MVIEW_CL_VERSION] = $newClVersion;
                    $advanceMviewStateTo = $newClVersion;
                }
            }
        }

        // 2 & 3. MSI inventory_cl and inventory_reservation deltas
        $invClTable = $this->resourceConnection->getTableName('inventory_cl');
        $invWatermark = $this->readOrInitWatermark($connection, self::FLAG_INVENTORY_CL_VERSION, $invClTable, 'version_id');
        $resTable = $this->resourceConnection->getTableName('inventory_reservation');
        $resWatermark = $this->readOrInitWatermark($connection, self::FLAG_RESERVATION_ID, $resTable, 'reservation_id');

        $stockSkus = 0;
        $stockHandled = true;
        $publishedChunks = 0;

        if ($routeStockSeparately) {
            $stockResult = $this->watermarkStockDispatcher->dispatchChangelogDeltas(
                $connection,
                $invWatermark,
                $resWatermark,
                $invClTable,
                $this->resourceConnection->getTableName('inventory_source_item'),
                $this->resourceConnection->getTableName('inventory_source_stock_link'),
                $resTable,
                $limit
            );
            $stockSkus = $stockResult['total_skus'];
            $publishedChunks += $stockResult['published_chunks'];
            $stockHandled = $stockResult['status'] === 'ok';
            if ($invWatermark !== null && ($stockResult['new_inv_version'] ?? $invWatermark) > $invWatermark) {
                $stockWatermarks[self::FLAG_INVENTORY_CL_VERSION] = (int) $stockResult['new_inv_version'];
            }
            if ($resWatermark !== null && ($stockResult['new_res_id'] ?? $resWatermark) > $resWatermark) {
                $stockWatermarks[self::FLAG_RESERVATION_ID] = (int) $stockResult['new_res_id'];
            }
        } else {
            if ($invWatermark !== null) {
                [$ids, $newInvVersion] = $this->fetchInventoryClDelta($connection, $invWatermark, $limit);
                $allProductIds = array_merge($allProductIds, $ids);
                if ($newInvVersion > $invWatermark) {
                    $productWatermarks[self::FLAG_INVENTORY_CL_VERSION] = $newInvVersion;
                }
            }
            if ($resWatermark !== null) {
                [$ids, $newResId] = $this->fetchReservationDelta($connection, $resWatermark, $limit);
                $allProductIds = array_merge($allProductIds, $ids);
                if ($newResId > $resWatermark) {
                    $productWatermarks[self::FLAG_RESERVATION_ID] = $newResId;
                }
            }
        }

        $uniqueIds = array_values(array_unique(array_filter(
            $allProductIds,
            static fn(int $id): bool => $id > 0
        )));

        $directSynced = 0;
        $buffered = 0;
        $productHandled = true;

        if ($uniqueIds !== []) {
            $dispatchResult = $this->resolvedDeltaDispatcher->dispatchIds(
                $uniqueIds,
                'mview_safety_net',
                [],
                false
            );
            $publishedChunks += $dispatchResult['published_chunks'];
            $directSynced = $dispatchResult['direct_synced'];
            $buffered = $dispatchResult['buffered'];
            $productHandled = $dispatchResult['status'] === 'ok';

            $this->logger->info(sprintf(
                '[MageCopilot_EdgeSync] Mview safety-net processed %d product ID(s) '
                . '(published_chunks=%d, direct=%d, buffered=%d, watermarks_saved=%s)',
                count($uniqueIds),
                $dispatchResult['published_chunks'],
                $directSynced,
                $buffered,
                $productHandled ? 'yes' : 'no'
            ));
        }

        if ($productHandled) {
            foreach ($productWatermarks as $flagCode => $newWatermark) {
                $this->flagManager->saveFlag($flagCode, (string) $newWatermark);
            }
            if ($advanceMviewStateTo !== null) {
                $this->advanceMviewStateVersion(
                    $connection,
                    MviewSubscriptionManager::VIEW_ID,
                    $advanceMviewStateTo
                );
            }
        }

        if ($stockHandled) {
            foreach ($stockWatermarks as $flagCode => $newWatermark) {
                $this->flagManager->saveFlag($flagCode, (string) $newWatermark);
            }
        }

        $allChunksHandled = $productHandled && $stockHandled;

        return [
            'status' => $allChunksHandled ? 'ok' : 'partial_failure',
            'unique_ids' => count($uniqueIds),
            'stock_skus' => $stockSkus,
            'published_chunks' => $publishedChunks,
            'direct_synced' => $directSynced,
            'buffered' => $buffered,
        ];
    }

    /**
     * Load persisted watermark or initialize it safely on first execution.
     *
     * @param AdapterInterface $connection
     * @param string $flagCode
     * @param string $tableName
     * @param string $columnName
     * @param string|null $mviewViewId
     * @return int|null
     */
    private function readOrInitWatermark(
        AdapterInterface $connection,
        string $flagCode,
        string $tableName,
        string $columnName,
        ?string $mviewViewId = null
    ): ?int {
        if (!$connection->isTableExists($tableName)) {
            return null;
        }

        $stored = $this->flagManager->getFlagData($flagCode);
        if ($stored !== null && is_numeric($stored)) {
            return (int) $stored;
        }

        $initialWatermark = null;
        if ($mviewViewId !== null) {
            $mviewStateTable = $this->resourceConnection->getTableName('mview_state');
            if ($connection->isTableExists($mviewStateTable)) {
                $stateSelect = $connection->select()
                    ->from($mviewStateTable, ['version_id'])
                    ->where('view_id = ?', $mviewViewId)
                    ->limit(1);
                $stateVersion = $connection->fetchOne($stateSelect);
                if (is_numeric($stateVersion)) {
                    $initialWatermark = (int) $stateVersion;
                }
            }
        }

        if ($initialWatermark === null) {
            $maxSelect = $connection->select()->from(
                $tableName,
                ['max_val' => new \Zend_Db_Expr(sprintf('COALESCE(MAX(%s), 0)', $columnName))]
            );
            $maxVal = $connection->fetchOne($maxSelect);
            $initialWatermark = is_numeric($maxVal) ? (int) $maxVal : 0;
        }

        $this->flagManager->saveFlag($flagCode, (string) $initialWatermark);

        return $initialWatermark;
    }

    /**
     * Read current status and version_id from mview_state for a view.
     *
     * @param AdapterInterface $connection
     * @param string $viewId
     * @return array{status: string, version_id: int}|null
     */
    private function readMviewState(AdapterInterface $connection, string $viewId): ?array
    {
        $mviewStateTable = $this->resourceConnection->getTableName('mview_state');
        if (!$connection->isTableExists($mviewStateTable)) {
            return null;
        }

        $select = $connection->select()
            ->from($mviewStateTable, ['status', 'version_id'])
            ->where('view_id = ?', $viewId)
            ->limit(1);

        $row = $connection->fetchRow($select);
        if (!is_array($row) || !isset($row['version_id'])) {
            return null;
        }

        return [
            'status' => (string) ($row['status'] ?? 'idle'),
            'version_id' => is_numeric($row['version_id']) ? (int) $row['version_id'] : 0,
        ];
    }

    /**
     * Advance mview_state.version_id after dispatching changelog rows so indexer_update_all_views skips them.
     *
     * @param AdapterInterface $connection
     * @param string $viewId
     * @param int $newVersionId
     * @return void
     */
    private function advanceMviewStateVersion(AdapterInterface $connection, string $viewId, int $newVersionId): void
    {
        $mviewStateTable = $this->resourceConnection->getTableName('mview_state');
        if (!$connection->isTableExists($mviewStateTable)) {
            return;
        }

        try {
            $connection->update(
                $mviewStateTable,
                [
                    'version_id' => $newVersionId,
                    'updated' => gmdate('Y-m-d H:i:s'),
                ],
                [
                    'view_id = ?' => $viewId,
                    'status = ?' => 'idle',
                    'version_id < ?' => $newVersionId,
                ]
            );
        } catch (\Throwable $e) {
            $this->logger->warning(
                '[MageCopilot_EdgeSync] Unable to advance mview_state.version_id: ' . $e->getMessage()
            );
        }
    }

    /**
     * Fetch new entity IDs and highest version ID from a standard Mview changelog table.
     *
     * @param AdapterInterface $connection
     * @param string $tableName
     * @param string $versionColumn
     * @param string $entityColumn
     * @param int $watermark
     * @param int $limit
     * @return array{0: list<int>, 1: int}
     */
    private function fetchChangelogDelta(
        AdapterInterface $connection,
        string $tableName,
        string $versionColumn,
        string $entityColumn,
        int $watermark,
        int $limit
    ): array {
        $select = $connection->select()
            ->from($tableName, [$versionColumn, $entityColumn])
            ->where($versionColumn . ' > ?', $watermark)
            ->order($versionColumn . ' ASC')
            ->limit($limit);

        $rows = $connection->fetchAll($select);
        return $this->collectWatermarkRows(array_values($rows), $versionColumn, $entityColumn, $watermark);
    }

    /**
     * Resolve product entity IDs from Magento's inventory_cl (inventory_source_item changes).
     *
     * @param AdapterInterface $connection
     * @param int $watermark
     * @param int $limit
     * @return array{0: list<int>, 1: int}
     */
    private function fetchInventoryClDelta(AdapterInterface $connection, int $watermark, int $limit): array
    {
        $invClTable = $this->resourceConnection->getTableName('inventory_cl');
        $sourceItemTable = $this->resourceConnection->getTableName('inventory_source_item');
        $productTable = $this->resourceConnection->getTableName('catalog_product_entity');

        if (!$connection->isTableExists($sourceItemTable) || !$connection->isTableExists($productTable)) {
            return [[], $watermark];
        }

        $select = $connection->select()
            ->from(['icl' => $invClTable], ['version_id'])
            ->joinLeft(
                ['isi' => $sourceItemTable],
                'isi.source_item_id = icl.entity_id',
                []
            )
            ->joinLeft(
                ['cpe' => $productTable],
                'cpe.sku = isi.sku',
                ['product_id' => 'cpe.entity_id']
            )
            ->where('icl.version_id > ?', $watermark)
            ->order('icl.version_id ASC')
            ->limit($limit);

        return $this->collectWatermarkRows(
            array_values($connection->fetchAll($select)),
            'version_id',
            'product_id',
            $watermark
        );
    }

    /**
     * Resolve product entity IDs from new rows in inventory_reservation.
     *
     * @param AdapterInterface $connection
     * @param int $watermark
     * @param int $limit
     * @return array{0: list<int>, 1: int}
     */
    private function fetchReservationDelta(AdapterInterface $connection, int $watermark, int $limit): array
    {
        $resTable = $this->resourceConnection->getTableName('inventory_reservation');
        $productTable = $this->resourceConnection->getTableName('catalog_product_entity');

        if (!$connection->isTableExists($productTable)) {
            return [[], $watermark];
        }

        $select = $connection->select()
            ->from(['ir' => $resTable], ['reservation_id'])
            ->joinLeft(
                ['cpe' => $productTable],
                'cpe.sku = ir.sku',
                ['product_id' => 'cpe.entity_id']
            )
            ->where('ir.reservation_id > ?', $watermark)
            ->order('ir.reservation_id ASC')
            ->limit($limit);

        return $this->collectWatermarkRows(
            array_values($connection->fetchAll($select)),
            'reservation_id',
            'product_id',
            $watermark
        );
    }

    /**
     * Extract positive entity IDs and max watermark value from changelog rows.
     *
     * @param list<array<string, mixed>> $rows
     * @param string $versionColumn
     * @param string $entityColumn
     * @param int $watermark
     * @return array{0: list<int>, 1: int}
     */
    private function collectWatermarkRows(
        array $rows,
        string $versionColumn,
        string $entityColumn,
        int $watermark
    ): array {
        $ids = [];
        $maxVersion = $watermark;

        foreach ($rows as $row) {
            $ver = (int) ($row[$versionColumn] ?? 0);
            if ($ver > $maxVersion) {
                $maxVersion = $ver;
            }
            $entityId = (int) ($row[$entityColumn] ?? 0);
            if ($entityId > 0) {
                $ids[] = $entityId;
            }
        }

        return [$ids, $maxVersion];
    }
}
