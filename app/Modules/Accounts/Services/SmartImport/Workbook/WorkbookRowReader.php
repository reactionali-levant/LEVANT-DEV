<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport\Workbook;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountCellDate;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use Generator;
use InvalidArgumentException;
use Normalizer;

/**
 * The account workbook, as the same rows a CSV would have produced.
 *
 * An input adapter and nothing more. It reads `.xlsx` / `.xlsm` through
 * `WorkbookReader`, then hands the planner exactly the shape
 * `AccountCsvReader::stream()` hands it — same keys, same normalisation, same
 * error codes. Everything after this point is format-blind, which is the whole
 * reason there is one importer instead of two.
 *
 * ## Why the rows are held, when the CSV path streams
 *
 * PhpSpreadsheet loads the sheet whole regardless — there is no streaming xlsx
 * reader here to be had — so holding the normalised rows costs nothing that was
 * not already paid. It also buys the one thing the CSV path gets from its
 * second pass: a view of the whole file, which is what makes a numeric identity
 * resolvable in one query instead of one per row.
 */
final class WorkbookRowReader
{
    /**
     * Text columns carried straight through when the cell is not empty.
     *
     * A blank cell is absent from the row, and absent means "says nothing" —
     * the same rule the CSV reader applies. `القيمة المالية` and `ملاحظات` are
     * deliberately not here: their blank is a CLEAR rather than silence, and
     * they are the only two (`AccountRowDiff::CLEARED_BY_BLANK`).
     *
     * @var list<string>
     */
    private const TEXT_FIELDS = [
        'type', 'account_name', 'serial_number', 'kit_number', 'ut_number',
        'acc_number', 'financial_status', 'payment_date',
        'ownership_type', 'billing_account', 'service_status',
        // Read off column B since رمز الأمين was inserted there, and then
        // dropped here: the workbook import never carried it, while the CSV
        // reader and the row sync did (ACC-05). Same rule as the CSV reader —
        // a blank cell says nothing.
        'ameen_code',
    ];

    public function __construct(private readonly WorkbookReader $reader) {}

    public static function handles(string $extension): bool
    {
        return in_array(mb_strtolower($extension), ['xlsx', 'xlsm'], true);
    }

    /**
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
        $parsed = $this->reader->read($path);
        $rows = $parsed['rows'];

        if (count($rows) > $maxRows) {
            throw new WorkbookRowLimitExceeded((string) $maxRows);
        }

        $resolved = $this->resolveNumericCandidates($rows);
        $frequency = $this->frequencies($rows, $resolved);

        foreach ($rows as $raw) {
            yield $this->normalize($raw, $resolved, $frequency);
        }
    }

    /**
     * @param  list<array<string,mixed>>  $raw
     * @param  array<string,list<string>>  $resolved
     * @return array<string,int>
     */
    private function frequencies(array $raw, array $resolved): array
    {
        $counts = [];
        foreach ($raw as $row) {
            $number = $this->identityOf($row, $resolved);
            if ($number !== null) {
                $counts[$number] = ($counts[$number] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * The account number this row names, once a numeric cell has been resolved.
     *
     * @param  array<string,mixed>  $row
     * @param  array<string,list<string>>  $resolved
     */
    private function identityOf(array $row, array $resolved): ?string
    {
        $number = $row['account_number'] ?? null;
        if (is_string($number) && $number !== '') {
            return $number;
        }

        $candidate = $row['numeric_candidate'] ?? null;
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }

        $matches = $resolved[$candidate] ?? [];

        /*
         * Two spellings the digits could mean is an ambiguity, and choosing
         * between them is the one thing that must not happen. One spelling —
         * stored, or stated as text elsewhere in this same file — is the
         * identity the cell lost its zeros from.
         *
         * And NO spelling means the digits are their own identity. This used
         * to refuse instead, on the reasoning that a candidate must never
         * become a create — which read as safety until the estate was
         * legitimately empty: the production clean reset turned every numeric
         * account cell into a blocked row. Digits nothing could collide with
         * are not a guess; they are exactly what the workbook shows.
         */
        if (count($matches) > 1) {
            return null;
        }

        return $matches[0] ?? $candidate;
    }

    /**
     * @param  array<string,mixed>  $raw
     * @param  array<string,list<string>>  $resolved
     * @param  array<string,int>  $frequency
     * @return array{row: ?array<string,mixed>, error: ?array{row:int,code:string,account_number:?string}, invalid: bool, duplicate: bool, pending: array<string,mixed>, has_pending: bool}
     */
    private function normalize(array $raw, array $resolved, array $frequency): array
    {
        $line = (int) $raw['row'];
        $fields = $raw['fields'];
        $number = $this->identityOf($raw, $resolved);

        if ($number === null) {
            /*
             * Either the cell was empty, or it held digits that MORE than one
             * known spelling could claim — `123` beside a stored or in-file
             * `000123`. Minting either spelling would split one device into
             * two identities, so the row is refused; the digits are shown in
             * the report so the operator can see which cell to fix.
             */
            $candidate = $raw['numeric_candidate'] ?? null;

            return $this->rowError(
                $line,
                ($raw['ambiguous'] ?? false) ? 'invalid_account_number' : 'missing_account_number',
                is_string($candidate) && $candidate !== '' ? $candidate : null,
            );
        }

        // No device_type column in the workbook, so the account-number grammar
        // decides — the same fallback the CSV reader uses.
        $deviceType = str_starts_with($number, 'M') ? DeviceType::Mini : DeviceType::Standard;

        try {
            $canonical = AccountNumber::from($number, $deviceType);
        } catch (InvalidArgumentException) {
            return $this->rowError($line, 'invalid_account_number', $number);
        }

        if (($raw['financial_error'] ?? null) !== null) {
            // One unreadable money cell blocks its row and nothing else. The
            // code is the parser's own, so the CSV path and this one report the
            // same fault by the same name.
            return $this->rowError($line, (string) $raw['financial_error']['code'], $number);
        }

        $dueDate = $this->parseDate($fields['payment_due_date'] ?? null);
        if ($dueDate === false) {
            return $this->rowError($line, 'invalid_payment_due_date', $number);
        }

        $normalized = [
            'row' => $line,
            'account_number' => $canonical->value,
            'device_type' => $deviceType->value,
            'account_numeric_part' => $canonical->numericPart,
            'source_classification' => $this->text($fields['source_classification'] ?? null),
            'source_entity' => $this->text($fields['source_entity'] ?? null),
            'source_distribution_place' => $this->text($fields['source_distribution_place'] ?? null),
            'source_distribution_place_public_code' => null,

            // All three, always. `WorkbookContract` freezes the table at
            // nineteen columns in a fixed order, so the hierarchy columns are
            // present in every workbook by definition — a blank cell in one is
            // the operator saying the account has no branch, not the file
            // declining to mention it.
            'hierarchy_present' => ['classification', 'entity', 'distribution_place'],

            // Emitted even when empty. An empty cell is the workbook saying
            // the account costs nothing, which is a value the estate should
            // stop showing — see `AccountRowDiff::CLEARED_BY_BLANK`.
            'financial_value_amount' => $fields['financial_amount'] ?? null,

            /*
             * Notes, emitted even when the cell is empty.
             *
             * The workbook always has the ملاحظات column — it is one of the
             * nineteen — and it is the operator's authoring surface for that
             * field, so an emptied cell says the note is gone. Same rule as the
             * account price; see `AccountRowDiff::CLEARED_BY_BLANK`.
             */
            'notes' => $this->text($fields['notes'] ?? null),
        ];

        if ($dueDate !== null) {
            $normalized['payment_due_date'] = $dueDate;
        }

        foreach (self::TEXT_FIELDS as $field) {
            $value = $this->text($fields[$field] ?? null);
            if ($value !== null) {
                $normalized[$field] = $value;
            }
        }

        $duplicate = ($frequency[$canonical->value] ?? 0) > 1;

        return [
            'row' => $normalized,
            'error' => $duplicate
                ? ['row' => $line, 'code' => 'duplicate_account_number', 'account_number' => $canonical->value]
                : null,
            'invalid' => false,
            'duplicate' => $duplicate,
            'pending' => [],
            'has_pending' => false,
        ];
    }

    /**
     * @return array{row: null, error: array{row:int,code:string,account_number:?string}, invalid: bool, duplicate: bool, pending: array<string,mixed>, has_pending: bool}
     */
    private function rowError(int $line, string $code, ?string $number): array
    {
        return [
            'row' => null,
            'error' => ['row' => $line, 'code' => $code, 'account_number' => $number],
            'invalid' => true,
            'duplicate' => false,
            'pending' => [],
            'has_pending' => false,
        ];
    }

    /**
     * Which spellings each numeric cell's digits could mean, in one query.
     *
     * Only reached for cells whose zeros the number format could not restore.
     * The comparison is leading-zero-insensitive, and the universe is every
     * spelling those digits could collide with: the stored accounts, AND the
     * digit-only text cells of this same file — because on a fresh estate the
     * file itself is the only place a zero-padded twin can live.
     *
     * One spelling resolves the cell to it; several block the row; none means
     * the digits stand as their own identity (see `identityOf()`).
     *
     * `M%` is excluded because a mini terminal's number is not digits, so it can
     * never be what a numeric cell held.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array<string,list<string>>
     */
    private function resolveNumericCandidates(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $raw) {
            $candidate = $raw['numeric_candidate'] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $wanted[ltrim($candidate, '0') ?: '0'] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $byStripped = [];
        StarlinkAccount::query()
            ->where('account_number', 'not like', 'M%')
            ->orderBy('id')
            ->select(['id', 'account_number'])
            ->chunk(2000, function ($accounts) use (&$byStripped, $wanted): void {
                foreach ($accounts as $account) {
                    $number = (string) $account->account_number;
                    if (preg_match('/^\d+$/', $number) !== 1) {
                        continue;
                    }
                    $stripped = ltrim($number, '0') ?: '0';
                    if (! isset($wanted[$stripped])) {
                        continue;
                    }
                    $byStripped[$stripped][] = $number;
                }
            });

        // The file's own text spellings join the universe: a text `000123`
        // three rows down claims numeric `123` exactly the way a stored row
        // would, and resolving to it hands the pair to the duplicate check —
        // the same outcome the estate-backed lookup produces.
        foreach ($rows as $raw) {
            $number = $raw['account_number'] ?? null;
            if (! is_string($number) || preg_match('/^\d+$/', $number) !== 1) {
                continue;
            }
            $stripped = ltrim($number, '0') ?: '0';
            if (isset($wanted[$stripped])) {
                $byStripped[$stripped][] = $number;
            }
        }

        $resolved = [];
        foreach ($rows as $raw) {
            $candidate = $raw['numeric_candidate'] ?? null;
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }
            $stripped = ltrim($candidate, '0') ?: '0';
            // De-duplicated: two stored rows under the same exact number are one
            // ambiguity the account resolver already refuses, not two candidates.
            $resolved[$candidate] = array_values(array_unique($byStripped[$stripped] ?? []));
        }

        return $resolved;
    }

    /** @return string|null|false false means "present but unparseable" */
    private function parseDate(mixed $raw): string|null|false
    {
        $value = $this->text($raw);
        if ($value === null) {
            return null;
        }

        return AccountCellDate::parse($value) ?? false;
    }

    private function text(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $string = (string) $value;
        $normalized = Normalizer::normalize($string, Normalizer::FORM_C);
        $clean = trim(is_string($normalized) ? $normalized : $string);

        return $clean === '' ? null : $clean;
    }
}
