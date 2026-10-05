<?php

/**
 * WooCommerce: the Inventoros Official plugin template.
 *
 * Inventoros requires this file once per PHP process and calls the closure it
 * returns once per application (route:cache and the test suite boot more than
 * one). Everything the plugin registers happens in WooCommercePlugin::register().
 */

use Inventoros\Plugins\WooCommerce\WooCommercePlugin;

require_once __DIR__.'/bootstrap.php';

return static function (string $slug, array $manifest): void {
    (new WooCommercePlugin($slug, $manifest, __DIR__))->register();
};
