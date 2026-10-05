<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Kit\Sync\CursorStore;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Sync\Catalog;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPull;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Sync\OrderImporter;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;
use Throwable;

/**
 * Initial, incremental and manual sync of one or more resources, in order:
 * products, inventory, orders.
 *
 *  initial / manual  everything (orders since the connection's start date)
 *  incremental       products and orders modified since the stored cursor
 *                    (modified_after; the polling fallback under webhooks,
 *                    scheduled every 15 minutes)
 *
 * Lists are read a page at a time (per_page and page, ordered by id) and
 * the cursor advances after each page, so a run that stops resumes where
 * it left off. After MAX_PAGES pages the job queues its own continuation
 * (the next page number), so one job never runs for long. An order that
 * cannot be imported (unmapped SKU, not enough stock) fails on its own: it
 * is logged and dead-lettered as an ImportOrder job, and the rest of the
 * run continues (the run is then "partial").
 */
class RunSync extends IntegrationJob
{
    public const RESOURCES = ['products', 'inventory', 'orders'];

    public const MODES = ['initial', 'incremental', 'manual'];

    private const MAX_PAGES = 10;

    /** Incremental reads start a little before the cursor, for clock skew. */
    private const OVERLAP_SECONDS = 120;

    /**
     * @param  array<int, string>  $resources
     */
    public function __construct(
        public int $connectionKey,
        public array $resources,
        public string $mode = 'incremental',
        public string $trigger = 'schedule',
        public ?int $userId = null,
        public ?string $after = null,
    ) {
        $this->resources = array_values(array_intersect(self::RESOURCES, $resources));
    }

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->resources, $this->mode, 'retry', $this->userId, $this->after];
    }

    public function reference(): ?string
    {
        return $this->mode.' sync of '.implode(', ', $this->resources);
    }

    protected function perform(Connection $connection): void
    {
        $resource = $this->resources[0] ?? null;

        if ($resource === null) {
            return;
        }

        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, $this->mode, $resource, $this->trigger, $this->userId);

        try {
            $next = match ($resource) {
                'products' => $this->products($connection, $run),
                'inventory' => $this->inventory($connection, $run),
                'orders' => $this->orders($connection, $run),
            };
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);

        if ($next !== null) {
            dispatch(new static($this->connectionKey, $this->resources, $this->mode, $this->trigger, $this->userId, $next));

            return;
        }

        $rest = array_slice($this->resources, 1);
        if ($rest !== []) {
            dispatch(new static($this->connectionKey, $rest, $this->mode, $this->trigger, $this->userId));
        }
    }

    /**
     * @return string|null the page to continue from
     */
    private function products(Connection $connection, SyncRun $run): ?string
    {
        $client = app(ClientFactory::class)->make($connection);
        $cursors = app(CursorStore::class);
        $catalog = app(Catalog::class);
        $since = $this->mode === 'incremental' ? $this->since($cursors->position($connection, 'products')) : null;
        $page = max(1, (int) ($this->after ?? 1));

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $result = $client->products($page, $since);
            $newest = null;

            foreach ($result->items as $product) {
                $catalog->ingest($connection, $product, $run, applyChanges: $this->mode === 'incremental');
                $newest = $this->later($newest, $product['updated_at'] ?? null);
            }

            $next = $result->nextPage();
            $cursors->advance($connection, 'products', $next === null ? null : (string) $next, $newest);

            if ($next === null) {
                return null;
            }

            $page = $next;
        }

        return (string) $page;
    }

    /**
     * Inventoros owns stock: queue every mapped item for a full push.
     * WooCommerce owns stock: read every product and apply its quantity.
     *
     * @return string|null the page to continue from
     */
    private function inventory(Connection $connection, SyncRun $run): ?string
    {
        $policy = SyncPolicy::for($connection);
        $recorder = app(SyncRecorder::class);

        if ($policy->pushesStock()) {
            $queued = app(InventoryPush::class)->queueAll($connection);
            $recorder->log($connection, $run, 'info', "Queued {$queued} mapped item(s) for a full stock push to WooCommerce.", ['action' => 'queue_push']);
            $recorder->count($run, 'processed', $queued);
            $recorder->count($run, 'updated', $queued);

            if ($queued > 0 && app(Outbox::class)->hasDue($connection, InventoryPush::KIND)) {
                PushInventory::dispatch($connection->id);
            }

            return null;
        }

        $store = app(MappingStore::class);

        if ($store->mapped($connection, Catalog::ENTITY)->isEmpty()) {
            return null;
        }

        $client = app(ClientFactory::class)->make($connection);
        $pull = app(InventoryPull::class);
        $page = max(1, (int) ($this->after ?? 1));

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $result = $client->products($page);

            foreach ($result->items as $product) {
                foreach ($product['variants'] ?? [] as $variant) {
                    $mapping = $store->find($connection, Catalog::ENTITY, (string) $variant['id']);

                    if ($mapping === null || ! $mapping->isMapped()) {
                        continue;
                    }

                    $recorder->count($run, 'processed');

                    if ($variant['manage_stock'] !== true || $variant['stock_quantity'] === null) {
                        $recorder->count($run, 'skipped');

                        continue;
                    }

                    $mapping->meta = array_merge($mapping->meta ?? [], ['manage_stock' => true]);

                    try {
                        $outcome = $pull->apply($connection, $mapping, (int) $variant['stock_quantity'], $run);
                        $recorder->count($run, $outcome === 'applied' ? 'updated' : 'skipped');
                    } catch (PermanentError $error) {
                        $recorder->count($run, 'failed');
                        $recorder->log($connection, $run, 'error', $error->getMessage(), [
                            'entity' => Catalog::ENTITY, 'external_id' => (string) $variant['id'], 'action' => 'pull_inventory',
                        ]);
                    }
                }
            }

            $next = $result->nextPage();

            if ($next === null) {
                return null;
            }

            $page = $next;
        }

        return (string) $page;
    }

    /**
     * @return string|null the page to continue from
     */
    private function orders(Connection $connection, SyncRun $run): ?string
    {
        $policy = SyncPolicy::for($connection);

        if (! $policy->importsOrders()) {
            return null;
        }

        $client = app(ClientFactory::class)->make($connection);
        $cursors = app(CursorStore::class);
        $importer = app(OrderImporter::class);
        $recorder = app(SyncRecorder::class);

        $updatedSince = $this->mode === 'incremental' ? $this->since($cursors->position($connection, 'orders')) : null;
        $createdSince = $this->mode === 'incremental' ? null : ($policy->ordersSince() ?? $connection->created_at?->toDateString());
        $createdSince = $createdSince === null ? null : Carbon::parse($createdSince)->startOfDay()->utc()->format('Y-m-d\TH:i:s');
        $page = max(1, (int) ($this->after ?? 1));

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $result = $client->orders($page, $updatedSince, $createdSince);
            $newest = null;

            foreach ($result->items as $order) {
                $recorder->count($run, 'processed');
                $newest = $this->later($newest, $order['updated_at'] ?? null);

                try {
                    $outcome = $importer->import($connection, $order, $run);
                    $recorder->count($run, match ($outcome) {
                        'created' => 'created',
                        'cancelled' => 'updated',
                        default => 'skipped',
                    });
                } catch (PermanentError $error) {
                    $recorder->count($run, 'failed');
                    $recorder->log($connection, $run, 'error', $error->getMessage(), [
                        'entity' => OrderImporter::ENTITY, 'external_id' => $order['id'], 'action' => 'import_order',
                    ]);
                    app(DeadLetterQueue::class)->record($connection, new ImportOrder($connection->id, (string) $order['id'], $order['name'] ?? null), $error->getMessage());
                }
            }

            $next = $result->nextPage();
            $cursors->advance($connection, 'orders', $next === null ? null : (string) $next, $newest);

            if ($next === null) {
                return null;
            }

            $page = $next;
        }

        return (string) $page;
    }

    /**
     * WooCommerce's modified_after takes a GMT time without a zone when
     * dates_are_gmt is set.
     */
    private function since(?CarbonInterface $position): ?string
    {
        return $position?->copy()->subSeconds(self::OVERLAP_SECONDS)->utc()->format('Y-m-d\TH:i:s');
    }

    private function later(?Carbon $current, mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return $current;
        }

        $time = Carbon::parse($value);

        return $current === null || $time->gt($current) ? $time : $current;
    }
}
