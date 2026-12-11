<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * One page of a requester's devices, with the counts the heading needs.
 *
 * A named type rather than a bare array because the four numbers are easy to
 * confuse: `page` is zero-based, `offset` is the row number of the first item
 * minus one, `total` counts the whole scope and `pageCount` counts pages. Three
 * ints in one signature is exactly where an argument-order mistake hides.
 */
final readonly class SenderDeviceListPage
{
    /** @param list<StarlinkAccount> $accounts */
    public function __construct(
        public array $accounts,
        public int $page,
        public int $pageCount,
        public int $total,
        public int $offset,
    ) {}

    public function isEmpty(): bool
    {
        return $this->accounts === [];
    }

    public function hasPrevious(): bool
    {
        return $this->page > 0;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->pageCount - 1;
    }

    /** The row number of the first and last item, as a human counts them. */
    public function firstRow(): int
    {
        return $this->isEmpty() ? 0 : $this->offset + 1;
    }

    public function lastRow(): int
    {
        return $this->offset + count($this->accounts);
    }
}
