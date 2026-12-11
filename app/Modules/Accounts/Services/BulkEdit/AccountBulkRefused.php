<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\BulkEdit;

use InvalidArgumentException;

/**
 * A bulk edit refused whole: nothing was written.
 *
 * `account_not_found` when a selected id is missing OR outside the actor's
 * scope — one answer for both, so a selection cannot probe which ids exist.
 * `bulk_rows_refused` when every row is visible but some cannot take the
 * change, with each of those rows and the reason its own one-row edit would
 * give; the employee sees which rows to take out and keeps the selection.
 */
final class AccountBulkRefused extends InvalidArgumentException
{
    public const NOT_FOUND = 'account_not_found';

    public const ROWS_REFUSED = 'bulk_rows_refused';

    /**
     * @param  list<array{account_id:int,account_number:string,code:string}>  $rows
     */
    private function __construct(string $code, public readonly array $rows = [])
    {
        parent::__construct($code);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    /** @param list<array{account_id:int,account_number:string,code:string}> $rows */
    public static function rows(array $rows): self
    {
        return new self(self::ROWS_REFUSED, $rows);
    }
}
