<?php

declare(strict_types=1);

namespace MageCopilot\EdgeSync\Api;

/**
 * Provides decoupled RabbitMQ CDC pipeline lag, DLQ depth, consumer counts, and SLA status.
 */
interface PipelineTelemetryProviderInterface
{
    /**
     * Return consolidated EdgeSync queue and SLA telemetry snapshot.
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
    public function getSnapshot(): array;
}
