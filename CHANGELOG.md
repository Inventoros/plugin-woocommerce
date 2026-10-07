# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

## [1.0.1] - 2026-10-07

### Fixed

- Order imports, WooCommerce cancellations and stock pulls now work when the connection's user belongs to the organization through a membership rather than as their home organization (Multi-Company, 3PL operator staff in client organizations): such members are accepted as the user the connection acts as, and the records they create belong to the connection's organization. Users who are not members of the organization are still refused.

## [1.0.0] - 2026-10-05

### Added

- Connect WooCommerce stores through the REST API v3 with a consumer key and secret over HTTPS (Basic auth, or query-string auth for servers that drop the Authorization header), stored encrypted; background connection test against the system status; public-address (SSRF) checks before every request.
- Webhooks (orders and products) created on connect with a generated secret, verified by HMAC-SHA256, deduplicated in an idempotent inbox, and removed on disconnect and uninstall.
- Order import by WooCommerce status through core `OrderService` with `external_reference`, exactly once across duplicate, replayed and out-of-order deliveries, polls and resyncs; cancelled, refunded and failed orders cancel and restock through core; unpaid orders wait until they are paid.
- Stock sync with a chosen owner and a chosen set of warehouses: coalesced, queued pushes of absolute quantities through the batch endpoints (respecting Manage stock), or WooCommerce quantities applied as audited core adjustments.
- Simple products and variations of variable products mapped by SKU with review; product names and prices synced with a chosen owner.
- Initial, manual and incremental (`modified_after`, every 15 minutes) syncs, recorded as runs with per-record logs.
- Retries with backoff, 429 and 503 Retry-After handling, a per-store request budget, a circuit breaker, per-item batch failures, and failed items to retry or dismiss.
- Health per store, the `woocommerce.order_imported` and `woocommerce.sync_failed` webhook events and the `woocommerce_sync_status` MCP tool.
- `woocommerce.view` and `woocommerce.manage` permissions with core fallbacks.
- Integration kit 1.1.0 in `src/Kit`, copied from the Shopify plugin with provider-neutral credential scrubbing.
- Tests inside Inventoros on SQLite, PostgreSQL and MySQL against recorded WooCommerce responses; CI, packaging and release workflows.
- Translations in the 14 languages Inventoros ships.
