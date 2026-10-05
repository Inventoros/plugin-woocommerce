<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\WooCommerce\Jobs\RegisterWebhooks;
use Inventoros\Plugins\WooCommerce\Kit\Kit;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Throwable;

/**
 * Removes the webhooks the plugin created in a store, so the store stops
 * delivering to an address that no longer answers: on disconnect
 * (DisconnectStore, queued) and when the plugin is deleted
 * (hooks/uninstall.php, which cannot queue because the plugin's classes are
 * about to disappear; it uses a short timeout per store).
 *
 * Best effort by design: a store that is down or a key that was revoked
 * must never stop a disconnect or an uninstall. WooCommerce disables a
 * webhook by itself after repeated failed deliveries, so a webhook left
 * behind stops on its own.
 */
final class WebhookCleaner
{
    /**
     * @return int webhooks deleted
     */
    public static function remove(Connection $connection, int $timeout = 15): int
    {
        if (! $connection->hasCredential('consumer_key')) {
            return 0;
        }

        $url = RegisterWebhooks::callbackUrl($connection);
        $known = array_map('strval', array_values((array) (($connection->remote ?? [])['webhook_ids'] ?? [])));
        $deleted = 0;

        try {
            $client = app(ClientFactory::class)->make($connection, $timeout);

            foreach ($client->webhooks() as $webhook) {
                if (in_array($webhook['id'], $known, true) || rtrim($webhook['delivery_url'], '/') === rtrim($url, '/')) {
                    $client->deleteWebhook($webhook['id']);
                    $deleted++;
                }
            }
        } catch (Throwable $error) {
            Log::warning('WooCommerce plugin could not remove the store\'s webhooks', [
                'connection' => $connection->id,
                'error' => mb_substr($error->getMessage(), 0, 300),
            ]);
        }

        return $deleted;
    }

    /**
     * Every connection that may still have webhooks (uninstall).
     */
    public static function removeAll(int $timeout = 5): int
    {
        if (! Schema::hasTable(Kit::table('connections'))) {
            return 0;
        }

        $deleted = 0;

        Connection::query()
            ->where('status', '!=', Connection::DISCONNECTED)
            ->orderBy('id')
            ->each(function (Connection $connection) use (&$deleted, $timeout) {
                $deleted += self::remove($connection, $timeout);
            });

        return $deleted;
    }
}
