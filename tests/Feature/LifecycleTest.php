<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Order\Order;
use App\Models\Plugin;
use App\Models\Role;
use App\Services\PluginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Support\Migrations;
use Inventoros\Plugins\WooCommerce\Support\Permissions;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

final class LifecycleTest extends TestCase
{
    use WooCommerceWorld;

    private const TABLES = [
        'plg_woocommerce_connections',
        'plg_woocommerce_sync_runs',
        'plg_woocommerce_sync_logs',
        'plg_woocommerce_webhook_inbox',
        'plg_woocommerce_mappings',
        'plg_woocommerce_cursors',
        'plg_woocommerce_outbox',
        'plg_woocommerce_dead_letters',
    ];

    public function test_activation_marks_the_plugin_active_and_creates_its_tables(): void
    {
        $this->assertTrue((bool) Plugin::where('slug', 'woocommerce')->value('is_active'));

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist after activation");
        }
    }

    public function test_migrations_are_recorded_under_the_plugin_prefix(): void
    {
        $ran = DB::table('migrations')->where('migration', 'like', '%_plg_woocommerce_%')->pluck('migration');

        $this->assertCount(count(glob(Migrations::path().'/*.php')), $ran);
    }

    public function test_deactivating_keeps_the_data_and_reactivating_is_idempotent(): void
    {
        $this->setUpWorld();

        $plugins = app(PluginService::class);
        $plugins->deactivatePlugin('woocommerce');

        $this->assertFalse((bool) Plugin::where('slug', 'woocommerce')->value('is_active'));
        $this->assertTrue(Schema::hasTable('plg_woocommerce_connections'));

        $plugins->activatePlugin('woocommerce');

        $this->assertSame('Acme Outdoor', Connection::query()->sole()->name);
        $this->assertSame(self::CONSUMER_KEY, Connection::query()->sole()->credential('consumer_key'));
    }

    public function test_uninstall_drops_only_the_plugin_tables_and_keeps_imported_orders_and_stock(): void
    {
        $this->setUpWorld();
        $this->mapCatalog();
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $order = Order::withoutGlobalScopes()->where('source', 'woocommerce')->sole();
        $ledger = StockAdjustment::query()->count();

        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::VIEW, Permissions::MANAGE]]);

        $coreMigrations = DB::table('migrations')->where('migration', 'not like', '%_plg_woocommerce_%')->count();

        $this->runUninstallHook();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped on uninstall");
        }

        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%_plg_woocommerce_%')->count());
        $this->assertSame($coreMigrations, DB::table('migrations')->count());
        $this->assertSame(['view_products'], $role->fresh()->permissions);

        $this->assertNotNull(Order::withoutGlobalScopes()->find($order->id), 'imported orders are core records and stay');
        $this->assertSame('woocommerce:acme-outdoor.com:501', $order->fresh()->external_reference);
        $this->assertSame(8, $this->bolt->fresh()->stock);
        $this->assertSame($ledger, StockAdjustment::query()->count());
        $this->assertTrue(Schema::hasTable('orders'));
    }

    public function test_uninstall_removes_the_webhooks_it_created_in_each_store(): void
    {
        $this->setUpWorld();
        $ours = $this->woocommerce->createWebhook('order.created', url('webhooks/plugins/woocommerce/'.$this->store->id), self::SECRET, 'Inventoros: order.created');
        $this->woocommerce->webhooks['5'] = ['id' => '5', 'name' => 'Mailer', 'topic' => 'order.created', 'delivery_url' => 'https://hooks.example.com/x', 'status' => 'active'];
        $this->store->forceFill(['remote' => ['webhook_ids' => ['order.created' => $ours]]])->save();

        $this->runUninstallHook();

        $this->assertSame(['5'], array_map('strval', array_keys($this->woocommerce->webhooks)), 'only the plugin\'s own webhooks are removed');
    }

    public function test_a_store_that_is_down_never_blocks_the_uninstall(): void
    {
        $this->setUpWorld();
        $this->woocommerce->failNext('webhooks', new \Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError('Could not reach the store.'));

        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_woocommerce_connections'));
    }

    public function test_uninstall_is_safe_to_run_twice(): void
    {
        $this->runUninstallHook();
        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_woocommerce_connections'));
    }

    public function test_reinstalling_after_uninstall_starts_clean(): void
    {
        $this->runUninstallHook();

        Migrations::run();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertSame(0, Connection::query()->count());
    }

    public function test_the_migrations_path_points_at_the_plugin(): void
    {
        $this->assertDirectoryExists(Migrations::path());
        $this->assertNotEmpty(glob(Migrations::path().'/*_plg_woocommerce_*.php'));
    }

    /**
     * Run hooks/uninstall.php the way PluginService::deletePlugin() does,
     * without deleting the plugin folder the test suite is running from.
     */
    private function runUninstallHook(): void
    {
        (static function (string $file): void {
            require $file;
        })(dirname(__DIR__, 2).'/hooks/uninstall.php');
    }
}
