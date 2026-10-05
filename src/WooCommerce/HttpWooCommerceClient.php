<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\RateLimited;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError;
use Inventoros\Plugins\WooCommerce\Kit\Support\CostBudget;
use Inventoros\Plugins\WooCommerce\Kit\Support\RetryAfter;

/**
 * WooCommerceClient over the WooCommerce REST API v3.
 *
 * Authentication: the consumer key and secret as HTTP Basic auth over
 * HTTPS (WooCommerce's documented method), or, for hosts whose web server
 * drops the Authorization header, as consumer_key and consumer_secret
 * query parameters (still HTTPS only). Never logged: errors carry no
 * request, and the key and secret are scrubbed from any message.
 *
 * Rate limits: WooCommerce publishes none, but hosts and firewalls do.
 * Requests are paced by a local budget (CostBudget, BURST requests,
 * refilled at RATE per second); a 429, or a 503 with Retry-After, raises
 * RateLimited with the wait, and the job re-queues itself instead of
 * sleeping in a worker.
 *
 * Pagination: per_page and page, with the X-WP-TotalPages header; lists
 * are ordered by id so a page boundary never moves while a sync reads.
 *
 * Safety: redirects are never followed (a redirect to another address is
 * refused with the address to use instead), and when the factory resolved
 * the host to a checked public address, the connection is pinned to it.
 */
final class HttpWooCommerceClient implements WooCommerceClient
{
    /** Requests in a burst, and the steady rate per second, per store. */
    public const BURST = 20.0;

    public const RATE = 4.0;

    private const ORDER_PAGE_SIZE = 50;

    public function __construct(
        private readonly string $storeUrl,
        private readonly string $consumerKey,
        private readonly string $consumerSecret,
        private readonly CostBudget $budget,
        private readonly bool $queryStringAuth = false,
        private readonly ?string $pinnedAddress = null,
        private readonly int $timeout = 30,
    ) {}

    public function store(): array
    {
        $status = $this->json($this->get('system_status'));
        $environment = is_array($status['environment'] ?? null) ? $status['environment'] : [];
        $settings = is_array($status['settings'] ?? null) ? $status['settings'] : [];

        $home = (string) ($environment['home_url'] ?? $environment['site_url'] ?? $this->storeUrl);

        return [
            'name' => (string) ($environment['site_title'] ?? StoreUrl::label($home)),
            'url' => (string) ($environment['site_url'] ?? $home),
            'home_url' => $home,
            'currency' => strtoupper((string) ($settings['currency'] ?? '')),
            'wc_version' => isset($environment['version']) ? (string) $environment['version'] : null,
            'wp_version' => isset($environment['wp_version']) ? (string) $environment['wp_version'] : null,
        ];
    }

    public function products(int $page = 1, ?string $modifiedAfter = null): Page
    {
        $response = $this->get('products', array_filter([
            'per_page' => self::PAGE_SIZE,
            'page' => max(1, $page),
            'orderby' => 'id',
            'order' => 'asc',
            'modified_after' => $modifiedAfter,
            'dates_are_gmt' => $modifiedAfter === null ? null : 'true',
        ], fn ($value) => $value !== null));

        $items = [];

        foreach ($this->list($response) as $product) {
            $items[] = $this->withVariations($product);
        }

        return new Page($items, max(1, $page), $this->totalPages($response));
    }

    public function product(string $id): ?array
    {
        $response = $this->get('products/'.rawurlencode($id), [], allowMissing: true);

        if ($response === null) {
            return null;
        }

        $product = $this->json($response);

        if ((int) ($product['parent_id'] ?? 0) > 0) {
            return Normalizer::product($product);
        }

        return $this->withVariations($product);
    }

    public function orders(int $page = 1, ?string $modifiedAfter = null, ?string $createdAfter = null): Page
    {
        $response = $this->get('orders', array_filter([
            'per_page' => self::ORDER_PAGE_SIZE,
            'page' => max(1, $page),
            'orderby' => 'id',
            'order' => 'asc',
            'modified_after' => $modifiedAfter,
            'after' => $createdAfter,
            'dates_are_gmt' => ($modifiedAfter ?? $createdAfter) === null ? null : 'true',
        ], fn ($value) => $value !== null));

        return new Page(
            array_map([Normalizer::class, 'order'], $this->list($response)),
            max(1, $page),
            $this->totalPages($response),
        );
    }

    public function order(string $id): ?array
    {
        $response = $this->get('orders/'.rawurlencode($id), [], allowMissing: true);

        return $response === null ? null : Normalizer::order($this->json($response));
    }

    public function setStock(array $items): array
    {
        return $this->batch(array_map(fn (array $item) => [
            'id' => (string) $item['id'],
            'parent_id' => $item['parent_id'] ?? null,
            'fields' => ['stock_quantity' => (int) $item['stock_quantity']],
        ], $items));
    }

    public function updateProducts(array $items): array
    {
        return $this->batch(array_map(function (array $item) {
            $fields = [];

            if (isset($item['name']) && ($item['parent_id'] ?? null) === null) {
                $fields['name'] = (string) $item['name'];
            }

            if (isset($item['regular_price'])) {
                $fields['regular_price'] = (string) $item['regular_price'];
            }

            return ['id' => (string) $item['id'], 'parent_id' => $item['parent_id'] ?? null, 'fields' => $fields];
        }, $items));
    }

    public function webhooks(): array
    {
        $webhooks = [];
        $page = 1;

        do {
            $response = $this->get('webhooks', ['per_page' => self::PAGE_SIZE, 'page' => $page]);

            foreach ($this->list($response) as $webhook) {
                $webhooks[] = [
                    'id' => (string) ($webhook['id'] ?? ''),
                    'name' => (string) ($webhook['name'] ?? ''),
                    'topic' => (string) ($webhook['topic'] ?? ''),
                    'delivery_url' => (string) ($webhook['delivery_url'] ?? ''),
                    'status' => (string) ($webhook['status'] ?? ''),
                ];
            }

            $page++;
        } while ($page <= $this->totalPages($response) && $page <= 20);

        return $webhooks;
    }

    public function createWebhook(string $topic, string $deliveryUrl, string $secret, string $name): string
    {
        $webhook = $this->json($this->send('post', 'webhooks', [
            'name' => $name,
            'topic' => $topic,
            'delivery_url' => $deliveryUrl,
            'secret' => $secret,
            'status' => 'active',
        ]));

        $id = (string) ($webhook['id'] ?? '');

        if ($id === '') {
            throw new PermanentError("WooCommerce did not return an id for the {$topic} webhook.");
        }

        return $id;
    }

    public function deleteWebhook(string $id): void
    {
        $this->send('delete', 'webhooks/'.rawurlencode($id), ['force' => 'true'], allowMissing: true);
    }

    /**
     * A product with its variations read (variable products), normalized.
     *
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private function withVariations(array $product): array
    {
        if (strtolower((string) ($product['type'] ?? '')) !== 'variable') {
            return Normalizer::product($product);
        }

        $variations = [];
        $page = 1;

        do {
            $response = $this->get('products/'.rawurlencode((string) $product['id']).'/variations', [
                'per_page' => self::PAGE_SIZE,
                'page' => $page,
                'orderby' => 'id',
                'order' => 'asc',
            ]);

            $variations = array_merge($variations, $this->list($response));
            $page++;
        } while ($page <= $this->totalPages($response) && $page <= 20);

        return Normalizer::product($product, $variations);
    }

    /**
     * Send updates through the batch endpoints: products/batch for simple
     * products, products/{parent}/variations/batch per parent for
     * variations, BATCH_LIMIT items per request.
     *
     * @param  array<int, array{id: string, parent_id: string|null, fields: array<string, mixed>}>  $items
     * @return array<string, string> failed items: id => message
     */
    private function batch(array $items): array
    {
        $groups = [];

        foreach ($items as $item) {
            if ($item['fields'] === []) {
                continue;
            }

            $endpoint = $item['parent_id'] === null
                ? 'products/batch'
                : 'products/'.rawurlencode((string) $item['parent_id']).'/variations/batch';

            $groups[$endpoint][] = ['id' => (int) $item['id']] + $item['fields'];
        }

        $failures = [];

        foreach ($groups as $endpoint => $updates) {
            foreach (array_chunk($updates, self::BATCH_LIMIT) as $chunk) {
                $result = $this->json($this->send('post', $endpoint, ['update' => $chunk]));
                $answered = is_array($result['update'] ?? null) ? array_values($result['update']) : [];

                foreach ($chunk as $index => $sent) {
                    $answer = $answered[$index] ?? null;
                    $id = (string) $sent['id'];

                    if (! is_array($answer)) {
                        $failures[$id] = 'WooCommerce did not confirm this item.';
                    } elseif (isset($answer['error'])) {
                        $error = is_array($answer['error']) ? $answer['error'] : ['message' => (string) $answer['error']];
                        $failures[$id] = $this->clean((string) ($error['message'] ?? $error['code'] ?? 'Rejected.'));
                    }
                }
            }
        }

        return $failures;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function get(string $path, array $query = [], bool $allowMissing = false): ?Response
    {
        return $this->send('get', $path, $query, $allowMissing);
    }

    /**
     * @param  array<string, mixed>  $data  the query string (GET, DELETE) or the JSON body (POST, PUT)
     */
    private function send(string $method, string $path, array $data = [], bool $allowMissing = false): ?Response
    {
        $this->budget->reserve(1);

        $url = $this->storeUrl.self::API_PATH.'/'.ltrim($path, '/');

        try {
            $response = $this->request()->send(strtoupper($method), $url, in_array($method, ['get', 'delete'], true) ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $error) {
            throw new TransientError('Could not reach the store: '.$this->clean($error->getMessage()));
        }

        if ($allowMissing && $response->status() === 404) {
            return null;
        }

        $this->checkStatus($response);

        return $response;
    }

    private function request(): PendingRequest
    {
        $request = Http::acceptJson()
            ->withUserAgent('Inventoros-WooCommerce/1.0')
            ->timeout($this->timeout)
            ->connectTimeout(min(10, $this->timeout))
            ->withoutRedirecting();

        if ($this->queryStringAuth) {
            $request = $request->withQueryParameters([
                'consumer_key' => $this->consumerKey,
                'consumer_secret' => $this->consumerSecret,
            ]);
        } else {
            $request = $request->withBasicAuth($this->consumerKey, $this->consumerSecret);
        }

        if ($this->pinnedAddress !== null && defined('CURLOPT_RESOLVE')) {
            $host = StoreUrl::host($this->storeUrl);
            $address = str_contains($this->pinnedAddress, ':') ? '['.$this->pinnedAddress.']' : $this->pinnedAddress;
            $request = $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$address}"]]]);
        }

        return $request;
    }

    private function checkStatus(Response $response): void
    {
        $status = $response->status();
        $body = $response->json();
        $code = is_array($body) ? (string) ($body['code'] ?? '') : '';
        $message = is_array($body) ? $this->clean((string) ($body['message'] ?? '')) : '';

        if ($status === 429 || ($status === 503 && $response->header('Retry-After') !== '')) {
            throw new RateLimited("The store asked Inventoros to slow down (HTTP {$status}).", RetryAfter::seconds($response->header('Retry-After'), 10));
        }

        if ($status >= 300 && $status < 400) {
            $location = $this->clean((string) $response->header('Location'));

            throw new PermanentError("The store redirected the API request (HTTP {$status}) to {$location}. Use the address the store redirects to in the connection settings.");
        }

        if ($status === 401 || $status === 403) {
            throw new PermanentError($this->authenticationMessage($status, $code, $message), authentication: true);
        }

        if ($status === 404) {
            if ($code === 'rest_no_route' || $code === '') {
                throw new PermanentError('The WooCommerce REST API was not found at this address (HTTP 404). Check the store address, that WooCommerce is active, and that WordPress permalinks are not set to "Plain".');
            }

            throw new PermanentError("WooCommerce could not find it (HTTP 404): {$message}");
        }

        if ($status >= 500) {
            throw new TransientError("The store had a server error (HTTP {$status}).");
        }

        if ($status >= 400) {
            throw new PermanentError("WooCommerce rejected the request (HTTP {$status})".($message === '' ? '.' : ": {$message}"));
        }

        if (! is_array($body)) {
            throw new TransientError("The store answered with a page that is not JSON (HTTP {$status}). A maintenance page, a security plugin or a firewall may be in the way.");
        }
    }

    private function authenticationMessage(int $status, string $code, string $message): string
    {
        $detail = $message === '' ? '' : " ({$message})";

        return match (true) {
            str_contains($code, 'cannot_create'), str_contains($code, 'cannot_edit'), str_contains($code, 'cannot_delete'), str_contains($code, 'cannot_batch') => "WooCommerce refused a change (HTTP {$status}){$detail}. The API key needs Read/Write permission.",
            $code === 'woocommerce_rest_cannot_view' => "WooCommerce refused the API key (HTTP {$status}){$detail}. Check the key and secret, that the key's user can manage WooCommerce, and, if they are right, turn on \"Send the keys in the query string\": some web servers drop the Authorization header.",
            default => "WooCommerce refused the API key (HTTP {$status}){$detail}. Check the consumer key and secret.",
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function json(?Response $response): array
    {
        $body = $response?->json();

        return is_array($body) ? $body : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function list(?Response $response): array
    {
        return array_values(array_filter($this->json($response), 'is_array'));
    }

    private function totalPages(?Response $response): int
    {
        $header = $response?->header('X-WP-TotalPages');

        return is_numeric($header) ? max(1, (int) $header) : 1;
    }

    private function clean(string $message): string
    {
        $message = str_replace([$this->consumerKey, $this->consumerSecret], '[redacted]', $message);
        $message = (string) preg_replace('/\b(consumer_key|consumer_secret)=[^&\s"\']+/i', '$1=[redacted]', $message);

        return mb_substr($message, 0, 500);
    }
}
