<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce;

use Inventoros\Plugins\WooCommerce\Support\Permissions;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 */
final class WooCommercePlugin
{
    public const SLUG = 'woocommerce';

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $manifest,
        private readonly string $path,
    ) {}

    public function register(): void
    {
        $this->registerTranslations();
        $this->registerPermissions();
    }

    /**
     * Server strings live in lang/{locale}/messages.php: __('woocommerce::messages.key').
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'WooCommerce');
        }
    }

    /**
     * @return array<int, class-string>
     */
    public static function commands(): array
    {
        return [];
    }
}
