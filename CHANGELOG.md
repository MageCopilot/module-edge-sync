# Changelog

All notable changes to `magecopilot/module-edge-sync` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.3.0] - 2026-12-19

### Added
- **Batch SQL & MSI Stock Pre-fetching (`ProductDataMapper`)**: Added per-page batch prefetching (`prefetchForProducts()`, `prefetchStockForSkus()`) covering catalog rule prices (`CatalogRulePriceResolver::prefetchRulePrices()`), negative-cached review summaries, cross-sell/up-sell links, MSI `inventory_stock_{stock_id}` + `inventory_reservation` net quantities, `min_qty` threshold overrides, and legacy `cataloginventory_stock_status` fallback across simple, configurable, bundle, and grouped child products.
- **Real Multi-Store & Multi-Website Emulation (`IndexerService`)**: Wired `Magento\Store\Model\App\Emulation` and `Magento\Framework\App\State` via `etc/di.xml` to emulate each active store view (`Area::AREA_FRONTEND`) cleanly with `addStoreFilter()`, strict per-store EAV/swatch/review scoping (`store_id IN [0, current]`), runtime cache resets around store transitions, and targeted `--store=<code>` isolation that preserves the primary `products` alias.
- **DI Wiring & Service Unit Tests**: Added `CatalogRulePriceResolverTest`, `IndexCommandTest`, MSI batch/store-scope tests in `ProductDataMapperTest`, multi-store/multi-website tests in `IndexerServiceTest`, and `IndexerService` DI wiring assertions in `ConsumerDiWiringTest`.

### Fixed
- **Full Reindex Pagination & Memory Stability**: Reset `media_gallery_added`, `tier_price_added`, and `category_ids_added` collection flags after `clear()`, sorted paginated collections deterministically by `entity_id ASC`, set `has_stock_status_filter` so out-of-stock SKUs are retained under store emulation, deferred composite parent stock resolution after child aggregation, initialized CLI/worker area code (`Area::AREA_CRONTAB`) before store emulation, and split `alias_swap_ms` from `cleanup_ms`.

## [1.2.0] - 2026-12-16

### Added
- **Zero-Downtime Blue-Green Alias Swaps**: Atomic Typesense collection alias rotation with copy-synonyms/rules, cleanup retention, and `LockManagerInterface` guard in `IndexerService` and `TypesenseClient`.
- **Durable Mview Safety-Net CDC & Millisecond Freshness**: Mview subscription tooling (`MviewSubscriptionManager`, `EnableTypesenseMviewSubscription`, `MviewEnsureCommand`), 1-minute `MviewChangelogDispatcher` across `typesense_products_cl`, `inventory_cl`, and `inventory_reservation`, multi-store stock propagation, and `updated_at_ms` latency tracking across all publishers and `Consumer`.
- **Category & Catalog Price Rule CDC**: `ProductDeltaDispatcher` chunked publisher with massive-batch changelog staggering, `CategorySaveCommitAfterObserver` with post-commit callback safety, `CatalogRuleApplyPlugin` around `IndexBuilder`, multi-timezone hourly `PriceWindowCheck`, and runtime cache resets (`ProductDataMapper::resetRuntimeCache()`, `CatalogRulePriceResolver::clearCache()`).
- **Consumer Liveness & Anti-Memory-Leak Manifests**: Production Supervisor/Systemd units and idempotent Docker watchdog wrapper under `deploy/` (`--max-messages=5000`, `memory_limit=256M`, `--single-thread`).
- **Decoupled Pipeline Telemetry Contract & Admin SLA Bar**: `Api\PipelineTelemetryProviderInterface`, `Service\NullPipelineTelemetryProvider`, per-queue `Consumer` progress tracking in cache, and `4. CDC Queue & Pipeline SLA` metrics in `SyncInspector` and `SurgicalSync`.

## [1.1.1] - 2026-12-12

### Added
- **Post-Commit Product Sync Observer**: Added `Observer\ProductSaveCommitAfterObserver` (`etc/events.xml` and `etc/di.xml`) with unit test coverage to publish product upserts reliably after Admin/save DB transaction commit.

### Fixed
- **Typesense Float Encoding & Nested Schema**: Added `JSON_PRESERVE_ZERO_FRACTION` in `Model\Client\TypesenseClient` and declared nested `variants.*`, `bundle_options.*`, and `tier_prices.*` numeric field definitions in `Model\Schema\ProductSchema`.
- **DI Wiring Unit Test**: Updated `ConsumerDiWiringTest` to recognize `TransientBufferInterface` DI overrides in either `MageCopilot_RevenueGuard` or `MageCopilot_Core` when present.

## [1.1.0] - 2026-11-17

### Upgrade Note
- Run `bin/magento setup:upgrade` after updating to create the new `magecopilot_edgesync_failure` declarative schema table.

### Added
- **DLQ Failure Diagnostics (`magecopilot_edgesync_failure`)**: Added declarative schema (`etc/db_schema.xml`, `etc/db_schema_whitelist.json`) and `Service\FailureRecorder` to persist failed sync payloads idempotently in `open` status, classified by `transient` or `poison` error class.
- **Transient vs. Poison Error Separation**: Added `Exception\TransientSyncException`, `Exception\PoisonMessageException`, `Api\TransientBufferInterface`, and default `Service\NullTransientBuffer` DI preference to harden RabbitMQ consumer processing.
- **Batch Relation Resolution**: Added `Service\RelationResolver` for batch SKU-to-ID mapping and composite parent ID lookups in `Model\Queue\Consumer` and `Model\Queue\Publisher`.
- **SKU Charset Policy**: Extracted `Service\SkuCharsetPolicy` for shared SKU control-character and length validation alongside `Console\Command\SkuCharsetReportCommand`.
- **Typesense Synonym Deletion**: Added `TypesenseClient::deleteSynonym()` to delete synonym rules by ID.
- **Admin Endpoint Mode Indicator**: Added `Block\Adminhtml\System\Config\EndpointMode` (`endpoint_mode.phtml`) to display active endpoint classification (`managed_cloud`, `self_hosted_local`, or `self_hosted_remote`) in system configuration.
- **Unit Tests**: Added unit tests for `EndpointMode`, `Consumer`, `ConsumerDiWiring`, `FailureRecorder`, `RelationResolver`, and `ProductDataMapper`.

### Fixed
- **External Product Image URLs**: Preserved absolute `http://` and `https://` image URLs in `Service\ProductDataMapper` instead of prefixing them as local Magento catalog media paths.

### Changed
- **Sample Catalog Seeder**: Updated sample product imagery in `Service\Seeder\SimpleProductSeeder`.

## [1.0.1] - 2026-11-09

### Added
- Dynamic customer group price mapping (`price_group_*`) in product schema and data mapper.
- High-precision timestamp tracking (`updated_at_ms`) for change-data-capture synchronization.
- Sales channel stock resolution in inventory reservation sync plugin via `StockResolverInterface`.
- Configurable product parent change tracking in `mview.xml` on `catalog_product_super_link`.

### Changed
- Standardized asynchronous queue consumer commands in documentation (`magecopilot_typesense_product_sync` and `magecopilot_typesense_stock_sync`).
- Cleaned default placeholder API key in system configuration.
- Enforced strict Composer semver constraints.

## [1.0.0] - 2026-10-31

### Added
- Initial enterprise release of MageCopilot EdgeSync.
- Asynchronous CDC pipeline with RabbitMQ and MySQL AMQP fallback.
- In-memory Typesense indexer for catalog products and MSI stock allocations.
- Admin surgical sync inspector and live schema verification tools.
- AES-256 encrypted configuration storage for Typesense API keys.
