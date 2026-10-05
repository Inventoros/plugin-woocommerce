<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use App\Models\Role;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Plugins\PluginWebhookEventRegistry;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Support\Permissions;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/**
 * The woocommerce_sync_status MCP tool and the woocommerce.order_imported and
 * woocommerce.sync_failed webhook events.
 */
final class McpAndEventsTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? (object) [] : $params,
        ])->assertOk();
    }

    /**
     * @return array<int, string>
     */
    private function toolNames(): array
    {
        $names = [];
        $cursor = null;
        $pages = 0;

        do {
            $response = $this->rpc('tools/list', $cursor === null ? [] : ['cursor' => $cursor]);
            $names = array_merge($names, collect($response->json('result.tools'))->pluck('name')->all());
            $cursor = $response->json('result.nextCursor');
        } while ($cursor !== null && ++$pages < 20);

        return $names;
    }

    public function test_the_status_tool_reports_this_organizations_connections(): void
    {
        $viewer = $this->worker([Permissions::VIEW]);
        Sanctum::actingAs($viewer, ['*']);
        $this->connect([], $this->makeOrganization('Other'), null, 'https://other-store.com');

        $this->assertContains('woocommerce_sync_status', $this->toolNames());

        $response = $this->rpc('tools/call', ['name' => 'woocommerce_sync_status', 'arguments' => (object) []]);
        $payload = json_decode((string) $response->json('result.content.0.text'), true);

        $this->assertCount(1, $payload['connections']);
        $this->assertSame('https://acme-outdoor.com', $payload['connections'][0]['store_url']);
        $this->assertSame('healthy', $payload['connections'][0]['state']);
        $this->assertArrayHasKey('queue_depth', $payload['connections'][0]);
        $this->assertArrayHasKey('error_rate', $payload['connections'][0]);
        $this->assertStringNotContainsString(self::CONSUMER_KEY, (string) $response->getContent());
        $this->assertStringNotContainsString(self::CONSUMER_SECRET, (string) $response->getContent());
    }

    public function test_the_status_tool_is_hidden_from_users_without_the_permission(): void
    {
        Sanctum::actingAs($this->worker(['view_products']), ['*']);

        $this->assertNotContains('woocommerce_sync_status', $this->toolNames());
    }

    public function test_both_webhook_events_are_registered(): void
    {
        $registry = app(PluginWebhookEventRegistry::class);

        $this->assertTrue($registry->has('woocommerce.order_imported'));
        $this->assertTrue($registry->has('woocommerce.sync_failed'));
    }

    public function test_an_imported_order_is_announced_to_subscribed_webhooks(): void
    {
        Queue::fake([WebhookDeliveryJob::class]);
        $this->subscribe(['woocommerce.order_imported']);

        $this->webhook('order.created', $this->payload('order_created'))->assertOk();

        $delivery = WebhookDelivery::query()->where('event', 'woocommerce.order_imported')->sole();
        $this->assertSame('501', $delivery->payload['data']['woocommerce_order_id']);
        $this->assertSame('1001', $delivery->payload['data']['woocommerce_order_number']);
        $this->assertSame('processing', $delivery->payload['data']['woocommerce_status']);
        $this->assertSame('https://acme-outdoor.com', $delivery->payload['data']['store_url']);
        Queue::assertPushed(WebhookDeliveryJob::class);
    }

    public function test_a_failure_that_gives_up_is_announced(): void
    {
        Queue::fake([WebhookDeliveryJob::class]);
        $this->subscribe(['woocommerce.sync_failed']);
        $this->woocommerce->failNext('order', new PermanentError('WooCommerce order 9 no longer exists.'));

        dispatch(new \Inventoros\Plugins\WooCommerce\Jobs\ImportOrder($this->store->id, '9'));

        $delivery = WebhookDelivery::query()->where('event', 'woocommerce.sync_failed')->sole();
        $this->assertSame('import_order', $delivery->payload['data']['kind']);
        $this->assertStringContainsString('no longer exists', $delivery->payload['data']['error']);
    }

    /**
     * @param  array<int, string>  $events
     */
    private function subscribe(array $events): void
    {
        Webhook::create([
            'organization_id' => $this->organization->id,
            'created_by' => $this->admin->id,
            'name' => 'Ops',
            'url' => 'https://hooks.example.com/inventoros',
            'events' => $events,
            'is_active' => true,
        ]);
    }
}
