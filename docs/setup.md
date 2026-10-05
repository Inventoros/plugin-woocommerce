# Setting up the WooCommerce connection

This guide connects one WooCommerce store to one Inventoros organization with a WooCommerce REST API key. You need a WordPress user who can manage WooCommerce (an Administrator or Shop manager), and an Inventoros user with **Manage WooCommerce sync** (or **Edit Settings** on cores without plugin permissions).

## Contents

1. [Before you start](#1-before-you-start)
2. [Create a REST API key in WooCommerce](#2-create-a-rest-api-key-in-woocommerce)
3. [Connect it in Inventoros](#3-connect-it-in-inventoros)
4. [Webhooks and the webhook secret](#4-webhooks-and-the-webhook-secret)
5. [Run the first sync and review mappings](#5-run-the-first-sync-and-review-mappings)
6. [Check that orders arrive](#6-check-that-orders-arrive)
7. [Rotating keys, disconnecting, troubleshooting](#7-rotating-keys-disconnecting-troubleshooting)

## 1. Before you start

- The store must be reachable over **https** at a public address. Inventoros refuses plain http (the API keys travel with every request), IP addresses, and names that resolve to a private network.
- WooCommerce 7.0 or newer, and WordPress **Settings > Permalinks** set to anything but *Plain* (the REST API lives under `/wp-json/`).
- For webhooks, Inventoros itself must be reachable at a public **https** address (its `APP_URL`). Without that the plugin still works: a scheduled sync reads changes every 15 minutes.
- The Inventoros queue worker and scheduler must run (on cPanel the scheduler also drains the queue; see the core's CPANEL.md).

## 2. Create a REST API key in WooCommerce

1. In WordPress, open **WooCommerce > Settings > Advanced > REST API** and choose **Add key**.
2. **Description**: for example *Inventoros*.
3. **User**: a user who can manage WooCommerce. Changes Inventoros makes are recorded in WooCommerce as this user.
4. **Permissions**: **Read/Write**. Read is not enough: Inventoros writes stock (and, if you choose, names and prices) and creates the store's webhooks.
5. Choose **Generate API key** and copy the **Consumer key** (starts with `ck_`) and **Consumer secret** (starts with `cs_`). WooCommerce shows the secret only once.

## 3. Connect it in Inventoros

Open **WooCommerce** in the sidebar and fill in **Connect a store**:

| Field | Value |
|-------|-------|
| Name | Anything that tells your stores apart |
| Store address | The https address of the site, for example `https://shop.example.com`, or `https://example.com/shop` when WordPress is installed in a folder. Pasting an admin page of the store works too. |
| Consumer key, Consumer secret | From step 2 |
| Webhook secret | Leave blank: Inventoros generates one (see step 4) |
| Who owns stock levels | **Inventoros** pushes Inventoros quantities to WooCommerce; **WooCommerce** applies WooCommerce's quantities to Inventoros. Pick one owner. |
| Who owns product names and prices | **WooCommerce** copies WooCommerce edits into Inventoros; **Inventoros** pushes Inventoros edits to WooCommerce. |
| Warehouses that make up the store's stock | WooCommerce keeps one quantity per product. Tick the warehouses that sell through this store; their stock is added together. None ticked means every warehouse. |
| Warehouse for imported orders | Where imported orders are placed (and where stock pulled from WooCommerce lands). Defaults to the first ticked warehouse. |
| Import WooCommerce orders, statuses | On, for Processing, On hold and Completed. Add Pending payment only if you want unpaid orders to take stock. |
| Import orders placed on or after | Today by default, so old orders are not imported by accident |

**Save and test** stores the keys encrypted and queues a connection test, which reads the store's system status (WooCommerce and WordPress versions, currency) and checks that the key belongs to the store at this address. The page never waits on the store: refresh after a few seconds. When the test passes the store shows **Healthy**, the plugin creates its webhooks and reads your products for review. If it fails, the card shows why.

## 4. Webhooks and the webhook secret

After a passing test the plugin creates six webhooks in **WooCommerce > Settings > Advanced > Webhooks**, named *Inventoros: ...*, all pointing at the store card's **Webhook address** (`https://your-inventoros/webhooks/plugins/woocommerce/{id}`):

| Topic | Used for |
|-------|----------|
| `order.created`, `order.updated` | Importing, updating and cancelling orders |
| `order.deleted` | Logged (the Inventoros order is kept) |
| `product.created`, `product.updated` | New items for review, name and price changes, stock when WooCommerce owns it |
| `product.deleted` | Stops syncing the item |

WooCommerce signs every delivery with the **webhook secret** (`X-WC-Webhook-Signature`, HMAC-SHA256 of the raw body, base64). Inventoros generated that secret when you connected the store and set it on each webhook; it is stored encrypted and never shown. Anything not signed with it, or sent from another store, is refused and not stored.

Running the test again replaces the plugin's webhooks (never anyone else's), so they always carry the current secret.

**Creating the webhooks by hand** (only if your setup needs it): enter your own secret of at least 16 characters in the connection's **Webhook secret**, then in WooCommerce add a webhook per topic above with **Status** *Active*, **Delivery URL** the store card's webhook address, **Secret** the same value and **API version** *WP REST API Integration v3*.

When Inventoros is not at a public https address (local development, an intranet install), no webhooks are created and the card says so; the 15-minute scheduled sync picks up product and order changes instead.

## 5. Run the first sync and review mappings

On the store card choose **Run full sync**. It reads products (with the variations of variable products), stock and orders, in that order, and records each step under **Activity**.

Then open **Mappings > Products**. Every simple product and every variation of a variable product has a row; grouped and external products have nothing to stock and are skipped.

| Status | Meaning | What to do |
|--------|---------|------------|
| Suggested | Exactly one Inventoros product or variant has the same SKU | **Confirm**, or **Confirm all suggestions** |
| Unmatched | No SKU in WooCommerce, or no Inventoros record with it | Type an Inventoros SKU and **Link**, or **Ignore** |
| Conflict | Several Inventoros records share the SKU, another WooCommerce item already holds the match, or the product was deleted in WooCommerce | Fix the SKUs, **Ignore** the wrong side, then **Link** the right one |
| Mapped | Confirmed: stock and orders sync | **Resync** pushes its stock now (or reads it, when WooCommerce owns stock) |
| Ignored | Never synced | **Match again** to reconsider it |

Each row also shows whether WooCommerce tracks the item's stock. Items with **Manage stock** off, and variations that leave their stock to the parent product, are never given a quantity.

Nothing syncs for an item until its mapping is confirmed: suggestions are never acted on by themselves. Confirming queues a stock push for that item. Orders that contain an unmapped item wait under **Activity > Failed items** until you map it and press **Retry**.

## 6. Check that orders arrive

Place a test order in the store and mark it *Processing* (or pay for it). Within seconds **Activity** shows a `webhook` run for `order.created`, and the order appears under **Orders** with source *woocommerce*, its stock taken from the order warehouse. Cancel or refund it in WooCommerce and the Inventoros order is cancelled and restocked.

## 7. Rotating keys, disconnecting, troubleshooting

- **Rotate the keys or the webhook secret**: open **Settings** on the store card and paste the new values. Blank fields keep the saved ones. Changing a credential re-runs the test (and recreates the webhooks with the current secret). Revoke the old key in WooCommerce afterwards.
- **Disconnect** stops syncing at once, removes the plugin's webhooks from the store, then deletes the connection with its mappings, history and queued work. Orders it imported and stock changes it made are core Inventoros records and stay. If the store cannot be reached, the connection is removed anyway and WooCommerce disables the orphaned webhooks by itself after a few failed deliveries.
- **"WooCommerce refused the API key"**: check the key and secret and that the key's user can still manage WooCommerce. If they are right, the web server is probably dropping the `Authorization` header: turn on **Send the keys in the query string**.
- **"The API key needs Read/Write permission"**: edit the key in WooCommerce and set Read/Write.
- **"The WooCommerce REST API was not found"**: check the address (and folder), that WooCommerce is active, and the permalinks setting.
- **"The store redirected the API request"**: use the address the store redirects to (for example with or without `www.`). Inventoros never follows redirects.
- **"A page that is not JSON"**: a maintenance page, a security plugin or a firewall answered instead of WooCommerce. Allow requests from your Inventoros server to `/wp-json/wc/v3/`.
