<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Database\Eloquent\Builder;

/**
 * The order an account list is read in, when nobody asked for another.
 *
 * Standard accounts before mini, each in natural numeric order — so `2` comes
 * before `10`, `M5` after `1300`, and `00123` (a zero-padded `123`) before
 * `500`. Levant Link wrote this as `CAST(... AS UNSIGNED)`, which is MySQL-only;
 * coercing the stripped digits to a number with `+ 0` sorts by VALUE on both
 * drivers without a driver-specific cast. An earlier digit-count-then-
 * lexicographic key got every unpadded number right but put `00123` — five
 * digits — after `500`, three digits; a value sort puts it in its true place.
 *
 * ## Why it is a class
 *
 * It was four `orderByRaw` lines private to `StarlinkAccountController`, which
 * was fine while one surface used it. The sender device list is a second, and a
 * second copy of this SQL is how two screens showing the same accounts end up
 * disagreeing about which one is first — `1, 10, 100, 2` on one of them, and
 * nobody notices until somebody scrolls.
 *
 * The table name is a parameter rather than a constant because the controller
 * joins hierarchy tables and needs the columns qualified; a caller with no
 * joins passes the default and gets the same order.
 *
 * ## The tiebreak is not decoration
 *
 * `id` last, always. Two accounts can normalise to the same sort key — `M1300`
 * and `1300` differ only by the stripped prefix — and without a deterministic
 * final key a paginated list can repeat a row on page 2 that it already showed
 * on page 1, or skip one entirely. That is invisible in a table somebody
 * scrolls and obvious in a device list somebody counts.
 */
final readonly class NaturalAccountNumberOrder
{
    /**
     * @param  Builder<StarlinkAccount>  $query
     * @param  string  $table  qualified prefix, for callers that join
     * @return Builder<StarlinkAccount>
     */
    public static function apply(Builder $query, string $table = 'starlink_accounts'): Builder
    {
        /*
         * The `m` is stripped rather than matched, so `M1300` sorts among the
         * numbers by its digits and the leading CASE is what keeps the whole
         * mini block after the standard one.
         */
        $stripped = "REPLACE(LOWER({$table}.account_number), 'm', '')";

        return $query
            ->orderByRaw("CASE WHEN LOWER({$table}.account_number) LIKE 'm%' THEN 1 ELSE 0 END")
            // Value, not digit count: `+ 0` coerces the stripped digits to a
            // number on SQLite and MySQL alike, so `00123` sorts as 123 (before
            // `500`) instead of after it. The lexicographic line below is now
            // only the tiebreak for two spellings of the SAME value — `00123`
            // before `123` — kept so a paginated list is deterministic.
            ->orderByRaw("({$stripped}) + 0")
            ->orderByRaw($stripped)
            ->orderBy("{$table}.id");
    }
}
