<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\RetryDecision;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\RetryPolicy;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Kit\Support\CostBudget;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Tests\Concerns\WooCommerceWorld;
use Inventoros\Plugins\WooCommerce\Tests\Fakes\FakeWooCommerceClient;
use Inventoros\Plugins\WooCommerce\Tests\TestCase;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\HttpWooCommerceClient;

/**
 * Rate limits (429, 503 with Retry-After, the local request budget), 5xx
 * retries with backoff then dead-letter, permanent failures, and the
 * circuit breaker, through the real HTTP client against faked store
 * responses.
 */
final class RetryAndRateLimitTest extends TestCase
{
    use WooCommerceWorld;

    private const BATCH = 'https://acme-outdoor.com/wp-json/wc/v3/products/batch';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->mapCatalog();

        // The real client (and DNS guard), against faked HTTP responses.
        $this->app->instance(ClientFactory::class, new ClientFactory($this->dns));
        CostBudget::for($this->store->id)->reset();
        app(Outbox::class)->put($this->store, InventoryPush::KIND, 'p'.$this->bolt->id);
    }

    private function push(int $attempt = 1, int $throttles = 0): void
    {
        $job = new PushInventory($this->store->id);
        $job->attempt = $attempt;
        $job->throttles = $throttles;
        $job->handle();
    }

    public function test_a_429_waits_for_retry_after_without_using_an_attempt(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response(['code' => 'too_many_requests', 'message' => 'Slow down.'], 429, ['Retry-After' => '7'])]);

        $this->push();

        Queue::assertPushed(PushInventory::class, function (PushInventory $job) {
            return $job->attempt === 1 && $job->throttles === 1
                && abs(now()->diffInSeconds($job->delay, false) - 7) <= 1;
        });
        $this->assertSame(0, DeadLetter::query()->count());
        $this->assertSame(0, $this->store->fresh()->consecutive_failures, 'a rate limit is not a failure');
        $this->assertSame(1, OutboxEntry::query()->count());
    }

    public function test_a_503_with_retry_after_is_a_rate_limit_too(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response('<html>Service unavailable</html>', 503, ['Retry-After' => '30'])]);

        $this->push();

        Queue::assertPushed(PushInventory::class, fn (PushInventory $job) => $job->throttles === 1 && $job->attempt === 1
            && abs(now()->diffInSeconds($job->delay, false) - 30) <= 1);
        $this->assertSame(0, $this->store->fresh()->consecutive_failures);
    }

    public function test_after_the_wait_the_push_goes_through_with_the_keys(): void
    {
        Http::fake([self::BATCH => Http::sequence()
            ->push(['code' => 'too_many_requests'], 429, ['Retry-After' => '1'])
            ->push(FakeWooCommerceClient::fixture('batch_products'), 200)]);

        $this->push();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode(self::CONSUMER_KEY.':'.self::CONSUMER_SECRET))
            && $request->data() === ['update' => [['id' => 101, 'stock_quantity' => 10]]]);
        $this->assertSame(0, OutboxEntry::query()->count());
    }

    public function test_an_empty_request_budget_waits_before_sending_anything(): void
    {
        Queue::fake();
        Http::fake();
        CostBudget::for($this->store->id, HttpWooCommerceClient::BURST, HttpWooCommerceClient::RATE)->observe(0);

        $this->push();

        Http::assertNothingSent();
        Queue::assertPushed(PushInventory::class, fn (PushInventory $job) => $job->throttles === 1);
    }

    public function test_a_5xx_without_retry_after_is_retried_with_backoff(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response('upstream error', 502)]);

        $this->push();

        Queue::assertPushed(PushInventory::class, fn (PushInventory $job) => $job->attempt === 2
            && abs(now()->diffInSeconds($job->delay, false) - 15) <= 1);
        $this->assertSame(1, $this->store->fresh()->consecutive_failures);
        $this->assertSame(0, DeadLetter::query()->count());
    }

    public function test_the_last_5xx_attempt_is_dead_lettered_and_announced(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response('upstream error', 503)]);
        $failed = [];
        add_action('woocommerce_sync_failed', function ($connection, $letter) use (&$failed) {
            $failed[] = $letter->id;
        });

        $this->push(attempt: 5);

        Queue::assertNotPushed(PushInventory::class);
        $letter = DeadLetter::query()->sole();
        $this->assertSame('push_inventory', $letter->kind);
        $this->assertSame(5, $letter->attempts);
        $this->assertStringContainsString('HTTP 503', $letter->error);
        $this->assertSame([$letter->id], $failed);
        $this->assertSame(1, OutboxEntry::query()->count(), 'the work is kept');
    }

    public function test_rejected_keys_stop_the_connection_at_once_without_leaking_them(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response(FakeWooCommerceClient::fixture('error_cannot_view'), 401)]);

        $this->push();

        Queue::assertNotPushed(PushInventory::class);
        $store = $this->store->fresh();
        $this->assertSame(Connection::ERROR, $store->status);
        $this->assertStringContainsString('refused the API key', $store->last_error);
        $this->assertStringNotContainsString(self::CONSUMER_KEY, $store->last_error);
        $this->assertStringNotContainsString(self::CONSUMER_SECRET, $store->last_error);
        $this->assertSame(1, DeadLetter::query()->count());
    }

    public function test_a_read_only_key_says_it_needs_read_write(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response(FakeWooCommerceClient::fixture('error_cannot_create'), 401)]);

        $this->push();

        $this->assertStringContainsString('Read/Write', $this->store->fresh()->last_error);
    }

    public function test_a_validation_error_is_permanent_and_the_connection_stays_up(): void
    {
        Queue::fake();
        Http::fake([self::BATCH => Http::response(['code' => 'rest_invalid_param', 'message' => 'Invalid parameter(s): update'], 400)]);

        $this->push();

        Queue::assertNotPushed(PushInventory::class);
        $this->assertStringContainsString('Invalid parameter(s)', DeadLetter::query()->sole()->error);
        $this->assertSame(Connection::CONNECTED, $this->store->fresh()->status);
    }

    public function test_five_failures_in_a_row_open_the_circuit_and_a_success_or_resume_closes_it(): void
    {
        $health = app(ConnectionHealth::class);

        foreach (range(1, 5) as $i) {
            $health->recordFailure($this->store->refresh(), 'HTTP 503');
        }

        $store = $this->store->fresh();
        $this->assertTrue($store->isPaused());
        $this->assertFalse($store->canSync());
        $this->assertSame('paused', $health->state($store));

        // While paused nothing is sent; the work waits.
        Http::fake();
        $this->push();
        Http::assertNothingSent();
        $this->assertSame(1, OutboxEntry::query()->count());

        $this->actingAs($this->admin)->post(route('woocommerce.actions.connections.resume', $store))->assertRedirect();
        $this->assertTrue($this->store->fresh()->canSync());
    }

    public function test_the_retry_policy(): void
    {
        $policy = new RetryPolicy;

        $this->assertSame(RetryDecision::RETRY, $policy->decide(new TransientError('x'), 1, 0)->action);
        $this->assertSame([15, 60, 240, 900], [$policy->delayBefore(2), $policy->delayBefore(3), $policy->delayBefore(4), $policy->delayBefore(5)]);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new TransientError('x'), 5, 0)->action);
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new PermanentError('x'), 1, 0)->action);
        $this->assertSame(RetryDecision::RETRY, $policy->decide(new \RuntimeException('bug'), 1, 0)->action);

        $throttle = $policy->decide(new RateLimited('x', 12), 5, 3);
        $this->assertSame(RetryDecision::THROTTLE, $throttle->action, 'a rate limit on the last attempt still waits');
        $this->assertSame(12, $throttle->delay);
        $this->assertSame(900, $policy->decide(new RateLimited('x', 99999), 1, 0)->delay, 'capped');
        $this->assertSame(RetryDecision::DEAD_LETTER, $policy->decide(new RateLimited('x', 1), 1, 30)->action);
    }
}
