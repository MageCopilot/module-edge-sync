<?php

/**
 * MageCopilot - AI-Powered Store Operations Platform
 *
 * @category  MageCopilot
 * @package   MageCopilot_EdgeSync
 * @author    MageCopilot Team
 * @copyright Copyright (c) 2026 MageCopilot
 * @license   OSL-3.0
 */

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Block\Adminhtml\Product;

use MageCopilot\EdgeSync\Api\PipelineTelemetryProviderInterface;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\Product;
use Magento\Framework\Registry;

/**
 * Sync Inspector Block for Catalog Product Edit Form
 */
class SyncInspector extends Template
{
    /**
     * @param Context $context
     * @param Registry $coreRegistry
     * @param array<string, mixed> $data
     * @param PipelineTelemetryProviderInterface|null $telemetryProvider
     */
    public function __construct(
        Context $context,
        private Registry $coreRegistry,
        array $data = [],
        private ?PipelineTelemetryProviderInterface $telemetryProvider = null
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Get current product from registry
     *
     * @return Product|null
     */
    public function getProduct(): ?Product
    {
        return $this->coreRegistry->registry('current_product');
    }

    /**
     * Get current product entity ID
     *
     * @return int|null
     */
    public function getProductId(): ?int
    {
        $product = $this->getProduct();
        return $product ? (int) $product->getId() : null;
    }

    /**
     * Get current product SKU
     *
     * @return string|null
     */
    public function getProductSku(): ?string
    {
        $product = $this->getProduct();
        return $product ? (string) $product->getSku() : null;
    }

    /**
     * Get surgical sync backend URL
     *
     * @return string
     */
    public function getSurgicalSyncUrl(): string
    {
        return $this->getUrl('magecopilot_edgesync/product/surgicalSync');
    }

    /**
     * Get preview token generation URL
     *
     * @return string
     */
    public function getGeneratePreviewTokenUrl(): string
    {
        return $this->getUrl('magecopilot/product/generatePreviewToken');
    }

    /**
     * Return live CDC queue depth, lag, DLQ depth, consumer counts, and SLA status.
     *
     * @return array{
     *     telemetry_available: bool,
     *     sla_status: string,
     *     queue_depth: int,
     *     oldest_message_age_ms: int,
     *     dlq_depth: int,
     *     product_consumers: int,
     *     stock_consumers: int,
     *     last_processed_ms_product: int|null,
     *     last_processed_ms_stock: int|null,
     *     checked_at_ms: int
     * }
     */
    public function getPipelineTelemetry(): array
    {
        if ($this->telemetryProvider !== null) {
            try {
                return $this->telemetryProvider->getSnapshot();
            } catch (\Throwable) {
                // Fall back to unavailable snapshot below
            }
        }

        return [
            'telemetry_available' => false,
            'sla_status' => 'unavailable',
            'queue_depth' => 0,
            'oldest_message_age_ms' => 0,
            'dlq_depth' => 0,
            'product_consumers' => 0,
            'stock_consumers' => 0,
            'last_processed_ms_product' => null,
            'last_processed_ms_stock' => null,
            'checked_at_ms' => 0,
        ];
    }
}
