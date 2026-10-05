<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

use Inventoros\Plugins\WooCommerce\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\WooCommerce\Kit\Exceptions\TransientError;

/**
 * Store addresses, and the guard that keeps requests away from private
 * networks (SSRF).
 *
 * A store URL is typed by a person, so before any request it must be:
 *  - https on the default port, with no user name or password in it;
 *  - a host name with a dot (no IP literal, no localhost, no .local,
 *    .localhost, .test, .internal, .lan or .home.arpa name);
 *  - resolving only to public addresses (checked again right before each
 *    client is built, and the connection is pinned to the checked address
 *    so a DNS change between the check and the request cannot redirect it).
 * Redirects are never followed (HttpWooCommerceClient).
 *
 * A WordPress site installed in a folder keeps its path:
 * "https://example.com/shop".
 */
final class StoreUrl
{
    private const BLOCKED_SUFFIXES = ['.local', '.localhost', '.test', '.internal', '.lan', '.home.arpa', '.invalid', '.example'];

    /**
     * "Example.com/shop/wp-admin/" becomes "https://example.com/shop".
     * http:// is kept, so validation can refuse it with a clear message.
     */
    public static function normalize(string $input): string
    {
        $value = trim($input);

        if ($value === '') {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) !== 1) {
            $value = 'https://'.$value;
        }

        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['host'])) {
            return $value;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = rtrim(strtolower($parts['host']), '.');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $user = isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '';
        $path = (string) ($parts['path'] ?? '');

        // The admin, the REST root or a page of the store all point at the site.
        $path = (string) preg_replace('#/(wp-admin|wp-json|wp-login\.php|index\.php)(/.*)?$#i', '', $path);
        $path = rtrim($path, '/');

        return $scheme.'://'.$user.$host.$port.$path;
    }

    /**
     * Why the URL cannot be used, or null when it can.
     */
    public static function problem(?string $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return 'Enter the address of the WooCommerce store.';
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return 'That is not a web address.';
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return 'The store must be reached over https: WooCommerce sends the API keys with every request.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Leave the user name and password out of the address.';
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return 'Use the store address on the standard https port.';
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            return 'Leave the query string out of the address.';
        }

        $host = strtolower($parts['host']);

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return 'Use the store\'s domain name, not an IP address.';
        }

        if ($host === 'localhost' || ! str_contains($host, '.') || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return 'Use the store\'s public domain name.';
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return 'Use the store\'s public domain name.';
            }
        }

        return null;
    }

    public static function valid(?string $url): bool
    {
        return self::problem($url) === null;
    }

    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * Host and path without the scheme: "example.com/shop". Used in order
     * references and labels.
     */
    public static function label(string $url): string
    {
        return (string) preg_replace('#^https?://#i', '', $url);
    }

    /**
     * Whether two addresses are the same site (ignoring "www." and a
     * trailing slash).
     */
    public static function sameSite(string $a, string $b): bool
    {
        $strip = static fn (string $url) => (string) preg_replace('/^www\./', '', self::host($url));

        return $strip($a) === $strip($b);
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Resolve the store's host and return the public address to connect to.
     *
     * @throws PermanentError when the host resolves to a private or reserved address
     * @throws TransientError when it does not resolve (DNS may be down)
     */
    public static function publicAddress(string $url, HostResolver $resolver): string
    {
        $host = self::host($url);
        $addresses = $resolver->resolve($host);

        if ($addresses === []) {
            throw new TransientError("Could not resolve {$host}.");
        }

        foreach ($addresses as $address) {
            if (! self::isPublicIp($address)) {
                throw new PermanentError("{$host} resolves to a private or reserved address; Inventoros only connects to public stores.");
            }
        }

        return $addresses[0];
    }
}
