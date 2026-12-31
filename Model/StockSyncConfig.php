<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Typed configuration reader for high-concurrency stock coalescing and Mview watermark routing.
 */
class StockSyncConfig
{
    private const XML_PATH_STOCK_COALESCE_WINDOW_SEC =
        'magecopilot_edgesync/mview/stock_coalesce_window_sec';
    private const XML_PATH_PARENT_COALESCE_WINDOW_SEC =
        'magecopilot_edgesync/mview/parent_coalesce_window_sec';
    private const XML_PATH_STOCK_CHUNK_SIZE =
        'magecopilot_edgesync/mview/stock_chunk_size';
    private const XML_PATH_ROUTE_INVENTORY_WATERMARKS =
        'magecopilot_edgesync/mview/route_inventory_watermarks_to_stock_queue';

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Short-window coalescing duration in seconds for per-SKU stock updates (0 disables coalescing).
     *
     * @param int|null $storeId
     * @return int
     */
    public function getStockCoalesceWindowSec(?int $storeId = null): int
    {
        $raw = $this->scopeConfig->getValue(
            self::XML_PATH_STOCK_COALESCE_WINDOW_SEC,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($raw === null || trim((string) $raw) === '') {
            return 3;
        }
        return max(0, min(60, (int) $raw));
    }

    /**
     * Short-window coalescing duration in seconds for parent product reindex triggers (0 disables coalescing).
     *
     * @param int|null $storeId
     * @return int
     */
    public function getParentCoalesceWindowSec(?int $storeId = null): int
    {
        $raw = $this->scopeConfig->getValue(
            self::XML_PATH_PARENT_COALESCE_WINDOW_SEC,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($raw === null || trim((string) $raw) === '') {
            return 5;
        }
        return max(0, min(120, (int) $raw));
    }

    /**
     * Number of SKUs packed per lightweight AMQP stock message by Mview watermark dispatchers.
     *
     * @param int|null $storeId
     * @return int
     */
    public function getStockChunkSize(?int $storeId = null): int
    {
        $raw = $this->scopeConfig->getValue(
            self::XML_PATH_STOCK_CHUNK_SIZE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($raw === null || trim((string) $raw) === '') {
            return 100;
        }
        return max(1, min(500, (int) $raw));
    }

    /**
     * Whether pure MSI changelog and reservation deltas route to the lightweight stock queue.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isRouteInventoryWatermarksToStockQueueEnabled(?int $storeId = null): bool
    {
        $val = $this->scopeConfig->getValue(
            self::XML_PATH_ROUTE_INVENTORY_WATERMARKS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        return $val === null ? true : (bool) $val;
    }
}
