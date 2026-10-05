<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Sync;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use Illuminate\Support\Carbon;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Models\SyncRun;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Support\Core;
use Inventoros\Plugins\WooCommerce\WooCommerce\Normalizer;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;
use Throwable;

/**
 * WooCommerce products and variations against Inventoros products and
 * variants.
 *
 * Every stockable WooCommerce item gets a mapping row: a simple product,
 * or each variation of a variable product (the variable product itself
 * holds no stock of its own unless its variations say "parent"). An item
 * whose SKU matches exactly one Inventoros variant (or product not sold by
 * variant) is SUGGESTED; a person confirms suggestions on the Mappings
 * page (the review step) before anything syncs. No SKU, no match, several
 * matches, or a match already taken by another WooCommerce item are left
 * for review, never guessed.
 *
 * When WooCommerce owns products (SyncPolicy), changes to mapped products
 * update the Inventoros name and price; when it owns stock, its stock
 * quantity is applied through InventoryPull.
 */
final class Catalog
{
    public const ENTITY = 'product';

    public function __construct(
        private readonly MappingStore $mappings,
        private readonly SyncRecorder $recorder,
        private readonly InventoryPull $inventory,
    ) {}

    /**
     * @param  array<string, mixed>  $product  Normalizer::product() shape
     * @param  bool  $applyChanges  apply names, prices and (when WooCommerce owns stock) quantities of mapped items
     */
    public function ingest(Connection $connection, array $product, SyncRun $run, bool $applyChanges): void
    {
        if (! in_array($product['type'] ?? 'simple', Normalizer::STOCKABLE_TYPES, true)) {
            $this->recorder->count($run, 'processed');
            $this->recorder->count($run, 'skipped');

            return;
        }

        $updatedAt = isset($product['updated_at']) ? Carbon::parse($product['updated_at']) : null;
        $policy = SyncPolicy::for($connection);

        foreach ($product['variants'] ?? [] as $variant) {
            if (($variant['id'] ?? null) === null) {
                continue;
            }

            $this->recorder->count($run, 'processed');

            try {
                $outcome = $this->ingestVariant($connection, $product, $variant, $updatedAt, $policy, $applyChanges, $run);
                $this->recorder->count($run, $outcome);
            } catch (Throwable $error) {
                $this->recorder->count($run, 'failed');
                $this->recorder->log($connection, $run, 'error', "Item {$variant['id']} ({$variant['sku']}): {$error->getMessage()}", [
                    'entity' => self::ENTITY,
                    'external_id' => $variant['id'],
                    'action' => 'ingest',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $variant
     * @return string the counter to bump (created, updated, skipped)
     */
    private function ingestVariant(Connection $connection, array $product, array $variant, ?Carbon $updatedAt, SyncPolicy $policy, bool $applyChanges, SyncRun $run): string
    {
        $existing = $this->mappings->find($connection, self::ENTITY, $variant['id']);

        if ($existing !== null && $this->mappings->isStale($existing, $updatedAt)) {
            $this->recorder->log($connection, null, 'info', "Ignored an older update of item {$variant['id']}.", [
                'entity' => self::ENTITY, 'external_id' => $variant['id'], 'action' => 'stale',
            ]);

            return 'skipped';
        }

        $isVariation = $product['type'] !== 'simple';
        $label = ! $isVariation || $variant['title'] === ''
            ? (string) $product['name']
            : $product['name'].' / '.$variant['title'];

        $mapping = $this->mappings->remember($connection, self::ENTITY, $variant['id'], [
            'external_parent_id' => $isVariation ? $product['id'] : null,
            'external_label' => $label,
            'sku' => $variant['sku'],
            'meta' => [
                'woo_type' => $isVariation ? 'variation' : 'simple',
                'product_name' => $product['name'],
                'variant_title' => $variant['title'],
                'price' => $variant['price'],
                'manage_stock' => $variant['manage_stock'],
                'stock_quantity' => $variant['stock_quantity'],
                'options' => $variant['options'],
            ],
        ]);

        if (in_array($mapping->status, [Mapping::PENDING, Mapping::UNMATCHED, Mapping::CONFLICT], true)) {
            $this->match($connection, $mapping);
        } elseif ($mapping->isMapped() && $applyChanges) {
            if ($policy->pullsProducts()) {
                $this->applyToCore($connection, $mapping, $product, $variant);
            }

            if ($policy->pullsStock() && $variant['manage_stock'] === true && $variant['stock_quantity'] !== null) {
                $this->inventory->apply($connection, $mapping, (int) $variant['stock_quantity'], $run);
            }
        }

        $this->mappings->touch($mapping, $updatedAt);

        return $existing === null ? 'created' : 'updated';
    }

    /**
     * Suggest the Inventoros record with the same SKU, when there is exactly one.
     */
    public function match(Connection $connection, Mapping $mapping): Mapping
    {
        if ($mapping->sku === null || $mapping->sku === '') {
            return $this->mappings->unlink($mapping, Mapping::UNMATCHED);
        }

        $candidates = SkuMatcher::candidates($connection->organization_id, $mapping->sku);

        if ($candidates === []) {
            return $this->mappings->unlink($mapping, Mapping::UNMATCHED);
        }

        if (count($candidates) > 1) {
            $this->noteConflict($mapping, 'Several Inventoros records have this SKU.');

            return $this->mappings->unlink($mapping, Mapping::CONFLICT);
        }

        try {
            $this->mappings->link($mapping, $candidates[0]['type'], $candidates[0]['id'], Mapping::SUGGESTED);
            $this->noteConflict($mapping, null);
        } catch (MappingConflict $conflict) {
            $this->noteConflict($mapping, $conflict->getMessage());
            $this->mappings->unlink($mapping->refresh(), Mapping::CONFLICT);
        }

        return $mapping->refresh();
    }

    /**
     * The product was deleted in WooCommerce: stop syncing its items, keep
     * the rows (with why) so the history still makes sense.
     */
    public function deleted(Connection $connection, string $productId, SyncRun $run): int
    {
        $rows = Mapping::query()
            ->where('connection_id', $connection->id)
            ->where('entity', self::ENTITY)
            ->where(fn ($q) => $q->where('external_id', $productId)->orWhere('external_parent_id', $productId))
            ->get();

        foreach ($rows as $row) {
            $this->noteConflict($row, 'Deleted in WooCommerce.');
            $this->mappings->unlink($row, Mapping::IGNORED);
            $this->recorder->log($connection, $run, 'warning', "{$row->external_label} was deleted in WooCommerce; it is no longer synced.", [
                'entity' => self::ENTITY,
                'external_id' => $row->external_id,
                'action' => 'deleted',
            ]);
        }

        return $rows->count();
    }

    /**
     * WooCommerce owns products: copy the name and price of a changed
     * WooCommerce item onto its Inventoros record (prices only in the same
     * currency).
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $variant
     */
    private function applyToCore(Connection $connection, Mapping $mapping, array $product, array $variant): void
    {
        $storeCurrency = strtoupper((string) (($connection->remote ?? [])['currency'] ?? ''));

        if ($mapping->internal_type === 'variant') {
            $core = Core::variants($connection->organization_id)->find($mapping->internal_id);
            $parent = $core?->product;
        } else {
            $core = Core::products($connection->organization_id)->find($mapping->internal_id);
            $parent = $core;
        }

        if ($core === null || $parent === null) {
            $this->mappings->unlink($mapping, Mapping::UNMATCHED);

            return;
        }

        $changed = [];

        // A variation delivered on its own carries a derived parent name: never rename from it.
        if (! ($product['partial'] ?? false) && $product['name'] !== '' && $parent->name !== $product['name']) {
            $parent->name = $product['name'];
            $parent->save();
            $changed[] = 'name';
        }

        $sameCurrency = $storeCurrency === '' || strtoupper((string) $parent->currency) === $storeCurrency;

        if ($sameCurrency && $variant['price'] !== null) {
            if ($core instanceof ProductVariant && number_format((float) $core->price, 2, '.', '') !== $variant['price']) {
                $core->price = $variant['price'];
                $core->save();
                $changed[] = 'price';
            } elseif ($core instanceof Product && $core->selling_price === null && number_format((float) $core->price, 2, '.', '') !== $variant['price']) {
                $core->price = $variant['price'];
                $core->save();
                $changed[] = 'price';
            }
        }

        if ($changed !== []) {
            $this->recorder->log($connection, null, 'info', 'Updated '.implode(' and ', $changed)." of {$mapping->external_label} from WooCommerce.", [
                'entity' => self::ENTITY,
                'external_id' => $mapping->external_id,
                'internal_id' => $mapping->internal_id,
                'action' => 'pull_product',
            ]);
        }
    }

    private function noteConflict(Mapping $mapping, ?string $reason): void
    {
        $meta = $mapping->meta ?? [];

        if ($reason === null) {
            unset($meta['conflict']);
        } else {
            $meta['conflict'] = $reason;
        }

        $mapping->meta = $meta;
        $mapping->save();
    }
}
