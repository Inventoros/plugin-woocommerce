# How the sync works

Everything the plugin does with WooCommerce runs in queued jobs. An Inventoros request never calls a store: a stock change, a mapping confirmation or a button press only records what needs doing and queues it.

## Contents

- [Orders](#orders)
- [Stock](#stock)
- [Kits](#kits)
- [Products and variations](#products-and-variations)
- [Webhooks](#webhooks)
- [Incremental sync and cursors](#incremental-sync-and-cursors)
- [Retries, rate limits and failures](#retries-rate-limits-and-failures)
- [Health](#health)
- [Data the plugin keeps](#data-the-plugin-keeps)

## Orders

WooCommerce orders always flow into Inventoros, by status:

| WooCommerce status | Before import | After import |
|--------------------|---------------|--------------|
| Processing, On hold, Completed (configurable) | Imported | Status recorded |
| Pending payment (unless added to the imported statuses), Draft | Waits; imported when a later update brings an imported status | Status recorded |
| Cancelled, Refunded, Failed | Remembered and not imported (imported after all if the order is re-opened later) | Cancelled and restocked through core |
| Moved to the trash or deleted | Nothing | Logged; the Inventoros order is kept |

- An order is created through core's `OrderService`, exactly as an order entered in Inventoros: product rows are locked, an `order_fulfillment` ledger row is written per line, the units come out of their bins, serials are allocated and `order_created` fires. It is placed in the connection's order warehouse.
- It carries `source = woocommerce`, `external_id` (the WooCommerce order id) and `external_reference = woocommerce:{store}:{id}`, unique per organization. Line prices are the line subtotal per unit; the line's coupon discount becomes the line discount; shipping and tax are carried over.
- **Exactly once**: the order's mapping row is locked while it is created and core's unique `external_reference` backs it up, so `order.created`, `order.updated`, a retry, the scheduled sync and a manual resync of the same order produce one Inventoros order.
- **Out of order**: each delivery's `date_modified_gmt` is compared with the newest one already applied; older deliveries are ignored.
- **Cancellation**: `OrderService::cancel()` restocks the order once. An order that already shipped in Inventoros is not cancelled; the history says why.
- Lines without a product (fees, deleted products) are left out with a warning. A line whose product is not mapped stops the import with an error naming the SKU; map it and press **Retry**. Not enough stock in Inventoros also stops the import, and nothing is changed.

## Stock

WooCommerce keeps **one** stock quantity per simple product or variation. The connection's **stock warehouses** define what that quantity is in Inventoros:

| Inventoros record | Quantity |
|-------------------|----------|
| Product, every warehouse (nothing ticked) | The product's total stock |
| Product, chosen warehouses | The product's bins in those warehouses, added together |
| Product without any bins | Its total stock |
| Variant | The variant's stock (core keeps variant stock without a location breakdown) |
| Kit (Inventoros 2.7+) | How many kits its components can make, see [Kits](#kits) |

Negative stock is sent as 0. Items whose **Manage stock** is off in WooCommerce, and variations that leave their stock to the parent product, are never given a quantity.

**Inventoros owns stock** (default):

- Core fires `stock_changed` after every committed change, from every surface (adjustments, orders, receipts, transfers, returns, audits, imports). The plugin's listener writes one outbox row per changed item and queues a push a few seconds later.
- Ten changes to one item before the push leave one row; the push sends the item's **current** quantity as an absolute `stock_quantity` through the batch endpoints: `products/batch` for simple products and `products/{parent}/variations/batch` for variations, 100 items per request. Retrying a push is harmless.
- An item WooCommerce refuses inside an otherwise successful batch (a deleted product, an invalid value) is logged, the rest of the batch is applied, the run is marked partly failed, and the item waits under **Failed items**; **Retry** pushes that one item's current quantity.
- Stock changes made in WooCommerce are recorded with the product, not applied.

**WooCommerce owns stock**:

- `product.updated` deliveries, **Resync stock**, and a full stock read every hour (WooCommerce lowers stock for its own orders without always changing the product's modified date) compare WooCommerce's quantity with Inventoros' quantity in the stock warehouses, and apply the difference as one audited `correction` adjustment through `StockAdjustment::adjust()` (or `adjustVariant()`), in a bin of the order warehouse, attributed to the user who connected the store. Stock is never written directly.
- Inventoros never pushes stock to WooCommerce, so the two never echo each other.

## Kits

Inventoros 2.7 and newer sells a kit by taking its components and never moves the kit's own stock. On those cores:

- **Quantity**: how many whole kits the components can make, counting each component's on-hand stock less reservations. With chosen stock warehouses a component counts only what is free there. A kit core cannot sell (no components, a fractional quantity, a component that is tracked, deleted, sold by variant or itself a kit or assembly) and a variant of a kit are sent as 0.
- **When**: a change of a component's stock or reservations queues every mapped kit that uses it, and so does a change of a kit's component list. `woocommerce:sync` also queues a mapped kit, or a variant of one, whose count differs from the last one sent, for changes no hook reports (a component was deleted, or a product became a kit, for example), and a product or variant last sent as a kit that no longer is one. An unchanged kit is not sent again, so a sale WooCommerce has counted and Inventoros has not imported yet is not undone.
- **Never pulled**: when WooCommerce owns stock, its quantity for a kit is not written back.
- **Orders**: an order for a kit takes its components through core's `OrderService`; one that cannot be filled waits under **Failed items** with the short component named.
- Kits that share a component each show the full count that component allows, so WooCommerce can sell more of them together than it covers until the next push.

Older cores sell a kit from its own stock, and the plugin pushes and pulls it like any other product.

## Products and variations

- A **simple product** is one item. A **variable product** is not mapped itself; each of its **variations** is one item (its SKU, price, attributes and stock), read from `products/{id}/variations`. Grouped and external products are skipped.
- Initial and incremental product syncs refresh a mapping row per item. New items wait for review.
- **WooCommerce owns products** (default): `product.updated` copies a mapped product's name to the Inventoros product name and the regular price to the Inventoros price (only when the currencies match). A variation delivered on its own updates its price, never its parent's name.
- **Inventoros owns products**: Inventoros edits push the product name and regular prices through the batch endpoints (a variant pushes its price to the variation and its product's name to the parent). WooCommerce edits only refresh the mapping. Descriptions, images, sale prices, attributes and SEO stay WooCommerce's.
- `product.deleted` marks the item's mapping ignored ("Deleted in WooCommerce") so nothing is pushed to it again.

## Webhooks

`POST /webhooks/plugins/woocommerce/{connection}` handles `order.created`, `order.updated`, `order.deleted`, `product.created`, `product.updated` and `product.deleted`.

1. The connection must exist, not be disconnected, and have a webhook secret; otherwise 404.
2. WooCommerce's ping when a webhook is saved (the form body `webhook_id=N`) is answered 200 and not stored.
3. `X-WC-Webhook-Signature` must match the raw body signed with the webhook secret (base64 HMAC-SHA256, compared with `hash_equals`), and `X-WC-Webhook-Source` must be the connection's store (with or without `www.`); otherwise 401 and nothing is stored.
4. The delivery is stored in the inbox once. WooCommerce's `X-WC-Webhook-Delivery-ID` is a hash of the webhook id and the current second, so two different deliveries can share it: the inbox key is the delivery id together with a hash of the body. A redelivery of the same body is answered 200 and dropped.
5. A job processes it; the request answers 200 at once. A variable product's delivery has no variations in it; the job reads them from the store.

The processing job claims the entry first; a claim succeeds once, so even two workers process a delivery once.

The plugin creates its webhooks after a passing connection test and removes them when the store is disconnected or the plugin is deleted (best effort: a store that cannot be reached never blocks either; WooCommerce disables webhooks that keep failing).

## Incremental sync and cursors

`woocommerce:sync` runs every 15 minutes. For each connection that can sync it queues an incremental sync of products and orders modified since the stored cursor (`modified_after`, GMT, minus two minutes for clock skew), re-queues inbox entries left unprocessed, queues mapped [kits](#kits) whose count changed, and drains due pushes; when WooCommerce owns stock it also queues a full stock read once an hour. Lists are read with `per_page` and `page`, ordered by id (so a page boundary never moves during a read), using `X-WP-TotalPages`; the cursor advances after each page, and a run reads at most 10 pages before it queues its own continuation from the next page.

## Retries, rate limits and failures

WooCommerce publishes no rate limit, but hosts, CDNs and security plugins do.

| What happened | What the job does |
|---------------|-------------------|
| HTTP 429, or 503 with `Retry-After` | Waits as long as asked, without using up an attempt |
| Local request budget empty | Waits before sending anything (20 requests in a burst, 4 per second per store) |
| 5xx, timeout, network error, a page that is not JSON | Retries after 15 s, 1 min, 4 min, 15 min, then gives up |
| 401 or 403 | Gives up at once and puts the connection in the error state, with a hint (wrong key, Read only key, dropped Authorization header) |
| 404, a redirect, a validation error, an unmapped SKU, not enough stock | Gives up at once |
| An item refused inside a batch | That item alone goes to Failed items; the rest is applied |

Work that gives up lands in **Activity > Failed items** with its error, and fires `woocommerce.sync_failed`. **Retry** queues it again from the first attempt (after you fixed the cause); **Dismiss** removes it. Nothing is lost while it waits: pushes stay in the outbox and webhooks in the inbox.

Five failures in a row open the circuit breaker: the connection pauses for 15 minutes (doubling up to 4 hours) and says so on its card. A success, or **Resume syncing**, closes it.

## Health

Each store card and the `woocommerce_sync_status` MCP tool report: state (healthy, recent failures, paused, error, disconnected, testing), the last sync and its result, waiting work (webhooks, pushes, running syncs), the error rate over 24 hours (failed or partly failed runs out of all runs) and the number of failed items.

## Data the plugin keeps

All in its own tables, removed when the plugin is deleted:

| Table | Holds |
|-------|-------|
| `plg_woocommerce_connections` | Stores, encrypted keys and webhook secret, settings, health, webhook ids |
| `plg_woocommerce_mappings` | WooCommerce product, variation and order ids and their Inventoros records |
| `plg_woocommerce_sync_runs`, `plg_woocommerce_sync_logs` | History (30 days by default, `woocommerce:prune --days=`) |
| `plg_woocommerce_webhook_inbox` | Verified deliveries (processed ones kept 7 days) |
| `plg_woocommerce_cursors` | Incremental positions |
| `plg_woocommerce_outbox` | Pushes waiting to be sent |
| `plg_woocommerce_dead_letters` | Failed work waiting for a retry |
