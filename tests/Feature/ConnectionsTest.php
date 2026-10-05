<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncLog;
use Inventoros\Plugins\WooCommerce\Sync\WebhookProcessor;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * Connecting a store: validation (https, public address, key format),
 * encrypted credentials that never reach the browser, the background
 * connection test, and webhooks created on connect and removed on
 * disconnect.
 */
final class ConnectionsTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->store->delete();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Acme Outdoor',
            'store_url' => 'Acme-Outdoor.com/wp-admin/',
            'consumer_key' => self::CONSUMER_KEY,
            'consumer_secret' => self::CONSUMER_SECRET,
            'stock_source' => 'inventoros',
            'product_source' => 'woocommerce',
            'import_orders' => true,
        ], $overrides);
    }

    private function publicSite(): void
    {
        config(['app.url' => 'https://inventory.example.com']);
        url()->forceRootUrl('https://inventory.example.com');
        url()->forceScheme('https');
    }

    public function test_connecting_stores_encrypted_credentials_and_tests_them_in_the_background(): void
    {
        $this->publicSite();

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors()->assertRedirect();

        $connection = Connection::query()->sole();
        $this->assertSame('https://acme-outdoor.com', $connection->shop_domain);
        $this->assertSame(Connection::CONNECTED, $connection->status, 'the queued test ran and passed');
        $this->assertSame('USD', $connection->remote['currency']);
        $this->assertSame('9.3.1', $connection->remote['wc_version']);
        $this->assertSame($this->admin->id, $connection->acting_user_id);
        $this->assertSame(self::CONSUMER_KEY, $connection->credential('consumer_key'));
        $this->assertGreaterThanOrEqual(32, strlen((string) $connection->credential('webhook_secret')), 'a webhook secret is generated');

        $raw = (string) DB::table('plg_woocommerce_connections')->value('credentials');
        $this->assertStringNotContainsString(self::CONSUMER_KEY, $raw, 'encrypted at rest');
        $this->assertStringNotContainsString(self::CONSUMER_SECRET, $raw);
        $this->assertStringNotContainsString((string) $connection->credential('webhook_secret'), $raw);

        $created = collect($this->woocommerce->calls)->where(0, 'createWebhook')->values();
        $this->assertSame(WebhookProcessor::TOPICS, $created->map(fn ($call) => $call[1][0])->all());
        $this->assertSame('https://inventory.example.com/webhooks/plugins/woocommerce/'.$connection->id, $created->first()[1][1]);
        $this->assertSame($connection->credential('webhook_secret'), $created->first()[1][2], 'each webhook is signed with the connection secret');
        $this->assertCount(6, $connection->remote['webhook_ids']);

        $this->assertSame(3, Mapping::query()->where('status', Mapping::SUGGESTED)->count(), 'products are read after the test for review');
    }

    public function test_reconnecting_replaces_the_webhooks_already_pointing_here_and_leaves_others_alone(): void
    {
        $this->publicSite();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();
        $connection = Connection::query()->sole();
        $this->woocommerce->webhooks['5'] = ['id' => '5', 'name' => 'Mailer', 'topic' => 'order.created', 'delivery_url' => 'https://hooks.example.com/x', 'status' => 'active'];

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.test', $connection))->assertRedirect();

        $this->assertCount(7, $this->woocommerce->webhooks, 'six of ours, once, and the store\'s own');
        $this->assertArrayHasKey('5', $this->woocommerce->webhooks);
    }

    public function test_a_given_webhook_secret_is_kept(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form(['webhook_secret' => 'my-own-webhook-secret-123']))->assertSessionHasNoErrors();

        $this->assertSame('my-own-webhook-secret-123', Connection::query()->sole()->credential('webhook_secret'));
    }

    public function test_webhooks_are_not_registered_on_a_non_public_address(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();

        $this->assertSame(0, $this->woocommerce->callsTo('createWebhook'));
        $this->assertTrue(SyncLog::query()->where('action', 'webhooks')->where('message', 'like', '%public https address%')->exists());
    }

    public function test_a_failing_test_leaves_the_connection_in_error_without_leaking_the_key(): void
    {
        $this->woocommerce->failNext('store', new PermanentError('WooCommerce refused the API key (HTTP 401). Check the consumer key and secret.', authentication: true));

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();

        $connection = Connection::query()->sole();
        $this->assertSame(Connection::ERROR, $connection->status);
        $this->assertStringContainsString('refused the API key', $connection->last_error);
        $this->assertSame(0, $this->woocommerce->callsTo('createWebhook'));
    }

    public function test_a_key_that_belongs_to_another_store_fails_the_test(): void
    {
        $this->woocommerce->store['home_url'] = 'https://another-shop.com';
        $this->woocommerce->store['url'] = 'https://another-shop.com';

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();

        $connection = Connection::query()->sole();
        $this->assertSame(Connection::ERROR, $connection->status);
        $this->assertStringContainsString('another-shop.com', $connection->last_error);
    }

    public function test_only_public_https_store_addresses_are_accepted(): void
    {
        foreach ([
            'http://acme-outdoor.com',
            'https://127.0.0.1',
            'https://10.0.0.8/shop',
            'https://localhost',
            'https://shop.local',
            'https://shop.test',
            'https://intranet',
            'https://user:pass@acme-outdoor.com',
            'https://acme-outdoor.com:8443',
            'ftp://acme-outdoor.com',
            '',
        ] as $url) {
            $this->actingAs($this->admin)
                ->post(route('woocommerce.actions.connections.store'), $this->form(['store_url' => $url]))
                ->assertSessionHasErrors('store_url');
        }

        $this->assertSame(0, Connection::query()->count());
    }

    public function test_a_store_whose_name_resolves_to_a_private_address_is_never_called(): void
    {
        $this->app->instance(\Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory::class, new \Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory($this->dns));
        $this->dns->answers['acme-outdoor.com'] = ['192.168.1.20'];
        \Illuminate\Support\Facades\Http::fake();

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();

        \Illuminate\Support\Facades\Http::assertNothingSent();
        $connection = Connection::query()->sole();
        $this->assertSame(Connection::ERROR, $connection->status);
        $this->assertStringContainsString('private', $connection->last_error);
    }

    public function test_api_keys_must_look_like_woocommerce_keys(): void
    {
        $this->actingAs($this->admin)
            ->post(route('woocommerce.actions.connections.store'), $this->form(['consumer_key' => 'not-a-key', 'consumer_secret' => 'ck_swapped']))
            ->assertSessionHasErrors(['consumer_key', 'consumer_secret']);
    }

    public function test_a_store_in_a_folder_keeps_its_path(): void
    {
        $this->woocommerce->store['home_url'] = 'https://acme-outdoor.com/shop';

        // Pasting an admin page of the store is fine: the site address is kept.
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form(['store_url' => 'https://acme-outdoor.com/shop/wp-admin/admin.php?page=wc-settings']))
            ->assertSessionHasNoErrors();

        $this->assertSame('https://acme-outdoor.com/shop', Connection::query()->sole()->shop_domain);
    }

    public function test_the_same_store_cannot_be_connected_twice_by_one_organization(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form(['store_url' => 'https://acme-outdoor.com/']))->assertSessionHasErrors('store_url');
    }

    public function test_the_order_warehouse_must_be_one_of_the_stock_warehouses(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form([
            'stock_warehouses' => [$this->main->id],
            'order_warehouse_id' => $this->annex->id,
        ]))->assertSessionHasErrors('order_warehouse_id');

        $other = $this->warehouse('Elsewhere', $this->makeOrganization('Other'));
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form([
            'stock_warehouses' => [$other->id],
        ]))->assertSessionHasErrors('stock_warehouses.0');
    }

    public function test_updating_settings_keeps_credentials_left_blank_and_never_changes_the_store(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();
        $connection = Connection::query()->sole();
        $secret = $connection->credential('webhook_secret');

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.update', $connection), $this->form([
            'name' => 'Renamed',
            'store_url' => 'https://other-store.com',
            'consumer_key' => '',
            'consumer_secret' => '',
            'webhook_secret' => '',
            'stock_source' => 'woocommerce',
            'product_source' => 'inventoros',
            'import_orders' => false,
            'import_statuses' => ['processing'],
            'stock_warehouses' => [$this->main->id],
            'order_warehouse_id' => $this->main->id,
        ]))->assertSessionHasNoErrors();

        $connection->refresh();
        $this->assertSame('Renamed', $connection->name);
        $this->assertSame('https://acme-outdoor.com', $connection->shop_domain);
        $this->assertSame(self::CONSUMER_KEY, $connection->credential('consumer_key'));
        $this->assertSame($secret, $connection->credential('webhook_secret'));
        $this->assertSame('woocommerce', $connection->settings['stock_source']);
        $this->assertSame('inventoros', $connection->settings['product_source']);
        $this->assertFalse($connection->settings['import_orders']);
        $this->assertSame(['processing'], $connection->settings['import_statuses']);
        $this->assertSame([$this->main->id], $connection->settings['stock_warehouses']);
        $this->assertSame(Connection::CONNECTED, $connection->status, 'no credentials changed, no new test');
    }

    public function test_the_page_never_receives_credentials(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();
        $secret = (string) Connection::query()->sole()->credential('webhook_secret');

        $response = $this->actingAs($this->admin)->get('/woocommerce')->assertOk();

        foreach ([self::CONSUMER_KEY, self::CONSUMER_SECRET, $secret] as $value) {
            $this->assertStringNotContainsString($value, $response->getContent());
        }

        $response->assertInertia(fn ($page) => $page
            ->component('Plugin::woocommerce/Overview')
            ->where('connections.0.has_consumer_key', true)
            ->where('connections.0.has_webhook_secret', true)
            ->where('connections.0.health.state', 'healthy')
            ->has('connections.0.health.queue_depth')
            ->has('warehouses', 2));
    }

    public function test_disconnecting_removes_the_webhooks_and_keeps_the_orders_it_imported(): void
    {
        $this->publicSite();
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form(['orders_since' => '2026-01-01']))->assertSessionHasNoErrors();
        $connection = Connection::query()->sole();
        $this->mapCatalog($connection);
        $connection->refresh();
        $this->webhook('order.created', $this->payload('order_created'), [], $connection, $connection->credential('webhook_secret'))->assertOk();
        $this->assertCount(6, $this->woocommerce->webhooks);

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.destroy', $connection))->assertRedirect(route('woocommerce.overview'));

        $this->assertSame([], $this->woocommerce->webhooks, 'the store no longer delivers to Inventoros');
        $this->assertSame(0, Connection::query()->count());
        $this->assertSame(0, Mapping::query()->count());
        $this->assertSame(1, Order::withoutGlobalScopes()->where('source', 'woocommerce')->count());
        $this->assertSame(8, $this->bolt->fresh()->stock);
    }

    public function test_disconnecting_a_store_that_is_down_still_disconnects(): void
    {
        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.store'), $this->form())->assertSessionHasNoErrors();
        $connection = Connection::query()->sole();
        $this->woocommerce->failNext('webhooks', new \Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError('The store had a server error (HTTP 502).'));

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.destroy', $connection))->assertRedirect();

        $this->assertSame(0, Connection::query()->count());
    }
}
