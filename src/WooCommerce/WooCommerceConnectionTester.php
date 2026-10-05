<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

use Inventoros\Plugins\WooCommerce\Kit\Connections\ConnectionTester;
use Inventoros\Plugins\WooCommerce\Kit\Connections\TestResult;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\IntegrationException;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;

/**
 * Reads the store's system status (name, address, currency, WooCommerce
 * and WordPress versions): the cheapest call that proves the key works and
 * belongs to a user who can manage WooCommerce. Also checks that the key
 * belongs to the store at this address, and that a webhook secret exists
 * (without it no webhook can be verified).
 */
final class WooCommerceConnectionTester implements ConnectionTester
{
    public function __construct(private readonly ClientFactory $clients) {}

    public function test(Connection $connection): TestResult
    {
        try {
            $store = $this->clients->make($connection)->store();
        } catch (IntegrationException $error) {
            return TestResult::failed($error->getMessage());
        }

        if (! $connection->hasCredential('webhook_secret')) {
            return TestResult::failed('The API key works, but the connection has no webhook secret: webhooks cannot be verified without it. Save the connection again to generate one.');
        }

        $reported = $store['home_url'] !== '' ? $store['home_url'] : $store['url'];

        if ($reported !== '' && ! StoreUrl::sameSite($reported, (string) $connection->shop_domain) && ! StoreUrl::sameSite($store['url'], (string) $connection->shop_domain)) {
            return TestResult::failed('The API key belongs to '.StoreUrl::label($reported).', not '.StoreUrl::label((string) $connection->shop_domain).'.');
        }

        return TestResult::passed("Connected to {$store['name']}.", [
            'store_name' => $store['name'],
            'store_url' => $store['home_url'],
            'currency' => $store['currency'],
            'wc_version' => $store['wc_version'],
            'wp_version' => $store['wp_version'],
        ]);
    }
}
