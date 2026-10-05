<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\WooCommerce\Support\Core;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * order.created and order.updated through the inbox into core orders:
 * exactly once, in any delivery order, by WooCommerce status, with core
 * stock integrity (ledger rows, bins) and restock on cancel or refund.
 */
final class OrderWebhooksTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->configure(['stock_warehouses' => [$this->main->id]]);
        $this->mapCatalog();
    }

    private function orders()
    {
        return Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('source', 'woocommerce');
    }

    private function binQuantity(): int
    {
        return (int) ProductLocationStock::query()->where('product_id', $this->bolt->id)->where('location_id', $this->binA->id)->value('quantity');
    }

    /**
     * @return array<string, mixed>
     */
    private function withStatus(string $status, string $modified): array
    {
        $order = $this->payload('order_created');
        $order['status'] = $status;
        $order['date_modified_gmt'] = $modified;

        return $order;
    }

    public function test_a_processing_order_is_imported_through_core_with_ledger_rows_and_bins(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $order = $this->orders()->with('items')->sole();
        $this->assertSame('woocommerce:acme-outdoor.com:501', $order->external_reference);
        $this->assertSame('501', $order->external_id);
        $this->assertSame($this->main->id, $order->warehouse_id);
        $this->assertSame('Ada Lovelace', $order->customer_name);
        $this->assertSame('ada@example.com', $order->customer_email);
        $this->assertSame(OrderStatus::PENDING, $order->status);
        $this->assertCount(2, $order->items);
        $this->assertSame('15.00', number_format((float) $order->items->firstWhere('product_variant_id', $this->teeS->id)->unit_price, 2));
        $this->assertSame('1.50', (string) $order->items->firstWhere('product_variant_id', $this->teeS->id)->discount_amount);
        $this->assertSame('processing', $order->metadata['woocommerce']['status']);

        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(8, $this->binQuantity(), 'the sold units come out of the bin');
        $this->assertSame(4, $this->teeS->fresh()->stock);

        $ledger = StockAdjustment::query()->where('reference_type', Order::class)->where('reference_id', $order->id)->get();
        $this->assertCount(2, $ledger);
        $this->assertSame([-2, -1], $ledger->sortBy('id')->pluck('adjustment_quantity')->map(fn ($q) => (int) $q)->values()->all());
        $this->assertSame('order_fulfillment', $ledger->first()->type);
        $this->assertSame($this->admin->id, $ledger->first()->user_id);

        $this->assertSame(WebhookInboxEntry::PROCESSED, WebhookInboxEntry::query()->sole()->status);
        $this->assertSame($order->id, $this->mapping('order', '501')->internal_id);
    }

    public function test_a_redelivery_of_the_same_body_is_acknowledged_and_not_imported_again(): void
    {
        $headers = ['X-WC-Webhook-Delivery-ID' => 'same-delivery'];

        $this->webhook('order.created', $this->payload('order_created'), $headers)->assertOk();
        $this->webhook('order.created', $this->payload('order_created'), $headers)->assertOk()->assertJson(['message' => 'Already received.']);
        $this->webhook('order.created', $this->payload('order_created'))->assertOk()->assertJson(['message' => 'Already received.']);

        $this->assertSame(1, $this->orders()->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(1, WebhookInboxEntry::query()->count());
    }

    public function test_two_different_deliveries_sharing_a_delivery_id_are_both_kept(): void
    {
        // WooCommerce's delivery id is a hash of the webhook id and the second.
        $headers = ['X-WC-Webhook-Delivery-ID' => 'same-second'];

        $this->webhook('order.created', $this->payload('order_created'), $headers)->assertOk();
        $this->webhook('order.updated', $this->withStatus('completed', '2026-10-04T10:05:00'), $headers)->assertOk()->assertJson(['message' => 'Received.']);

        $this->assertSame(2, WebhookInboxEntry::query()->count());
        $this->assertSame(1, $this->orders()->count());
    }

    public function test_create_and_update_deliveries_of_one_order_import_it_exactly_once(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
        $this->webhook('order.updated', $this->withStatus('processing', '2026-10-04T10:05:00') + ['customer_note' => 'Leave at the door'])->assertOk();
        $this->webhook('order.updated', $this->withStatus('completed', '2026-10-04T10:20:00'))->assertOk();

        $this->assertSame(1, $this->orders()->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(3, WebhookInboxEntry::query()->where('status', WebhookInboxEntry::PROCESSED)->count());
        $this->assertSame('completed', $this->mapping('order', '501')->meta('status'));
    }

    public function test_an_update_that_arrives_before_the_create_imports_once_and_the_late_create_is_a_no_op(): void
    {
        $this->webhook('order.updated', $this->withStatus('processing', '2026-10-04T10:05:00'))->assertOk();
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $this->assertSame(1, $this->orders()->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(WebhookInboxEntry::IGNORED, WebhookInboxEntry::query()->where('topic', 'order.created')->sole()->status, 'the older create is stale');
    }

    public function test_a_pending_order_waits_and_is_imported_once_it_is_paid(): void
    {
        $this->webhook('order.created', $this->withStatus('pending', '2026-10-04T10:00:00'))->assertOk();

        $this->assertSame(0, $this->orders()->count());
        $this->assertSame(10, $this->bolt->fresh()->stock, 'nothing is taken from stock for an unpaid order');
        $this->assertSame(Mapping::IGNORED, $this->mapping('order', '501')->status);

        $this->webhook('order.updated', $this->withStatus('processing', '2026-10-04T10:03:00'))->assertOk();

        $this->assertSame(1, $this->orders()->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(Mapping::MAPPED, $this->mapping('order', '501')->status);
    }

    public function test_on_hold_is_imported_by_default_and_the_imported_statuses_are_configurable(): void
    {
        $this->configure(['import_statuses' => ['processing', 'completed']]);

        $this->webhook('order.created', $this->withStatus('on-hold', '2026-10-04T10:00:00'))->assertOk();
        $this->assertSame(0, $this->orders()->count());

        $this->configure(['import_statuses' => ['processing', 'on-hold', 'completed']]);
        $this->webhook('order.updated', $this->withStatus('on-hold', '2026-10-04T10:01:00'))->assertOk();
        $this->assertSame(1, $this->orders()->count());
    }

    public function test_a_cancellation_that_arrives_before_the_create_means_the_order_is_never_imported(): void
    {
        $this->webhook('order.updated', $this->payload('order_cancelled'))->assertOk();
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $this->assertSame(0, $this->orders()->count());
        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(5, $this->teeS->fresh()->stock);
        $this->assertSame(Mapping::IGNORED, $this->mapping('order', '501')->status);
    }

    public function test_a_cancellation_cancels_through_core_and_restocks_once(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
        $this->assertSame(8, $this->bolt->fresh()->stock);

        $this->webhook('order.updated', $this->payload('order_cancelled'))->assertOk();
        $this->webhook('order.updated', $this->payload('order_cancelled'), ['X-WC-Webhook-Delivery-ID' => 'another'])->assertOk();
        $this->webhook('order.updated', $this->withStatus('cancelled', '2026-10-04T10:31:00'))->assertOk();

        $order = $this->orders()->sole();
        $this->assertSame(OrderStatus::CANCELLED, $order->status);
        $this->assertSame(10, $this->bolt->fresh()->stock, 'restocked once');
        $this->assertSame(10, $this->binQuantity());
        $this->assertSame(5, $this->teeS->fresh()->stock);
        $this->assertSame($this->admin->id, StockAdjustment::query()->where('type', 'order_cancellation')->latest('id')->value('user_id'), 'restock booked to the connection user');
    }

    public function test_a_refund_cancels_and_restocks_the_imported_order(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
        $this->webhook('order.updated', $this->withStatus('refunded', '2026-10-04T11:00:00'))->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $this->orders()->sole()->status);
        $this->assertSame(10, $this->bolt->fresh()->stock);
    }

    public function test_an_older_update_after_the_cancellation_does_not_reopen_anything(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
        $this->webhook('order.updated', $this->payload('order_cancelled'))->assertOk();
        $this->webhook('order.updated', $this->withStatus('processing', '2026-10-04T10:10:00'))->assertOk();

        $this->assertSame(OrderStatus::CANCELLED, $this->orders()->sole()->status);
        $this->assertSame(10, $this->bolt->fresh()->stock);
    }

    public function test_the_cancel_actor_is_passed_or_signed_in_depending_on_the_core(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
        $this->webhook('order.updated', $this->payload('order_cancelled'))->assertOk();

        // Either way the queue has no signed-in user afterwards.
        $this->assertNull(auth()->user());
        $this->assertIsBool(Core::cancelTakesActor());
    }

    public function test_an_order_with_an_unmapped_sku_waits_in_the_error_list_and_imports_after_mapping(): void
    {
        $order = $this->payload('order_created');
        $order['id'] = 503;
        $order['number'] = '1003';
        $order['line_items'] = [[
            'id' => 604, 'name' => 'Washer', 'product_id' => 104, 'variation_id' => 0, 'quantity' => 10,
            'subtotal' => '5.00', 'total' => '5.00', 'sku' => 'WASH-1', 'price' => 0.5,
        ]];

        $this->webhook('order.created', $order)->assertOk();

        $this->assertSame(0, $this->orders()->count());
        $this->assertSame(WebhookInboxEntry::DEAD, WebhookInboxEntry::query()->sole()->status);
        $letter = DeadLetter::query()->sole();
        $this->assertStringContainsString('WASH-1', $letter->error);
        $this->assertStringContainsString('not mapped', $letter->error);

        $washer = $this->product('WASH-1', 'Washer', 30, $this->binA);
        $this->actingAs($this->admin)
            ->post(route('woocommerce.actions.mappings.link', $this->mapping('product', '104')), ['sku' => 'WASH-1'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post(route('woocommerce.actions.failed.retry', $letter))->assertRedirect();

        $this->assertSame(1, $this->orders()->count());
        $this->assertSame(20, $washer->fresh()->stock);
        $this->assertNotNull($letter->fresh()->resolved_at);
        $this->assertSame(WebhookInboxEntry::PROCESSED, WebhookInboxEntry::query()->sole()->status);
    }

    public function test_an_order_inventoros_cannot_fill_is_not_imported_and_stock_is_untouched(): void
    {
        $order = $this->payload('order_created');
        $order['line_items'][0]['quantity'] = 50;
        $order['line_items'][0]['subtotal'] = '200.00';
        $order['line_items'][0]['total'] = '200.00';

        $this->webhook('order.created', $order)->assertOk();

        $this->assertSame(0, $this->orders()->count());
        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(5, $this->teeS->fresh()->stock);
        $this->assertStringContainsString('not enough stock', DeadLetter::query()->sole()->error);
    }

    public function test_a_line_without_a_product_is_left_out_and_the_rest_imported(): void
    {
        $order = $this->payload('order_created');
        $order['line_items'][] = ['id' => 699, 'name' => 'Gift wrapping', 'product_id' => 0, 'variation_id' => 0, 'quantity' => 1, 'subtotal' => '2.00', 'total' => '2.00', 'sku' => '', 'price' => 2];

        $this->webhook('order.created', $order)->assertOk();

        $this->assertCount(2, $this->orders()->with('items')->sole()->items);
    }

    public function test_a_deleted_order_is_logged_and_the_inventoros_order_kept(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
        $this->webhook('order.deleted', ['id' => 501])->assertOk();

        $this->assertSame(OrderStatus::PENDING, $this->orders()->sole()->status);
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame(WebhookInboxEntry::IGNORED, WebhookInboxEntry::query()->where('topic', 'order.deleted')->sole()->status);
    }
}
