<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use Illuminate\Support\Collection;
use Inventoros\Plugins\WooCommerce\Jobs\PushItem;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\WooCommerce\Kit\Kit;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\OutboxEntry;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncLog;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Support\Core;
use Inventoros\Plugins\WooCommerce\WooCommerce\ClientFactory;

/**
 * Pushes Inventoros names and prices of mapped products to WooCommerce,
 * when Inventoros owns products (SyncPolicy). Coalesced through the outbox
 * like stock: one row per changed product or variant, current values sent
 * through the batch endpoints.
 *
 * Only the product name and regular prices are pushed; WooCommerce keeps
 * its descriptions, images, sale prices, attributes and SEO fields. A
 * variation's name is made from its attributes by WooCommerce, so for a
 * variant the parent product's name is pushed.
 */
final class ProductPush
{
    public const KIND = 'product';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly MappingStore $mappings,
        private readonly Outbox $outbox,
        private readonly SyncRecorder $recorder,
        private readonly DeadLetterQueue $deadLetters,
    ) {}

    /**
     * @param  Collection<int, OutboxEntry>  $entries
     */
    public function push(Connection $connection, Collection $entries, SyncRun $run): void
    {
        $currency = strtoupper((string) (($connection->remote ?? [])['currency'] ?? ''));
        $items = [];
        $subjects = [];

        foreach ($entries as $entry) {
            [$type, $id] = InventoryPush::parse($entry->subject);

            if ($type === 'variant') {
                $variant = Core::variants($connection->organization_id)->with('product')->find($id);
                $mapping = $this->mappings->forInternal($connection, Catalog::ENTITY, 'variant', $id);

                if ($variant === null || $mapping === null) {
                    continue;
                }

                $parentId = $mapping->external_parent_id;

                if ($variant->product !== null) {
                    $this->add($items, $parentId ?? $mapping->external_id, null, ['name' => $variant->product->name]);
                }

                if ($variant->price !== null && $this->sameCurrency($variant->product?->currency, $currency)) {
                    $this->add($items, $mapping->external_id, $parentId, ['regular_price' => number_format((float) $variant->price, 2, '.', '')]);
                }

                $subjects[$mapping->external_id] = [$entry->subject, $mapping->external_label];

                continue;
            }

            $product = Core::products($connection->organization_id)->find($id);
            if ($product === null) {
                continue;
            }

            // A simple product maps directly; a product sold by variant is
            // reached through any of its mapped variants (for its name).
            $mapping = $this->mappings->forInternal($connection, Catalog::ENTITY, 'product', $id)
                ?? Mapping::query()
                    ->where('connection_id', $connection->id)
                    ->where('entity', Catalog::ENTITY)
                    ->where('status', Mapping::MAPPED)
                    ->where('internal_type', 'variant')
                    ->whereIn('internal_id', Core::variants($connection->organization_id)->where('product_id', $id)->select('id'))
                    ->first();

            if ($mapping === null) {
                continue;
            }

            $target = $mapping->external_parent_id ?? $mapping->external_id;
            $this->add($items, $target, null, ['name' => $product->name]);

            $price = $product->selling_price ?? $product->price;
            if ($mapping->internal_type === 'product' && $price !== null && $this->sameCurrency($product->currency, $currency)) {
                $this->add($items, $mapping->external_id, null, ['regular_price' => number_format((float) $price, 2, '.', '')]);
            }

            $subjects[$target] = [$entry->subject, $mapping->external_label];
        }

        $failures = $items === [] ? [] : $this->clients->make($connection)->updateProducts(array_values($items));

        foreach ($items as $externalId => $item) {
            $this->recorder->count($run, 'processed');
            $fields = implode(' and ', array_keys(array_diff_key($item, ['id' => 1, 'parent_id' => 1])));

            if (isset($failures[(string) $externalId])) {
                $this->recorder->count($run, 'failed');
                $message = "WooCommerce refused the {$fields} of item {$externalId}: {$failures[(string) $externalId]}";
                $this->recorder->log($connection, $run, SyncLog::ERROR, $message, [
                    'entity' => Catalog::ENTITY, 'external_id' => (string) $externalId, 'action' => 'push_product',
                ]);

                [$subject, $label] = $subjects[$externalId] ?? [null, null];
                if ($subject !== null) {
                    $letter = $this->deadLetters->record($connection, new PushItem($connection->id, $subject, (string) $label, self::KIND), SyncRecorder::scrub($connection, $message));
                    Kit::fire('sync_failed', $connection, $letter);
                }

                continue;
            }

            $this->recorder->count($run, 'updated');
            $this->recorder->log($connection, $run, SyncLog::INFO, "Updated the {$fields} of WooCommerce item {$externalId}.", [
                'entity' => Catalog::ENTITY, 'external_id' => (string) $externalId, 'action' => 'push_product',
            ]);
        }

        foreach ($entries as $entry) {
            $this->outbox->done($entry);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @param  array<string, string>  $fields
     */
    private function add(array &$items, string $id, ?string $parentId, array $fields): void
    {
        $items[$id] = array_merge($items[$id] ?? ['id' => $id, 'parent_id' => $parentId], $fields);
    }

    private function sameCurrency(?string $productCurrency, string $storeCurrency): bool
    {
        return $storeCurrency === '' || strtoupper((string) $productCurrency) === $storeCurrency;
    }
}
