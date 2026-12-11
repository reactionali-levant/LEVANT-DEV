<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Services\SmartImport\Workbook\FinancialCellParser;
use App\Modules\Accounts\ValueObjects\AccountCellDate;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use Generator;
use InvalidArgumentException;
use Normalizer;
use RuntimeException;

/**
 * Parses the operational account CSV.
 *
 * The real files come from Levant Link, not from a template we control, so the
 * reader has to cope with what operators actually have: Arabic headers, a known
 * misspelling of one of them, files exported with no header row at all, a BOM,
 * inconsistent Unicode composition, and four different date formats.
 *
 * It deliberately does NOT resolve master data. Unknown classification / entity
 * / place values are returned as pending names for a human to map — inventing
 * hierarchy records during an import would invent access-control boundaries.
 */
final class AccountCsvReader
{
    /** Header title (normalised) => canonical field. */
    private const ALIASES = [
        'الرقم' => 'account_number',
        'رقم الحساب' => 'account_number',
        'account_number' => 'account_number',
        'النوع' => 'type',
        'type' => 'type',
        'اسم الحساب' => 'account_name',
        'account_name' => 'account_name',
        'نوع الجهاز' => 'device_type',
        'device_type' => 'device_type',
        's/n' => 'serial_number',
        'sn' => 'serial_number',
        'serial_number' => 'serial_number',
        'kit' => 'kit_number',
        'kit_number' => 'kit_number',
        'ut' => 'ut_number',
        'ut_number' => 'ut_number',
        'acc' => 'acc_number',
        'acc_number' => 'acc_number',

        // The headers the application's own exporter writes.
        //
        // The legacy Levant Link file used `S/N`, `KIT`, `UT`, `ACC` — short
        // Latin labels — so those were the only aliases the reader knew. The
        // exporter writes the Arabic labels operators actually read, and until
        // now nothing mapped them back: fixing the BOM made the header
        // *recognised*, and then these five columns still arrived unmapped,
        // which is the same round-trip failure one layer down.
        //
        // Additive only. Every legacy alias above is untouched.
        'السيريال' => 'serial_number',
        'رقم الطقم' => 'kit_number',
        'معرّف UT' => 'ut_number',
        'معرّف ACC' => 'acc_number',
        'ملاحظات' => 'notes',
        'notes' => 'notes',
        'التصنيف' => 'classification',
        'classification' => 'classification',
        'الجهة' => 'entity',
        'entity' => 'entity',
        'الجهة الفرعية' => 'distribution_place',
        // The spelling this column carried before the business renamed
        // it. Accepted so a file exported under the old heading still
        // lands in the same column. See WorkbookContract::HEADER_ALIASES.
        'مكان التوزيع' => 'distribution_place',
        'distribution_place' => 'distribution_place',
        'تاريخ استحقاق الدفع' => 'payment_due_date',
        // Known misspelling in the production export — same column.
        'تاريح استحقاق الدفع' => 'payment_due_date',
        // The shorter label the application's own exporter writes.
        'تاريخ الاستحقاق' => 'payment_due_date',
        'payment_due_date' => 'payment_due_date',
        'الحالة المالية' => 'financial_status',
        'financial_status' => 'financial_status',
        'تاريخ الدفع' => 'payment_date',
        'payment_date' => 'payment_date',
        'نوع الملكية' => 'ownership_type',
        'ownership_type' => 'ownership_type',
        'حساب الفوترة' => 'billing_account',
        'billing_account' => 'billing_account',
        'رمز الأمين' => 'ameen_code',
        'ameen_code' => 'ameen_code',
        // The headers the column carried before it became رمز الأمين. Kept
        // so a file exported under the old name still lands in the same
        // column instead of being silently ignored.
        'مؤقت للحاجة' => 'ameen_code',
        'temp_need' => 'ameen_code',
        'حالة الخدمة' => 'service_status',
        'service_status' => 'service_status',

        // One column, one account column. `FinancialCellParser` reads it, so a
        // CSV exported from the workbook carries the money through exactly as
        // the workbook itself does — the whole point of the formats sharing one
        // contract.
        'القيمة المالية' => 'financial_value',
        'financial_value' => 'financial_value',
        // The allocation columns, absorbed from the inventory importer so one
        // file describes the whole account. `service_status` still feeds the
        // machine column when it carries one of the two machine values — that
        // is how the old inventory file, which had only that one column, keeps
        // importing unchanged — but a unified file can now say both things
        // separately and unambiguously.
        'حالة خدمة المخزون' => 'inventory_service_status',
        'inventory_service_status' => 'inventory_service_status',
        'ترتيب التخصيص' => 'allocation_order',
        'allocation_order' => 'allocation_order',
        'اللون' => 'row_color',
        'row_color' => 'row_color',
    ];

    /**
     * Confirmed column order of the legacy export, used only when the file has
     * no header row.
     */
    private const FIXED_ORDER = [
        'account_number', 'type', 'account_name', 'serial_number', 'kit_number',
        'ut_number', 'acc_number', 'notes', 'classification', 'entity',
        'distribution_place', 'payment_due_date', 'financial_status', 'payment_date',
        'ownership_type', 'billing_account', 'ameen_code', 'service_status', 'row_color',
    ];

    /**
     * Every reason this reader refuses a row.
     *
     * Declared as a list because the frontend has to translate all of them, and
     * until now it translated none. `HierarchyResolution`'s codes were mapped;
     * these six were not, so a row rejected here reached the operator as
     * "سبب غير معروف" — unknown reason — which is the least useful thing a
     * validator can say about a file it just read.
     *
     * The contract test asserts the frontend map covers this list *and*
     * `HierarchyResolution`'s. Its previous version checked only the latter,
     * which is why it passed while six codes had no translation: a completeness
     * test is only as complete as the set it compares against.
     *
     * @var list<string>
     */
    public const ROW_ERROR_CODES = [
        'missing_account_number',
        'duplicate_account_number',
        'invalid_account_number',
        'invalid_device_type',
        'invalid_payment_due_date',
        'invalid_row_color',
        'inventory_service_status_invalid',
        'financial_value_unreadable',
        'financial_amount_missing',
        'financial_amount_invalid',
        'financial_value_ambiguous',
    ];

    public function __construct(
        private readonly MasterDataResolver $masterData,
        private readonly FinancialCellParser $financial,
    ) {}

    /**
     * The machine status of a cell: null for "says nothing", false for invalid.
     *
     * Normalisation is `InventoryServiceStatus`'s own, so whatever it would
     * accept later is what is accepted here — one definition of the two legal
     * values rather than a second copy that can drift from it.
     */
    private function machineStatus(mixed $raw): string|false|null
    {
        $value = preg_replace('/^\s+|\s+$/u', '', (string) ($raw ?? ''));
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $status = InventoryServiceStatus::from($value);
        } catch (InvalidArgumentException) {
            return false;
        }

        if ($status === null) {
            return null;
        }

        return $status->isActive() || $status->isInactive() ? $status->value : false;
    }

    /**
     * The whole file, analysed and accumulated.
     *
     * Kept exactly as it was, contract included, because the existing importer
     * depends on every key here. It now delegates per-row work to
     * `normalizeRow()` and reads the file through `rawRows()`, so there is one
     * definition of "what this row means" shared with `stream()`.
     *
     * @return array{
     *   rows: list<array<string,mixed>>,
     *   errors: list<array{row:int,code:string,account_number:?string}>,
     *   summary: array<string,int>,
     *   unresolved: array<string,array<string,array{name:string,count:int}>>,
     *   had_header: bool
     * }
     */
    public function analyze(string $path, int $maxRows): array
    {
        $header = $this->header($path);
        $present = array_flip($header['present']);
        $frequency = $this->accountNumberFrequency($path, $maxRows, $header);

        $rows = [];
        $errors = [];
        $unresolved = ['classification' => [], 'entity' => [], 'distribution_place' => []];
        $summary = array_fill_keys(
            ['total', 'valid', 'invalid', 'duplicate', 'with_unresolved_hierarchy'],
            0,
        );

        foreach ($this->rawRows($path, $maxRows, $header) as $raw) {
            $summary['total']++;
            $outcome = $this->normalizeRow($raw['data'], (int) $raw['row'], $present, $frequency);

            if ($outcome['error'] !== null) {
                $errors[] = $outcome['error'];
                $summary[$outcome['duplicate'] ? 'duplicate' : 'invalid']++;

                continue;
            }

            foreach (['classification', 'entity', 'distribution_place'] as $level) {
                $pending = $outcome['pending'][$level] ?? null;
                if ($pending === null) {
                    continue;
                }
                $hash = $pending['hash'];
                $unresolved[$level][$hash] ??= ['name' => $pending['name'], 'count' => 0];
                $unresolved[$level][$hash]['count']++;
            }
            if ($outcome['has_pending']) {
                $summary['with_unresolved_hierarchy']++;
            }

            $rows[] = $outcome['row'];
            $summary['valid']++;
        }

        return [
            'rows' => $rows,
            'errors' => $errors,
            'summary' => $summary,
            'unresolved' => $unresolved,
            'had_header' => $header['had_header'],
        ];
    }

    /**
     * The same analysis, yielded one row at a time and never accumulated.
     *
     * This exists because `analyze()` cannot be made streaming without changing a
     * contract the existing importer relies on — it returns every row, by design.
     * That is fine at its own scale and wrong for Smart Import, where a
     * 10,000-row file would sit in memory twice: once as raw mapped rows and again
     * as normalised ones.
     *
     * So Smart Import iterates this instead. The only thing held across the whole
     * file is the account-number frequency map, which is strings rather than rows
     * — roughly a megabyte at the 10,000-row cap instead of tens of them.
     *
     * The file is read twice: once to count account numbers (duplicates cannot be
     * detected from a single forward pass), once to yield rows. Two sequential
     * reads of a bounded file are cheaper than holding it all.
     *
     * @return Generator<int, array{
     *   row: ?array<string,mixed>,
     *   error: ?array{row:int,code:string,account_number:?string},
     *   invalid: bool,
     *   duplicate: bool,
     *   pending: array<string,mixed>,
     *   has_pending: bool
     * }>
     */
    public function stream(string $path, int $maxRows): Generator
    {
        $header = $this->header($path);
        $present = array_flip($header['present']);
        $frequency = $this->accountNumberFrequency($path, $maxRows, $header);

        foreach ($this->rawRows($path, $maxRows, $header) as $raw) {
            yield $this->normalizeRow($raw['data'], (int) $raw['row'], $present, $frequency);
        }
    }

    /**
     * One row, validated and normalised, or the reason it cannot be.
     *
     * @param  array<string,string>  $data
     * @param  array<string,int>  $present
     * @param  array<string,int>  $frequency
     * @return array{row: ?array<string,mixed>, error: ?array{row:int,code:string,account_number:?string}, invalid: bool, duplicate: bool, pending: array<string,mixed>, has_pending: bool}
     */
    private function normalizeRow(array $data, int $line, array $present, array $frequency): array
    {
        $number = strtoupper(trim((string) ($data['account_number'] ?? '')));

        if ($number === '') {
            return $this->rowError($line, 'missing_account_number', null, invalid: true);
        }
        /*
         * A repeat is reported, and the row is still normalised.
         *
         * It used to return here with `row => null`, which meant nobody
         * downstream could see what the repeated rows actually said — so every
         * duplicate was a blocker, including the very common case of the same
         * account listed twice with identical values. The planner compares the
         * payloads and only blocks when they disagree; it cannot do that from a
         * row that was thrown away.
         *
         * `error` is still set, so `analyze()` — which checks it first — behaves
         * exactly as before.
         */
        $duplicate = ($frequency[$number] ?? 0) > 1;

        $deviceType = $this->deviceType($data, $number);
        if ($deviceType === null) {
            return $this->rowError($line, 'invalid_device_type', $number, invalid: true);
        }

        try {
            $canonical = AccountNumber::from($number, $deviceType);
        } catch (InvalidArgumentException) {
            return $this->rowError($line, 'invalid_account_number', $number, invalid: true);
        }

        $dueDate = isset($present['payment_due_date']) ? $this->parseDate($data['payment_due_date'] ?? null) : null;
        if ($dueDate === false) {
            return $this->rowError($line, 'invalid_payment_due_date', $number, invalid: true);
        }

        $rowColor = isset($present['row_color']) ? $this->normalizeColor($data['row_color'] ?? null) : null;
        if ($rowColor === false) {
            return $this->rowError($line, 'invalid_row_color', $number, invalid: true);
        }

        // The machine-critical status has exactly two legal values. An absent
        // column and an empty cell both mean "no opinion" and are fine; a value
        // that was written and is neither is a mistake in the file.
        //
        // Rejecting the row rather than ignoring the cell is the decided
        // contract, and the distinction it draws is the one that matters:
        // silence must not carry a destructive intent, but an error somebody
        // typed must not pass as though it never happened. A trailing space in
        // `فعال ` normalises away; `فعالة` does not, and the operator is told
        // rather than left wondering why nothing moved.
        //
        // This applies only to `inventory_service_status`. `service_status` is
        // the free-text operational column — معلق, عطل كهربائي — so an
        // unrecognised value there is ordinary data, not an error, and rejecting
        // it would reject most of the estate.
        if (isset($present['inventory_service_status'])
            && $this->machineStatus($data['inventory_service_status'] ?? null) === false) {
            return $this->rowError($line, 'inventory_service_status_invalid', $number, invalid: true);
        }

        // The money column, if the file has one. Present-but-unreadable blocks
        // the row rather than being ignored: "approximately $130" parsed loosely
        // becomes 130 and is then filed as a fact nobody goes back to check.
        $financial = null;
        if (isset($present['financial_value'])) {
            try {
                // `false` marks "column present, cell empty" — a deliberate
                // clear — and is distinguishable from a column the file never
                // had, which must say nothing about the value at all.
                $financial = $this->financial->parse($this->text($data['financial_value'] ?? null), '') ?? false;
            } catch (InvalidArgumentException $e) {
                return $this->rowError($line, $e->getMessage(), $number, invalid: true);
            }
        }

        // A column the file does not contain must not be interpreted as
        // "clear this value". Only hierarchy levels actually present are
        // resolved and written.
        $hasHierarchyColumns = isset($present['classification'])
            || isset($present['entity'])
            || isset($present['distribution_place']);

        $hierarchy = $hasHierarchyColumns
            ? $this->masterData->resolve(
                $this->text($data['classification'] ?? null),
                $this->text($data['entity'] ?? null),
                $this->text($data['distribution_place'] ?? null),
            )
            : ['ids' => [], 'pending_columns' => [], 'pending' => [], 'has_pending' => false];

        $normalized = [
            'row' => $line,
            'account_number' => $canonical->value,
            'device_type' => $deviceType->value,
            'account_numeric_part' => $canonical->numericPart,

            /*
             | The hierarchy names exactly as the file spelled them.
             |
             | Everything else here is already resolved: `$hierarchy['ids']`
             | carries whatever matched, and the pending columns carry what
             | did not. That is enough for the existing importer, which
             | resolves globally.
             |
             | It is not enough for Smart Import, which has to resolve the
             | same names *inside one actor's scope* — a supervisor's foreign
             | classification must be a scope violation, not a match, and
             | that decision cannot be made from an id somebody else's
             | resolver already chose. So the raw values are carried
             | alongside rather than replaced.
             |
             | Prefixed `source_` deliberately: these are not account columns
             | and must never be mistaken for one. The existing importer
             | writes through its IMPORTABLE whitelist, so they are inert
             | there.
             */
            'source_classification' => $this->text($data['classification'] ?? null),
            'source_entity' => $this->text($data['entity'] ?? null),
            'source_distribution_place' => $this->text($data['distribution_place'] ?? null),
            'source_distribution_place_public_code' => $this->text($data['distribution_place_public_code'] ?? null),

            /*
             * Which hierarchy columns the file HAS, as opposed to what they say.
             *
             * The workbook is authoritative for the data it carries, and the
             * only way to be authoritative about a blank is to know the column
             * was there to be left blank. A CSV that never mentions التصنيف is
             * silent about it; one with an empty التصنيف cell is saying to clear
             * it. Without this list the resolver sees null for both and cannot
             * tell an instruction from an omission.
             */
            'hierarchy_present' => array_values(array_filter(
                ['classification', 'entity', 'distribution_place'],
                static fn (string $level): bool => isset($present[$level]),
            )),
        ] + $hierarchy['ids'] + $hierarchy['pending_columns'];

        if ($financial !== null) {
            // `CLEARED_BY_BLANK`: a present-but-empty cell writes null, which
            // the server reads as "stop showing a price for this account".
            $normalized['financial_value_amount'] = $financial === false ? null : $financial;
        }

        if (isset($present['payment_due_date'])) {
            $normalized['payment_due_date'] = $dueDate;
        }
        if (isset($present['row_color'])) {
            // Parsed and validated, but the writer's whitelist still drops
            // it — row colour is operator-authored, never imported.
            $normalized['row_color'] = $rowColor;
        }

        // Present-but-empty clears it; absent says nothing. A file without a
        // notes column must never be read as "delete every note".
        if (isset($present['notes'])) {
            $normalized['notes'] = $this->text($data['notes'] ?? null);
        }

        foreach ([
            'account_name', 'type', 'serial_number', 'kit_number', 'ut_number',
            'acc_number', 'service_status', 'ownership_type', 'payment_date',
            'financial_status', 'billing_account', 'ameen_code',
            'inventory_service_status', 'allocation_order',
        ] as $column) {
            $value = $this->text($data[$column] ?? null);
            if ($value !== null) {
                $normalized[$column] = $value;
            }
        }

        return [
            'row' => $normalized,
            'error' => $duplicate
                ? ['row' => $line, 'code' => 'duplicate_account_number', 'account_number' => $number]
                : null,
            'invalid' => false,
            'duplicate' => $duplicate,
            'pending' => $hierarchy['pending'],
            'has_pending' => (bool) $hierarchy['has_pending'],
        ];
    }

    /**
     * @return array{row: null, error: array{row:int,code:string,account_number:?string}, invalid: bool, duplicate: bool, pending: array<string,mixed>, has_pending: bool}
     */
    private function rowError(
        int $line,
        string $code,
        ?string $number,
        bool $invalid = false,
        bool $duplicate = false,
    ): array {
        return [
            'row' => null,
            'error' => ['row' => $line, 'code' => $code, 'account_number' => $number],
            'invalid' => $invalid,
            'duplicate' => $duplicate,
            'pending' => [],
            'has_pending' => false,
        ];
    }

    /**
     * How far into the file the header line is looked for.
     *
     * A workbook exported to CSV keeps whatever the operator parks above the
     * table — most often a row counting the accounts. Pinned to line 1, the
     * reader saw that line, recognised nothing, fell back to positional
     * mapping, and then read both the count line and the real header line as
     * accounts: a 5,000-account export previewed as 5,002 rows with two of them
     * nonsense. The workbook reader already searches; this is the same rule for
     * the same file in a different container.
     */
    private const HEADER_SEARCH_LINES = 5;

    /**
     * Where the header is and what it maps, from a short look at the top of the file.
     *
     * Separate from row reading so both passes agree on the column layout without
     * either of them having to hand it to the other.
     *
     * @return array{positions: array<string,int>, had_header: bool, present: list<string>, header_line: int}
     */
    private function header(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('csv_unreadable');
        }

        try {
            $this->skipByteOrderMark($handle);

            $line = 0;
            while ($line < self::HEADER_SEARCH_LINES) {
                $values = $this->readLine($handle);
                if (! is_array($values)) {
                    break;
                }
                $line++;
                $positions = $this->headerPositions(
                    array_map(fn ($v): string => $this->clean((string) $v), $values),
                );
                if ($positions !== null) {
                    return [
                        'positions' => $positions,
                        'had_header' => true,
                        'present' => array_keys($positions),
                        'header_line' => $line,
                    ];
                }
            }

            if ($line === 0) {
                throw new RuntimeException('csv_empty');
            }

            // No recognisable header anywhere near the top: fall back to the
            // confirmed column order, reading from the very first line.
            $positions = array_flip(self::FIXED_ORDER);

            return [
                'positions' => $positions,
                'had_header' => false,
                'present' => array_keys($positions),
                'header_line' => 0,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * One CSV record, with the delimiter set stated in exactly one place.
     *
     * @param  resource  $handle
     * @return list<string|null>|false
     */
    private function readLine($handle): array|false
    {
        return fgetcsv($handle, 0, ',', '"', '\\');
    }

    /**
     * How many times each account number appears in the file.
     *
     * Holds strings, not rows. A duplicate cannot be spotted from a single forward
     * pass, so something has to span the file — this is the cheapest thing that
     * can.
     *
     * @param  array{positions: array<string,int>, had_header: bool, present: list<string>}  $header
     * @return array<string,int>
     */
    private function accountNumberFrequency(string $path, int $maxRows, array $header): array
    {
        $numbers = [];
        foreach ($this->rawRows($path, $maxRows, $header) as $raw) {
            $number = strtoupper(trim((string) ($raw['data']['account_number'] ?? '')));
            if ($number !== '') {
                $numbers[$number] = ($numbers[$number] ?? 0) + 1;
            }
        }

        return $numbers;
    }

    /**
     * Yields raw mapped rows, one at a time, without building a list.
     *
     * @param  array{positions: array<string,int>, had_header: bool, present: list<string>}  $header
     * @return Generator<int, array{row:int,data:array<string,string>}>
     */
    private function rawRows(string $path, int $maxRows, array $header): Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('csv_unreadable');
        }

        try {
            $this->skipByteOrderMark($handle);

            $position = $header['positions'];
            $count = 0;
            $line = 0;

            // Everything above the header line is skipped, whatever it holds —
            // a count, a title, a blank. It is not data and it is not
            // interpreted; it is simply not part of the table. `header_line` is
            // 0 in the positional fallback, so that path still reads from the
            // very first line exactly as it always did.
            for ($skip = 0; $skip < (int) $header['header_line']; $skip++) {
                if (! is_array($this->readLine($handle))) {
                    throw new RuntimeException('csv_empty');
                }
                $line++;
            }

            while (($values = $this->readLine($handle)) !== false) {
                $line++;
                if ($values === [null] || $values === []) {
                    continue;
                }
                if ($count >= $maxRows) {
                    throw new RuntimeException('csv_too_many_rows');
                }
                $mapped = $this->mapRow($values, $position);
                if (trim(implode('', $mapped)) === '') {
                    continue;
                }
                $count++;
                yield ['row' => $line, 'data' => $mapped];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Moves the handle past a UTF-8 byte-order mark, if one is present.
     *
     * This is the whole fix for the export/import round trip, and it is done
     * here — at the file boundary, before any parsing — for a specific reason.
     *
     * The exporter writes a BOM so Excel opens Arabic correctly. That puts
     * three bytes in front of the first field, and when that field is quoted
     * the file begins `<BOM>"رقم الحساب",...`. `fgetcsv` only treats a field as
     * quoted when the quote is the *first* character, so it reads the field as
     * unquoted and the literal `"` characters survive into the value. The first
     * header then matches no alias, `headerPositions()` returns null because it
     * requires `account_number`, and the reader falls back to `FIXED_ORDER` —
     * positional mapping against the legacy Levant Link column order, which is
     * not the exporter's order. Every column silently lands in the wrong field.
     *
     * Stripping the BOM from the parsed *value* afterwards — which `clean()`
     * already tries — cannot fix this, because by then the quotes have already
     * been misread as data. The parse has to be right, not the output.
     *
     * Deliberately narrow: three bytes at offset zero, or nothing. It never
     * touches a cell value, never rewrites the file, and a file without a BOM
     * is rewound and read exactly as before.
     *
     * @param  resource  $handle
     */
    private function skipByteOrderMark($handle): void
    {
        $prefix = fread($handle, 3);
        if ($prefix !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
    }

    /**
     * @param  list<string>  $header
     * @return array<string,int>|null
     */
    private function headerPositions(array $header): ?array
    {
        $positions = [];
        foreach ($header as $index => $title) {
            $key = mb_strtolower($title);
            $field = self::ALIASES[$title] ?? self::ALIASES[$key] ?? null;
            if ($field !== null && ! isset($positions[$field])) {
                $positions[$field] = $index;
            }
        }

        // A header row has to at least identify the account number; anything
        // less is data that happens to contain a recognisable word.
        return isset($positions['account_number']) ? $positions : null;
    }

    /**
     * @param  array<int,string|null>  $values
     * @param  array<string,int>  $position
     * @return array<string,string>
     */
    private function mapRow(array $values, array $position): array
    {
        $out = [];
        foreach ($position as $field => $index) {
            $out[$field] = $this->clean((string) ($values[$index] ?? ''));
        }

        return $out;
    }

    private function clean(string $value): string
    {
        $stripped = preg_replace('/^\xEF\xBB\xBF/', '', $value);
        $normalized = Normalizer::normalize((string) $stripped, Normalizer::FORM_C);

        return trim(is_string($normalized) ? $normalized : (string) $stripped);
    }

    private function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = $this->clean($value);

        return $clean === '' ? null : $clean;
    }

    /**
     * Explicit `device_type` wins; otherwise it is inferred from the account
     * number grammar, where an M prefix means a mini terminal.
     *
     * @param  array<string,string>  $data
     */
    private function deviceType(array $data, string $number): ?DeviceType
    {
        $explicit = $this->text($data['device_type'] ?? null);
        if ($explicit !== null) {
            return DeviceType::tryFrom(mb_strtolower($explicit));
        }

        return str_starts_with($number, 'M') ? DeviceType::Mini : DeviceType::Standard;
    }

    /** @return string|null|false false means "present but unparseable" */
    private function parseDate(?string $raw): string|null|false
    {
        $value = $this->text($raw);
        if ($value === null) {
            return null;
        }

        return AccountCellDate::parse($value) ?? false;
    }

    /** @return string|null|false false means "present but invalid" */
    private function normalizeColor(?string $raw): string|null|false
    {
        $value = $this->text($raw);
        if ($value === null) {
            return null;
        }
        $candidate = str_starts_with($value, '#') ? $value : '#'.$value;

        return preg_match('/^#[0-9A-Fa-f]{6}$/', $candidate) === 1 ? strtolower($candidate) : false;
    }

    /** Exposed so the preview can show which header shape was detected. */
    public function normalizeName(string $value): ?NormalizedName
    {
        return NormalizedName::from($value);
    }
}
