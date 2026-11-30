<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductComponent;
use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Services\Inventory\KitSaleService;
use App\Services\StockReservationService;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry;
use Inventoros\Plugins\WooCommerce\Sync\Catalog;
use Inventoros\Plugins\WooCommerce\Sync\StockScope;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * On cores that sell kits from their components, a kit mapped to a
 * WooCommerce item shows how many its components can make, follows its
 * components' stock and reservations, and an order for it takes the
 * components.
 *
 * The recorded catalog's item 101 (BOLT-1) is mapped to a kit of 2 x Part A
 * (7 on hand) and 1 x Part B (20 on hand): 3 kits.
 */
final class KitAvailabilityTest extends TestCase
{
    use WooCommerceWorld;

    private Product $partA;

    private Product $partB;

    private Product $kit;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(KitSaleService::class)) {
            $this->markTestSkipped('This Inventoros release sells kits from their own stock.');
        }

        $this->setUpWorld();
        $this->mapCatalog();

        $this->partA = $this->product('PART-A', 'Part A', 7, $this->binA);
        $this->partB = $this->product('PART-B', 'Part B', 20, $this->binA);
        $this->kit = $this->kitOf('KIT-1', [[$this->partA, 2], [$this->partB, 1]]);
        $this->mapTo('101', $this->kit);

        $this->woocommerce->pushes = [];
        $this->woocommerce->calls = [];
    }

    /**
     * @param  array<int, array{0: Product, 1: int}>  $components
     */
    private function kitOf(string $sku, array $components): Product
    {
        $kit = $this->product($sku, $sku, 0);
        $kit->forceFill(['type' => 'kit'])->save();

        foreach ($components as $i => [$component, $quantity]) {
            ProductComponent::create(['parent_product_id' => $kit->id, 'component_product_id' => $component->id, 'quantity' => $quantity, 'sort_order' => $i]);
        }

        return $kit;
    }

    private function mapTo(string $externalId, Product $product): void
    {
        $mapping = $this->mapping(Catalog::ENTITY, $externalId);
        $mapping->forceFill([
            'internal_type' => 'product',
            'internal_id' => $product->id,
            'status' => Mapping::MAPPED,
            'meta' => array_merge($mapping->meta ?? [], ['manage_stock' => true]),
        ])->save();
    }

    private function adjust(Product $product, int $by, ?int $locationId = null): void
    {
        StockAdjustment::adjust($product->fresh(), $by, 'manual', 'test', null, null, true, $this->admin, $locationId ?? $this->binA->id);
    }

    private function quantity(): ?int
    {
        return app(StockScope::class)->quantity($this->store, 'product', $this->kit->id);
    }

    private function bomRow(Product $component): ProductComponent
    {
        return ProductComponent::query()->where('parent_product_id', $this->kit->id)->where('component_product_id', $component->id)->sole();
    }

    public function test_a_component_stock_change_pushes_how_many_kits_can_be_made(): void
    {
        $this->adjust($this->partA, -1);

        $this->assertSame(['101' => 3], $this->woocommerce->pushedQuantities(), '6 of Part A make 3 kits');
    }

    public function test_the_kits_own_stock_is_never_pushed(): void
    {
        $this->adjust($this->kit, 50);

        $this->assertSame(['101' => 3], $this->woocommerce->pushedQuantities());
    }

    public function test_reserving_and_releasing_a_component_moves_the_pushed_kit_count(): void
    {
        app(StockReservationService::class)->reserve($this->partB->fresh(), null, 19, 'shop', 'CART-1');
        $this->assertSame(['101' => 1], $this->woocommerce->pushedQuantities());

        app(StockReservationService::class)->release('shop', 'CART-1', $this->organization->id);
        $this->assertSame(['101' => 3], $this->woocommerce->pushedQuantities());
    }

    public function test_a_kit_counts_only_its_components_free_stock_in_the_chosen_warehouses(): void
    {
        $this->configure(['stock_warehouses' => [$this->main->id]]);

        $this->adjust($this->partA, 10, $this->annexBin->id);
        $this->assertSame(['101' => 3], $this->woocommerce->pushedQuantities(), 'the annex is not part of this store\'s stock');

        app(StockReservationService::class)->reserve($this->partA->fresh(), null, 4, 'shop', 'CART-1', $this->binA->id);
        $this->assertSame(['101' => 1], $this->woocommerce->pushedQuantities(), '3 of Part A are free in Main');

        $this->configure(['stock_warehouses' => []]);
        $this->assertSame(6, $this->quantity(), 'all warehouses: 13 of Part A are free');
    }

    public function test_a_change_to_an_unrelated_product_does_not_push_the_kit(): void
    {
        Queue::fake();
        $this->adjust($this->product('LOOSE-1', 'Loose part', 5, $this->binA), 1);

        $this->assertSame(0, OutboxEntry::query()->count());
        Queue::assertNotPushed(PushInventory::class);
    }

    public function test_a_component_shared_by_several_kits_queues_every_mapped_kit(): void
    {
        Queue::fake();
        $second = $this->kitOf('KIT-2', [[$this->partA, 1]]);
        $this->kitOf('KIT-UNMAPPED', [[$this->partA, 1]]);
        $this->mapTo('104', $second);

        $this->adjust($this->partA, -1);

        $this->assertEqualsCanonicalizing(['p'.$this->kit->id, 'p'.$second->id], OutboxEntry::query()->pluck('subject')->all());

        (new PushInventory($this->store->id))->handle();

        $this->assertEquals(['101' => 3, '104' => 6], $this->woocommerce->pushedQuantities());
    }

    public function test_nothing_is_queued_when_woocommerce_owns_stock(): void
    {
        $this->configure(['stock_source' => 'woocommerce']);
        Queue::fake();

        $this->adjust($this->partA, -1);
        $this->bomRow($this->partA)->update(['quantity' => 1]);
        $this->artisan('woocommerce:sync')->assertSuccessful();

        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_changing_the_component_list_pushes_the_kit(): void
    {
        $row = $this->bomRow($this->partA);

        $row->update(['quantity' => 1]);
        $this->assertSame(['101' => 7], $this->woocommerce->pushedQuantities());

        $row->delete();
        $this->assertSame(['101' => 20], $this->woocommerce->pushedQuantities());

        ProductComponent::create(['parent_product_id' => $this->kit->id, 'component_product_id' => $this->partA->id, 'quantity' => 3, 'sort_order' => 2]);
        $this->assertSame(['101' => 2], $this->woocommerce->pushedQuantities());
    }

    public function test_a_kit_core_cannot_sell_is_pushed_as_zero(): void
    {
        $this->bomRow($this->partA)->update(['quantity' => 1.5]);
        $this->assertSame(['101' => 0], $this->woocommerce->pushedQuantities(), 'a fractional quantity');

        ProductComponent::query()->where('parent_product_id', $this->kit->id)->delete();
        $this->assertSame(0, $this->quantity(), 'no components');
    }

    public function test_a_variant_of_a_kit_is_pushed_as_zero(): void
    {
        $this->tee->forceFill(['type' => 'kit'])->save();

        StockAdjustment::adjustVariant($this->teeS->fresh(), 2, 'manual', 'test', null, null, true, $this->admin);

        $this->assertSame(['201' => 0], $this->woocommerce->pushedQuantities(), 'core never sells a kit by variant');
    }

    public function test_a_full_stock_push_sends_the_kit_count(): void
    {
        RunSync::dispatch($this->store->id, ['inventory'], 'manual', 'user', $this->admin->id);

        $this->assertEquals(['101' => 3, '201' => 5, '202' => 4], $this->woocommerce->pushedQuantities());
    }

    public function test_the_scheduled_sync_pushes_a_kit_whose_count_changed_without_a_hook(): void
    {
        Queue::fake();
        $this->artisan('woocommerce:sync')->assertSuccessful();
        (new PushInventory($this->store->id))->handle();
        $this->assertSame(['101' => 3], $this->woocommerce->pushedQuantities(), 'never sent before');

        $this->artisan('woocommerce:sync')->assertSuccessful();
        $this->assertSame(0, OutboxEntry::query()->count(), 'unchanged, so nothing to send');

        $this->partB->delete();
        $this->artisan('woocommerce:sync')->assertSuccessful();
        $this->assertSame(['p'.$this->kit->id], OutboxEntry::query()->pluck('subject')->all());
        Queue::assertPushed(PushInventory::class);

        (new PushInventory($this->store->id))->handle();
        $this->assertSame(['101' => 0], $this->woocommerce->pushedQuantities(), 'a component was deleted');
    }

    public function test_the_scheduled_sync_does_not_resend_a_kit_woocommerce_refused(): void
    {
        Queue::fake();
        $this->woocommerce->refuse['101'] = 'Invalid ID.';

        for ($i = 0; $i < 2; $i++) {
            $this->artisan('woocommerce:sync')->assertSuccessful();
            (new PushInventory($this->store->id))->handle();
        }

        $this->assertSame(1, $this->woocommerce->callsTo('setStock'));
        $this->assertSame(1, DeadLetter::query()->count());
    }

    public function test_the_scheduled_sync_leaves_a_kit_without_manage_stock_alone(): void
    {
        Queue::fake();
        $mapping = $this->mapping(Catalog::ENTITY, '101');
        $mapping->forceFill(['meta' => array_merge($mapping->meta, ['manage_stock' => false])])->save();

        $this->artisan('woocommerce:sync')->assertSuccessful();

        $this->assertSame(0, OutboxEntry::query()->count());
    }

    /**
     * Run the scheduled sync, then whatever it queued.
     *
     * @return array<string, int> external id => quantity pushed
     */
    private function scheduledSync(): array
    {
        Queue::fake();
        $this->woocommerce->pushes = [];
        $this->artisan('woocommerce:sync')->assertSuccessful();
        (new PushInventory($this->store->id))->handle();

        return $this->woocommerce->pushedQuantities();
    }

    public function test_a_kit_turned_into_another_type_is_pushed_once_with_its_own_stock(): void
    {
        $this->assertSame(['101' => 3], $this->scheduledSync());

        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $this->assertSame(['101' => 2], $this->scheduledSync());
        $this->assertSame([], $this->scheduledSync());

        $this->kit->forceFill(['type' => 'kit'])->saveQuietly();
        $this->assertSame(['101' => 3], $this->scheduledSync(), 'a kit again');
    }

    public function test_the_variants_of_a_product_that_became_a_kit_are_pushed_once_as_zero(): void
    {
        $this->scheduledSync();

        $this->tee->forceFill(['type' => 'kit'])->saveQuietly();
        $this->assertEquals(['201' => 0, '202' => 0], $this->scheduledSync());
        $this->assertSame([], $this->scheduledSync());

        $this->tee->forceFill(['type' => 'standard'])->saveQuietly();
        $this->assertEquals(['201' => 5, '202' => 4], $this->scheduledSync());
        $this->assertSame([], $this->scheduledSync());
    }

    public function test_the_scheduled_sync_does_not_resend_a_former_kit_woocommerce_refused(): void
    {
        $this->scheduledSync();
        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $this->woocommerce->refuse['101'] = 'Invalid ID.';

        $this->scheduledSync();
        $this->scheduledSync();

        $this->assertSame(1, DeadLetter::query()->count());
        $this->assertSame([], $this->scheduledSync());
    }

    public function test_the_scheduled_sync_leaves_a_former_kit_without_manage_stock_alone(): void
    {
        $this->scheduledSync();
        $this->kit->forceFill(['type' => 'standard', 'stock' => 2])->saveQuietly();
        $mapping = $this->mapping(Catalog::ENTITY, '101');
        $mapping->forceFill(['meta' => array_merge($mapping->meta, ['manage_stock' => false])])->save();

        $this->artisan('woocommerce:sync')->assertSuccessful();

        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_the_scheduled_sync_leaves_products_that_never_were_kits_alone(): void
    {
        RunSync::dispatch($this->store->id, ['inventory'], 'manual', 'user', $this->admin->id);

        $this->assertSame([], $this->scheduledSync());
    }

    public function test_an_order_for_the_kit_takes_its_components(): void
    {
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $order = Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('source', 'woocommerce')->with('items')->sole();
        $this->assertSame(2, (int) $order->items->firstWhere('product_id', $this->kit->id)->quantity);
        $this->assertSame(3, $this->partA->fresh()->stock, '2 kits take 4 of Part A');
        $this->assertSame(18, $this->partB->fresh()->stock, '2 kits take 2 of Part B');
        $this->assertSame(0, $this->kit->fresh()->stock, 'the kit itself holds no stock');
        $this->assertSame(1, $this->woocommerce->pushedQuantities()['101'], '3 of Part A are left');
    }

    public function test_an_order_for_more_kits_than_can_be_made_is_held_back_naming_the_component(): void
    {
        $this->adjust($this->partA, -6);

        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $this->assertSame(0, Order::withoutGlobalScopes()->where('organization_id', $this->organization->id)->count());
        $this->assertSame(1, $this->partA->fresh()->stock);
        $error = DeadLetter::query()->sole()->error;
        $this->assertStringContainsString('not enough stock', $error);
        $this->assertStringContainsString('Part A', $error);
    }

    public function test_a_woocommerce_quantity_is_never_written_onto_a_kit(): void
    {
        $this->configure(['stock_source' => 'woocommerce']);
        $this->tee->forceFill(['type' => 'kit'])->save();
        $this->woocommerce->productPages[0][0]['variants'][0]['stock_quantity'] = 25;

        $this->webhook('product.updated', $this->payload('product_updated'))->assertOk();
        $this->webhook('product.updated', $this->payload('variation_updated'))->assertOk();
        RunSync::dispatch($this->store->id, ['inventory'], 'manual', 'user', $this->admin->id);

        $this->assertSame(0, $this->kit->fresh()->stock);
        $this->assertSame(5, $this->teeS->fresh()->stock);
        $this->assertSame(0, StockAdjustment::query()->count());
    }
}
