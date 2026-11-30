# WooCommerce for Inventoros

**Keep products, inventory and orders in sync with WooCommerce.** An Inventoros Official plugin (free, AGPL-3.0-or-later).

Connect Inventoros with WooCommerce through the WooCommerce REST API. Run asynchronous two-way synchronization for products, inventory levels and orders.

Map records across the two systems and use webhooks to support ongoing synchronization. Review sync history and health, with retries available when a sync operation needs another attempt.

![A connected store with its sync health](docs/screenshots/overview.png)

## Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [Install](#install)
- [Set up a store](#set-up-a-store)
- [Configuration](#configuration)
- [Permissions](#permissions)
- [Compatibility](#compatibility)
- [Develop and test](#develop-and-test)
- [FAQ](#faq)
- [License](#license)

## Features

- **WooCommerce REST API v3** (`/wp-json/wc/v3`) with a consumer key and secret over HTTPS, behind a client interface; tested against recorded responses, never a live store.
- **Orders into Inventoros, exactly once**: by WooCommerce status (processing, on hold and completed by default) through core's `OrderService` (ledger rows, bins, serials) with `external_reference`, safe against duplicate, replayed and out-of-order webhooks. Cancelled, refunded and failed orders cancel and restock through core; unpaid orders wait until they are paid.
- **Stock both ways, one owner**: Inventoros quantities pushed through WooCommerce's batch endpoints, coalesced per item and queued, from the warehouses you choose; or WooCommerce quantities applied as audited core adjustments. WooCommerce's **Manage stock** flag is respected.
- **Products and variations**: simple products and the variations of variable products match Inventoros products and variants by SKU. Suggestions wait for your review; conflicts and unmatched items are listed, never guessed. Names and prices sync with a chosen owner.
- **Webhooks created for you** on connect (orders and products), signed with HMAC-SHA256, verified, stored in an idempotent inbox and processed in the background; removed again on disconnect and uninstall. A 15-minute `modified_after` poll is the fallback.
- **Retries and rate limits**: 429 and 503 with Retry-After, a per-store request budget, backoff, a circuit breaker, items refused inside a batch retried on their own, and failed work you can retry from the UI.
- **Health and history**: last sync, waiting work, error rate, every run with its per-record log, errors and failed items.
- **Never blocks Inventoros**: no request waits on a store. Store addresses are checked against private networks before any request.
- `woocommerce.order_imported` and `woocommerce.sync_failed` webhook events, and a read-only `woocommerce_sync_status` MCP tool.
- Built on the reusable [integration kit](src/Kit/README.md) shared with the Shopify plugin.

## Screenshots

| | |
|-|-|
| ![Mapping review](docs/screenshots/mappings.png) | ![Imported orders and their WooCommerce status](docs/screenshots/orders.png) |
| ![Sync history with a run's log](docs/screenshots/history.png) | ![Failed items with retry](docs/screenshots/failed.png) |
| ![Connecting a store](docs/screenshots/connect.png) | ![The store card on a phone](docs/screenshots/overview-mobile.png) |

## Install

From a release: download `woocommerce-X.Y.Z.zip` from the [releases](../../releases), upload it in **Plugins**, then activate it. Or install it from **Plugins > Marketplace** once it is listed.

From source:

```bash
cd ui && npm ci && npm run build && cd ..
cp -r . /path/to/inventoros/plugins/woocommerce     # the folder name is the slug
php artisan plugin:activate woocommerce              # from the Inventoros root
```

Activation creates the plugin's `plg_woocommerce_*` tables. Deactivation keeps them. Deleting the plugin removes the webhooks it created in your stores, drops its tables and removes its permissions from roles; orders it imported and stock changes it made are core records and stay.

The plugin needs the Inventoros **queue worker** and **scheduler** running (`woocommerce:sync` every 15 minutes, `woocommerce:prune` daily). On cPanel the scheduler drains the queue too.

## Set up a store

In short: in WordPress open **WooCommerce > Settings > Advanced > REST API**, add a key with **Read/Write** permission for a store manager, then paste the consumer key and secret under **WooCommerce > Connect a store**. Choose the warehouses that make up the store's stock, run a full sync and confirm the SKU suggestions. Inventoros creates the webhooks itself when Inventoros is reachable at a public https address.

The step-by-step guide, with what each status means: **[docs/setup.md](docs/setup.md)**. How orders, stock, products, webhooks and retries behave: **[docs/sync.md](docs/sync.md)**.

## Configuration

Per connection, on the store card's **Settings**:

| Setting | Default | Effect |
|---------|---------|--------|
| Who owns stock levels | Inventoros | Inventoros pushes quantities; or WooCommerce's quantities are applied to Inventoros |
| Who owns product names and prices | WooCommerce | WooCommerce edits copied in; or Inventoros edits pushed out |
| Warehouses that make up the store's stock | All | WooCommerce's one quantity per product is the stock of these warehouses added together |
| Warehouse for imported orders | The first stock warehouse | Where imported orders are placed and pulled stock lands |
| Import WooCommerce orders | On | Orders flow into Inventoros |
| Import orders with these statuses | Processing, On hold, Completed | Pending payment can be added |
| Import orders placed on or after | The day you connect | Older orders are skipped |
| Send the keys in the query string | Off | For web servers that drop the Authorization header (still HTTPS) |
| Webhook secret | Generated | Set on every webhook the plugin creates; give your own only if you create webhooks by hand |

## Permissions

| Permission | Allows |
|------------|--------|
| `woocommerce.view` (View WooCommerce sync) | The WooCommerce pages and the `woocommerce_sync_status` MCP tool |
| `woocommerce.manage` (Manage WooCommerce sync) | Connecting stores, settings, mappings, syncs, retrying and dismissing failed work |

Admins hold both. On Inventoros versions without plugin permissions they fall back to **View Settings** and **Edit Settings**. Every action is checked on the server and limited to the user's organization.

## Compatibility

- Inventoros 2.0.0 or newer with the plugin SDK of Inventoros#250 and #251 (plugin permissions, shared UI components and translations, `stock_changed` and the other domain hooks, `register_webhook_event`, `register_mcp_tool`). Plugin permissions, webhook events and the MCP tool are feature-detected and skipped on cores without them; the `stock_changed` hook is required for stock pushes.
- On cores with organization memberships (Inventoros#257) members from other organizations are included as the user a connection acts as; older cores use the home organization only.
- `OrderService::cancel()` with an actor parameter is feature-detected: on cores where it takes `?User $actor` the connection's user is passed; on cores where it reads the actor from `auth()`, the plugin signs that user in for the one call (the same workaround as the Shopify plugin).
- WooCommerce 7.0 or newer (REST API v3 with `modified_after` and the batch endpoints) on WordPress with pretty permalinks; PHP 8.4+ for Inventoros.
- Tested against Inventoros `main` on SQLite, PostgreSQL and MySQL.
- Known limitations and SDK gaps:
  - Core has no stock reservations (SDK gap G4): an order placed in WooCommerce takes stock in Inventoros when it is imported (when it reaches an imported status), not when it is placed.
  - WooCommerce has one stock quantity per product or variation, with no locations: one set of Inventoros warehouses maps to it. Core keeps variant stock without a location breakdown, so variants always sync their total.
  - Kits (Inventoros 2.7+) that share a component each show the full count it allows (see [sync.md](docs/sync.md#kits)). The Mappings page still shows a kit's own stock.
  - Variations whose stock is managed on the parent product ("Manage stock" at product level) are not given a quantity; the history says so.
  - Fulfilment, tracking and partial refunds are not pushed back to WooCommerce; an order edited in WooCommerce after import is not re-imported. A refunded order is cancelled and restocked in Inventoros.
  - Webhooks need Inventoros at a public https address; otherwise the 15-minute poll keeps data flowing.

## Develop and test

The tests run inside a real Inventoros against a fake store built from recorded WooCommerce REST responses (`tests/Fixtures`); no test calls a store or DNS.

```bash
git clone https://github.com/Inventoros/Inventoros.git && cd Inventoros
composer install && cp .env.example .env && php artisan key:generate
git clone git@github.com:Inventoros/plugin-woocommerce.git plugins/woocommerce
(cd plugins/woocommerce/ui && npm ci && npm run build)
vendor/bin/phpunit -c plugins/woocommerce/phpunit.xml          # SQLite
vendor/bin/phpunit -c plugins/woocommerce/phpunit.pgsql.xml    # PostgreSQL (DB_* from the environment)
vendor/bin/phpunit -c plugins/woocommerce/phpunit.mysql.xml    # MySQL
```

README screenshots: `SCREENSHOTS=1 npx playwright test -c plugins/woocommerce/e2e/playwright.config.ts` against a served, seeded core (see the config file).

## FAQ

**Does Inventoros slow down when the store is slow or down?** No. Requests only queue work; outages show up as retries and failed items, and the connection pauses itself after repeated failures.

**What if the same order arrives twice, or the update before the create?** It is imported once. Older updates are ignored.

**My key is right but the test says it was refused.** Some Apache and CGI setups drop the `Authorization` header. Turn on **Send the keys in the query string** in the connection settings (still over https), or let the web server pass the header through.

**The test says the REST API was not found.** Check the store address (include the folder if WordPress is installed in one), that WooCommerce is active, and that **Settings > Permalinks** is not set to *Plain*.

**Can two stores sync into one organization?** Yes, one connection per store, each with its own mappings and webhooks. Two organizations can also connect two different stores; they never see each other's data.

**What happens to my data if I remove the plugin?** The webhooks it created in your stores are removed, then its own tables are dropped. Imported orders, stock adjustments and products stay in Inventoros.

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
