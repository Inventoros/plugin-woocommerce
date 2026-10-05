<?php

/**
 * Runs when the plugin is deleted, whether or not it was active.
 *
 * Removes everything the plugin created and nothing else:
 *  - the webhooks it created in connected stores (best effort, a few
 *    seconds per store at most: a store that is down never blocks this),
 *  - its own tables (by rolling back exactly its own migrations),
 *  - its permission names from roles and permission sets.
 * Core records (products, stock, orders) are never touched.
 */

use App\Models\PermissionSet;
use App\Models\Role;
use Inventoros\Plugins\WooCommerce\Support\Migrations;
use Inventoros\Plugins\WooCommerce\Support\WebhookCleaner;

require_once dirname(__DIR__).'/bootstrap.php';

try {
    WebhookCleaner::removeAll();
} catch (Throwable $error) {
    // Never let a store stop the uninstall; WooCommerce disables webhooks that keep failing.
    report($error);
}

Migrations::reset();

$prefix = 'woocommerce.';
$strip = static function ($model) use ($prefix): void {
    $permissions = $model->permissions ?? [];
    $kept = array_values(array_filter($permissions, fn ($name) => ! str_starts_with((string) $name, $prefix)));

    if (count($kept) !== count($permissions)) {
        $model->permissions = $kept;
        $model->save();
    }
};

Role::query()->whereNotNull('permissions')->each($strip);
PermissionSet::query()->whereNotNull('permissions')->each($strip);
