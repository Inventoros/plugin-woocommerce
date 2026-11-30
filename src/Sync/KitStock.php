<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\ProductVariant;
use App\Services\Inventory\KitSaleService;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Support\Core;

/**
 * Kit products on cores that sell them from their components (Inventoros
 * 2.7+; not to be confused with the integration kit in src/Kit).
 *
 * There a kit holds no stock of its own: selling one takes its components,
 * so WooCommerce is told how many kits the components can make, and a kit is
 * pushed again whenever one of its components moves or its component list
 * changes. Older cores sell a kit from its own stock, so it is pushed like
 * any other product.
 */
final class KitStock
{
    public static function supported(): bool
    {
        return class_exists(KitSaleService::class) && method_exists(KitSaleService::class, 'available');
    }

    /**
     * Whether $target is a kit, or a variant of one (core never sells a
     * kit by variant).
     */
    public static function isKit(Product|ProductVariant $target): bool
    {
        if (! self::supported()) {
            return false;
        }

        $product = $target instanceof ProductVariant ? $target->product()->withoutGlobalScopes()->first() : $target;

        return $product?->type === 'kit';
    }

    /**
     * Whole kits the components can make now: the number core sells
     * against (on hand less reservations; 0 for a kit core cannot sell),
     * and no more than $free(component), the component's free stock in the
     * connection's stock scope, allows.
     *
     * @param  callable(Product): int  $free
     */
    public static function available(Product $kit, callable $free): int
    {
        $service = app(KitSaleService::class);
        $kits = max(0, $service->available($kit));

        if ($kits === 0) {
            return 0;
        }

        foreach ($service->components($kit) as $row) {
            $kits = min($kits, intdiv(max(0, $free($row->componentProduct)), (int) round((float) $row->quantity)));
        }

        return $kits;
    }

    /**
     * Ids of this organization's kits that have this product as a
     * component, in ascending order.
     *
     * @return list<int>
     */
    public static function kitsUsing(int $organizationId, int $productId): array
    {
        if (! self::supported()) {
            return [];
        }

        return ProductComponent::query()
            ->where('component_product_id', $productId)
            ->whereIn('parent_product_id', Core::products($organizationId)->where('type', 'kit')->select('products.id'))
            ->orderBy('parent_product_id')
            ->pluck('parent_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * What to remember of a quantity sent for a mapped item: the count sent
     * for a kit or a variant of one, null for anything else.
     */
    public static function remembered(Connection $connection, string $internalType, int $internalId, int $quantity): ?int
    {
        $target = $internalType === 'variant'
            ? Core::variants($connection->organization_id)->find($internalId)
            : Core::products($connection->organization_id)->find($internalId);

        return $target !== null && self::isKit($target) ? $quantity : null;
    }

    /**
     * Queue a push for every mapped kit, or variant of one, whose count
     * differs from the last one sent, and for everything sent as a kit that
     * no longer is one. The scheduled sync calls this for changes no hook
     * reports (a component deleted or no longer sellable, a product turned
     * into a kit or back, an upgrade to a core that sells kits from
     * components).
     *
     * Unchanged kits are not sent again: that would undo what WooCommerce has
     * sold but Inventoros has not imported yet.
     */
    public static function queueChanged(Connection $connection): void
    {
        if (! self::supported()) {
            return;
        }

        foreach (['=', '!='] as $operator) {
            $products = Core::products($connection->organization_id)->where('type', $operator, 'kit')->select('products.id');
            $variants = Core::variants($connection->organization_id)->whereIn('product_id', clone $products)->select('product_variants.id');

            $mappings = Mapping::query()
                ->where('connection_id', $connection->id)
                ->where('entity', Catalog::ENTITY)
                ->where('status', Mapping::MAPPED)
                ->when($operator === '!=', fn ($query) => $query->whereNotNull('meta->sent_quantity'))
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('internal_type', 'product')->whereIn('internal_id', $products))
                    ->orWhere(fn ($query) => $query->where('internal_type', 'variant')->whereIn('internal_id', $variants)))
                ->orderBy('id')
                ->get();

            foreach ($mappings as $mapping) {
                $type = (string) $mapping->internal_type;
                $id = (int) $mapping->internal_id;

                if ($mapping->meta('manage_stock') === true
                    && ($operator === '!=' || app(StockScope::class)->quantity($connection, $type, $id) !== $mapping->meta('sent_quantity'))) {
                    app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject($type, $id));
                }
            }
        }
    }
}
