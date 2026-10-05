<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Fakes;

use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\WooCommerceClient;

/**
 * Hands every connection its own fake store (keyed by connection id), so
 * tenant tests can tell two stores apart. The default fake serves any
 * connection without one of its own.
 */
final class FakeClientFactory extends ClientFactory
{
    /** @var array<int, FakeWooCommerceClient> */
    public array $stores = [];

    /** @var array<int, int> connection ids served, in order */
    public array $served = [];

    public function __construct(public FakeWooCommerceClient $default) {}

    public function make(Connection $connection, int $timeout = 30): WooCommerceClient
    {
        $this->served[] = $connection->id;

        return $this->stores[$connection->id] ?? $this->default;
    }
}
