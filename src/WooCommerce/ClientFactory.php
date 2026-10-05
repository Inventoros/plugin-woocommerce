<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Support\CostBudget;

/**
 * Builds the client for a connection. Resolved from the container, so the
 * tests swap in a factory that returns a fake client.
 *
 * Every client is built against a checked address: the store URL must pass
 * StoreUrl's rules and its host must resolve only to public addresses (SSRF
 * guard), and the client is pinned to the address that was checked.
 */
class ClientFactory
{
    public function __construct(private readonly HostResolver $resolver) {}

    public function make(Connection $connection, int $timeout = 30): WooCommerceClient
    {
        $key = $connection->credential('consumer_key');
        $secret = $connection->credential('consumer_secret');

        if ($key === null || $secret === null) {
            throw new PermanentError('This connection has no API key. Add the consumer key and secret in the connection settings.', authentication: true);
        }

        $url = (string) $connection->shop_domain;

        if (($problem = StoreUrl::problem($url)) !== null) {
            throw new PermanentError($problem);
        }

        $address = StoreUrl::publicAddress($url, $this->resolver);

        return new HttpWooCommerceClient(
            $url,
            $key,
            $secret,
            CostBudget::for($connection->id, HttpWooCommerceClient::BURST, HttpWooCommerceClient::RATE),
            SyncPolicy::for($connection)->queryStringAuth(),
            $address,
            $timeout,
        );
    }
}
