<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Fakes;

use Inventoros\Plugins\WooCommerce\WooCommerce\Normalizer;
use Inventoros\Plugins\WooCommerce\WooCommerce\Page;
use Inventoros\Plugins\WooCommerce\WooCommerce\WooCommerceClient;
use Throwable;

/**
 * A WooCommerce store in memory, loaded from the recorded REST responses in
 * tests/Fixtures/rest and read through the same Normalizer as the real
 * client. Records every call; failures can be scripted per method, and
 * batch items can be refused per id (a partial batch failure).
 */
final class FakeWooCommerceClient implements WooCommerceClient
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $calls = [];

    /** @var array<int, array<int, array{id: string, parent_id: string|null, stock_quantity: int}>> one entry per setStock() call */
    public array $pushes = [];

    /** @var array<int, array<int, array<string, mixed>>> one entry per updateProducts() call */
    public array $productUpdates = [];

    /** @var array<string, string> item id => message: refused inside a batch */
    public array $refuse = [];

    /** @var array<string, array<int, Throwable>> */
    private array $failures = [];

    /** @var array<string, mixed> */
    public array $store;

    /** @var array<int, array<int, array<string, mixed>>> product pages, normalized */
    public array $productPages = [];

    /** @var array<int, array<string, mixed>> */
    public array $orders = [];

    /** @var array<int, array{id: string, name: string, topic: string, delivery_url: string, status: string, secret?: string}> */
    public array $webhooks = [];

    private int $nextWebhookId = 900;

    public function __construct()
    {
        $status = self::fixture('system_status');
        $this->store = [
            'name' => 'acme-outdoor.com',
            'url' => $status['environment']['site_url'],
            'home_url' => $status['environment']['home_url'],
            'currency' => $status['settings']['currency'],
            'wc_version' => $status['environment']['version'],
            'wp_version' => $status['environment']['wp_version'],
        ];

        $variations = self::fixture('variations_102');

        foreach (['products_page1', 'products_page2'] as $page) {
            $this->productPages[] = array_map(
                fn (array $product) => Normalizer::product($product, $product['type'] === 'variable' ? $variations : []),
                self::fixture($page),
            );
        }

        $this->orders = array_map([Normalizer::class, 'order'], self::fixture('orders'));
    }

    /**
     * @return array<int|string, mixed>
     */
    public static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/rest/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Throw these, one per call, before $method succeeds again.
     */
    public function failNext(string $method, Throwable ...$errors): self
    {
        $this->failures[$method] = array_merge($this->failures[$method] ?? [], $errors);

        return $this;
    }

    public function callsTo(string $method): int
    {
        return count(array_filter($this->calls, fn (array $call) => $call[0] === $method));
    }

    /**
     * The last quantity pushed per item id.
     *
     * @return array<string, int>
     */
    public function pushedQuantities(): array
    {
        $out = [];

        foreach ($this->pushes as $push) {
            foreach ($push as $item) {
                $out[(string) $item['id']] = $item['stock_quantity'];
            }
        }

        return $out;
    }

    public function store(): array
    {
        $this->record(__FUNCTION__, []);

        return $this->store;
    }

    public function products(int $page = 1, ?string $modifiedAfter = null): Page
    {
        $this->record(__FUNCTION__, [$page, $modifiedAfter]);

        $items = $this->productPages[$page - 1] ?? [];

        if ($modifiedAfter !== null) {
            $items = array_values(array_filter($items, fn ($p) => strtotime((string) $p['updated_at']) >= strtotime($modifiedAfter.'Z')));
        }

        return new Page($items, $page, max(1, count($this->productPages)));
    }

    public function product(string $id): ?array
    {
        $this->record(__FUNCTION__, [$id]);

        foreach ($this->productPages as $page) {
            foreach ($page as $product) {
                if ($product['id'] === $id) {
                    return $product;
                }
            }
        }

        return null;
    }

    public function orders(int $page = 1, ?string $modifiedAfter = null, ?string $createdAfter = null): Page
    {
        $this->record(__FUNCTION__, [$page, $modifiedAfter, $createdAfter]);

        $items = $this->orders;

        if ($modifiedAfter !== null) {
            $items = array_values(array_filter($items, fn ($o) => strtotime((string) $o['updated_at']) >= strtotime($modifiedAfter.'Z')));
        }

        if ($createdAfter !== null) {
            $items = array_values(array_filter($items, fn ($o) => strtotime((string) $o['created_at']) >= strtotime($createdAfter.'Z')));
        }

        return new Page($items, $page, 1);
    }

    public function order(string $id): ?array
    {
        $this->record(__FUNCTION__, [$id]);

        foreach ($this->orders as $order) {
            if ($order['id'] === $id) {
                return $order;
            }
        }

        return null;
    }

    public function setStock(array $items): array
    {
        $this->record(__FUNCTION__, [$items]);
        $this->pushes[] = $items;

        return $this->refused($items);
    }

    public function updateProducts(array $items): array
    {
        $this->record(__FUNCTION__, [$items]);
        $this->productUpdates[] = $items;

        return $this->refused($items);
    }

    public function webhooks(): array
    {
        $this->record(__FUNCTION__, []);

        return array_values($this->webhooks);
    }

    public function createWebhook(string $topic, string $deliveryUrl, string $secret, string $name): string
    {
        $this->record(__FUNCTION__, [$topic, $deliveryUrl, $secret, $name]);

        $id = (string) $this->nextWebhookId++;
        $this->webhooks[$id] = ['id' => $id, 'name' => $name, 'topic' => $topic, 'delivery_url' => $deliveryUrl, 'status' => 'active', 'secret' => $secret];

        return $id;
    }

    public function deleteWebhook(string $id): void
    {
        $this->record(__FUNCTION__, [$id]);

        unset($this->webhooks[$id]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, string>
     */
    private function refused(array $items): array
    {
        $failures = [];

        foreach ($items as $item) {
            if (isset($this->refuse[(string) $item['id']])) {
                $failures[(string) $item['id']] = $this->refuse[(string) $item['id']];
            }
        }

        return $failures;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function record(string $method, array $args): void
    {
        $this->calls[] = [$method, $args];

        if (($this->failures[$method] ?? []) !== []) {
            throw array_shift($this->failures[$method]);
        }
    }
}
