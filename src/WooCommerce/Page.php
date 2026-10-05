<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WooCommerce\WooCommerce;

/**
 * One page of a paginated WooCommerce list (per_page and page, with the
 * page count from the X-WP-TotalPages header).
 *
 * @template T
 */
final class Page
{
    /**
     * @param  array<int, T>  $items
     */
    public function __construct(
        public readonly array $items,
        public readonly int $page = 1,
        public readonly int $totalPages = 1,
    ) {}

    public function hasNextPage(): bool
    {
        return $this->page < $this->totalPages;
    }

    public function nextPage(): ?int
    {
        return $this->hasNextPage() ? $this->page + 1 : null;
    }
}
