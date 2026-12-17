<?php

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Service;

use MageCopilot\EdgeSync\Api\PipelineTelemetryProviderInterface;

/**
 * Default no-op telemetry provider used when RevenueGuard is not installed.
 */
class NullPipelineTelemetryProvider implements PipelineTelemetryProviderInterface
{
    /**
     * @inheritDoc
     */
    public function getSnapshot(): array
    {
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
