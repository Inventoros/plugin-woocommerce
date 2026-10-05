<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\Normalizer;

/**
 * Applies one stored webhook delivery. Called by ProcessWebhook after it
 * claimed the inbox entry, so each delivery is applied once.
 *
 * WooCommerce sends the full REST representation of the order or product.
 * A variable product's webhook does not include its variations, so they
 * are read from the store here (in the queued job, never in the request).
 */
final class WebhookProcessor
{
    /** The topics the plugin subscribes to, in order. */
    public const TOPICS = [
        'order.created',
        'order.updated',
        'order.deleted',
        'product.created',
        'product.updated',
        'product.deleted',
    ];

    public function __construct(
        private readonly OrderImporter $orders,
        private readonly Catalog $catalog,
        private readonly ClientFactory $clients,
        private readonly SyncRecorder $recorder,
    ) {}

    /**
     * @return string|null why the delivery was ignored, or null when it was applied
     */
    public function process(Connection $connection, WebhookInboxEntry $entry, SyncRun $run): ?string
    {
        $data = $entry->data();

        switch ($entry->topic) {
            case 'order.created':
            case 'order.updated':
                $outcome = $this->orders->import($connection, Normalizer::order($data), $run);
                $this->count($run, $outcome);

                return in_array($outcome, ['stale', 'skipped'], true) ? "order {$outcome}" : null;

            case 'order.deleted':
                $this->count($run, 'skipped');
                $this->recorder->log($connection, $run, 'warning', 'WooCommerce order '.($data['id'] ?? '?').' was deleted or moved to the trash. The Inventoros order (if any) is kept; cancel it there if needed.', [
                    'entity' => OrderImporter::ENTITY,
                    'external_id' => isset($data['id']) ? (string) $data['id'] : null,
                    'action' => 'order_deleted',
                ]);

                return 'deleted in WooCommerce; Inventoros order kept';

            case 'product.created':
            case 'product.updated':
                $product = $this->product($connection, $data);

                if ($product === null) {
                    $this->count($run, 'skipped');

                    return 'product no longer exists';
                }

                $this->catalog->ingest($connection, $product, $run, applyChanges: true);

                return null;

            case 'product.deleted':
                $id = (string) ($data['id'] ?? '');
                $removed = $id === '' ? 0 : $this->catalog->deleted($connection, $id, $run);
                $this->recorder->count($run, 'processed');
                $this->recorder->count($run, $removed > 0 ? 'updated' : 'skipped');

                return $removed > 0 ? null : 'product was not mapped';
        }

        $this->count($run, 'skipped');

        return "topic {$entry->topic} is not handled";
    }

    /**
     * The delivered product, normalized; a variable product is read again
     * with its variations.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function product(Connection $connection, array $data): ?array
    {
        $isVariation = strtolower((string) ($data['type'] ?? '')) === 'variation' || (int) ($data['parent_id'] ?? 0) > 0;

        if (! $isVariation && strtolower((string) ($data['type'] ?? '')) === 'variable' && isset($data['id'])) {
            $product = $this->clients->make($connection)->product((string) $data['id']);

            // The variations arrive with the delivery's own timestamp, so a
            // newer state read now is never mistaken for an older one.
            return $product === null ? null : ['updated_at' => Normalizer::time($data['date_modified_gmt'] ?? null, $data['date_modified'] ?? null) ?? $product['updated_at']] + $product;
        }

        return Normalizer::product($data);
    }

    private function count(SyncRun $run, string $outcome): void
    {
        $this->recorder->count($run, 'processed');
        $this->recorder->count($run, match ($outcome) {
            'created' => 'created',
            'cancelled', 'updated' => 'updated',
            default => 'skipped',
        });
    }
}
