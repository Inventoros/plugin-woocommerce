<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;

/**
 * A connection's sync settings and conflict policy.
 *
 * stock_source decides who owns stock levels:
 *   inventoros   Inventoros pushes its quantities to WooCommerce (only to
 *                items whose "Manage stock" is on); stock changes made in
 *                WooCommerce are recorded, not applied.
 *   woocommerce  WooCommerce's quantities are applied to Inventoros (as
 *                audited adjustments); Inventoros never pushes stock.
 *
 * WooCommerce keeps one quantity per product or variation (no locations).
 * stock_warehouses is the set of Inventoros warehouses whose stock makes
 * up that quantity: empty means every warehouse (the organization's
 * total). order_warehouse_id is where imported orders are placed (default:
 * the first stock warehouse).
 *
 * product_source decides who owns names and prices of mapped products:
 *   woocommerce  product updates change Inventoros names and prices.
 *   inventoros   Inventoros edits are pushed to WooCommerce; WooCommerce
 *                edits only refresh the mapping.
 *
 * Orders always flow from WooCommerce into Inventoros. import_statuses
 * are the WooCommerce statuses that create an Inventoros order;
 * CANCEL_STATUSES cancel (and restock) one that was imported.
 *
 * query_string_auth sends the API keys as query parameters instead of an
 * Authorization header, for web servers that drop the header (HTTPS only).
 */
final class SyncPolicy
{
    public const STOCK_SOURCES = ['inventoros', 'woocommerce'];

    public const PRODUCT_SOURCES = ['woocommerce', 'inventoros'];

    /** WooCommerce order statuses that may create an Inventoros order. */
    public const IMPORTABLE_STATUSES = ['pending', 'processing', 'on-hold', 'completed'];

    /** WooCommerce order statuses that cancel an imported order (and restock it). */
    public const CANCEL_STATUSES = ['cancelled', 'refunded', 'failed'];

    public const DEFAULTS = [
        'stock_source' => 'inventoros',
        'product_source' => 'woocommerce',
        'import_orders' => true,
        'import_statuses' => ['processing', 'on-hold', 'completed'],
        'orders_since' => null,
        'stock_warehouses' => [],
        'order_warehouse_id' => null,
        'query_string_auth' => false,
        'push_delay_seconds' => 10,
    ];

    /**
     * @param  array<string, mixed>  $settings
     */
    private function __construct(private readonly array $settings) {}

    public static function for(Connection $connection): self
    {
        return new self(array_merge(self::DEFAULTS, array_intersect_key($connection->settings ?? [], self::DEFAULTS)));
    }

    /**
     * Keep the known settings with valid values. Warehouse ids are checked
     * against the organization by the caller.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $current
     * @return array<string, mixed> settings to store
     */
    public static function sanitize(array $input, array $current = []): array
    {
        $settings = array_merge(self::DEFAULTS, array_intersect_key($current, self::DEFAULTS));

        if (in_array($input['stock_source'] ?? null, self::STOCK_SOURCES, true)) {
            $settings['stock_source'] = $input['stock_source'];
        }

        if (in_array($input['product_source'] ?? null, self::PRODUCT_SOURCES, true)) {
            $settings['product_source'] = $input['product_source'];
        }

        foreach (['import_orders', 'query_string_auth'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $settings[$flag] = (bool) $input[$flag];
            }
        }

        if (array_key_exists('import_statuses', $input) && is_array($input['import_statuses'])) {
            $statuses = array_values(array_intersect(self::IMPORTABLE_STATUSES, $input['import_statuses']));
            $settings['import_statuses'] = $statuses === [] ? self::DEFAULTS['import_statuses'] : $statuses;
        }

        if (array_key_exists('orders_since', $input)) {
            $settings['orders_since'] = $input['orders_since'] ?: null;
        }

        if (array_key_exists('stock_warehouses', $input)) {
            $settings['stock_warehouses'] = array_values(array_unique(array_map('intval', array_filter((array) $input['stock_warehouses'], 'is_numeric'))));
        }

        if (array_key_exists('order_warehouse_id', $input)) {
            $settings['order_warehouse_id'] = is_numeric($input['order_warehouse_id']) ? (int) $input['order_warehouse_id'] : null;
        }

        return $settings;
    }

    public function pushesStock(): bool
    {
        return $this->settings['stock_source'] === 'inventoros';
    }

    public function pullsStock(): bool
    {
        return $this->settings['stock_source'] === 'woocommerce';
    }

    public function pushesProducts(): bool
    {
        return $this->settings['product_source'] === 'inventoros';
    }

    public function pullsProducts(): bool
    {
        return $this->settings['product_source'] === 'woocommerce';
    }

    public function importsOrders(): bool
    {
        return (bool) $this->settings['import_orders'];
    }

    public function imports(string $status): bool
    {
        return in_array($status, (array) $this->settings['import_statuses'], true);
    }

    public function cancels(string $status): bool
    {
        return in_array($status, self::CANCEL_STATUSES, true);
    }

    public function ordersSince(): ?string
    {
        return $this->settings['orders_since'];
    }

    /**
     * The warehouses whose stock is WooCommerce's quantity (empty: all).
     *
     * @return array<int, int>
     */
    public function stockWarehouses(): array
    {
        return array_values(array_map('intval', (array) $this->settings['stock_warehouses']));
    }

    public function allStock(): bool
    {
        return $this->stockWarehouses() === [];
    }

    /**
     * Where imported orders go: the chosen warehouse, else the first stock
     * warehouse, else none (core's default).
     */
    public function orderWarehouseId(): ?int
    {
        if ($this->settings['order_warehouse_id'] !== null) {
            return (int) $this->settings['order_warehouse_id'];
        }

        return $this->stockWarehouses()[0] ?? null;
    }

    public function queryStringAuth(): bool
    {
        return (bool) $this->settings['query_string_auth'];
    }

    public function pushDelay(): int
    {
        return max(0, (int) $this->settings['push_delay_seconds']);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->settings;
    }
}
