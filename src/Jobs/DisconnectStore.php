<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Support\WebhookCleaner;

/**
 * Disconnects a store: removes the webhooks the plugin created there (best
 * effort), then deletes the connection with its mappings, history and
 * queued work. The orders and stock changes it made are core records and
 * stay.
 *
 * The connection is already marked disconnected when this is queued, so
 * nothing else syncs and its webhook URL answers 404 in the meantime.
 */
class DisconnectStore implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $connectionKey) {}

    public function handle(): void
    {
        $connection = Connection::query()->find($this->connectionKey);

        if ($connection === null) {
            return;
        }

        WebhookCleaner::remove($connection);

        $connection->delete();
    }
}
