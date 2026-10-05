<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

/**
 * Turns WooCommerce records into one shape, whether they came from the REST
 * API or from a webhook (WooCommerce sends the same REST representation in
 * both, so this is mostly about types, money and GMT timestamps).
 *
 * Product:  id, type (simple|variable|variation|grouped|external), name,
 *           status, sku, updated_at, partial,
 *           variants[id, product_id, sku, title, price, manage_stock
 *           (true|false|"parent"), stock_quantity, stock_status,
 *           options{name: value}]
 *           A simple product is its own single variant; a variable
 *           product's variants are its variations. A variation delivered on
 *           its own becomes a partial product holding just that variation.
 * Order:    id, number, name, status, created_at, updated_at, currency,
 *           email, customer_name, address, note, payment_method, paid_at,
 *           tax, shipping, discount, total,
 *           line_items[id, product_id, variation_id, item_id, sku, title,
 *           quantity, price (unit, before discounts), discount (line)]
 */
final class Normalizer
{
    public const STOCKABLE_TYPES = ['simple', 'variable', 'variation'];

    /**
     * @param  array<string, mixed>  $product
     * @param  array<int, array<string, mixed>>  $variations
     * @return array<string, mixed>
     */
    public static function product(array $product, array $variations = []): array
    {
        $type = strtolower((string) ($product['type'] ?? 'simple'));
        $parentId = self::id($product['parent_id'] ?? null);

        // A variation delivered on its own (a webhook, a single read).
        if ($type === 'variation' || ($parentId !== null && $parentId !== '0')) {
            return [
                'id' => $parentId,
                'type' => 'variable',
                'name' => self::parentName((string) ($product['name'] ?? '')),
                'status' => strtolower((string) ($product['status'] ?? 'publish')),
                'sku' => null,
                'updated_at' => self::time($product['date_modified_gmt'] ?? null, $product['date_modified'] ?? null),
                'partial' => true,
                'variants' => [self::variation($product, $parentId)],
            ];
        }

        $id = self::id($product['id'] ?? null);
        $variants = match ($type) {
            'variable' => array_values(array_map(fn (array $variation) => self::variation($variation, $id), $variations)),
            'simple' => [self::simpleAsVariant($product)],
            default => [],
        };

        return [
            'id' => $id,
            'type' => $type,
            'name' => (string) ($product['name'] ?? ''),
            'status' => strtolower((string) ($product['status'] ?? 'publish')),
            'sku' => self::sku($product['sku'] ?? null),
            'updated_at' => self::time($product['date_modified_gmt'] ?? null, $product['date_modified'] ?? null),
            'partial' => false,
            'variation_ids' => array_values(array_map(fn ($v) => (string) (is_array($v) ? ($v['id'] ?? '') : $v), (array) ($product['variations'] ?? []))),
            'variants' => $variants,
        ];
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private static function simpleAsVariant(array $product): array
    {
        $id = self::id($product['id'] ?? null);

        return [
            'id' => $id,
            'product_id' => $id,
            'sku' => self::sku($product['sku'] ?? null),
            'title' => '',
            'price' => self::price($product),
            'manage_stock' => self::manageStock($product['manage_stock'] ?? false),
            'stock_quantity' => self::quantity($product['stock_quantity'] ?? null),
            'stock_status' => (string) ($product['stock_status'] ?? ''),
            'options' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $variation
     * @return array<string, mixed>
     */
    public static function variation(array $variation, ?string $productId): array
    {
        $options = [];

        foreach ((array) ($variation['attributes'] ?? []) as $attribute) {
            if (is_array($attribute) && isset($attribute['name'], $attribute['option'])) {
                $options[(string) $attribute['name']] = (string) $attribute['option'];
            }
        }

        return [
            'id' => self::id($variation['id'] ?? null),
            'product_id' => $productId ?? self::id($variation['parent_id'] ?? null),
            'sku' => self::sku($variation['sku'] ?? null),
            'title' => implode(' / ', $options),
            'price' => self::price($variation),
            'manage_stock' => self::manageStock($variation['manage_stock'] ?? false),
            'stock_quantity' => self::quantity($variation['stock_quantity'] ?? null),
            'stock_status' => (string) ($variation['stock_status'] ?? ''),
            'options' => $options,
        ];
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    public static function order(array $order): array
    {
        $billing = is_array($order['billing'] ?? null) ? $order['billing'] : [];
        $shipping = is_array($order['shipping'] ?? null) ? $order['shipping'] : [];

        $name = trim(((string) ($billing['first_name'] ?? '')).' '.((string) ($billing['last_name'] ?? '')));
        if ($name === '') {
            $name = trim(((string) ($shipping['first_name'] ?? '')).' '.((string) ($shipping['last_name'] ?? '')));
        }
        if ($name === '' && ($billing['company'] ?? '') !== '') {
            $name = (string) $billing['company'];
        }

        $number = (string) ($order['number'] ?? $order['id'] ?? '');
        $email = trim((string) ($billing['email'] ?? ''));

        return [
            'id' => self::id($order['id'] ?? null),
            'number' => $number,
            'name' => $number === '' ? '' : '#'.$number,
            'status' => strtolower((string) ($order['status'] ?? '')),
            'created_at' => self::time($order['date_created_gmt'] ?? null, $order['date_created'] ?? null),
            'updated_at' => self::time($order['date_modified_gmt'] ?? null, $order['date_modified'] ?? null),
            'paid_at' => self::time($order['date_paid_gmt'] ?? null, $order['date_paid'] ?? null),
            'currency' => strtoupper((string) ($order['currency'] ?? '')),
            'email' => $email === '' ? null : $email,
            'customer_name' => $name === '' ? null : $name,
            'address' => self::address(self::hasAddress($shipping) ? $shipping : $billing),
            'note' => ($order['customer_note'] ?? '') !== '' ? (string) $order['customer_note'] : null,
            'payment_method' => ($order['payment_method_title'] ?? '') !== '' ? (string) $order['payment_method_title'] : null,
            'tax' => self::money($order['total_tax'] ?? null),
            'shipping' => self::money($order['shipping_total'] ?? null),
            'discount' => self::money($order['discount_total'] ?? null),
            'total' => self::money($order['total'] ?? null),
            'line_items' => array_values(array_map([self::class, 'lineItem'], array_filter((array) ($order['line_items'] ?? []), 'is_array'))),
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function lineItem(array $line): array
    {
        $quantity = (int) ($line['quantity'] ?? 0);
        $productId = self::id($line['product_id'] ?? null);
        $variationId = self::id($line['variation_id'] ?? null);
        $productId = $productId === '0' ? null : $productId;
        $variationId = $variationId === '0' ? null : $variationId;

        $subtotal = (float) ($line['subtotal'] ?? 0);
        $total = (float) ($line['total'] ?? $subtotal);
        $unit = $quantity > 0 ? $subtotal / $quantity : (float) ($line['price'] ?? 0);

        return [
            'id' => self::id($line['id'] ?? null),
            'product_id' => $productId,
            'variation_id' => $variationId,
            'item_id' => $variationId ?? $productId,
            'sku' => self::sku($line['sku'] ?? null),
            'title' => (string) ($line['name'] ?? ''),
            'quantity' => $quantity,
            'price' => self::money($unit),
            'discount' => self::money(max(0.0, $subtotal - $total)),
        ];
    }

    /**
     * A decimal string with two places from a WooCommerce money string or
     * number.
     */
    public static function money(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * WooCommerce's *_gmt fields carry no zone ("2026-10-04T10:00:00"):
     * mark them UTC. Falls back to the store-local field as given.
     */
    public static function time(mixed $gmt, mixed $local = null): ?string
    {
        if (is_string($gmt) && $gmt !== '') {
            return preg_match('/(Z|[+-]\d\d:?\d\d)$/', $gmt) === 1 ? $gmt : $gmt.'Z';
        }

        return is_string($local) && $local !== '' ? $local : null;
    }

    private static function id(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_scalar($value)) {
            return null;
        }

        return (string) $value;
    }

    private static function sku(mixed $value): ?string
    {
        $sku = trim((string) ($value ?? ''));

        return $sku === '' ? null : $sku;
    }

    private static function quantity(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * true, false, or "parent" (a variation whose stock the parent product keeps).
     */
    private static function manageStock(mixed $value): bool|string
    {
        if ($value === 'parent') {
            return 'parent';
        }

        return $value === true || $value === 1 || $value === '1' || $value === 'yes' || $value === 'true';
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private static function price(array $record): ?string
    {
        $price = $record['regular_price'] ?? null;

        if (! is_numeric($price)) {
            $price = $record['price'] ?? null;
        }

        return is_numeric($price) ? self::money($price) : null;
    }

    /**
     * "T-shirt - Small" (a variation's name) becomes "T-shirt".
     */
    private static function parentName(string $name): string
    {
        $cut = strrpos($name, ' - ');

        return $cut === false ? $name : substr($name, 0, $cut);
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private static function hasAddress(array $address): bool
    {
        return trim((string) ($address['address_1'] ?? '')) !== '';
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private static function address(array $address): ?string
    {
        $parts = [
            $address['address_1'] ?? null,
            $address['address_2'] ?? null,
            $address['city'] ?? null,
            $address['state'] ?? null,
            $address['postcode'] ?? null,
            $address['country'] ?? null,
        ];

        $text = implode(', ', array_filter(array_map(fn ($part) => is_string($part) && trim($part) !== '' ? trim($part) : null, $parts)));

        return $text === '' ? null : $text;
    }
}
