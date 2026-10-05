<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Support;

use App\Models\Order\Order;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Throwable;

/**
 * The plugin's outbound webhook events, sent through core's webhooks
 * (signed, retried, delivery-logged) when the running Inventoros supports
 * plugin events (register_webhook_event, Inventoros#251).
 *
 *   woocommerce.order_imported  a WooCommerce order became an Inventoros order
 *   woocommerce.sync_failed     sync work gave up and is waiting in the error list
 */
final class Events
{
    public const ORDER_IMPORTED = 'woocommerce.order_imported';

    public const SYNC_FAILED = 'woocommerce.sync_failed';

    public static function supported(): bool
    {
        return function_exists('register_webhook_event') && function_exists('dispatch_webhook_event');
    }

    public static function register(): void
    {
        if (! self::supported()) {
            return;
        }

        register_webhook_event(self::ORDER_IMPORTED, 'A WooCommerce order was imported as an Inventoros order', 'WooCommerce');
        register_webhook_event(self::SYNC_FAILED, 'WooCommerce sync work failed and needs attention', 'WooCommerce');
    }

    public static function orderImported(Connection $connection, Order $order, string $woocommerceId, string $woocommerceNumber, string $status): void
    {
        self::send(self::ORDER_IMPORTED, [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'woocommerce_order_id' => $woocommerceId,
            'woocommerce_order_number' => $woocommerceNumber,
            'woocommerce_status' => $status,
            'store_url' => $connection->shop_domain,
            'connection_id' => $connection->id,
            'total' => $order->total,
            'currency' => $order->currency,
        ], $connection->organization_id);
    }

    public static function syncFailed(Connection $connection, DeadLetter $letter): void
    {
        self::send(self::SYNC_FAILED, [
            'connection_id' => $connection->id,
            'store_url' => $connection->shop_domain,
            'kind' => $letter->kind,
            'reference' => $letter->reference,
            'error' => $letter->error,
            'failed_item_id' => $letter->id,
        ], $connection->organization_id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function send(string $event, array $data, int $organizationId): void
    {
        if (! self::supported()) {
            return;
        }

        try {
            dispatch_webhook_event($event, $data, $organizationId);
        } catch (Throwable $error) {
            // Never let an outbound notification fail the sync itself.
            Log::warning('WooCommerce plugin could not send a webhook event', ['event' => $event, 'error' => $error->getMessage()]);
        }
    }
}
