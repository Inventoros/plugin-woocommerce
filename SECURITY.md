# Security policy

## Supported versions

The latest 1.x release of the WooCommerce plugin receives security fixes.

## Reporting a vulnerability

Please do not open a public issue. Email **security@inventoros.com** with a description, the steps to reproduce and the versions of the plugin and Inventoros you used. We acknowledge reports within three working days and tell you when a fix is released.

## What the plugin guards

- WooCommerce consumer keys and secrets and the webhook secret are stored encrypted with the application key, hidden from serialization, scrubbed from every log and error message (including key shapes, Basic authorization headers and credentials in query strings), and never sent to the browser.
- API keys are only ever sent over HTTPS. Store addresses must be public https host names on the standard port, without credentials; IP literals, `localhost` and local suffixes are refused, the host must resolve only to public addresses, each client is pinned to the address that was checked, and redirects are never followed (SSRF).
- Webhooks are accepted only with a valid HMAC-SHA256 signature over the raw body, made with the connection's own secret, from the connection's own store; anything else is refused before it is stored. Duplicate and replayed deliveries are dropped. The webhook endpoint is rate limited.
- Every page and action checks `woocommerce.view` or `woocommerce.manage` on the server, and every query is scoped to the user's organization; another organization's ids answer 404.
- Failed work can only be retried as one of this plugin's own jobs, for its own connection.
- Core records change only through core services (`OrderService`, `StockAdjustment::adjust()`), inside transactions.
