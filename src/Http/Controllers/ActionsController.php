<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\WooCommerce\Jobs\DisconnectStore;
use Inventoros\Plugins\WooCommerce\Jobs\ImportOrder;
use Inventoros\Plugins\WooCommerce\Jobs\ImportProduct;
use Inventoros\Plugins\WooCommerce\Jobs\PushInventory;
use Inventoros\Plugins\WooCommerce\Jobs\RunSync;
use Inventoros\Plugins\WooCommerce\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\WooCommerce\Kit\Jobs\TestConnection;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\WooCommerce\Kit\Mapping\MappingStore;
use Inventoros\Plugins\WooCommerce\Kit\Models\Connection;
use Inventoros\Plugins\WooCommerce\Kit\Models\DeadLetter;
use Inventoros\Plugins\WooCommerce\Kit\Models\Mapping;
use Inventoros\Plugins\WooCommerce\Kit\Outbox\Outbox;
use Inventoros\Plugins\WooCommerce\Support\Permissions;
use Inventoros\Plugins\WooCommerce\Sync\Catalog;
use Inventoros\Plugins\WooCommerce\Sync\InventoryPush;
use Inventoros\Plugins\WooCommerce\Sync\OrderImporter;
use Inventoros\Plugins\WooCommerce\Sync\SkuMatcher;
use Inventoros\Plugins\WooCommerce\WooCommerce\StoreUrl;
use Inventoros\Plugins\WooCommerce\WooCommerce\SyncPolicy;
use InvalidArgumentException;

/**
 * Every write the pages make, under /woocommerce/actions (web group:
 * session, CSRF, sign-in). Each one checks woocommerce.manage on the
 * server and loads records only from the user's organization (another
 * organization's id is a 404). Nothing here calls WooCommerce: tests,
 * syncs, pushes and webhook changes are queued.
 */
final class ActionsController extends Controller
{
    private const CREDENTIALS = ['consumer_key', 'consumer_secret', 'webhook_secret'];

    public function storeConnection(Request $request): RedirectResponse
    {
        $user = $this->authorizeManage($request);

        $data = $this->validateConnection($request, null);
        $organizationId = (int) $user->organization_id;

        if (Connection::query()->forOrganization($organizationId)->where('shop_domain', $data['store_url'])->exists()) {
            throw ValidationException::withMessages(['store_url' => __('woocommerce::messages.store_taken')]);
        }

        $connection = Connection::create([
            'organization_id' => $organizationId,
            'acting_user_id' => $user->id,
            'name' => $data['name'],
            'shop_domain' => $data['store_url'],
            'credentials' => [
                'consumer_key' => trim($data['consumer_key']),
                'consumer_secret' => trim($data['consumer_secret']),
                // Inventoros signs nothing with it: WooCommerce signs every
                // delivery with it, and the plugin sets it on each webhook it
                // creates. Generated unless one is given.
                'webhook_secret' => ($data['webhook_secret'] ?? '') !== '' ? $data['webhook_secret'] : Str::random(48),
            ],
            'status' => Connection::PENDING,
            'settings' => SyncPolicy::sanitize($data + ['orders_since' => $data['orders_since'] ?? now()->toDateString()]),
        ]);

        TestConnection::dispatch($connection->id, $user->id);

        return back()->with('success', __('woocommerce::messages.connection_saved'));
    }

    public function updateConnection(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);
        $data = $this->validateConnection($request, $record);

        $credentials = $record->credentials ?? [];
        $retest = false;

        foreach (self::CREDENTIALS as $key) {
            if (trim((string) ($data[$key] ?? '')) !== '') {
                $credentials[$key] = trim((string) $data[$key]);
                $retest = true;
            }
        }

        $before = SyncPolicy::for($record);
        $settings = SyncPolicy::sanitize($data, $record->settings ?? []);
        $retest = $retest || (bool) $settings['query_string_auth'] !== $before->queryStringAuth();

        $record->forceFill([
            'name' => $data['name'],
            'acting_user_id' => $user->id,
            'credentials' => $credentials,
            'settings' => $settings,
        ]);

        if ($retest) {
            $record->status = Connection::PENDING;
        }

        $record->save();

        if ($retest) {
            TestConnection::dispatch($record->id, $user->id);
        } elseif ($before->stockWarehouses() !== SyncPolicy::for($record)->stockWarehouses()
            || ($before->pullsStock() && SyncPolicy::for($record)->pushesStock())) {
            // What WooCommerce should show changed: push every mapped item.
            $this->queueFullPush($record->id);
        }

        return back()->with('success', __('woocommerce::messages.connection_updated'));
    }

    public function testConnection(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        TestConnection::dispatch($record->id, $user->id);

        return back()->with('success', __('woocommerce::messages.test_queued'));
    }

    public function resumeConnection(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        app(ConnectionHealth::class)->resume($this->connection($request, $connection));

        return back()->with('success', __('woocommerce::messages.resumed'));
    }

    /**
     * Stop syncing at once (the webhook URL answers 404 from now on), then
     * remove the store's webhooks and the connection in the background.
     * Mappings, history and queued work go with it (foreign keys); the
     * orders and stock changes it made are core records and stay.
     */
    public function destroyConnection(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $record->forceFill(['status' => Connection::DISCONNECTED])->save();
        DisconnectStore::dispatch($record->id);

        return redirect()->route('woocommerce.overview')->with('success', __('woocommerce::messages.connection_removed'));
    }

    public function sync(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $data = $request->validate([
            'resource' => ['required', Rule::in(['all', ...RunSync::RESOURCES])],
            'mode' => ['nullable', Rule::in(RunSync::MODES)],
        ]);

        if (! $record->canSync()) {
            return back()->with('error', __('woocommerce::messages.cannot_sync'));
        }

        $resources = $data['resource'] === 'all' ? RunSync::RESOURCES : [$data['resource']];

        RunSync::dispatch($record->id, $resources, $data['mode'] ?? 'manual', 'user', $user->id);

        return back()->with('success', __('woocommerce::messages.sync_queued'));
    }

    public function confirmMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->status !== Mapping::SUGGESTED || $row->internal_id === null) {
            return back()->with('error', __('woocommerce::messages.nothing_to_confirm'));
        }

        app(MappingStore::class)->mark($row, Mapping::MAPPED);
        $this->afterLink($row);

        return back()->with('success', __('woocommerce::messages.mapping_confirmed'));
    }

    public function confirmAll(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $count = 0;
        Mapping::query()->forOrganization($record->organization_id)->where('connection_id', $record->id)
            ->where('entity', Catalog::ENTITY)->where('status', Mapping::SUGGESTED)->whereNotNull('internal_id')
            ->orderBy('id')
            ->each(function (Mapping $row) use (&$count) {
                app(MappingStore::class)->mark($row, Mapping::MAPPED);
                $this->afterLink($row);
                $count++;
            });

        return back()->with('success', __('woocommerce::messages.mappings_confirmed', ['count' => $count]));
    }

    /**
     * Link a WooCommerce product or variation to the Inventoros product or
     * variant with the given SKU.
     */
    public function linkMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->entity !== Catalog::ENTITY) {
            return back()->with('error', __('woocommerce::messages.cannot_link'));
        }

        $data = $request->validate(['sku' => ['required', 'string', 'max:191']]);
        $candidates = SkuMatcher::candidates((int) $row->organization_id, $data['sku']);

        if (count($candidates) !== 1) {
            throw ValidationException::withMessages(['sku' => count($candidates) === 0
                ? __('woocommerce::messages.sku_not_found')
                : __('woocommerce::messages.sku_ambiguous')]);
        }

        try {
            app(MappingStore::class)->link($row, $candidates[0]['type'], $candidates[0]['id'], Mapping::MAPPED);
        } catch (MappingConflict $conflict) {
            throw ValidationException::withMessages(['sku' => $conflict->getMessage()]);
        }

        $meta = $row->meta ?? [];
        unset($meta['conflict']);
        $row->forceFill(['meta' => $meta])->save();
        $this->afterLink($row);

        return back()->with('success', __('woocommerce::messages.mapping_linked'));
    }

    public function ignoreMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->entity === OrderImporter::ENTITY && $row->internal_id !== null) {
            return back()->with('error', __('woocommerce::messages.cannot_ignore_imported'));
        }

        app(MappingStore::class)->unlink($row, Mapping::IGNORED);

        return back()->with('success', __('woocommerce::messages.mapping_ignored'));
    }

    /**
     * Drop the link and match again by SKU.
     */
    public function resetMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->entity !== Catalog::ENTITY) {
            return back()->with('error', __('woocommerce::messages.cannot_reset_order'));
        }

        app(MappingStore::class)->unlink($row, Mapping::UNMATCHED);
        app(Catalog::class)->match(Connection::query()->forOrganization((int) $row->organization_id)->findOrFail($row->connection_id), $row->refresh());

        return back()->with('success', __('woocommerce::messages.mapping_reset'));
    }

    /**
     * Manual resync of one record: push an item's stock (Inventoros owns
     * stock), read it again from WooCommerce (WooCommerce owns stock), or
     * re-import an order.
     */
    public function resyncMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);
        $connection = Connection::query()->forOrganization((int) $row->organization_id)->findOrFail($row->connection_id);

        if (! $connection->canSync()) {
            return back()->with('error', __('woocommerce::messages.cannot_sync'));
        }

        if ($row->entity === OrderImporter::ENTITY) {
            ImportOrder::dispatch($connection->id, $row->external_id, $row->external_label);

            return back()->with('success', __('woocommerce::messages.resync_queued'));
        }

        if ($row->entity === Catalog::ENTITY && $row->isMapped() && SyncPolicy::for($connection)->pushesStock()) {
            app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject((string) $row->internal_type, (int) $row->internal_id));
            PushInventory::dispatch($connection->id);

            return back()->with('success', __('woocommerce::messages.resync_queued'));
        }

        if ($row->entity === Catalog::ENTITY && $row->isMapped()) {
            ImportProduct::dispatch($connection->id, $row->external_parent_id ?? $row->external_id, $row->external_label);

            return back()->with('success', __('woocommerce::messages.resync_queued'));
        }

        return back()->with('error', __('woocommerce::messages.cannot_resync'));
    }

    public function retryDeadLetter(Request $request, int $deadLetter): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $letter = $this->deadLetter($request, $deadLetter);

        try {
            app(DeadLetterQueue::class)->retry($letter, $user->id);
        } catch (InvalidArgumentException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', __('woocommerce::messages.retry_queued'));
    }

    public function dismissDeadLetter(Request $request, int $deadLetter): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        app(DeadLetterQueue::class)->dismiss($this->deadLetter($request, $deadLetter), $user->id);

        return back()->with('success', __('woocommerce::messages.dismissed'));
    }

    private function afterLink(Mapping $row): void
    {
        if ($row->entity !== Catalog::ENTITY || ! $row->isMapped()) {
            return;
        }

        $connection = Connection::query()->find($row->connection_id);

        if ($connection !== null && $connection->status === Connection::CONNECTED && SyncPolicy::for($connection)->pushesStock()) {
            $delay = SyncPolicy::for($connection)->pushDelay();
            app(Outbox::class)->put($connection, InventoryPush::KIND, InventoryPush::subject((string) $row->internal_type, (int) $row->internal_id), [], $delay);
            PushInventory::dispatch($connection->id)->delay(now()->addSeconds($delay));
        }
    }

    private function queueFullPush(int $connectionId): void
    {
        $connection = Connection::query()->find($connectionId);

        if ($connection !== null && $connection->status === Connection::CONNECTED && SyncPolicy::for($connection)->pushesStock()
            && app(InventoryPush::class)->queueAll($connection) > 0) {
            PushInventory::dispatch($connection->id);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateConnection(Request $request, ?Connection $existing): array
    {
        // The store of an existing connection never changes: a different
        // store is a new connection.
        if ($existing === null) {
            $request->merge(['store_url' => StoreUrl::normalize((string) $request->input('store_url', ''))]);
        }

        $required = $existing === null ? 'required' : 'nullable';
        $organizationId = (int) $request->user()->organization_id;
        $warehouse = Rule::exists('warehouses', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'store_url' => $existing === null ? ['required', 'string', 'max:191'] : ['exclude'],
            'consumer_key' => [$required, 'string', 'max:191', 'regex:/^\s*ck_[A-Za-z0-9]+\s*$/'],
            'consumer_secret' => [$required, 'string', 'max:191', 'regex:/^\s*cs_[A-Za-z0-9]+\s*$/'],
            'webhook_secret' => ['nullable', 'string', 'min:16', 'max:191'],
            'stock_source' => ['required', Rule::in(SyncPolicy::STOCK_SOURCES)],
            'product_source' => ['required', Rule::in(SyncPolicy::PRODUCT_SOURCES)],
            'import_orders' => ['required', 'boolean'],
            'import_statuses' => ['nullable', 'array'],
            'import_statuses.*' => ['string', Rule::in(SyncPolicy::IMPORTABLE_STATUSES)],
            'orders_since' => ['nullable', 'date'],
            'stock_warehouses' => ['nullable', 'array'],
            'stock_warehouses.*' => ['integer', $warehouse],
            'order_warehouse_id' => ['nullable', 'integer', $warehouse],
            'query_string_auth' => ['nullable', 'boolean'],
        ]);

        if ($existing === null && ($problem = StoreUrl::problem($data['store_url'])) !== null) {
            throw ValidationException::withMessages(['store_url' => $problem]);
        }

        $stock = array_map('intval', (array) ($data['stock_warehouses'] ?? []));
        if (isset($data['order_warehouse_id']) && $stock !== [] && ! in_array((int) $data['order_warehouse_id'], $stock, true)) {
            throw ValidationException::withMessages(['order_warehouse_id' => __('woocommerce::messages.order_warehouse_outside_scope')]);
        }

        $data['stock_warehouses'] = $stock;
        $data['order_warehouse_id'] = $data['order_warehouse_id'] ?? null;
        $data['query_string_auth'] = (bool) ($data['query_string_auth'] ?? false);

        return $data;
    }

    private function authorizeManage(Request $request): User
    {
        $user = $request->user();

        abort_unless(Permissions::canManage($user), 403);

        return $user;
    }

    private function connection(Request $request, int $id): Connection
    {
        return Connection::query()
            ->forOrganization((int) $request->user()->organization_id)
            ->where('status', '!=', Connection::DISCONNECTED)
            ->findOrFail($id);
    }

    private function mapping(Request $request, int $id): Mapping
    {
        return Mapping::query()->forOrganization((int) $request->user()->organization_id)->findOrFail($id);
    }

    private function deadLetter(Request $request, int $id): DeadLetter
    {
        return DeadLetter::query()->forOrganization((int) $request->user()->organization_id)->whereNull('resolved_at')->findOrFail($id);
    }
}
