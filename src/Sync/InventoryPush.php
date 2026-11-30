<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use Illuminate\Support\Collection;
use Inventoros\Plugins\WooCommerce\Jobs\PushItem;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\WooCommerce\Kit\Kit;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncLog;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;

/**
 * Pushes Inventoros stock to WooCommerce as absolute stock quantities.
 *
 * The outbox holds one row per changed item ("p{product id}" or
 * "v{variant id}"), however many times it changed. A push reads the
 * CURRENT quantity of each (StockScope: never a stale delta), sends them
 * through WooCommerce's batch endpoints (products/batch, and
 * products/{parent}/variations/batch per parent, 100 items per request),
 * and clears the rows it pushed. Absolute values make a retried or
 * duplicated push harmless.
 *
 * WooCommerce's "Manage stock" flag is respected: an item that does not
 * track stock (or whose variation leaves it to the parent product) is
 * never given a quantity; the push says why in the history.
 *
 * A whole request that fails (5xx, 429, network) leaves the rows in the
 * outbox and the job retries. An item WooCommerce refuses inside a batch
 * that otherwise succeeded is logged, its row is cleared, and it waits in
 * the failed list as a PushItem that can be retried on its own: the run is
 * partial, the rest of the batch is applied.
 */
final class InventoryPush
{
    public const KIND = 'inventory';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly MappingStore $mappings,
        private readonly Outbox $outbox,
        private readonly StockScope $scope,
        private readonly SyncRecorder $recorder,
        private readonly DeadLetterQueue $deadLetters,
    ) {}

    public static function subject(string $internalType, int $internalId): string
    {
        return ($internalType === 'variant' ? 'v' : 'p').$internalId;
    }

    /**
     * @return array{0: string, 1: int} [internal type, internal id]
     */
    public static function parse(string $subject): array
    {
        return [str_starts_with($subject, 'v') ? 'variant' : 'product', (int) substr($subject, 1)];
    }

    /**
     * Queue every mapped item for a full push (initial or manual resync).
     */
    public function queueAll(Connection $connection): int
    {
        $count = 0;

        foreach ($this->mappings->mapped($connection, Catalog::ENTITY) as $mapping) {
            $this->outbox->put($connection, self::KIND, self::subject((string) $mapping->internal_type, (int) $mapping->internal_id));
            $count++;
        }

        return $count;
    }

    /**
     * Push the given outbox rows.
     *
     * @param  Collection<int, OutboxEntry>  $entries
     */
    public function push(Connection $connection, Collection $entries, SyncRun $run): void
    {
        $items = [];

        foreach ($entries as $entry) {
            [$type, $id] = self::parse($entry->subject);
            $mapping = $this->mappings->forInternal($connection, Catalog::ENTITY, $type, $id);

            if ($mapping === null) {
                continue;
            }

            $manage = $mapping->meta('manage_stock');

            if ($manage !== true) {
                $this->recorder->count($run, 'processed');
                $this->recorder->count($run, 'skipped');
                $this->recorder->log($connection, $run, SyncLog::INFO, $manage === 'parent'
                    ? "Did not push {$mapping->external_label}: WooCommerce keeps this variation's stock on its parent product."
                    : "Did not push {$mapping->external_label}: \"Manage stock\" is off for it in WooCommerce.", [
                        'entity' => Catalog::ENTITY,
                        'external_id' => $mapping->external_id,
                        'internal_id' => $id,
                        'action' => 'skip_push',
                    ]);

                continue;
            }

            $quantity = $this->scope->quantity($connection, $type, $id);

            if ($quantity === null) {
                continue;
            }

            $items[$mapping->external_id] = [
                'id' => $mapping->external_id,
                'parent_id' => $mapping->external_parent_id,
                'stock_quantity' => $quantity,
                'sent_quantity' => KitStock::remembered($connection, $type, $id, $quantity),
                'mapping' => $mapping,
                'subject' => $entry->subject,
            ];
        }

        $failures = $items === []
            ? []
            : $this->clients->make($connection)->setStock(array_values(array_map(
                fn (array $item) => ['id' => $item['id'], 'parent_id' => $item['parent_id'], 'stock_quantity' => $item['stock_quantity']],
                $items,
            )));

        foreach ($items as $externalId => $item) {
            $mapping = $item['mapping'];
            $this->recorder->count($run, 'processed');

            if (isset($failures[(string) $externalId])) {
                $this->failed($connection, $run, $item, $failures[(string) $externalId]);

                continue;
            }

            $this->recorder->count($run, 'updated');
            $this->recorder->log($connection, $run, SyncLog::INFO, "Set {$mapping->external_label} to {$item['stock_quantity']} in WooCommerce.", [
                'entity' => Catalog::ENTITY,
                'external_id' => $mapping->external_id,
                'internal_id' => $mapping->internal_id,
                'action' => 'push_inventory',
                'context' => ['quantity' => $item['stock_quantity']],
            ]);

            $mapping->meta = array_merge($mapping->meta ?? [], ['stock_quantity' => $item['stock_quantity'], 'sent_quantity' => $item['sent_quantity']]);
            $mapping->synced_at = now();
            $mapping->save();
        }

        foreach ($entries as $entry) {
            $this->outbox->done($entry);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function failed(Connection $connection, SyncRun $run, array $item, string $error): void
    {
        $mapping = $item['mapping'];
        $message = "WooCommerce refused the stock of {$mapping->external_label}: {$error}";

        // Sent, though refused: the scheduled sync does not send it again (KitStock).
        $mapping->meta = array_merge($mapping->meta ?? [], ['sent_quantity' => $item['sent_quantity']]);
        $mapping->save();

        $this->recorder->count($run, 'failed');
        $this->recorder->log($connection, $run, SyncLog::ERROR, $message, [
            'entity' => Catalog::ENTITY,
            'external_id' => $mapping->external_id,
            'internal_id' => $mapping->internal_id,
            'action' => 'push_inventory',
        ]);

        $letter = $this->deadLetters->record($connection, new PushItem($connection->id, $item['subject'], (string) $mapping->external_label), SyncRecorder::scrub($connection, $message));

        Kit::fire('sync_failed', $connection, $letter);
    }
}
