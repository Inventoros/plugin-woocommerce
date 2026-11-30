<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Console;

use Illuminate\Console\Command;
use Inventoros\Plugins\WooCommerce\Jobs\ProcessWebhook;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Jobs\PushProducts;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Sync\KitStock;
use Inventoros\Plugins\WooCommerce\Sync\ProductPush;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;

/**
 * woocommerce:sync, every 15 minutes: for each connection that can sync,
 * queue an incremental sync (products and orders modified since the
 * cursor: the polling fallback under webhooks), re-queue inbox entries
 * left unprocessed (a worker died, the connection was paused), queue
 * mapped kits whose count changed without a hook (KitStock, when
 * Inventoros owns stock) and drain due outbox rows. Only queues work.
 *
 * When WooCommerce owns stock, a full stock read is also queued once an
 * hour: WooCommerce lowers stock for its own orders without always
 * changing the product's modified date, so modified_after alone can miss
 * those changes.
 */
final class SyncCommand extends Command
{
    protected $signature = 'woocommerce:sync {--connection= : Only this connection id}';

    protected $description = 'Queue incremental WooCommerce syncs and pick up waiting webhook and push work';

    public function handle(Outbox $outbox): int
    {
        $connections = Connection::query()
            ->where('status', Connection::CONNECTED)
            ->when($this->option('connection'), fn ($q, $id) => $q->whereKey((int) $id))
            ->get();

        foreach ($connections as $connection) {
            if (! $connection->canSync()) {
                $this->line("{$connection->name}: paused, skipped.");

                continue;
            }

            RunSync::dispatch($connection->id, ['products', 'orders'], 'incremental', 'schedule');

            if (SyncPolicy::for($connection)->pullsStock() && ! $this->readStockRecently($connection)) {
                RunSync::dispatch($connection->id, ['inventory'], 'incremental', 'schedule');
            }

            $waiting = WebhookInboxEntry::query()
                ->where('connection_id', $connection->id)
                ->whereIn('status', [WebhookInboxEntry::RECEIVED, WebhookInboxEntry::FAILED])
                ->where('updated_at', '<', now()->subMinutes(2))
                ->orderBy('id')
                ->limit(500)
                ->pluck('id');

            foreach ($waiting as $entryId) {
                ProcessWebhook::dispatch($connection->id, (int) $entryId);
            }

            if (SyncPolicy::for($connection)->pushesStock()) {
                KitStock::queueChanged($connection);
            }

            if ($outbox->hasDue($connection, InventoryPush::KIND)) {
                PushInventory::dispatch($connection->id);
            }

            if ($outbox->hasDue($connection, ProductPush::KIND)) {
                PushProducts::dispatch($connection->id);
            }

            $this->line("{$connection->name}: incremental sync queued, {$waiting->count()} webhook(s) re-queued.");
        }

        return self::SUCCESS;
    }

    private function readStockRecently(Connection $connection): bool
    {
        return SyncRun::query()
            ->where('connection_id', $connection->id)
            ->where('resource', 'inventory')
            ->where('created_at', '>=', now()->subHour())
            ->exists();
    }
}
