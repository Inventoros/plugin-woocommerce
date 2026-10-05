<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Services\ProductLocationStockService;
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

            return $variant instanceof ProductVariant ? max(0, (int) $variant->stock) : null;
        }

        $product = Core::products($connection->organization_id)->find($internalId);

        return $product instanceof Product ? max(0, $this->productQuantity($connection, $product)) : null;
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
