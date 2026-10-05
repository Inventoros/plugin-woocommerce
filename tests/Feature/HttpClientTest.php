<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Support\CostBudget;
use Inventoros\Plugins\WooCommerce\Tests\Fakes\FakeWooCommerceClient;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\HttpWooCommerceClient;
use Inventoros\Plugins\WooCommerce\WooCommerce\Normalizer;

/**
 * The real REST client against the recorded responses: what it sends, how
 * it pages and batches, how it reads each response, and how it reports
 * failures.
 */
final class HttpClientTest extends TestCase
{
    private const BASE = 'https://acme-outdoor.com/wp-json/wc/v3/';

    private const KEY = 'ck_0a1b2c3d4e5f60718293a4b5c6d7e8f901234567';

    private const SECRET = 'cs_f0e1d2c3b4a5968778695a4b3c2d1e0f98765432';

    private function client(bool $queryStringAuth = false): HttpWooCommerceClient
    {
        $budget = CostBudget::for(4242, HttpWooCommerceClient::BURST, HttpWooCommerceClient::RATE);
        $budget->reset();

        return new HttpWooCommerceClient('https://acme-outdoor.com', self::KEY, self::SECRET, $budget, $queryStringAuth);
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function fixture(string $name): array
    {
        return FakeWooCommerceClient::fixture($name);
    }

    public function test_it_reads_the_store_with_basic_auth_over_https(): void
    {
        Http::fake([self::BASE.'system_status*' => Http::response(self::fixture('system_status'))]);

        $store = $this->client()->store();

        $this->assertSame([
            'name' => 'acme-outdoor.com',
            'url' => 'https://acme-outdoor.com',
            'home_url' => 'https://acme-outdoor.com',
            'currency' => 'USD',
            'wc_version' => '9.3.1',
            'wp_version' => '6.8.2',
        ], $store);

        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'system_status'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(self::KEY.':'.self::SECRET))
            && $request->hasHeader('Accept', 'application/json')
            && ! str_contains($request->url(), 'consumer_key'));
    }

    public function test_query_string_auth_sends_the_keys_as_parameters_instead_of_a_header(): void
    {
        Http::fake([self::BASE.'system_status*' => Http::response(self::fixture('system_status'))]);

        $this->client(queryStringAuth: true)->store();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), self::BASE.'system_status?')
            && str_contains($request->url(), 'consumer_key='.self::KEY)
            && str_contains($request->url(), 'consumer_secret='.self::SECRET)
            && ! $request->hasHeader('Authorization'));
    }

    public function test_it_pages_products_by_id_and_reads_the_variations_of_variable_products(): void
    {
        Http::fake([
            self::BASE.'products/102/variations*' => Http::response(self::fixture('variations_102'), 200, ['X-WP-TotalPages' => '1']),
            self::BASE.'products?*&page=1&*' => Http::response(self::fixture('products_page1'), 200, ['X-WP-TotalPages' => '2', 'X-WP-Total' => '6']),
            self::BASE.'products?*&page=2&*' => Http::response(self::fixture('products_page2'), 200, ['X-WP-TotalPages' => '2', 'X-WP-Total' => '6']),
        ]);

        $client = $this->client();
        $first = $client->products(1);
        $second = $client->products(2, '2026-10-01T00:00:00');

        $this->assertTrue($first->hasNextPage());
        $this->assertSame(2, $first->nextPage());
        $this->assertFalse($second->hasNextPage());

        $this->assertSame(['id' => '101', 'product_id' => '101', 'sku' => 'BOLT-1', 'title' => '', 'price' => '4.00', 'manage_stock' => true, 'stock_quantity' => 10, 'stock_status' => 'instock', 'options' => []], $first->items[0]['variants'][0]);
        $this->assertSame('variable', $first->items[1]['type']);
        $this->assertSame(['201', '202'], array_column($first->items[1]['variants'], 'id'));
        $this->assertSame(['id' => '201', 'product_id' => '102', 'sku' => 'TEE-S', 'title' => 'S', 'price' => '15.00', 'manage_stock' => true, 'stock_quantity' => 5, 'stock_status' => 'instock', 'options' => ['Size' => 'S']], $first->items[1]['variants'][0]);
        $this->assertNull($second->items[0]['variants'][0]['sku'], 'an empty SKU is no SKU');
        $this->assertFalse($second->items[0]['variants'][0]['manage_stock']);
        $this->assertSame([], $second->items[3]['variants'], 'a grouped product has nothing to stock');

        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'products?per_page=100&page=1&orderby=id&order=asc');
        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'products?per_page=100&page=2&orderby=id&order=asc&modified_after=2026-10-01T00%3A00%3A00&dates_are_gmt=true');
    }

    public function test_it_reads_orders_with_their_lines_discounts_and_customer(): void
    {
        Http::fake([self::BASE.'orders*' => Http::response(self::fixture('orders'), 200, ['X-WP-TotalPages' => '1'])]);

        $orders = $this->client()->orders(1, null, '2026-10-01T00:00:00');
        $order = $orders->items[0];

        $this->assertSame('501', $order['id']);
        $this->assertSame('#1001', $order['name']);
        $this->assertSame('processing', $order['status']);
        $this->assertSame('Ada Lovelace', $order['customer_name']);
        $this->assertSame('12 Analytical Way, London, N1 9GU, GB', $order['address']);
        $this->assertSame('5.00', $order['shipping']);
        $this->assertSame('1.20', $order['tax']);
        $this->assertSame('2026-10-04T10:00:00Z', $order['updated_at'], 'GMT times are marked UTC');
        $this->assertSame(['id' => '602', 'product_id' => '102', 'variation_id' => '201', 'item_id' => '201', 'sku' => 'TEE-S', 'title' => 'T-shirt - S', 'quantity' => 1, 'price' => '15.00', 'discount' => '1.50'], $order['line_items'][1]);
        $this->assertSame('101', $order['line_items'][0]['item_id'], 'a simple product line is its product');

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'after=2026-10-01T00%3A00%3A00') && str_contains($request->url(), 'dates_are_gmt=true'));
    }

    public function test_a_webhook_order_and_an_api_order_normalize_identically(): void
    {
        Http::fake([self::BASE.'orders*' => Http::response(self::fixture('orders'), 200)]);
        $fromApi = $this->client()->orders()->items[0];

        $fromWebhook = Normalizer::order(json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/webhooks/order_created.json'), true));

        $this->assertSame($fromApi, $fromWebhook);
    }

    public function test_stock_goes_through_the_batch_endpoints_per_parent_in_chunks_of_one_hundred(): void
    {
        Http::fake([
            self::BASE.'products/batch' => fn (Request $request) => Http::response(['update' => array_map(fn ($item) => ['id' => $item['id']], $request->data()['update'])]),
            self::BASE.'products/102/variations/batch' => Http::response(self::fixture('batch_variations')),
        ]);

        $simple = array_map(fn ($i) => ['id' => (string) (1000 + $i), 'parent_id' => null, 'stock_quantity' => $i], range(1, 150));

        $failures = $this->client()->setStock(array_merge($simple, [
            ['id' => '201', 'parent_id' => '102', 'stock_quantity' => 6],
            ['id' => '202', 'parent_id' => '102', 'stock_quantity' => 4],
        ]));

        $this->assertSame([], $failures);
        $batches = collect(Http::recorded())->map(fn ($pair) => $pair[0]);
        $this->assertSame(2, $batches->filter(fn (Request $r) => $r->url() === self::BASE.'products/batch')->count(), '150 items, two requests');
        $this->assertSame(100, count($batches->first(fn (Request $r) => $r->url() === self::BASE.'products/batch')->data()['update']));

        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'products/102/variations/batch'
            && $request->method() === 'POST'
            && $request->data() === ['update' => [['id' => 201, 'stock_quantity' => 6], ['id' => 202, 'stock_quantity' => 4]]]);
    }

    public function test_an_item_refused_inside_a_batch_is_returned_as_a_failure(): void
    {
        Http::fake([self::BASE.'products/batch' => Http::response(self::fixture('batch_partial'))]);

        $failures = $this->client()->setStock([
            ['id' => '101', 'parent_id' => null, 'stock_quantity' => 12],
            ['id' => '999', 'parent_id' => null, 'stock_quantity' => 1],
        ]);

        $this->assertSame(['999' => 'Invalid ID.'], $failures);
    }

    public function test_names_and_prices_are_updated_on_the_product_and_prices_on_variations(): void
    {
        Http::fake(['*' => Http::response(['update' => [['id' => 1]]])]);

        $this->client()->updateProducts([
            ['id' => '101', 'parent_id' => null, 'name' => 'Hex bolt', 'regular_price' => '4.00'],
            ['id' => '201', 'parent_id' => '102', 'name' => 'ignored for a variation', 'regular_price' => '15.00'],
        ]);

        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'products/batch'
            && $request->data() === ['update' => [['id' => 101, 'name' => 'Hex bolt', 'regular_price' => '4.00']]]);
        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'products/102/variations/batch'
            && $request->data() === ['update' => [['id' => 201, 'regular_price' => '15.00']]]);
    }

    public function test_webhooks_are_listed_created_with_their_secret_and_deleted_for_good(): void
    {
        Http::fake([
            self::BASE.'webhooks/11*' => Http::response(['id' => 11], 200),
            self::BASE.'webhooks?*' => Http::response(self::fixture('webhooks'), 200, ['X-WP-TotalPages' => '1']),
            self::BASE.'webhooks' => Http::response(self::fixture('webhook_created'), 201),
        ]);

        $client = $this->client();
        $listed = $client->webhooks();
        $id = $client->createWebhook('order.created', 'https://inventory.example.com/webhooks/plugins/woocommerce/1', 'shh-secret', 'Inventoros: order.created');
        $client->deleteWebhook('11');

        $this->assertSame(['11', '12'], array_column($listed, 'id'));
        $this->assertSame('31', $id);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::BASE.'webhooks'
            && $request['secret'] === 'shh-secret' && $request['status'] === 'active' && $request['topic'] === 'order.created');
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === self::BASE.'webhooks/11?force=true');
    }

    public function test_a_missing_single_record_is_null_not_an_error(): void
    {
        Http::fake(['*' => Http::response(['code' => 'woocommerce_rest_shop_order_invalid_id', 'message' => 'Invalid ID.', 'data' => ['status' => 404]], 404)]);

        $this->assertNull($this->client()->order('9'));
        $this->assertNull($this->client()->product('9'));
    }

    public function test_failures_are_classified_with_a_way_forward_and_never_echo_the_keys(): void
    {
        $cases = [
            [PermanentError::class, true, 'Check the key and secret'],
            [PermanentError::class, true, 'needs Read/Write permission'],
            [PermanentError::class, false, 'permalinks'],
            [TransientError::class, null, 'server error'],
            [PermanentError::class, false, 'Invalid parameter(s): stock_quantity'],
            [TransientError::class, null, 'not JSON'],
            [PermanentError::class, false, 'redirected the API request (HTTP 301) to https://www.acme-outdoor.com/'],
        ];

        Http::fake(['*' => Http::sequence()
            ->push(self::fixture('error_cannot_view'), 401)
            ->push(self::fixture('error_cannot_create'), 401)
            ->push(self::fixture('error_no_route'), 404)
            ->push('<html>Bad gateway</html>', 502)
            ->push(['code' => 'rest_invalid_param', 'message' => 'Invalid parameter(s): stock_quantity ('.self::KEY.')'], 400)
            ->push('<html>Under maintenance</html>', 200)
            ->push('', 301, ['Location' => 'https://www.acme-outdoor.com/wp-json/wc/v3/system_status?consumer_key='.self::KEY])]);

        foreach ($cases as [$class, $authentication, $message]) {
            try {
                $this->client()->store();
                $this->fail("expected {$class}");
            } catch (PermanentError|TransientError $error) {
                $this->assertInstanceOf($class, $error);
                $this->assertStringContainsString($message, $error->getMessage());
                $this->assertStringNotContainsString(self::KEY, $error->getMessage());
                $this->assertStringNotContainsString(self::SECRET, $error->getMessage());

                if ($authentication !== null) {
                    $this->assertSame($authentication, $error->authentication);
                }
            }
        }
    }

    public function test_redirects_are_never_followed(): void
    {
        Http::fake([
            self::BASE.'system_status' => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data']),
            '*' => Http::response(['should' => 'not be reached']),
        ]);

        try {
            $this->client()->store();
            $this->fail('expected a refusal');
        } catch (PermanentError $error) {
            $this->assertStringContainsString('redirected', $error->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_the_factory_refuses_a_store_that_resolves_to_a_private_address(): void
    {
        Http::fake();
        $connection = new Connection(['shop_domain' => 'https://acme-outdoor.com', 'credentials' => ['consumer_key' => self::KEY, 'consumer_secret' => self::SECRET]]);
        $connection->id = 77;

        foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '::1', 'fd00::1'] as $address) {
            $this->dns->answers['acme-outdoor.com'] = ['93.184.215.14', $address];

            try {
                (new ClientFactory($this->dns))->make($connection);
                $this->fail("expected {$address} to be refused");
            } catch (PermanentError $error) {
                $this->assertStringContainsString('private or reserved', $error->getMessage());
            }
        }

        $this->dns->answers['acme-outdoor.com'] = [];
        $this->expectException(TransientError::class);
        (new ClientFactory($this->dns))->make($connection);
    }

    public function test_the_factory_needs_both_keys(): void
    {
        $connection = new Connection(['shop_domain' => 'https://acme-outdoor.com', 'credentials' => ['consumer_key' => self::KEY]]);
        $connection->id = 78;

        try {
            (new ClientFactory($this->dns))->make($connection);
            $this->fail('expected a refusal');
        } catch (PermanentError $error) {
            $this->assertTrue($error->authentication);
        }
    }
}
