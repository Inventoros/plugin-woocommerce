<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Jobs;

use Inventoros\Plugins\WooCommerce\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Sync\ProductPush;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;
use Throwable;

/**
 * Pushes one item again: the retry of an item WooCommerce refused inside a
 * batch (the rest of that batch was applied). Sends the item's CURRENT
 * stock (or name and price), so a retry after the cause was fixed is
 * always up to date. Refused again, it goes back to the failed list.
 */
class PushItem extends IntegrationJob
{
    public function __construct(
        public int $connectionKey,
        public string $subject,
        public ?string $label = null,
        public string $kindOfPush = InventoryPush::KIND,
    ) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->subject, $this->label, $this->kindOfPush];
    }

    public function kind(): string
    {
        return $this->kindOfPush === ProductPush::KIND ? 'push_product' : 'push_inventory';
    }

    public function reference(): ?string
    {
        return $this->label ?? $this->subject;
    }

    protected function perform(Connection $connection): void
    {
        $policy = SyncPolicy::for($connection);
        $allowed = $this->kindOfPush === ProductPush::KIND ? $policy->pushesProducts() : $policy->pushesStock();

        if (! $allowed) {
            return;
        }

        $entry = app(Outbox::class)->put($connection, $this->kindOfPush, $this->subject);
        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, 'push', $this->kindOfPush, 'retry');

        try {
            $entries = OutboxEntry::query()->whereKey($entry->id)->get();

            $this->kindOfPush === ProductPush::KIND
                ? app(ProductPush::class)->push($connection, $entries, $run)
                : app(InventoryPush::class)->push($connection, $entries, $run);
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);
    }
}
