<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Jobs;

use Inventoros\Plugins\WooCommerce\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncLog;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Sync\WebhookProcessor;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\StoreUrl;

/**
 * Creates the store's webhooks for this connection's inbox URL, signed
 * with the connection's webhook secret. Runs after a connection test
 * passes. Idempotent: webhooks already pointing at this URL (from an
 * earlier connection test, or made by hand) are replaced, so the store
 * never delivers twice and every webhook carries the current secret.
 *
 * WooCommerce can only deliver to a public https URL; on any other
 * APP_URL (local development) it records why and stops, and the scheduled
 * incremental sync keeps data flowing.
 */
class RegisterWebhooks extends IntegrationJob
{
    public function __construct(public int $connectionKey) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey];
    }

    public function reference(): ?string
    {
        return 'webhook subscriptions';
    }

    /**
     * Built with url() (not route()) so it also works where the plugin's
     * routes are not registered, such as uninstalling an inactive plugin.
     */
    public static function callbackUrl(Connection|int $connection): string
    {
        $id = $connection instanceof Connection ? $connection->id : $connection;

        return url('webhooks/plugins/woocommerce/'.$id);
    }

    public static function isPublic(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://') && $host !== '' && StoreUrl::valid('https://'.$host);
    }

    protected function perform(Connection $connection): void
    {
        $url = self::callbackUrl($connection);
        $recorder = app(SyncRecorder::class);

        if (! self::isPublic($url)) {
            $recorder->log($connection, null, SyncLog::WARNING, "Webhooks were not registered: WooCommerce needs a public https address and this site is at {$url}. The scheduled sync still picks up changes every 15 minutes.", ['action' => 'webhooks']);

            return;
        }

        $client = app(ClientFactory::class)->make($connection);
        $ids = [];

        foreach ($client->webhooks() as $webhook) {
            if (rtrim($webhook['delivery_url'], '/') === rtrim($url, '/')) {
                $client->deleteWebhook($webhook['id']);
            }
        }

        foreach (WebhookProcessor::TOPICS as $topic) {
            $ids[$topic] = $client->createWebhook($topic, $url, (string) $connection->credential('webhook_secret'), "Inventoros: {$topic}");
        }

        $connection->forceFill(['remote' => array_merge($connection->remote ?? [], [
            'webhook_ids' => $ids,
            'webhooks_registered_at' => now()->toIso8601String(),
        ])])->save();

        $recorder->log($connection, null, SyncLog::INFO, 'Created '.count($ids).' WooCommerce webhooks.', ['action' => 'webhooks']);
    }
}
