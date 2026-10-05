<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Concerns;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\WooCommerce\Kit\Webhooks\HmacSignature;
use Inventoros\Plugins\WooCommerce\Sync\Catalog;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;

/**
 * A small store for the sync tests, matching the recorded WooCommerce
 * fixtures: two warehouses with a bin each, a simple product BOLT-1 (10 in
 * bin A-01) and a T-shirt sold by variant (TEE-S 5, TEE-M 4). WASH-1 is
 * deliberately missing from Inventoros.
 *
 * WooCommerce ids: 101 Hex bolt (BOLT-1), 102 T-shirt (variable) with
 * variations 201 (TEE-S) and 202 (TEE-M), 103 Gift card (no SKU), 104
 * Washer (WASH-1), 105 Hex bolt bulk (BOLT-1 again: a conflict), 106 a
 * grouped product (nothing to stock).
 */
trait WooCommerceWorld
{
    protected Warehouse $main;

    protected Warehouse $annex;

    protected ProductLocation $binA;

    protected ProductLocation $annexBin;

    protected Product $bolt;

    protected Product $tee;

    protected ProductVariant $teeS;

    protected ProductVariant $teeM;

    protected Connection $store;

    protected const STORE_URL = 'https://acme-outdoor.com';

    protected const SECRET = 'whsec-test-secret-value-0123456789';

    protected const CONSUMER_KEY = 'ck_1f2e3d4c5b6a79881f2e3d4c5b6a79881f2e3d4c';

    protected const CONSUMER_SECRET = 'cs_9a8b7c6d5e4f30219a8b7c6d5e4f30219a8b7c6d';

    protected function setUpWorld(): void
    {
        Mail::fake();
        Notification::fake();

        $this->main = $this->warehouse('Main');
        $this->annex = $this->warehouse('Annex');
        $this->binA = $this->bin('A-01', $this->main);
        $this->annexBin = $this->bin('X-01', $this->annex);

        $this->bolt = $this->product('BOLT-1', 'Hex bolt', 10, $this->binA);

        $this->tee = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'TEE',
            'name' => 'T-shirt',
            'price' => 15,
            'currency' => 'USD',
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
            'has_variants' => true,
        ]);
        $this->teeS = $this->variant($this->tee, 'TEE-S', 'S', 5);
        $this->teeM = $this->variant($this->tee, 'TEE-M', 'M', 4);

        $this->store = $this->connect();
    }

    protected function warehouse(string $name, ?Organization $organization = null): Warehouse
    {
        return Warehouse::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'name' => $name,
            'code' => strtoupper(substr($name, 0, 3)).'-'.bin2hex(random_bytes(2)),
            'is_active' => true,
        ]);
    }

    protected function bin(string $code, Warehouse $warehouse): ProductLocation
    {
        return ProductLocation::create([
            'organization_id' => $warehouse->organization_id,
            'name' => 'Bin '.$code,
            'code' => $code.'-'.bin2hex(random_bytes(2)),
            'warehouse_id' => $warehouse->id,
            'is_active' => true,
        ]);
    }

    protected function product(string $sku, string $name, int $stock, ?ProductLocation $bin = null, ?Organization $organization = null): Product
    {
        $product = Product::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'sku' => $sku,
            'name' => $name,
            'price' => 4,
            'purchase_price' => 2,
            'currency' => 'USD',
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
            'location_id' => $bin?->id,
        ]);

        if ($bin !== null && $stock > 0) {
            ProductLocationStock::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'location_id' => $bin->id,
                'quantity' => $stock,
            ]);
        }

        return $product;
    }

    protected function variant(Product $product, string $sku, string $size, int $stock): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id,
            'organization_id' => $product->organization_id,
            'sku' => $sku,
            'title' => $size,
            'option_values' => ['Size' => $size],
            'price' => 15,
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * A tested, connected store (no WooCommerce call: as if TestConnection passed).
     *
     * @param  array<string, mixed>  $settings
     */
    protected function connect(array $settings = [], ?Organization $organization = null, ?User $actor = null, string $url = self::STORE_URL): Connection
    {
        $organization ??= $this->organization;

        return Connection::create([
            'organization_id' => $organization->id,
            'acting_user_id' => ($actor ?? $this->admin)->id,
            'name' => 'Acme Outdoor',
            'shop_domain' => $url,
            'credentials' => ['consumer_key' => self::CONSUMER_KEY, 'consumer_secret' => self::CONSUMER_SECRET, 'webhook_secret' => self::SECRET],
            'status' => Connection::CONNECTED,
            'remote' => ['store_name' => 'Acme Outdoor', 'currency' => 'USD', 'wc_version' => '9.3.1'],
            'settings' => array_merge(SyncPolicy::sanitize($settings + ['orders_since' => '2026-01-01']), ['push_delay_seconds' => $settings['push_delay_seconds'] ?? 0]),
            'last_success_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function configure(array $settings, ?Connection $connection = null): void
    {
        $connection ??= $this->store;
        $connection->forceFill(['settings' => array_merge($connection->settings ?? [], $settings)])->save();
        $connection->refresh();
    }

    /**
     * Ingest the recorded catalog and confirm every SKU suggestion
     * (BOLT-1, TEE-S, TEE-M).
     */
    protected function mapCatalog(?Connection $connection = null): void
    {
        $connection ??= $this->store;
        $run = app(SyncRecorder::class)->start($connection, 'initial', 'products', 'user');

        foreach ($this->woocommerce->productPages as $page) {
            foreach ($page as $product) {
                app(Catalog::class)->ingest($connection, $product, $run, applyChanges: false);
            }
        }

        Mapping::query()->where('connection_id', $connection->id)->where('status', Mapping::SUGGESTED)->update(['status' => Mapping::MAPPED]);
    }

    protected function mapping(string $entity, string $externalId, ?Connection $connection = null): ?Mapping
    {
        return Mapping::query()
            ->where('connection_id', ($connection ?? $this->store)->id)
            ->where('entity', $entity)
            ->where('external_id', $externalId)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/webhooks/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Deliver a signed webhook the way WooCommerce does.
     *
     * @param  array<string, mixed>|string  $payload
     * @param  array<string, string>  $headers
     */
    protected function webhook(string $topic, array|string $payload, array $headers = [], ?Connection $connection = null, ?string $secret = null): TestResponse
    {
        $connection ??= $this->store;
        $body = is_string($payload) ? $payload : (string) json_encode($payload);
        [$resource, $event] = array_pad(explode('.', $topic, 2), 2, '');

        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_USER_AGENT' => 'WooCommerce/9.3.1 Hookshot (WordPress/6.8.2)',
            'HTTP_X_WC_WEBHOOK_SOURCE' => $connection->shop_domain.'/',
            'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
            'HTTP_X_WC_WEBHOOK_RESOURCE' => $resource,
            'HTTP_X_WC_WEBHOOK_EVENT' => $event,
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => HmacSignature::sign($body, $secret ?? self::SECRET),
            'HTTP_X_WC_WEBHOOK_ID' => '31',
            'HTTP_X_WC_WEBHOOK_DELIVERY_ID' => bin2hex(random_bytes(16)),
        ];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/webhooks/plugins/woocommerce/'.$connection->id, [], [], [], $server, $body);
    }

    /**
     * A member holding exactly these permissions (through a custom role).
     *
     * @param  array<int, string>  $permissions
     */
    protected function worker(array $permissions, ?Organization $organization = null): User
    {
        $organization ??= $this->organization;
        $user = $this->makeUser($organization, 'member');
        $role = Role::create([
            'slug' => 'worker-'.bin2hex(random_bytes(3)),
            'name' => 'Worker',
            'is_system' => false,
            'organization_id' => $organization->id,
            'permissions' => $permissions,
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }
}
