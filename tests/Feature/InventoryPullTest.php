<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAdjustment;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * When WooCommerce owns stock, its quantities become audited core
 * adjustments in the connection's stock scope; when Inventoros owns stock
 * they are recorded and left alone.
 */
final class InventoryPullTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->configure(['stock_source' => 'woocommerce', 'stock_warehouses' => [$this->main->id]]);
        $this->mapCatalog();
    }

    private function binQty(int $locationId): int
    {
        return (int) ProductLocationStock::query()->where('product_id', $this->bolt->id)->where('location_id', $locationId)->value('quantity');
    }

    public function test_a_product_update_becomes_one_audited_adjustment_in_the_order_warehouse(): void
    {
        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $this->assertSame(7, $this->bolt->fresh()->stock);
        $this->assertSame(7, $this->binQty($this->binA->id));

        $adjustment = StockAdjustment::query()->where('product_id', $this->bolt->id)->sole();
        $this->assertSame('correction', $adjustment->type);
        $this->assertSame(-3, (int) $adjustment->adjustment_quantity);
        $this->assertSame($this->binA->id, $adjustment->location_id);
        $this->assertSame($this->admin->id, $adjustment->user_id);
        $this->assertSame('WooCommerce stock sync', $adjustment->reason);
        $this->assertSame(0, $this->woocommerce->callsTo('setStock'), 'pulling never pushes back');
    }

    public function test_only_the_chosen_warehouses_count_toward_the_store_quantity(): void
    {
        StockAdjustment::adjust($this->bolt->fresh(), 5, 'manual', 'test', null, null, true, $this->admin, $this->annexBin->id);

        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $this->assertSame(7, $this->binQty($this->binA->id), 'main moves from 10 to 7');
        $this->assertSame(5, $this->binQty($this->annexBin->id), 'the annex is untouched');
        $this->assertSame(12, $this->bolt->fresh()->stock);
    }

    public function test_the_same_quantity_twice_changes_nothing_the_second_time(): void
    {
        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();
        $again = $this->payload('product_updated');
        $again['date_modified_gmt'] = '2026-10-04T14:01:00';
        $this->webhook('product.updated', $again)->assertOk();

        $this->assertSame(7, $this->bolt->fresh()->stock);
        $this->assertSame(1, StockAdjustment::query()->where('product_id', $this->bolt->id)->count());
    }

    public function test_an_older_quantity_that_arrives_late_is_ignored(): void
    {
        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $older = $this->payload('product_updated');
        $older['stock_quantity'] = 2;
        $older['date_modified_gmt'] = '2026-10-04T13:00:00';
        $this->webhook('product.updated', $older)->assertOk();

        $this->assertSame(7, $this->bolt->fresh()->stock);
    }

    public function test_a_variation_quantity_adjusts_the_variant(): void
    {
        $this->webhook('product.updated', $this->payload('variation_updated'))->assertOk();

        $this->assertSame(9, $this->teeS->fresh()->stock);
        $this->assertSame(4, (int) StockAdjustment::query()->where('product_variant_id', $this->teeS->id)->sole()->adjustment_quantity);
    }

    public function test_items_without_manage_stock_are_left_alone(): void
    {
        $product = $this->payload('product_updated');
        $product['manage_stock'] = false;
        $product['stock_quantity'] = null;

        $this->webhook('product.updated', $product)->assertOk();

        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::query()->count());
    }

    public function test_quantities_are_ignored_while_inventoros_owns_stock(): void
    {
        $this->configure(['stock_source' => 'inventoros']);

        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $this->assertSame(10, $this->bolt->fresh()->stock);
        $this->assertSame(0, StockAdjustment::query()->count());
        $this->assertSame(WebhookInboxEntry::PROCESSED, WebhookInboxEntry::query()->sole()->status);
    }

    public function test_counting_all_warehouses_compares_with_the_total(): void
    {
        $this->configure(['stock_warehouses' => []]);
        StockAdjustment::adjust($this->bolt->fresh(), 5, 'manual', 'test', null, null, true, $this->admin, $this->annexBin->id);

        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $this->assertSame(7, $this->bolt->fresh()->stock, '15 in total becomes 7');
    }

    public function test_a_full_stock_resync_reads_every_mapped_item(): void
    {
        $this->woocommerce->productPages[0][0]['variants'][0]['stock_quantity'] = 25;

        RunSync::dispatch($this->store->id, ['inventory'], 'manual', 'user', $this->admin->id);

        $this->assertSame(25, $this->bolt->fresh()->stock);
        $this->assertSame(25, $this->binQty($this->binA->id));
        $this->assertSame(5, $this->teeS->fresh()->stock, 'unchanged');
        $this->assertSame(1, StockAdjustment::query()->count());
        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));
    }

    public function test_the_scheduled_command_also_reads_stock_once_an_hour(): void
    {
        $this->artisan('woocommerce:sync')->assertSuccessful();
        $first = \Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun::query()->where('resource', 'inventory')->count();

        $this->artisan('woocommerce:sync')->assertSuccessful();

        $this->assertSame(1, $first);
        $this->assertSame(1, \Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun::query()->where('resource', 'inventory')->count(), 'not again within the hour');
    }
}
