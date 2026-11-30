<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Support;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Jobs\PushProducts;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;
use Inventoros\Plugins\WooCommerce\Sync\Catalog;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Sync\KitStock;
use Inventoros\Plugins\WooCommerce\Sync\ProductPush;
use Throwable;

/**
 * Core hook listeners. They run inside Inventoros requests (after the
 * change committed), so they only record that something needs pushing
 * and queue a delayed push: no call to WooCommerce ever happens here, and a
 * failure here is logged, never thrown into the core request.
 */
final class Listeners
{
    /** @var array<int, Collection<int, Connection>> connected stores per organization, per request */
    private static array $connections = [];

    /**
     * stock_changed($product, $variant, $change): queue a stock push for
     * every connection that owns stock in Inventoros and maps this item,
     * and for every mapped kit that has this product as a component (how
     * many kits can be made may have changed; see KitStock).
     *
     * @param  array<string, mixed>  $change
     */
    public static function stockChanged(mixed $product, mixed $variant = null, mixed $change = []): void
    {
        if (! $product instanceof Product) {
            return;
        }

        self::guard(function () use ($product, $variant) {
            $connections = self::connected((int) $product->organization_id);

            if ($connections->isEmpty()) {
                return;
            }

            $subjects = $variant instanceof ProductVariant ? [['variant', (int) $variant->id]] : [['product', (int) $product->id]];

            if (! $variant instanceof ProductVariant) {
                foreach (KitStock::kitsUsing((int) $product->organization_id, (int) $product->id) as $kitId) {
                    $subjects[] = ['product', $kitId];
                }
            }

            self::queue($connections, $subjects);
        });
    }

    /**
     * eloquent.saved / eloquent.deleted on a core ProductComponent: queue
     * the kit whose component list changed, after the surrounding
     * transaction commits (core fires no hook for it).
     */
    public static function componentChanged(mixed $component): void
    {
        if (! $component instanceof ProductComponent || ! KitStock::supported()) {
            return;
        }

        DB::afterCommit(static function () use ($component): void {
            self::guard(function () use ($component) {
                $kit = Product::withoutGlobalScopes()->find($component->parent_product_id);

                if ($kit instanceof Product && KitStock::isKit($kit)) {
                    self::queue(self::connected((int) $kit->organization_id), [['product', (int) $kit->id]]);
                }
            });
        });
    }

    /**
     * product_updated / variant_updated: queue a title and price push when
     * Inventoros owns products.
     */
    public static function catalogChanged(mixed $record): void
    {
        if ($record instanceof ProductVariant) {
            [$type, $id, $org] = ['variant', (int) $record->id, (int) $record->organization_id];
        } elseif ($record instanceof Product) {
            [$type, $id, $org] = ['product', (int) $record->id, (int) $record->organization_id];
        } else {
            return;
        }

        self::guard(function () use ($type, $id, $org) {
            foreach (self::connected($org) as $connection) {
                $policy = SyncPolicy::for($connection);

                if (! $policy->pushesProducts()) {
                    continue;
                }

                $mapped = $type === 'variant'
                    ? self::isMapped($connection, 'variant', $id)
                    : self::isMapped($connection, 'product', $id) || Mapping::query()
                        ->where('connection_id', $connection->id)
                        ->where('entity', Catalog::ENTITY)
                        ->where('status', Mapping::MAPPED)
                        ->where('internal_type', 'variant')
                        ->whereIn('internal_id', Core::variants($org)->where('product_id', $id)->select('id'))
                        ->exists();

                if (! $mapped) {
                    continue;
                }

                app(Outbox::class)->put($connection, ProductPush::KIND, InventoryPush::subject($type, $id), [], $policy->pushDelay());
                PushProducts::dispatch($connection->id)->delay(now()->addSeconds($policy->pushDelay()));
            }
        });
    }

    /**
     * Forget the per-request connection cache (tests, long-running workers).
     */
    public static function flush(): void
    {
        self::$connections = [];
    }

    /**
     * Queue a stock push of the items each connection maps.
     *
     * @param  Collection<int, Connection>  $connections
     * @param  array<int, array{0: string, 1: int}>  $subjects  [internal type, internal id]
     */
    private static function queue(Collection $connections, array $subjects): void
    {
        foreach ($connections as $connection) {
            $policy = SyncPolicy::for($connection);

            if (! $policy->pushesStock()) {
                continue;
            }

            $queued = false;

            foreach ($subjects as [$type, $id]) {
                if (! self::isMapped($connection, $type, $id)) {
                    continue;
                }

                app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject($type, $id), [], $policy->pushDelay());
                $queued = true;
            }

            if ($queued) {
                PushInventory::dispatch($connection->id)->delay(now()->addSeconds($policy->pushDelay()));
            }
        }
    }

    /**
     * @return Collection<int, Connection>
     */
    private static function connected(int $organizationId): Collection
    {
        if (app()->runningInConsole() || ! isset(self::$connections[$organizationId])) {
            // Workers and commands live long: always read fresh there.
            self::$connections[$organizationId] = Connection::query()
                ->forOrganization($organizationId)
                ->where('status', Connection::CONNECTED)
                ->get();
        }

        return self::$connections[$organizationId];
    }

    private static function isMapped(Connection $connection, string $type, int $id): bool
    {
        return Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', Catalog::ENTITY)
            ->where('status', Mapping::MAPPED)
            ->where('internal_type', $type)
            ->where('internal_id', $id)
            ->exists();
    }

    private static function guard(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $error) {
            Log::warning('WooCommerce plugin could not queue a push', ['error' => $error->getMessage()]);
        }
    }
}
