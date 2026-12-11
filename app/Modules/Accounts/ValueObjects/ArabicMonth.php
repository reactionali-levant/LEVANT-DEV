<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * `2026-09` -> `سبتمبر 2026`, for the files a person reads.
 *
 * The manager's export is read beside a supplier invoice, and `2026-09` is a
 * storage format rather than something anybody writes on one. The internal
 * value is unchanged — only this presentation is new.
 *
 * ## Why a table and not `Intl`
 *
 * The same reason the SPA's `arabicDate.ts` uses one: `IntlDateFormatter`
 * renders Arabic-Indic digits (`٢٠٢٦`) and its month names vary with whichever
 * ICU data the host happens to ship. A spreadsheet column has to read the same
 * on the accountant's machine as on the server, and the Western digits are what
 * the rest of this file already uses.
 *
 * ## Why not shared with the SPA's table
 *
 * It cannot be — that one is TypeScript in the browser bundle and this runs in
 * PHP while writing a file. The two lists are the same twelve words and are
 * kept in step by `ArabicMonthTest`, which asserts them literally, rather than
 * by a build step that would couple a spreadsheet to the front-end.
 */
final readonly class ArabicMonth
{
    /** @var array<int,string> */
    private const NAMES = [
        1 => 'يناير',
        2 => 'فبراير',
        3 => 'مارس',
        4 => 'أبريل',
        5 => 'مايو',
        6 => 'يونيو',
        7 => 'يوليو',
        8 => 'أغسطس',
        9 => 'سبتمبر',
        10 => 'أكتوبر',
        11 => 'نوفمبر',
        12 => 'ديسمبر',
    ];

    /**
     * The month in words, or null.
     *
     * Null rather than the input when the value is not a month: this feeds a
     * cell, and echoing `2026-13` back would put a broken internal value in
     * front of the person the translation exists for.
     */
    public static function format(?string $month): ?string
    {
        if ($month === null || ! ProviderBillingPeriod::isMonth($month)) {
            return null;
        }

        [$year, $number] = explode('-', $month, 2);

        return self::NAMES[(int) $number].' '.$year;
    }
}
