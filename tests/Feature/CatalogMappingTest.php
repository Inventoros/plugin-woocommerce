<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Models\Cursor;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * The initial product sync maps simple products and the variations of
 * variable products by SKU for review, never guesses on a conflict, and
 * product updates apply (or not) by the conflict policy.
 */
final class CatalogMappingTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function statusOf(string $id): string
    {
        return $this->mapping('product', $id)->status;
    }

    public function test_the_initial_sync_suggests_sku_matches_and_leaves_the_rest_for_review(): void
    {
        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);

        $this->assertSame(2, $this->woocommerce->callsTo('products'), 'both pages read');

        $bolt = $this->mapping('product', '101');
        $this->assertSame(Mapping::SUGGESTED, $bolt->status);
        $this->assertSame($this->bolt->id, $bolt->internal_id);
        $this->assertSame('product', $bolt->internal_type);
        $this->assertNull($bolt->external_parent_id, 'a simple product is its own item');
        $this->assertSame('simple', $bolt->meta('woo_type'));
        $this->assertTrue($bolt->meta('manage_stock'));

        $small = $this->mapping('product', '201');
        $this->assertSame(Mapping::SUGGESTED, $small->status);
        $this->assertSame($this->teeS->id, $small->internal_id);
        $this->assertSame('variant', $small->internal_type);
        $this->assertSame('102', $small->external_parent_id, 'a variation remembers its variable product');
        $this->assertSame('T-shirt / S', $small->external_label);
        $this->assertSame(['Size' => 'S'], $small->meta('options'));
        $this->assertSame($this->teeM->id, $this->mapping('product', '202')->internal_id);

        $this->assertNull($this->mapping('product', '102'), 'the variable product itself holds no stock');
        $this->assertNull($this->mapping('product', '106'), 'grouped products have nothing to stock');
        $this->assertSame(Mapping::UNMATCHED, $this->statusOf('103'), 'no SKU');
        $this->assertSame(Mapping::UNMATCHED, $this->statusOf('104'), 'no such SKU in Inventoros');
        $this->assertSame(Mapping::CONFLICT, $this->statusOf('105'), 'BOLT-1 is already suggested for another WooCommerce product');
        $this->assertNull($this->mapping('product', '105')->internal_id);

        $run = SyncRun::query()->where('resource', 'products')->sole();
        $this->assertSame(SyncRun::SUCCEEDED, $run->status);
        $this->assertSame(7, $run->processed, '5 items with stock, the grouped product, and the gift card');
        $this->assertNull(Cursor::query()->where('connection_id', $this->store->id)->where('resource', 'products')->value('cursor'), 'read to the end');
    }

    public function test_suggestions_do_not_sync_until_confirmed(): void
    {
        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);
        $this->woocommerce->calls = [];

        StockAdjustment::adjust($this->bolt->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);
        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.confirm-all', $this->store))->assertRedirect();

        $this->assertSame(Mapping::MAPPED, $this->statusOf('101'));
        $this->assertSame(Mapping::MAPPED, $this->statusOf('202'));
        $this->assertSame(Mapping::CONFLICT, $this->statusOf('105'), 'conflicts are not confirmed in bulk');
        $this->assertSame(3, $this->woocommerce->callsTo('setStock'), 'each confirmed item is pushed once');
    }

    public function test_one_suggestion_can_be_confirmed_on_its_own(): void
    {
        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);

        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.confirm', $this->mapping('product', '201')))->assertRedirect();

        $this->assertSame(Mapping::MAPPED, $this->statusOf('201'));
        $this->assertSame(Mapping::SUGGESTED, $this->statusOf('202'));
        $this->assertSame(['201' => 5], $this->woocommerce->pushedQuantities());
    }

    public function test_two_inventoros_records_with_one_sku_are_a_conflict_not_a_guess(): void
    {
        $this->variant($this->tee, 'WASH-1', 'XL', 1);
        $this->product('WASH-1', 'Washer', 1);

        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);

        $this->assertSame(Mapping::CONFLICT, $this->statusOf('104'));
        $this->assertStringContainsString('Several', (string) $this->mapping('product', '104')->meta('conflict'));
    }

    public function test_linking_to_a_record_another_item_holds_is_refused(): void
    {
        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);

        $this->actingAs($this->admin)
            ->post(route('woocommerce.actions.mappings.link', $this->mapping('product', '105')), ['sku' => 'BOLT-1'])
            ->assertSessionHasErrors('sku');

        $this->assertSame(Mapping::CONFLICT, $this->statusOf('105'));
        $this->assertSame($this->bolt->id, $this->mapping('product', '101')->internal_id);
    }

    public function test_a_conflict_is_resolved_by_ignoring_one_side_and_linking_the_other(): void
    {
        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);
        $washer = $this->product('WASH-1', 'Washer', 2, $this->binA);

        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.ignore', $this->mapping('product', '105')))->assertRedirect();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.link', $this->mapping('product', '104')), ['sku' => 'WASH-1'])->assertSessionHasNoErrors();

        $this->assertSame(Mapping::IGNORED, $this->statusOf('105'));
        $this->assertSame(Mapping::MAPPED, $this->statusOf('104'));
        $this->assertSame($washer->id, $this->mapping('product', '104')->internal_id);
    }

    public function test_reset_matches_the_sku_again(): void
    {
        $this->mapCatalog();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.ignore', $this->mapping('product', '101')))->assertRedirect();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.reset', $this->mapping('product', '101')))->assertRedirect();

        $this->assertSame(Mapping::SUGGESTED, $this->statusOf('101'));
        $this->assertSame($this->bolt->id, $this->mapping('product', '101')->internal_id);
    }

    public function test_product_updates_change_inventoros_names_and_prices_when_woocommerce_owns_products(): void
    {
        $this->mapCatalog();

        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $this->assertSame('Hex bolt M8', $this->bolt->fresh()->name);
        $this->assertSame('4.50', number_format((float) $this->bolt->fresh()->price, 2));
        $this->assertSame(10, $this->bolt->fresh()->stock, 'Inventoros owns stock: the store\'s 7 is not applied');
        $this->assertSame(0, $this->woocommerce->callsTo('updateProducts'), 'no echo back to WooCommerce');
    }

    public function test_a_new_product_waits_for_review(): void
    {
        $this->mapCatalog();
        $this->product('NUT-1', 'Lock nut', 3);

        $this->webhook('product.created', $this->payload('product_created'))->assertOk();

        $this->assertSame(Mapping::SUGGESTED, $this->statusOf('107'));
    }

    public function test_a_variable_product_update_reads_its_variations(): void
    {
        $this->mapCatalog();
        $this->woocommerce->calls = [];

        $this->webhook('product.updated', $this->payload('product_variable_updated'))->assertOk();

        $this->assertSame(1, $this->woocommerce->callsTo('product'), 'variations are read in the job, not the request');
        $this->assertTrue($this->mapping('product', '201')->external_updated_at->eq('2026-10-04 14:10:00'));
    }

    public function test_a_variation_delivered_alone_updates_only_its_own_item_and_never_renames_the_parent(): void
    {
        $this->mapCatalog();

        $variation = $this->payload('variation_updated');
        $variation['regular_price'] = '16.00';
        $this->webhook('product.updated', $variation)->assertOk();

        $this->assertSame('16.00', number_format((float) $this->teeS->fresh()->price, 2));
        $this->assertSame('15.00', number_format((float) $this->teeM->fresh()->price, 2));
        $this->assertSame('T-shirt', $this->tee->fresh()->name);
    }

    public function test_an_older_product_update_is_ignored(): void
    {
        $this->mapCatalog();
        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();

        $older = $this->payload('product_updated');
        $older['name'] = 'Old name';
        $older['date_modified_gmt'] = '2026-10-04T12:00:00';
        $this->webhook('product.updated', $older)->assertOk();

        $this->assertSame('Hex bolt M8', $this->bolt->fresh()->name);
    }

    public function test_when_inventoros_owns_products_store_edits_are_not_applied_and_inventoros_edits_are_pushed(): void
    {
        $this->configure(['product_source' => 'inventoros']);
        $this->mapCatalog();

        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();
        $this->assertSame('Hex bolt', $this->bolt->fresh()->name);

        $bolt = $this->bolt->fresh();
        $bolt->name = 'Hex bolt (zinc)';
        $bolt->save();

        $this->assertSame([[['id' => '101', 'parent_id' => null, 'name' => 'Hex bolt (zinc)', 'regular_price' => '4.00']]], $this->woocommerce->productUpdates);

        $this->woocommerce->productUpdates = [];
        $small = $this->teeS->fresh();
        $small->price = 17;
        $small->save();

        $this->assertEqualsCanonicalizing([
            ['id' => '102', 'parent_id' => null, 'name' => 'T-shirt'],
            ['id' => '201', 'parent_id' => '102', 'regular_price' => '17.00'],
        ], $this->woocommerce->productUpdates[0], 'a variant pushes its price to the variation and its name to the parent');
    }

    public function test_a_product_deleted_in_woocommerce_stops_syncing(): void
    {
        RunSync::dispatch($this->store->id, ['products'], 'initial', 'user', $this->admin->id);
        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.ignore', $this->mapping('product', '101')))->assertRedirect();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.mappings.link', $this->mapping('product', '105')), ['sku' => 'BOLT-1'])->assertSessionHasNoErrors();

        $this->webhook('product.deleted', $this->payload('product_deleted'))->assertOk();

        $this->assertSame(Mapping::IGNORED, $this->statusOf('105'));
        $this->assertSame('Deleted in WooCommerce.', $this->mapping('product', '105')->meta('conflict'));

        $this->woocommerce->calls = [];
        StockAdjustment::adjust($this->bolt->fresh(), -1, 'manual', 'test', null, null, true, $this->admin, $this->binA->id);
        $this->assertSame(0, $this->woocommerce->callsTo('setStock'));
    }
}
