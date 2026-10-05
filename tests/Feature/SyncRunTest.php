<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Order\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\WooCommerce\Jobs\ImportOrder;
use Inventoros\Plugins\WooCommerce\Jobs\ImportProduct;
use Inventoros\Plugins\WooCommerce\Jobs\ProcessWebhook;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Cursor;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * Initial, manual and incremental syncs (the polling fallback under
 * webhooks): history per resource, modified_after cursors, page
 * continuation, and partial failures that leave the rest of the run intact.
 */
final class SyncRunTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function wooOrders()
    {
        return Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('source', 'woocommerce');
    }

    public function test_the_initial_sync_records_one_run_per_resource_in_order(): void
    {
        $this->actingAs($this->admin)
            ->post(route('woocommerce.actions.connections.sync', $this->store), ['resource' => 'all', 'mode' => 'initial'])
            ->assertRedirect();

        $runs = SyncRun::query()->where('type', 'initial')->orderBy('id')->get();
        $this->assertSame(['products', 'inventory', 'orders'], $runs->pluck('resource')->all());
        $this->assertSame($this->admin->id, $runs->first()->user_id);
        $this->assertSame('user', $runs->first()->trigger);
        $this->assertSame(SyncRun::SUCCEEDED, $runs->firstWhere('resource', 'products')->status);
    }

    public function test_an_order_sync_with_one_bad_order_is_partial_and_the_bad_one_can_be_retried(): void
    {
        $this->mapCatalog();

        RunSync::dispatch($this->store->id, ['orders'], 'initial', 'user', $this->admin->id);

        $run = SyncRun::query()->where('resource', 'orders')->sole();
        $this->assertSame(SyncRun::PARTIAL, $run->status);
        $this->assertSame(4, $run->processed);
        $this->assertSame(2, $run->created, '#1001 and #1002');
        $this->assertSame(1, $run->skipped, '#1004 waits for payment');
        $this->assertSame(1, $run->failed, '#1003 has an unmapped washer');
        $this->assertSame(2, $this->wooOrders()->count());
        $this->assertSame(7, $this->bolt->fresh()->stock, '2 + 1 sold');

        $letter = DeadLetter::query()->sole();
        $this->assertSame('import_order', $letter->kind);
        $this->assertSame('order #1003', $letter->reference);

        $washer = $this->product('WASH-1', 'Washer', 12, $this->binA);
        app(MappingStore::class)->link($this->mapping('product', '104'), 'product', $washer->id);

        $this->actingAs($this->admin)->post(route('woocommerce.actions.failed.retry', $letter))->assertRedirect();

        $this->assertSame(3, $this->wooOrders()->count());
        $this->assertSame(2, $washer->fresh()->stock);
    }

    public function test_running_the_same_order_sync_twice_imports_nothing_twice(): void
    {
        $this->mapCatalog();

        RunSync::dispatch($this->store->id, ['orders'], 'manual', 'user', $this->admin->id);
        RunSync::dispatch($this->store->id, ['orders'], 'manual', 'user', $this->admin->id);
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $this->assertSame(2, $this->wooOrders()->count());
        $this->assertSame(7, $this->bolt->fresh()->stock);
    }

    public function test_incremental_sync_reads_from_the_cursor_with_a_small_overlap(): void
    {
        $this->mapCatalog();

        RunSync::dispatch($this->store->id, ['orders'], 'incremental', 'schedule');
        $position = Cursor::query()->where('resource', 'orders')->value('position_at');
        $this->assertSame('2026-10-04 12:00:01', Carbon::parse($position)->utc()->format('Y-m-d H:i:s'), 'the newest change seen');

        $this->woocommerce->calls = [];
        RunSync::dispatch($this->store->id, ['orders'], 'incremental', 'schedule');

        $call = collect($this->woocommerce->calls)->firstWhere(0, 'orders');
        $this->assertSame('2026-10-04T11:58:01', $call[1][1], 'modified after the cursor minus two minutes, GMT');
        $this->assertNull($call[1][2]);
    }

    public function test_a_long_product_list_continues_in_a_new_job_from_the_next_page(): void
    {
        Queue::fake([RunSync::class]);
        $this->woocommerce->productPages = array_fill(0, 12, $this->woocommerce->productPages[0]);

        (new RunSync($this->store->id, ['products'], 'initial', 'user'))->handle();

        $this->assertSame(10, $this->woocommerce->callsTo('products'), 'ten pages per job');
        Queue::assertPushed(RunSync::class, fn (RunSync $job) => $job->after === '11' && $job->resources === ['products']);
        $this->assertSame('11', Cursor::query()->where('resource', 'products')->value('cursor'));
    }

    public function test_orders_placed_before_the_start_date_are_not_imported(): void
    {
        $this->mapCatalog();
        $this->configure(['orders_since' => '2026-10-05']);

        RunSync::dispatch($this->store->id, ['orders'], 'initial', 'user', $this->admin->id);

        $this->assertSame(0, $this->wooOrders()->count());
        $call = collect($this->woocommerce->calls)->firstWhere(0, 'orders');
        $this->assertSame('2026-10-05T00:00:00', $call[1][2], 'created after the start date');
    }

    public function test_an_inventory_resync_queues_a_full_push_when_inventoros_owns_stock(): void
    {
        $this->mapCatalog();
        $this->woocommerce->pushes = [];

        RunSync::dispatch($this->store->id, ['inventory'], 'manual', 'user', $this->admin->id);

        $this->assertSame(['101' => 10, '201' => 5, '202' => 4], $this->woocommerce->pushedQuantities());
    }

    public function test_the_scheduled_command_queues_incremental_syncs_and_picks_up_waiting_webhooks(): void
    {
        Queue::fake();
        $entry = WebhookInboxEntry::create([
            'organization_id' => $this->organization->id,
            'connection_id' => $this->store->id,
            'topic' => 'order.created',
            'event_id' => 'stuck-1',
            'payload_hash' => hash('sha256', 'x'),
            'payload' => '{}',
            'status' => WebhookInboxEntry::RECEIVED,
        ]);
        WebhookInboxEntry::query()->whereKey($entry->id)->update(['updated_at' => now()->subMinutes(10)]);
        app(\Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox::class)->put($this->store, 'inventory', 'p'.$this->bolt->id);

        Artisan::call('woocommerce:sync');

        Queue::assertPushed(RunSync::class, fn (RunSync $job) => $job->mode === 'incremental' && $job->resources === ['products', 'orders']);
        Queue::assertNotPushed(RunSync::class, fn (RunSync $job) => $job->resources === ['inventory']);
        Queue::assertPushed(ProcessWebhook::class, fn (ProcessWebhook $job) => $job->entry === $entry->id);
        Queue::assertPushed(PushInventory::class);
    }

    public function test_the_scheduled_command_leaves_paused_and_failed_connections_alone(): void
    {
        Queue::fake();
        $this->store->forceFill(['paused_until' => now()->addMinutes(10)])->save();
        $this->connect([], null, null, 'https://second-store.com')->forceFill(['status' => 'error'])->save();

        Artisan::call('woocommerce:sync');

        Queue::assertNotPushed(RunSync::class);
    }

    public function test_manual_resync_of_one_order_fetches_and_imports_just_that_order(): void
    {
        Queue::fake([ImportOrder::class]);
        $this->mapCatalog();
        $mapping = app(MappingStore::class)->remember($this->store, 'order', '502', ['external_label' => '#1002']);

        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.resync', $mapping))->assertRedirect();

        Queue::assertPushed(ImportOrder::class, fn (ImportOrder $job) => $job->orderId === '502');
    }

    public function test_manual_resync_of_a_variation_reads_its_product_when_woocommerce_owns_stock(): void
    {
        $this->mapCatalog();
        $this->configure(['stock_source' => 'woocommerce']);
        $this->woocommerce->productPages[0][1]['variants'][0]['stock_quantity'] = 11;
        $this->woocommerce->productPages[0][1]['updated_at'] = '2026-10-04T15:00:00Z';

        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.resync', $this->mapping('product', '201')))->assertRedirect();

        $this->assertSame(['102'], collect($this->woocommerce->calls)->where(0, 'product')->map(fn ($call) => $call[1][0])->values()->all());
        $this->assertSame(11, $this->teeS->fresh()->stock);
        $this->assertTrue(SyncRun::query()->where('type', 'manual')->where('resource', 'products')->exists());
    }

    public function test_manual_resync_of_a_mapped_item_pushes_it_when_inventoros_owns_stock(): void
    {
        Queue::fake([PushInventory::class]);
        $this->mapCatalog();

        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.resync', $this->mapping('product', '101')))->assertRedirect();

        Queue::assertPushed(PushInventory::class);
        $this->assertSame('p'.$this->bolt->id, \Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry::query()->sole()->subject);
        Queue::assertNotPushed(ImportProduct::class);
    }
}
