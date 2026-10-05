<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\Tests\Fakes;

use Inventoros\Plugins\WooCommerce\WooCommerce\HostResolver;

/**
 * DNS without the network: every host resolves to a documentation address
 * treated as public, unless a test says otherwise.
 */
final class FakeHostResolver extends HostResolver
{
    /** @var array<string, array<int, string>> */
    public array $answers = [];

    /** @var array<int, string> */
    public array $asked = [];

    public function resolve(string $host): array
    {
        $this->asked[] = $host;

        return $this->answers[$host] ?? ['93.184.215.14'];
    }
}
