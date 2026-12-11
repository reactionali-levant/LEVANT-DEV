<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport\Workbook;

/**
 * The account workbook's shape, stated once.
 *
 * These nineteen headers, in this order, with these exact spellings — including
 * the two that carry a trailing space and the one whose Arabic is misspelled.
 * They are not typos to fix: they are what is in the company file, and the
 * mapping has always matched them literally. Correcting one here would stop the
 * column resolving and the workbook would import with a field silently missing.
 *
 * This is the same contract `LeventAccountMapper` enforces from inside Excel. It
 * is restated in PHP rather than parsed out of the VBA because the web importer
 * must not depend on a file that is now frozen — but the two must agree, and
 * `WorkbookReaderTest` fails if they drift.
 *
 * ## No column is added, removed or reordered
 *
 * The web importer accepts the completed Data Entry workbook as it is. There is
 * no helper column, no technical column, and nothing the operator has to add
 * before uploading. That is the whole point of moving off VBA: the file stays
 * exactly what it was.
 */
final class WorkbookContract
{
    /**
     * The worksheet the accounts live on: its current name.
     *
     * The workbook heads it «الصفحة الرئيسية» now; it was «عام» when the pack
     * was first built, and both are accepted (`SHEETS`). The VBA pack has
     * resolved both since the rename (`ResolveAccountsSheet`); this reader
     * looked only for «عام», so the very workbook the sync button writes to
     * every day was refused here as `sheet_missing` (ACC-04).
     */
    public const SHEET = 'الصفحة الرئيسية';

    /** The name the pack was first built against, still accepted. */
    public const LEGACY_SHEET = 'عام';

    /**
     * Every accepted name, current first. Resolved by NAME, never by tab
     * position — helper sheets on either side change nothing — and by the
     * same rule as the VBA pack: one present wins; both present, the one
     * holding the account table wins, and two tables are refused rather than
     * guessed; neither present is refused naming both.
     *
     * @var list<string>
     */
    public const SHEETS = [self::SHEET, self::LEGACY_SHEET];

    /**
     * Where the header row sits in the workbook as it is usually saved.
     *
     * A default and no longer a rule. The reader **finds** the header row (see
     * `HEADER_SEARCH_ROWS`); this constant is only what the test fixtures write
     * to and what the documentation quotes.
     */
    public const HEADER_ROW = 2;

    /**
     * How far down the sheet the header row is looked for.
     *
     * The real workbook has been seen with headers on row 2 under an
     * informational count row, and on row 1 once that row was deleted - the
     * same file, one edit apart, and a parser pinned to row 2 called the second
     * one "all eighteen columns missing". Whether somebody keeps a summary line
     * above the table is not a contract, so it is not treated as one.
     *
     * Five rows is a deliberate ceiling rather than a scan of the sheet: the
     * header row is at the top of a table people work in every day, and looking
     * further would start finding coincidences.
     */
    public const HEADER_SEARCH_ROWS = 5;

    /**
     * The account table is columns A..S of the header row. Exactly nineteen.
     *
     * This is the table boundary, and it is a stated business contract rather
     * than anything inferred from the file. Two rules were tried and both were
     * wrong: the sheet's used width drags in whatever the operator keeps beside
     * the data, and "stop at the first empty header cell" assumes a gap that
     * need not exist — a helper column butted straight against column S would be
     * read as an extra account column, and a helper captioned `KIT` would
     * then look exactly like a duplicated one.
     *
     * A fixed count, compared in order, ends both problems: everything from
     * column T rightwards is outside the table and is never looked at, whatever
     * it holds and however close it sits.
     *
     * It was eighteen until رمز الأمين was inserted at column B. The count and
     * `headers()` move together and always have — the file this validates IS the
     * workbook the VBA pack writes, so a column added to one is a column added
     * to both or an operator meets `workbook_structure_invalid` on a file that
     * is in fact correct.
     */
    public const COLUMN_COUNT = 19;

    /** The account-number column. Its own constant: it is an identity, not a field. */
    public const ACCOUNT_NUMBER_HEADER = 'الرقم';

    /**
     * Header → canonical import field, for the seventeen columns that carry data.
     *
     * The values are the SAME field names `AccountCsvReader` produces, because
     * the workbook is an input adapter and not a second contract. A column named
     * differently here would mean the planner had to know which file a row came
     * from, which is exactly the split this consolidation removed.
     *
     * `الرقم` is deliberately absent: it selects the row rather than being one
     * of its values. `القيمة المالية` is absent too — its cell needs a PARSER
     * rather than a mapping, see `FINANCIAL_HEADER`. (It was absent for a
     * second reason until the currency drop: it produced two fields that had to
     * move together. It produces one now, and is still not a mapping.)
     *
     * `التصنيف` / `الجهة` / `الجهة الفرعية` map to `source_*` rather than to id
     * columns: they are names the resolver reads inside the actor's scope, never
     * account columns, and the writer's whitelist would drop them anyway.
     *
     * @var array<string,string>
     */
    public const FIELD_HEADERS = [
        // Finance's own identifier for the account, in their external
        // accounting program. Free-form text: no grammar, no uniqueness, and
        // never read as a number — `00012345` is not `12345`.
        'رمز الأمين' => 'ameen_code',
        'النوع' => 'type',
        'اسم الحساب ' => 'account_name',
        'S/N' => 'serial_number',
        'KIT' => 'kit_number',
        'UT' => 'ut_number',
        'ACC' => 'acc_number',
        'ملاحظات' => 'notes',
        'التصنيف' => 'source_classification',
        'الجهة' => 'source_entity',
        'الجهة الفرعية' => 'source_distribution_place',
        'تاريح استحقاق الدفع' => 'payment_due_date',
        'الحالة المالية' => 'financial_status',
        'تاريخ الدفع' => 'payment_date',
        'نوع الملكية' => 'ownership_type',
        'حساب الفوترة' => 'billing_account',
        'حالة الخدمة ' => 'service_status',
    ];

    /**
     * The two columns Excel stores as serial numbers rather than as text.
     *
     * A date cell holds a float — 45678, not "2025-01-04" — and `getValue()`
     * returns exactly that, so without this the importer would file the serial
     * number as the payment date. Read through the cell's own date format, which
     * is where Excel keeps the fact that the number is a date at all.
     *
     * @var list<string>
     */
    public const DATE_HEADERS = ['تاريح استحقاق الدفع', 'تاريخ الدفع'];

    /**
     * Columns that hold an IDENTIFIER, never a number, whatever Excel thinks.
     *
     * The mirror image of `DATE_HEADERS`, and the same underlying problem: the
     * cell's type is Excel's opinion, not the column's meaning. An Ameen code
     * is a string of characters Finance hands over. Read as a number,
     * `00012345` comes back as `12345` and a code past fifteen digits comes
     * back rounded and then renders as `1.2345E+19` — three different values
     * for one identifier, none of which the operator typed.
     *
     * The workbook column is formatted as Text by the VBA pack, which is what
     * actually preserves a leading zero at entry time; nothing here can put
     * back a zero Excel discarded before this code ever saw the file. This
     * rule is the second half: whatever numeric value does arrive is rendered
     * as plain digits rather than in scientific notation, so what the server
     * stores is what the cell shows.
     *
     * Only رمز الأمين is listed. S/N, KIT, UT and ACC are identifiers too and
     * are read exactly as they were before this column existed; widening the
     * rule to them would change how existing estate data imports, which is a
     * separate decision with its own evidence.
     *
     * @var list<string>
     */
    public const TEXT_HEADERS = ['رمز الأمين'];

    /**
     * The financial column, which needs a parser rather than a mapping.
     *
     * Not in `FIELD_HEADERS` because the cell is not the value: it yields
     * `financial_amount` only after `FinancialCellParser` has read it, which is
     * a different thing from a header naming a field.
     *
     * It used to yield `financial_amount` AND `currency`, which had to move
     * together. Currency was removed from the account financial value, so the
     * cell produces one field — but still not by mapping.
     *
     * `WorkbookReader` still does not use `setReadDataOnly(true)`, and the
     * number format is still passed to the parser. Measured on a 5,000-row
     * fixture, loading styles costs
     * nothing (0.8 s and 36 MB either way — xlsx styles are shared, not
     * per-cell), and it still executes nothing: PhpSpreadsheet has no VBA
     * interpreter and `vbaProject.bin` is never unpacked.
     */
    public const FINANCIAL_HEADER = 'القيمة المالية';

    /**
     * Canonical header => the older spellings still accepted in its place.
     *
     * ## Why this exists at all
     *
     * The business renamed the sub-entity column: the workbook heads it
     * `الجهة الفرعية`, where it used to read `مكان التوزيع`. The VBA mapper
     * accepted both from the day of the rename. This class accepted only the
     * OLD one — so the very workbook the sync button writes to every day was
     * refused by the web importer as `workbook_structure_invalid`, and the two
     * Excel surfaces disagreed about whether a correct file was correct.
     *
     * One canonical spelling now, named in `headers()` and in `FIELD_HEADERS`,
     * and the old one accepted beside it. `LeventVbaPackContractTest` asserts
     * the two sides agree column for column, so this cannot drift again.
     *
     * An alias is a SPELLING of the same column, never a second column: it
     * matches at the same position and resolves to the same field.
     *
     * @var array<string,list<string>>
     */
    public const HEADER_ALIASES = [
        'الجهة الفرعية' => ['مكان التوزيع'],
    ];

    /**
     * Whether a header row satisfies the contract, aliases included.
     *
     * Position by position against `normalizedHeaders()`: same length, same
     * order, and each cell either the canonical spelling or one of that
     * column's accepted older ones. Nothing else is loosened — a renamed,
     * missing, duplicated or reordered column still fails.
     *
     * @param  list<string>  $found  normalized header cells, in sheet order
     */
    public static function headerRowMatches(array $found): bool
    {
        $expected = self::normalizedHeaders();
        if (count($found) !== count($expected)) {
            return false;
        }

        foreach ($expected as $position => $header) {
            $cell = $found[$position] ?? '';
            if ($cell === $header) {
                continue;
            }
            if (! in_array($cell, self::normalizedAliasesFor($header), true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every spelling this column answers to, canonical first, normalized.
     *
     * @return list<string>
     */
    public static function acceptedSpellings(string $canonical): array
    {
        return array_merge(
            [self::normalizeHeader($canonical)],
            self::normalizedAliasesFor(self::normalizeHeader($canonical)),
        );
    }

    /** @return list<string> */
    private static function normalizedAliasesFor(string $normalizedHeader): array
    {
        foreach (self::HEADER_ALIASES as $canonical => $aliases) {
            if (self::normalizeHeader($canonical) === $normalizedHeader) {
                return array_values(array_map(self::normalizeHeader(...), $aliases));
            }
        }

        return [];
    }

    /**
     * A header cell as it is compared.
     *
     * Surrounding whitespace only - including the non-breaking space Excel
     * leaves behind when a label is pasted or typed after an Arabic word.
     * Three of the real headers carry a trailing space, and whether they do is
     * invisible on screen and changes nothing about which column is which.
     *
     * Nothing inside the label is touched: the spelling, the word order and the
     * historical typo in the due-date header are all still matched exactly.
     * This makes an invisible difference stop mattering, and nothing else.
     */
    public static function normalizeHeader(string $header): string
    {
        // U+00A0 NBSP, U+202F narrow NBSP, U+2007 figure space, plus the
        // ordinary ASCII whitespace set.
        return trim($header, " \t\n\r\0\x0B\u{00A0}\u{202F}\u{2007}");
    }

    /**
     * The nineteen headers as they are compared - normalized, in order.
     *
     * @return list<string>
     */
    public static function normalizedHeaders(): array
    {
        return array_map(self::normalizeHeader(...), self::headers());
    }

    /**
     * Every header the sheet must carry, in order.
     *
     * @return list<string>
     */
    public static function headers(): array
    {
        return [
            'الرقم',
            'رمز الأمين',
            'النوع',
            'اسم الحساب ',
            'S/N',
            'KIT',
            'UT',
            'ACC',
            'ملاحظات',
            'التصنيف',
            'الجهة',
            'الجهة الفرعية',
            'تاريح استحقاق الدفع',
            'الحالة المالية',
            'تاريخ الدفع',
            'نوع الملكية',
            'حساب الفوترة',
            'القيمة المالية',
            'حالة الخدمة ',
        ];
    }
}
