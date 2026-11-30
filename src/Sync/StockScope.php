<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Services\ProductLocationStockService;
use App\Services\StockReservationService;
use App\Services\WarehouseStockLevelService;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Support\Core;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;

/**
 * WooCommerce keeps one stock quantity per product or variation; this is
 * how an Inventoros record's stock becomes that one number, and where a
 * quantity WooCommerce reports lands in Inventoros.
 *
 *   variant                       the variant's stock (core keeps variant
 *                                 stock without a location breakdown)
 *   product, all warehouses       the product's total stock
 *   product, chosen warehouses    the product's bins in those warehouses
 *   product without any bins      its total stock, whatever is chosen
 *   kit (core 2.7+)               how many its components' free stock in
 *                                 the chosen warehouses can make (KitStock)
 *
 * Negative stock is reported as 0.
 */
final class StockScope
{
    public function __construct(
        private readonly WarehouseStockLevelService $warehouseLevels,
        private readonly ProductLocationStockService $bins,
    ) {}

    /**
     * The quantity WooCommerce should show, or null when the Inventoros
     * record no longer exists.
     */
    public function quantity(Connection $connection, string $internalType, int $internalId): ?int
    {
        if ($internalType === 'variant') {
            $variant = Core::variants($connection->organization_id)->find($internalId);

            if (! $variant instanceof ProductVariant) {
                return null;
            }

            return KitStock::isKit($variant) ? 0 : max(0, (int) $variant->stock);
        }

        $product = Core::products($connection->organization_id)->find($internalId);

        if (! $product instanceof Product) {
            return null;
        }

        return KitStock::isKit($product)
            ? KitStock::available($product, fn (Product $component) => $this->freeQuantity($connection, $component))
            : max(0, $this->productQuantity($connection, $product));
    }

    /**
     * The product's stock as WooCommerce sees it (may be negative).
     */
    public function productQuantity(Connection $connection, Product $product): int
    {
        $policy = SyncPolicy::for($connection);

        if ($policy->allStock() || $this->bins->totalAssigned($product) <= 0) {
            return (int) $product->stock;
        }

        $total = 0;

        foreach ($policy->stockWarehouses() as $warehouseId) {
            $total += $this->warehouseLevels->onHandInWarehouse((int) $product->id, $warehouseId);
        }

        return $total;
    }

    /**
     * A kit component's stock in scope, less what is reserved in the chosen
     * warehouses' bins (KitStock takes off reservations of the total).
     */
    private function freeQuantity(Connection $connection, Product $component): int
    {
        $free = $this->productQuantity($connection, $component);
        $held = app(StockReservationService::class)->reservedByLocation((int) $component->id);

        if ($held === []) {
            return $free;
        }

        $chosen = Core::locations($connection->organization_id)
            ->whereIn('warehouse_id', SyncPolicy::for($connection)->stockWarehouses())
            ->pluck('id')
            ->flip()
            ->all();

        return $free - array_sum(array_intersect_key($held, $chosen));
    }

    /**
     * The bin a pulled change to $product lands in: none when the
     * connection counts all stock or the product has no bins; otherwise a
     * bin in the order warehouse (the bin already holding the product,
     * else the warehouse's first active location).
     */
    public function binFor(Connection $connection, Product $product): ?int
    {
        $policy = SyncPolicy::for($connection);
        $warehouseId = $policy->orderWarehouseId();

        if ($policy->allStock() || $warehouseId === null || $this->bins->totalAssigned($product) <= 0) {
            return null;
        }

        $holding = DB::table('product_location_stocks')
            ->join('product_locations', 'product_locations.id', '=', 'product_location_stocks.location_id')
            ->where('product_location_stocks.product_id', $product->id)
            ->where('product_locations.warehouse_id', $warehouseId)
            ->whereNull('product_locations.deleted_at')
            ->orderByDesc('product_location_stocks.quantity')
            ->value('product_location_stocks.location_id');

        if ($holding !== null) {
            return (int) $holding;
        }

        $first = Core::locations($connection->organization_id)
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        if ($first === null) {
            throw new PermanentError('The warehouse imported stock goes to has no locations to put stock in. Add a location to it, then retry.');
        }

        return (int) $first;
    }
}
