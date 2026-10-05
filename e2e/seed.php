<?php

/**
 * Seeds the README screenshots: run from the Inventoros root after
 * `php artisan db:seed --class=E2ETestSeeder`, with the plugin active and
 * QUEUE_CONNECTION=sync.
 *
 *     php plugins/woocommerce/e2e/seed.php
 *
 * Connects a store served by the test suite's fake WooCommerce client (the
 * recorded fixtures in tests/Fixtures; nothing reaches a store), runs a
 * full sync and imports its orders, so every page has realistic content:
 * suggestions, a conflict, imported orders, pushes, an order waiting for
 * payment and one order waiting in the failed list. Safe to run again.
 */

declare(strict_types=1);

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Contracts\Console\Kernel;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Tests\Fakes\FakeClientFactory;
use Inventoros\Plugins\WooCommerce\Tests\Fakes\FakeWooCommerceClient;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require $root.'/plugins/woocommerce/bootstrap.php';

config(['queue.default' => 'sync']);
App\Models\System\SystemSetting::set('installed', true, 'boolean');

$user = User::where('email', 'e2e-test@inventoros.test')->firstOrFail();
$organization = Organization::findOrFail($user->organization_id);
auth()->login($user);

$fake = new FakeWooCommerceClient;
app()->instance(ClientFactory::class, new FakeClientFactory($fake));

Connection::query()->where('organization_id', $organization->id)->delete();

$warehouse = static fn (string $code, string $name) => Warehouse::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => $code],
    ['name' => $name, 'is_active' => true],
);
$main = $warehouse('WOO-MAIN', 'Main warehouse');
$warehouse('WOO-OVER', 'Overflow');

$bin = ProductLocation::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => 'WC-A-01'],
    ['name' => 'Bin WC-A-01', 'warehouse_id' => $main->id, 'is_active' => true],
);

$bolt = Product::withTrashed()->updateOrCreate(
    ['organization_id' => $organization->id, 'sku' => 'BOLT-1'],
    ['name' => 'Hex bolt', 'price' => 4, 'purchase_price' => 2, 'currency' => 'USD', 'stock' => 40, 'min_stock' => 5, 'is_active' => true, 'location_id' => $bin->id, 'deleted_at' => null],
);
ProductLocationStock::updateOrCreate(
    ['product_id' => $bolt->id, 'location_id' => $bin->id],
    ['organization_id' => $organization->id, 'quantity' => 40],
);

$tee = Product::withTrashed()->updateOrCreate(
    ['organization_id' => $organization->id, 'sku' => 'TEE'],
    ['name' => 'T-shirt', 'price' => 15, 'currency' => 'USD', 'stock' => 0, 'min_stock' => 0, 'is_active' => true, 'has_variants' => true, 'deleted_at' => null],
);
foreach (['S' => 12, 'M' => 9] as $size => $stock) {
    ProductVariant::withTrashed()->updateOrCreate(
        ['organization_id' => $organization->id, 'sku' => 'TEE-'.$size],
        ['product_id' => $tee->id, 'title' => $size, 'option_values' => ['Size' => $size], 'price' => 15, 'stock' => $stock, 'min_stock' => 0, 'is_active' => true, 'deleted_at' => null],
    );
}

$topics = ['order.created', 'order.updated', 'order.deleted', 'product.created', 'product.updated', 'product.deleted'];

$connection = Connection::create([
    'organization_id' => $organization->id,
    'acting_user_id' => $user->id,
    'name' => 'Acme Outdoor',
    'shop_domain' => 'https://acme-outdoor.com',
    'credentials' => ['consumer_key' => 'ck_screenshot_only', 'consumer_secret' => 'cs_screenshot_only', 'webhook_secret' => 'screenshot-only-secret'],
    'status' => Connection::CONNECTED,
    'remote' => [
        'store_name' => 'acme-outdoor.com',
        'store_url' => 'https://acme-outdoor.com',
        'currency' => 'USD',
        'wc_version' => '9.3.1',
        'wp_version' => '6.8.2',
        'webhook_ids' => array_combine($topics, ['31', '32', '33', '34', '35', '36']),
        'webhooks_registered_at' => now()->subHours(3)->toIso8601String(),
    ],
    'settings' => array_merge(SyncPolicy::sanitize(['orders_since' => '2026-01-01', 'stock_warehouses' => [$main->id]]), ['push_delay_seconds' => 0]),
    'last_tested_at' => now()->subHours(3),
    'last_success_at' => now(),
]);

RunSync::dispatch($connection->id, ['products'], 'initial', 'user', $user->id);

// Confirm the bolt and the small T-shirt; leave the medium as a suggestion to review.
$store = app(MappingStore::class);
foreach (['101', '201'] as $item) {
    $store->mark($store->find($connection, 'product', $item), Mapping::MAPPED);
}

RunSync::dispatch($connection->id, ['inventory', 'orders'], 'initial', 'user', $user->id);

StockAdjustment::adjust($bolt->fresh(), 12, 'manual', 'Received from supplier', null, null, true, $user, $bin->id);

echo json_encode(['connection' => $connection->id]).PHP_EOL;
