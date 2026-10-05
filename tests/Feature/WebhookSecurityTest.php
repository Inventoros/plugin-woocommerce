<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use App\Models\Order\Order;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Webhooks\HmacSignature;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;

/**
 * The webhook endpoint refuses anything not signed by the connection's own
 * secret for its own store, stores nothing it refused, and answers
 * WooCommerce's ping without storing it.
 */
final class WebhookSecurityTest extends TestCase
{
    use WooCommerceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, WebhookInboxEntry::query()->count(), 'a refused delivery is never stored');
        $this->assertSame(0, Order::withoutGlobalScopes()->count());
        $this->assertSame(10, $this->bolt->fresh()->stock);
    }

    /**
     * @param  array<string, string>  $server
     */
    private function raw(string $body, array $server = []): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/webhooks/plugins/woocommerce/'.$this->store->id, [], [], [], array_merge(['CONTENT_TYPE' => 'application/json'], $server), $body);
    }

    public function test_a_wrong_signature_is_rejected(): void
    {
        $this->webhook('order.created', $this->payload('order_created'), [], null, 'not-the-secret')->assertStatus(401);

        $this->assertNothingStored();
    }

    public function test_a_missing_signature_is_rejected(): void
    {
        $this->raw((string) json_encode($this->payload('order_created')), [
            'HTTP_X_WC_WEBHOOK_TOPIC' => 'order.created',
            'HTTP_X_WC_WEBHOOK_SOURCE' => self::STORE_URL.'/',
        ])->assertStatus(401);

        $this->assertNothingStored();
    }

    public function test_a_body_changed_after_signing_is_rejected(): void
    {
        $body = (string) json_encode($this->payload('order_created'));
        $signature = HmacSignature::sign($body, self::SECRET);
        $tampered = str_replace('"quantity":2', '"quantity":1', $body);

        $this->raw($tampered, [
            'HTTP_X_WC_WEBHOOK_TOPIC' => 'order.created',
            'HTTP_X_WC_WEBHOOK_SOURCE' => self::STORE_URL.'/',
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => $signature,
        ])->assertStatus(401);

        $this->assertNothingStored();
    }

    public function test_a_hex_signature_is_not_accepted_for_a_base64_one(): void
    {
        $body = (string) json_encode($this->payload('order_created'));

        $this->raw($body, [
            'HTTP_X_WC_WEBHOOK_TOPIC' => 'order.created',
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => HmacSignature::sign($body, self::SECRET, HmacSignature::HEX),
        ])->assertStatus(401);

        $this->assertNothingStored();
    }

    public function test_a_delivery_from_another_store_is_rejected(): void
    {
        $this->webhook('order.created', $this->payload('order_created'), ['X-WC-Webhook-Source' => 'https://other-store.com/'])->assertStatus(401);

        $this->assertNothingStored();
    }

    public function test_the_www_form_of_the_store_address_is_the_same_store(): void
    {
        $this->webhook('order.created', $this->payload('order_created'), ['X-WC-Webhook-Source' => 'https://www.acme-outdoor.com/'])->assertOk();

        $this->assertSame(1, Order::withoutGlobalScopes()->count());
    }

    public function test_the_ping_woocommerce_sends_when_a_webhook_is_saved_is_answered_and_not_stored(): void
    {
        $this->call('POST', '/webhooks/plugins/woocommerce/'.$this->store->id, [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], 'webhook_id=31')->assertOk();

        $this->assertNothingStored();
    }

    public function test_an_unknown_connection_is_not_found(): void
    {
        $this->call('POST', '/webhooks/plugins/woocommerce/999999', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();
    }

    public function test_a_disconnected_connection_accepts_nothing(): void
    {
        $this->store->forceFill(['status' => Connection::DISCONNECTED])->save();

        $this->webhook('order.created', $this->payload('order_created'))->assertNotFound();

        $this->assertNothingStored();
    }

    public function test_the_endpoint_needs_no_session_or_csrf_token_but_only_accepts_post(): void
    {
        $this->get('/webhooks/plugins/woocommerce/'.$this->store->id)->assertStatus(405);
        $this->webhook('order.created', $this->payload('order_created'))->assertOk();
    }

    public function test_an_unhandled_topic_is_acknowledged_without_being_stored(): void
    {
        $this->webhook('customer.created', ['id' => 1])->assertOk();

        $this->assertSame(0, WebhookInboxEntry::query()->count());
    }

    public function test_a_signed_body_that_is_not_json_is_refused(): void
    {
        $this->webhook('order.created', 'not json')->assertStatus(400);

        $this->assertNothingStored();
    }
}
