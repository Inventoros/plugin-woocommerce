<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderItemException;
use App\Exceptions\InvalidStateException;
use App\Services\OrderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Support\Core;
use Inventoros\Plugins\WooCommerce\Support\Events;
use Inventoros\Plugins\WooCommerce\WooCommerce\StoreUrl;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;

/**
 * Imports WooCommerce orders as Inventoros orders, exactly once.
 *
 * Statuses:
 *   processing, on-hold, completed (configurable, see SyncPolicy)
 *       create the Inventoros order through core's OrderService, which
 *       locks stock, writes a ledger row per line, draws the units out of
 *       their bins and fires order_created. Source "woocommerce",
 *       external_id the WooCommerce id, external_reference
 *       "woocommerce:{store}:{id}".
 *   cancelled, refunded, failed
 *       cancel an imported order through OrderService::cancel(), which
 *       restocks it (once). Before import, the order is remembered as
 *       ignored and is not imported.
 *   pending (awaiting payment) and anything else
 *       wait: nothing is created until a later update brings an imported
 *       status.
 * An order skipped for its status (waiting, or cancelled) is imported
 * after all when a newer update brings an imported status (an unpaid order
 * that gets paid, a cancelled order re-opened).
 *
 * The order mapping row is locked while the order is created, and core's
 * unique external_reference backs it up, so concurrent or repeated
 * deliveries create one order. Every delivery is compared with the newest
 * update already applied (date_modified): older ones are ignored.
 *
 * Lines whose WooCommerce product is not mapped stop the import with an
 * error naming the SKU; it is retried from the failed list once mapped.
 */
final class OrderImporter
{
    public const ENTITY = 'order';

    /** Ignored for its status, so a newer update may still import it. */
    private const REVIVABLE = ['status', 'cancelled'];

    public function __construct(
        private readonly MappingStore $mappings,
        private readonly SyncRecorder $recorder,
        private readonly OrderService $orders,
    ) {}

    public static function reference(Connection $connection, string $orderId): string
    {
        return 'woocommerce:'.StoreUrl::label((string) $connection->shop_domain).':'.$orderId;
    }

    /**
     * @param  array<string, mixed>  $order  Normalizer::order() shape
     * @return string created, cancelled, unchanged, stale or skipped
     */
    public function import(Connection $connection, array $order, ?SyncRun $run = null): string
    {
        $id = (string) ($order['id'] ?? '');
        if ($id === '') {
            return 'skipped';
        }

        $policy = SyncPolicy::for($connection);
        $updatedAt = $this->time($order['updated_at'] ?? null);
        $label = ($order['name'] ?? '') !== '' ? $order['name'] : "#{$id}";
        $status = (string) ($order['status'] ?? '');

        $existing = $this->mappings->find($connection, self::ENTITY, $id);
        if ($existing !== null && $this->mappings->isStale($existing, $updatedAt)) {
            $this->log($connection, $run, 'info', "Ignored an older update of order {$label}.", $id, $existing->internal_id, 'stale');

            return 'stale';
        }

        if ($existing !== null && $existing->internal_id !== null) {
            return $this->update($connection, $existing, $order, $updatedAt, $label, $policy, $run);
        }

        if ($existing !== null && $existing->status === Mapping::IGNORED) {
            $revivable = in_array($existing->meta('ignored_reason'), self::REVIVABLE, true) && $policy->imports($status);

            if (! $revivable) {
                $this->mappings->touch($existing, $updatedAt);

                return 'skipped';
            }
        }

        if (! $policy->importsOrders()) {
            return 'skipped';
        }

        if ($policy->cancels($status)) {
            return $this->ignore($connection, $id, $label, $updatedAt, 'cancelled', "{$status} before it was imported", $run);
        }

        if (! $policy->imports($status)) {
            return $this->ignore($connection, $id, $label, $updatedAt, 'status', "its WooCommerce status is \"{$status}\"; it is imported once it moves to ".implode(', ', (array) $policy->all()['import_statuses']), $run);
        }

        $since = $policy->ordersSince();
        $createdAt = $this->time($order['created_at'] ?? null);
        if ($since !== null && $createdAt !== null && $createdAt->lt(Carbon::parse($since)->startOfDay())) {
            return $this->ignore($connection, $id, $label, $updatedAt, 'since', "placed before {$since}", $run);
        }

        return $this->create($connection, $id, $order, $updatedAt, $label, $policy, $run);
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function create(Connection $connection, string $id, array $order, ?Carbon $updatedAt, string $label, SyncPolicy $policy, ?SyncRun $run): string
    {
        $actor = Core::actor($connection);
        [$items, $skippedLines] = $this->items($connection, $order, $label);

        if ($items === []) {
            return $this->ignore($connection, $id, $label, $updatedAt, 'no_lines', 'no line items that ship from stock', $run);
        }

        $reference = self::reference($connection, $id);
        $mapping = $this->mappings->remember($connection, self::ENTITY, $id, ['external_label' => $label]);

        try {
            $created = DB::transaction(function () use ($connection, $mapping, $reference, $order, $items, $actor, $label, $policy) {
                // Serialize concurrent imports of the same order on its mapping row.
                $locked = Mapping::query()->whereKey($mapping->id)->lockForUpdate()->first();

                if ($locked->internal_id !== null) {
                    return null;
                }

                $duplicate = Core::orders($connection->organization_id)->where('external_reference', $reference)->first();
                if ($duplicate !== null) {
                    $this->mappings->link($locked, 'order', (int) $duplicate->id);

                    return null;
                }

                $created = $this->orders->create($this->orderData($connection, $order, $items, $reference, $label, $policy), $actor, 'woocommerce');
                $this->mappings->link($locked, 'order', (int) $created->id);

                return $created;
            });
        } catch (InsufficientStockException $error) {
            throw new PermanentError("Order {$label}: not enough stock in Inventoros ({$error->getMessage()}). Adjust the stock, then retry.");
        } catch (InvalidOrderItemException|BusinessRuleException|InvalidStateException $error) {
            throw new PermanentError("Order {$label}: {$error->getMessage()}");
        } catch (ValidationException $error) {
            throw new PermanentError("Order {$label}: ".implode(' ', $error->validator->errors()->all()));
        }

        $mapping = $mapping->refresh();
        $mapping->meta = array_merge($mapping->meta ?? [], ['status' => $order['status'] ?? null, 'ignored_reason' => null]);
        $this->mappings->touch($mapping, $updatedAt);

        if ($created === null) {
            $this->log($connection, $run, 'info', "Order {$label} was already imported.", $id, $mapping->internal_id, 'duplicate');

            return 'unchanged';
        }

        foreach ($skippedLines as $line) {
            $this->log($connection, $run, 'warning', "Order {$label}: left out \"{$line['title']}\" (no WooCommerce product, so nothing to take from stock).", $id, $created->id, 'skip_line');
        }

        $this->log($connection, $run, 'info', "Imported order {$label} ({$order['status']}) as {$created->order_number}.", $id, (int) $created->id, 'import_order');

        Events::orderImported($connection, $created, $id, (string) ($order['number'] ?? $id), (string) ($order['status'] ?? ''));

        return 'created';
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function update(Connection $connection, Mapping $mapping, array $order, ?Carbon $updatedAt, string $label, SyncPolicy $policy, ?SyncRun $run): string
    {
        $core = Core::orders($connection->organization_id)->find($mapping->internal_id);

        if ($core === null) {
            // The Inventoros order was deleted: never re-create it.
            $this->mappings->touch($mapping, $updatedAt);

            return 'skipped';
        }

        $status = (string) ($order['status'] ?? '');
        $previous = $mapping->meta('status');
        $outcome = 'unchanged';

        if ($policy->cancels($status) && $core->status !== OrderStatus::CANCELLED) {
            try {
                Core::cancelOrder($this->orders, $core, Core::actor($connection));
                $outcome = 'cancelled';
                $this->log($connection, $run, 'info', "Cancelled order {$core->order_number} (WooCommerce {$label} is {$status}) and restocked it.", (string) $order['id'], (int) $core->id, 'cancel_order');
            } catch (InvalidStateException $error) {
                $this->log($connection, $run, 'warning', "WooCommerce order {$label} is {$status}, but Inventoros order {$core->order_number} cannot be cancelled: {$error->getMessage()}", (string) $order['id'], (int) $core->id, 'cancel_order');
            }
        } elseif ($previous !== null && $previous !== $status && $status !== '') {
            $this->log($connection, $run, 'info', "WooCommerce order {$label} is now {$status} (Inventoros order {$core->order_number}).", (string) $order['id'], (int) $core->id, 'status');
        }

        $mapping->meta = array_merge($mapping->meta ?? [], ['status' => $status]);
        $this->mappings->touch($mapping, $updatedAt);

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function items(Connection $connection, array $order, string $label): array
    {
        $items = [];
        $skipped = [];

        foreach ($order['line_items'] ?? [] as $line) {
            if ($line['quantity'] <= 0) {
                continue;
            }

            if ($line['item_id'] === null) {
                $skipped[] = $line;

                continue;
            }

            $mapping = $this->mappings->find($connection, Catalog::ENTITY, $line['item_id']);

            if ($mapping === null || ! $mapping->isMapped()) {
                $sku = $line['sku'] ?? 'no SKU';

                throw new PermanentError("Order {$label}: \"{$line['title']}\" ({$sku}, WooCommerce item {$line['item_id']}) is not mapped to an Inventoros product. Map it on the Mappings page, then retry.");
            }

            if ($mapping->internal_type === 'variant') {
                $variant = Core::variants($connection->organization_id)->find($mapping->internal_id);
                if ($variant === null) {
                    throw new PermanentError("Order {$label}: the Inventoros variant mapped to {$line['title']} no longer exists. Map it again, then retry.");
                }
                $item = ['product_id' => (int) $variant->product_id, 'product_variant_id' => (int) $variant->id];
            } else {
                $item = ['product_id' => (int) $mapping->internal_id];
            }

            $item['quantity'] = (int) $line['quantity'];
            $item['unit_price'] = $line['price'];

            if ((float) $line['discount'] > 0) {
                $item['discount_type'] = 'fixed';
                $item['discount_value'] = $line['discount'];
            }

            $items[] = $item;
        }

        return [$items, $skipped];
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function orderData(Connection $connection, array $order, array $items, string $reference, string $label, SyncPolicy $policy): array
    {
        $created = $this->time($order['created_at'] ?? null) ?? now();

        return array_filter([
            'items' => $items,
            'customer_name' => $order['customer_name'] ?? $order['email'] ?? 'WooCommerce customer',
            'customer_email' => $order['email'] ?? null,
            'customer_address' => $order['address'] ?? null,
            'status' => OrderStatus::PENDING->value,
            'order_date' => $created->toDateString(),
            'warehouse_id' => $policy->orderWarehouseId(),
            'currency' => ($order['currency'] ?? '') !== '' ? $order['currency'] : null,
            'tax' => $order['tax'],
            'shipping' => $order['shipping'],
            'notes' => "Imported from WooCommerce order {$label}.",
            'external_id' => (string) $order['id'],
            'external_reference' => $reference,
            'metadata' => [
                'woocommerce' => [
                    'connection_id' => $connection->id,
                    'store_url' => $connection->shop_domain,
                    'order_id' => (string) $order['id'],
                    'number' => $order['number'] ?? null,
                    'status' => $order['status'] ?? null,
                    'payment_method' => $order['payment_method'] ?? null,
                    'total' => $order['total'] ?? null,
                    'total_discounts' => $order['discount'] ?? null,
                    'note' => $order['note'] ?? null,
                ],
            ],
        ], fn ($value) => $value !== null);
    }

    private function ignore(Connection $connection, string $id, string $label, ?Carbon $updatedAt, string $reason, string $why, ?SyncRun $run): string
    {
        $mapping = $this->mappings->remember($connection, self::ENTITY, $id, ['external_label' => $label, 'status' => Mapping::IGNORED]);
        if ($mapping->status !== Mapping::IGNORED && $mapping->internal_id === null) {
            $this->mappings->mark($mapping, Mapping::IGNORED);
        }
        $mapping->meta = array_merge($mapping->meta ?? [], ['ignored_reason' => $reason]);
        $this->mappings->touch($mapping, $updatedAt);

        $this->log($connection, $run, 'info', "Did not import order {$label}: {$why}.", $id, null, 'skip_order');

        return 'skipped';
    }

    private function log(Connection $connection, ?SyncRun $run, string $level, string $message, string $externalId, ?int $internalId, string $action): void
    {
        $this->recorder->log($connection, $run, $level, $message, [
            'entity' => self::ENTITY,
            'external_id' => $externalId,
            'internal_id' => $internalId,
            'action' => $action,
        ]);
    }

    private function time(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
