<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Jobs;

use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Sync\Catalog;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;
use Throwable;

/**
 * Reads one WooCommerce product (with its variations) and applies it: a
 * manual resync of one mapped item. Applies names, prices and stock by the
 * connection's policy, exactly like a product webhook. Idempotent.
 */
class ImportProduct extends IntegrationJob
{
    public function __construct(public int $connectionKey, public string $productId, public ?string $label = null) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->productId, $this->label];
    }

    public function reference(): ?string
    {
        return 'product '.($this->label ?? $this->productId);
    }

    protected function perform(Connection $connection): void
    {
        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, 'manual', 'products', 'user');

        try {
            $product = app(ClientFactory::class)->make($connection)->product($this->productId);

            if ($product === null) {
                throw new PermanentError("WooCommerce product {$this->productId} no longer exists.");
            }

            app(Catalog::class)->ingest($connection, $product, $run, applyChanges: true);
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);
    }
}
