<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Jobs\PushItem;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncLog;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * Inventoros stock changes reach WooCommerce as coalesced, queued, batched,
 * absolute quantities, respecting "Manage stock" and the connection's
 * warehouse scope, without ever blocking the change itself.
 */
final class InventoryPushTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
        $this->woocommerce->pushes = [];
        $this->woocommerce->calls = [];
    }

    public function test_many_changes_to_one_item_coalesce_into_one_queued_push_of_the_final_quantity(): void
    {
        Queue::fake();

        foreach ([-1, -2, 3, -4, -1] as $delta) {
            StockAdjustment::adjust($this->bolt->fresh(), $delta, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);
        }

        $this->assertSame(5, $this->bolt->fresh()->stock);
        $row = OutboxEntry::query()->sole();
        $this->assertSame('p'.$this->bolt->id, $row->subject);
        $this->assertSame(4, $row->coalesced, 'five changes, one row');
        Queue::assertPushed(PushInventory::class, 1);
        $this->assertSame(0, $this->woocommerce->callsTo('setStock'), 'nothing is sent inside the request');

        (new PushInventory($this->store->id))->handle();

        $this->assertSame(1, $this->woocommerce->callsTo('setStock'));
        $this->assertSame([['id' => '101', 'parent_id' => null, 'stock_quantity' => 5]], $this->woocommerce->pushes[0]);
        $this->assertSame(0, OutboxEntry::query()->count());
        $this->assertSame(SyncRun::SUCCEEDED, SyncRun::query()->where('type', 'push')->sole()->status);
        $this->assertSame(5, $this->mapping('product', '101')->meta('stock_quantity'));
    }

    public function test_simple_products_and_variations_go_out_in_one_push_with_their_parents(): void
    {
        Queue::fake();

        StockAdjustment::adjust($this->bolt->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);
        StockAdjustment::adjustVariant($this->teeS->fresh(), 2, 'manual', 'test', null, null, true, $this->admin);
        StockAdjustment::adjustVariant($this->teeM->fresh(), -1, 'manual', 'test', null, null, true, $this->admin);

        (new PushInventory($this->store->id))->handle();

        $this->assertSame(1, $this->woocommerce->callsTo('setStock'), 'one batch for everything that changed');
        $this->assertEqualsCanonicalizing([
            ['id' => '101', 'parent_id' => null, 'stock_quantity' => 9],
            ['id' => '201', 'parent_id' => '102', 'stock_quantity' => 7],
            ['id' => '202', 'parent_id' => '102', 'stock_quantity' => 3],
        ], $this->woocommerce->pushes[0]);
    }

    public function test_the_quantity_is_the_stock_in_the_chosen_warehouses(): void
    {
        $this->configure(['stock_warehouses' => [$this->main->id]]);

        StockAdjustment::adjust($this->bolt->fresh(), 6, 'manual', 'test', null, null, true, $this->admin, $this->annexBin->id);

        $this->assertSame(16, $this->bolt->fresh()->stock);
        $this->assertSame(['101' => 10], $this->woocommerce->pushedQuantities(), 'the annex is not part of this store\'s stock');

        $this->configure(['stock_warehouses' => []]);
        StockAdjustment::adjust($this->bolt->fresh(), 1, 'manual', 'test', null, null, true, $this->admin, $this->annexBin->id);

        $this->assertSame(['101' => 17], $this->woocommerce->pushedQuantities(), 'all warehouses');
    }

    public function test_items_without_manage_stock_are_never_given_a_quantity(): void
    {
        $mapping = $this->mapping('product', '101');
        $mapping->meta = array_merge($mapping->meta, ['manage_stock' => false]);
        $mapping->save();

        StockAdjustment::adjust($this->bolt->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));
        $this->assertSame(0, OutboxEntry::query()->count(), 'nothing left waiting');
        $this->assertTrue(SyncLog::query()->where('action', 'skip_push')->where('message', 'like', '%Manage stock%')->exists());
    }

    public function test_a_variation_that_leaves_stock_to_its_parent_is_skipped_with_the_reason(): void
    {
        $mapping = $this->mapping('product', '201');
        $mapping->meta = array_merge($mapping->meta, ['manage_stock' => 'parent']);
        $mapping->save();

        StockAdjustment::adjustVariant($this->teeS->fresh(), 1, 'manual', 'test', null, null, true, $this->admin);

        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));
        $this->assertTrue(SyncLog::query()->where('action', 'skip_push')->where('message', 'like', '%parent product%')->exists());
    }

    public function test_unmapped_items_and_suggestions_are_never_pushed(): void
    {
        $washer = $this->product('WASH-1', 'Washer', 3, $this->binA);
        StockAdjustment::adjust($washer, 1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));
        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_nothing_is_pushed_when_woocommerce_owns_stock(): void
    {
        $this->configure(['stock_source' => 'woocommerce']);

        StockAdjustment::adjust($this->bolt->fresh(), 1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));
    }

    public function test_negative_stock_is_pushed_as_zero(): void
    {
        StockAdjustment::adjust($this->bolt->fresh(), -14, 'manual', 'test', null, null, true, $this->admin);

        $this->assertSame(['101' => 0], $this->woocommerce->pushedQuantities());
    }

    public function test_an_item_refused_in_a_batch_fails_alone_and_can_be_retried(): void
    {
        $this->woocommerce->refuse['201'] = 'Invalid ID.';
        $outbox = app(Outbox::class);
        $outbox->put($this->store, InventoryPush::KIND, InventoryPush::subject('product', $this->bolt->id));
        $outbox->put($this->store, InventoryPush::KIND, InventoryPush::subject('variant', $this->teeS->id));

        (new PushInventory($this->store->id))->handle();

        $this->assertSame(1, $this->woocommerce->callsTo('setStock'), 'one batch');
        $run = SyncRun::query()->where('type', 'push')->sole();
        $this->assertSame(SyncRun::PARTIAL, $run->status, 'the bolt went through, the T-shirt did not');
        $this->assertSame(1, $run->updated);
        $this->assertSame(1, $run->failed);
        $this->assertSame(10, $this->mapping('product', '101')->meta('stock_quantity'));
        $this->assertSame(0, OutboxEntry::query()->count());

        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_inventory', $letter->kind);
        $this->assertStringContainsString('Invalid ID.', $letter->error);
        $this->assertSame(['job' => PushItem::class, 'args' => [$this->store->id, 'v'.$this->teeS->id, 'T-shirt / S', 'inventory']], $letter->payload);

        // Fixed in WooCommerce: the retry pushes the CURRENT quantity of just that item.
        unset($this->woocommerce->refuse['201']);
        $this->woocommerce->pushes = [];

        $this->actingAs($this->admin)->post(route('woocommerce.actions.failed.retry', $letter))->assertRedirect();

        $this->assertSame([[['id' => '201', 'parent_id' => '102', 'stock_quantity' => 5]]], $this->woocommerce->pushes);
        $this->assertNotNull($letter->fresh()->resolved_at);
        $this->assertSame(1, DeadLetter::query()->count(), 'no new failure');
    }

    public function test_an_item_still_refused_on_retry_goes_back_to_the_failed_list(): void
    {
        $this->woocommerce->refuse['101'] = 'Invalid ID.';

        StockAdjustment::adjust($this->bolt->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);
        $first = DeadLetter::query()->sole();

        $this->actingAs($this->admin)->post(route('woocommerce.actions.failed.retry', $first))->assertRedirect();

        $this->assertNotNull($first->fresh()->resolved_at);
        $this->assertSame(1, DeadLetter::query()->whereNull('resolved_at')->count());
    }

    public function test_a_store_outage_never_fails_the_inventoros_change_and_nothing_is_lost(): void
    {
        $this->woocommerce->failNext('setStock', ...array_fill(0, 5, new TransientError('The store had a server error (HTTP 503).')));

        $adjustment = StockAdjustment::adjust($this->bolt->fresh(), -3, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);

        $this->assertNotNull($adjustment->id);
        $this->assertSame(7, $this->bolt->fresh()->stock);
        $this->assertSame(5, $this->woocommerce->callsTo('setStock'), 'retried, then given up');
        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_inventory', $letter->kind);
        $this->assertSame(1, OutboxEntry::query()->count(), 'the item still waits in the outbox');

        // The store is back: retrying from the error list pushes the current quantity.
        $this->store->refresh()->forceFill(['paused_until' => null])->save();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.failed.retry', $letter))->assertRedirect();

        $this->assertSame(['101' => 7], $this->woocommerce->pushedQuantities());
        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_a_row_changed_after_it_was_read_is_kept_for_the_next_push(): void
    {
        $outbox = app(Outbox::class);
        $read = $outbox->put($this->store, InventoryPush::KIND, 'p'.$this->bolt->id);
        $outbox->put($this->store, InventoryPush::KIND, 'p'.$this->bolt->id);

        $this->assertFalse($outbox->done($read), 'changed since it was read');
        $this->assertSame(1, OutboxEntry::query()->count());

        $this->assertTrue($outbox->done(OutboxEntry::query()->sole()));
    }

    public function test_changing_the_stock_warehouses_pushes_every_mapped_item_again(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.update', $this->store), [
            'name' => 'Acme Outdoor',
            'stock_source' => 'inventoros',
            'product_source' => 'woocommerce',
            'import_orders' => true,
            'stock_warehouses' => [$this->annex->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['101' => 0, '201' => 5, '202' => 4], $this->woocommerce->pushedQuantities());
    }
}
