<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError;

/**
 * Everything the plugin asks of a WooCommerce store, in the plugin's own
 * terms.
 *
 * HttpWooCommerceClient implements it over the WooCommerce REST API v3
 * (/wp-json/wc/v3, consumer key and secret over HTTPS); the tests use a fake
 * built from recorded responses. No other class talks to WooCommerce.
 *
 * Ids are WooCommerce's numeric ids as strings. Records come back
 * normalized by Normalizer, so a product read through the API and one
 * delivered by a webhook look the same.
 *
 * Every method may throw RateLimited (429, or 503 with Retry-After, or the
 * local request budget is empty), TransientError (5xx, network, a page that
 * is not JSON) or PermanentError (401/403/404, validation errors).
 *
 * @throws RateLimited|TransientError|PermanentError
 */
interface WooCommerceClient
{
    /** Every request goes to {store url}{API_PATH}. */
    public const API_PATH = '/wp-json/wc/v3';

    /** WooCommerce's own maximum page size and batch size. */
    public const PAGE_SIZE = 100;

    public const BATCH_LIMIT = 100;

    /**
     * The store, from the system status report (the cheapest authenticated
     * call that also proves the key belongs to a store manager).
     *
     * @return array{name: string, url: string, home_url: string, currency: string, wc_version: string|null, wp_version: string|null}
     */
    public function store(): array;

    /**
     * Products, oldest id first, each with its variations (variable
     * products) in Normalizer::product() shape. Grouped and external
     * products are returned too (they have nothing to stock).
     *
     * @return Page<array<string, mixed>>
     */
    public function products(int $page = 1, ?string $modifiedAfter = null): Page;

    /**
     * One product with its variations, or null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function product(string $id): ?array;

    /**
     * Orders of every status, oldest id first, in Normalizer::order() shape.
     *
     * @return Page<array<string, mixed>>
     */
    public function orders(int $page = 1, ?string $modifiedAfter = null, ?string $createdAfter = null): Page;

    /**
     * One order, or null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function order(string $id): ?array;

    /**
     * Set absolute stock quantities through the batch endpoints (products
     * and, per parent, variations), at most BATCH_LIMIT per request.
     *
     * The batch endpoints answer per item: an item WooCommerce refused is
     * returned as a failure and the rest are applied.
     *
     * @param  array<int, array{id: string, parent_id: string|null, stock_quantity: int}>  $items
     * @return array<string, string> failed items: id => WooCommerce's message
     */
    public function setStock(array $items): array;

    /**
     * Update names and regular prices (products) and regular prices
     * (variations) through the batch endpoints.
     *
     * @param  array<int, array{id: string, parent_id: string|null, name?: string, regular_price?: string}>  $items
     * @return array<string, string> failed items: id => WooCommerce's message
     */
    public function updateProducts(array $items): array;

    /**
     * The store's webhooks.
     *
     * @return array<int, array{id: string, name: string, topic: string, delivery_url: string, status: string}>
     */
    public function webhooks(): array;

    /**
     * Create an active webhook signed with $secret. Returns its id.
     */
    public function createWebhook(string $topic, string $deliveryUrl, string $secret, string $name): string;

    /**
     * Delete a webhook. Deleting one that no longer exists is not an error.
     */
    public function deleteWebhook(string $id): void;
}
