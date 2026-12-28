# MageCopilot EdgeSync

[![License: OSL-3.0](https://img.shields.io/badge/License-OSL--3.0-blue.svg)](https://opensource.org/licenses/OSL-3.0)
[![Packagist](https://img.shields.io/packagist/v/magecopilot/module-edge-sync.svg)](https://packagist.org/packages/magecopilot/module-edge-sync)
[![CI](https://github.com/MageCopilot/module-edge-sync/actions/workflows/ci.yml/badge.svg)](https://github.com/MageCopilot/module-edge-sync/actions/workflows/ci.yml)

Enterprise catalog synchronization and change data capture (CDC) engine for Magento 2, Adobe Commerce, and Mage-OS, designed to feed in-memory Typesense clusters with minimal database overhead.

## Overview

MageCopilot_EdgeSync continuously replicates catalog data from Magento into Typesense. Rather than running slow full reindexes or issuing locking table queries, EdgeSync uses Magento MView changelogs, targeted EAV plugins, and RabbitMQ message queues to capture mutations in real time.

All catalog documents are denormalized and structured for sub-millisecond facet navigation and instant search.

## Key Features

- Real-Time CDC: Captures product saves, stock reservations, deletions, and indirect EAV mutations through MView subscriptions and targeted service plugins.
- Complex Product Resolution: Full support for Simple, Configurable (with swatches and child variants), Bundle (with dynamic salable option calculations), and Grouped products.
- Multi-Website MSI Support: Resolves salable quantity and availability per website sales channel using Magento Inventory Sales APIs (`StockResolverInterface`).
- B2B & Tier Pricing: Indexes customer group specific prices, active catalog rules (`catalogrule_product_price`), and tiered quantity breaks.
- RabbitMQ Topology with DLQ: Uses AMQP message routing with an isolated Dead Letter Exchange (`magecopilot.dlx`) and Dead Letter Queue (`magecopilot_typesense_sync_dlq`) for unprocessable messages.
- Concurrency Protection: Every document tracks `updated_at_ms` timestamps to ensure older queue messages cannot overwrite newer catalog states.
- Failure Triage & DLQ Persistence: Separates transient network/5xx/429 failures from poison payloads and records failed sync diagnostics in the `magecopilot_edgesync_failure` table via `FailureRecorder`.
- Batch Relation Resolution: Resolves child SKUs to parent composite product IDs in bulk (`RelationResolver`) to keep configurable, bundle, and grouped updates consistent under heavy queue load.
- Clean Purging: Automatically deletes documents from Typesense when products are removed, disabled, or set to not visible individually.

## Architecture

```
Magento Admin / API / Cron
          |
          v
   MView & Plugins (CDC)
          |
          v
     RabbitMQ Exchange
          |
          +--> magecopilot_typesense_product_sync
          +--> magecopilot_typesense_stock_sync
                    |
                    v
          EdgeSync Consumer
                    |
                    v
           Typesense Cluster (RAM)
```

## Requirements

- PHP 8.1, 8.2, 8.3, 8.4, or 8.5
- Magento Open Source / Adobe Commerce 2.4.4+ or Mage-OS 1.0+
- RabbitMQ 3.9+
- Typesense 27.0+ or 30.2+

## Installation

Install via Composer:

```bash
composer require magecopilot/module-edge-sync
bin/magento module:enable MageCopilot_EdgeSync
bin/magento setup:upgrade
bin/magento setup:di:compile
```

## Configuration

In the Magento Admin Panel, go to:
**Stores > Configuration > MageCopilot > EdgeSync**

1. General Settings:
   - Enable EdgeSync: Set to Yes.
   - Endpoint Mode: Displays an automatic status indicator classifying the active host (`managed_cloud`, `self_hosted_local`, or `self_hosted_remote`).
   - Typesense Host: The URL of your Typesense cluster (for example, `http://127.0.0.1:8108`).
   - Typesense API Key: Admin API key for Typesense (stored encrypted using Magento AES-256).
   - Collection Name: Target collection name (defaults to `products`).
   - Batch Size: Number of records per bulk import batch (default: `250`).

2. Vector Embedding (Optional):
   - Configure external providers (OpenAI or custom endpoints) if semantic search or hybrid search is needed.

## CLI Commands

Reindex the catalog into Typesense:

```bash
# Full reindex of all enabled and visible products
bin/magento indexer:reindex typesense_products

# Check indexer status
bin/magento indexer:status typesense_products
```

Start the queue consumers for background delta synchronization:

```bash
php -d memory_limit=256M bin/magento queue:consumers:start magecopilot_typesense_product_sync --max-messages=5000 --single-thread
php -d memory_limit=256M bin/magento queue:consumers:start magecopilot_typesense_stock_sync --max-messages=5000 --single-thread
```

## Production Process Supervision (Liveness and Anti-Memory-Leak)

Magento `queue:consumers:start` does not expose a `--max-memory` CLI option. To prevent PHP CLI memory growth and guarantee automatic restarts in under 3 seconds with zero message loss (AMQP manual ACK happens after callback completion), EdgeSync ships official manifests under `deploy/`:

1. **Supervisor** (`deploy/supervisor/magecopilot-edgesync.conf`):
   ```bash
   sudo cp deploy/supervisor/magecopilot-edgesync.conf /etc/supervisor/conf.d/magecopilot-edgesync.conf
   sudo supervisorctl reread
   sudo supervisorctl update
   sudo supervisorctl status magecopilot_edgesync:*
   ```

2. **Systemd** (`deploy/systemd/magecopilot-edgesync-product.service` and `deploy/systemd/magecopilot-edgesync-stock.service`):
   ```bash
   sudo cp deploy/systemd/magecopilot-edgesync-*.service /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now magecopilot-edgesync-product magecopilot-edgesync-stock
   sudo systemctl status magecopilot-edgesync-product magecopilot-edgesync-stock
   ```
   Both units set `StartLimitIntervalSec=0`, `Restart=always`, `RestartSec=3`, `MemoryHigh=272M`, and `MemoryMax=320M` alongside PHP `-d memory_limit=256M` and `--max-messages=5000 --single-thread`.

3. **Docker / Local Watchdog Wrapper** (`deploy/bin/start-edgesync-consumers.sh`):
   ```bash
   # Start both consumers idempotently under a restart watchdog
   app/code/MageCopilot/EdgeSync/deploy/bin/start-edgesync-consumers.sh ensure

   # Inspect running watchdog and worker PIDs
   app/code/MageCopilot/EdgeSync/deploy/bin/start-edgesync-consumers.sh status

   # Graceful shutdown
   app/code/MageCopilot/EdgeSync/deploy/bin/start-edgesync-consumers.sh stop
   ```

4. **Disable Magento Cron Consumer Runner Collision (`app/etc/env.php`):**
   When Supervisor, Systemd, or the watchdog manages these consumers, exclude them from `cron_consumers_runner` (or set `'cron_run' => false`) so cron does not spawn competing processes:
   ```php
   'cron_consumers_runner' => [
       'cron_run' => true,
       'consumers' => [
           // Exclude magecopilot_typesense_product_sync and magecopilot_typesense_stock_sync
       ],
   ],
   ```
   Note: Never run Magento core HTTP traffic under worker-mode runtimes (Swoole or FrankenPHP worker mode); keep HTTP on PHP-FPM + OPcache and run only dedicated CLI queue workers with `--max-messages=5000`.

EdgeSync also provides dedicated CLI commands for indexing, SKU validation, feed export, seeding, and pipeline diagnostics:

```bash
# Check Typesense cluster health or run direct indexing (--recreate / --store)
bin/magento magecopilot:typesense:index --health
bin/magento magecopilot:typesense:index --recreate --store default

# Audit catalog SKUs against SkuCharsetPolicy (control chars and length)
bin/magento magecopilot:edgesync:sku-charset-report

# Export Google Shopping, Meta, or TikTok feeds directly from Typesense
bin/magento magecopilot:edgesync:feed:export --channel all --store default

# Test real-time RabbitMQ stock sync for a specific SKU (--direct or --publish-only)
bin/magento magecopilot:test:stock-sync SKU-001 --direct

# Seed sample categories, B2B customers, and catalog products
bin/magento magecopilot:seed:catalog --count 50
```

## Performance Benchmarks (Synthetic vs. Full Magento EAV/MSI)

- **Synthetic Typesense HTTP Ingestion (`benchmarks/catalog-seeder.php`):** Generates and bulk-imports 50,000 pre-built JSON documents directly into Typesense in **< 15 seconds** (**> 4,000 docs/sec**), measuring pure Typesense write throughput without Magento DB reads.
- **Full Magento PHP/MariaDB Blue-Green Rebuild (`benchmarks/magento-reindex-benchmark.sh`):** Executes `bin/magento magecopilot:typesense:index --recreate` against real MariaDB EAV, category, catalog rule, review, and MSI tables while probing Typesense concurrently.
  - Measured on local Docker (`mageos-phpfpm-1`, PHP 8.4 + MariaDB 11.4 + Typesense 30.2): **40,067 active SKUs** (`0` failed) in **487.52s** (**82.2 SKUs/sec** under 4 concurrent search workers), **228 MB** peak PHP RAM (`memory_get_peak_usage(true)`), **21.37 ms** atomic alias cutover (`alias_swap_ms`), **11,618.07 ms** superseded physical collection cleanup (`cleanup_ms`), and **28,089 / 28,089 HTTP 200 (0 errors)** on concurrent search probes.

## Testing

Run unit tests via PHPUnit:

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/MageCopilot/EdgeSync/Test/Unit
```

Run static analysis:

```bash
vendor/bin/phpstan analyse --level 1 app/code/MageCopilot/EdgeSync
vendor/bin/phpcs --standard=Magento2 app/code/MageCopilot/EdgeSync
```

## License

Open Software License v3.0 (OSL-3.0).
