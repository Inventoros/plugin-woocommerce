<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Support\Core;

/**
 * Applies WooCommerce's stock quantity to Inventoros when WooCommerce owns
 * stock (SyncPolicy).
 *
 * The difference between WooCommerce's quantity and Inventoros' quantity
 * in the connection's stock scope (StockScope) becomes one audited stock
 * adjustment (type "correction") through core's StockAdjustment::adjust()
 * or adjustVariant(), under a row lock, attributed to the connection's
 * user, and placed in a bin of the order warehouse when the product is
 * kept in bins. Stock is never written directly. Out-of-order deliveries
 * are dropped before this runs (Catalog compares the product's
 * date_modified with the newest one applied).
 */
final class InventoryPull
{
    public const ADJUSTMENT_TYPE = 'correction';

    public function __construct(
        private readonly StockScope $scope,
        private readonly SyncRecorder $recorder,
    ) {}

    /**
     * @return string applied, unchanged or skipped
     */
    public function apply(Connection $connection, Mapping $item, int $quantity, ?SyncRun $run): string
    {
        if (! $item->isMapped() || $item->meta('manage_stock') !== true) {
            return 'skipped';
        }

        $actor = Core::actor($connection);
        $reason = 'WooCommerce stock sync';
        $notes = "WooCommerce stock {$quantity} for {$item->external_label}";

        $outcome = DB::transaction(function () use ($connection, $item, $quantity, $actor, $reason, $notes) {
            if ($item->internal_type === 'variant') {
                $variant = Core::variants($connection->organization_id)->lockForUpdate()->find($item->internal_id);
                if (! $variant instanceof ProductVariant || KitStock::isKit($variant)) {
                    return 'skipped';
                }

                $delta = $quantity - (int) $variant->stock;
                if ($delta === 0) {
                    return 'unchanged';
                }

                StockAdjustment::adjustVariant($variant, $delta, self::ADJUSTMENT_TYPE, $reason, $notes, null, true, $actor);

                return 'applied';
            }

            $product = Core::products($connection->organization_id)->lockForUpdate()->find($item->internal_id);
            // A kit sold from its components keeps no stock of its own, so
            // WooCommerce's count for it is never written back (KitStock).
            if (! $product instanceof Product || KitStock::isKit($product)) {
                return 'skipped';
            }

            $delta = $quantity - $this->scope->productQuantity($connection, $product);
            if ($delta === 0) {
                return 'unchanged';
            }

            StockAdjustment::adjust($product, $delta, self::ADJUSTMENT_TYPE, $reason, $notes, null, true, $actor, $this->scope->binFor($connection, $product));

            return 'applied';
        });

        $item->synced_at = now();
        $item->save();

        if ($outcome === 'applied') {
            $this->recorder->log($connection, $run, 'info', "Set {$item->external_label} to {$quantity} from WooCommerce.", [
                'entity' => Catalog::ENTITY,
                'external_id' => $item->external_id,
                'internal_id' => $item->internal_id,
                'action' => 'pull_inventory',
            ]);
        }

        return $outcome;
    }
}
