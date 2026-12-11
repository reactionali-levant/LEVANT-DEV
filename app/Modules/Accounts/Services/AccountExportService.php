<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountPlanPresentation;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Throwable;

/**
 * Exports the unified account table for the caller's scope.
 *
 * The scope resolver is the same one the list and the bot use, so an export can
 * never contain a row the operator could not already see on screen. Sensitive
 * columns are dropped unless permitted — the file is a data-egress channel and
 * gets the same treatment as the API.
 */
final class AccountExportService
{
    /** Column key => Arabic header. Sensitive keys are appended conditionally. */
    private const COLUMNS = [
        'account_number' => 'رقم الحساب',
        'account_name' => 'اسم الحساب',
        'type' => 'النوع',
        'device_type' => 'نوع الجهاز',
        'classification' => 'التصنيف',
        'entity' => 'الجهة',
        // «الجهة الفرعية» is the business name for a Distribution Place
        // (renamed 2026-09-29); the reader still accepts the old heading, so
        // files exported before the rename import unchanged.
        'distribution_place' => 'الجهة الفرعية',
        // Added beside the name, never instead of it. The name is what a
        // reader recognises; the code is what they can quote back without
        // spelling it. Re-importing this file is unaffected: AccountCsvReader
        // maps headers by alias and silently ignores one it does not know, and
        // its no-header fallback order describes the legacy file, not ours.
        'distribution_place_public_code' => 'رمز الجهة الفرعية',
        'serial_number' => 'السيريال',
        'kit_number' => 'رقم الطقم',
        'ut_number' => 'معرّف UT',
        'acc_number' => 'معرّف ACC',
        'availability_status' => 'الإتاحة',
        'service_status' => 'حالة الخدمة',
        'allocation_status' => 'حالة التخصيص',
        'ownership_type' => 'نوع الملكية',
        'payment_due_date' => 'تاريخ الاستحقاق',
        'payment_date' => 'تاريخ الدفع',
        'notes' => 'ملاحظات',
        'is_active' => 'نشط',
        // The table's activation and provenance columns, in the table's order.
        // The file left them out while the page showed them, so «تاريخ التفعيل»
        // was on every unrestricted reader's screen and in none of their files.
        // Headed as the page heads them; the importer has no alias for any of
        // the three, so a re-imported export skips them rather than writing.
        'activated_at' => 'تاريخ التفعيل',
        'package' => 'الباقة',
        'origin' => 'المصدر',
        'updated_at' => 'آخر تحديث',
    ];

    private const SENSITIVE_COLUMNS = [
        'financial_status' => 'الحالة المالية',
        'billing_account' => 'حساب الفوترة',
        'ameen_code' => 'رمز الأمين',
        // The account's price, by owner ruling (2026-10-14): in the file of a
        // reader whose table shows it, and only there. Appended so every
        // column already in the file keeps its position. `financial_value` is
        // the table's key, not a column — see value().
        'financial_value' => 'القيمة المالية',
    ];

    /**
     * The export a classification supervisor or a sender receives.
     *
     * The same eighteen fields their API returns, in the approved order, and
     * nothing else — no allocation status or order, no availability, no
     * inventory service status, no origin, no active flag, and none of the
     * sensitive financial columns. Declared in full rather than derived by
     * subtraction, for the same reason the API resource is: a column added to
     * COLUMNS above must not appear here by accident.
     *
     * That is exactly what happened with the Distribution Place public code:
     * it belongs in the full export and is deliberately absent here. A new
     * restricted field is a product decision, not a side effect of adding an
     * identifier — and a supervisor reads its places' codes on the hierarchy
     * pages, which is where they are managed.
     *
     * The reverse drift happened too. The owner added `service_status`,
     * `package` and `activated_at` to the restricted projection on the page and
     * both Telegram cards (2026-09-20); this list already carried the date and
     * never gained the other two, so a supervisor's file lacked «حالة الخدمة»
     * and «الباقة» while their table showed both. `ExportColumnParityTest`
     * now holds the file and the table to each other.
     *
     * @var array<string,string>
     */
    private const RESTRICTED_COLUMNS = [
        'account_number' => 'رقم الحساب',
        'type' => 'النوع',
        'account_name' => 'اسم الحساب',
        'serial_number' => 'السيريال',
        'kit_number' => 'رقم الطقم',
        'ut_number' => 'معرّف UT',
        'acc_number' => 'معرّف ACC',
        'classification' => 'التصنيف',
        'entity' => 'الجهة',
        'distribution_place' => 'الجهة الفرعية',
        'payment_due_date' => 'تاريخ الاستحقاق',
        'payment_date' => 'تاريخ الدفع',
        'ownership_type' => 'نوع الملكية',
        'notes' => 'ملاحظات',
        'service_status' => 'حالة الخدمة',
        'package' => 'الباقة',
        'activated_at' => 'تاريخ التفعيل',
        'updated_at' => 'آخر تحديث',
    ];

    /**
     * Table columns the file leaves out on purpose, so a column the page draws
     * is either exported or listed here — never missing by accident.
     * `ExportColumnParityTest` fails on a table column that is neither.
     *
     *  - `active_activation`: a live workflow badge (the running job's status
     *    and reference), true for a moment and stale in a saved file.
     *  - `intake_party`: the retired Intake Party's name for the row, read
     *    through the legacy relation. «التصنيف» is the canonical column and is
     *    exported; the retired one is waiting for the contract-release drop.
     *
     * `financial_value` was listed here until the owner ruled (2026-10-14)
     * that the price belongs in the file of a reader who already sees it.
     *
     * @var list<string>
     */
    public const NOT_EXPORTED = ['active_activation', 'intake_party'];

    /**
     * File columns the table no longer draws, kept on purpose.
     *
     * `distribution_place_public_code` is a quotable identifier the page shows
     * on the hierarchy screens. `availability_status` and `allocation_status`
     * left the table with Activation V2 and `is_active` is not a table column
     * (see `AccountCapabilities::COLUMN_ORDER`); their data stays, the file
     * kept them, and removing them from it is a separate decision.
     *
     * @var list<string>
     */
    public const EXPORT_ONLY = ['distribution_place_public_code', 'availability_status', 'allocation_status', 'is_active'];

    public function __construct(
        private readonly AccountScopeResolver $resolver,
        private readonly AccountCapabilities $capabilities,
        private readonly AuditLogger $audit,
        private readonly PlatformPermissionService $permissions,
    ) {}

    /**
     * @param  Builder<StarlinkAccount>  $query  already filtered by the caller
     * @return array{path:string,filename:string,rows:int}
     */
    public function export(User $actor, Builder $query, string $format): array
    {
        $canonical = User::query()->find($actor->id);
        if ($canonical === null || $canonical->isDisabled() || ! $this->mayExport($canonical)) {
            $this->audit->denied('accounts', 'accounts.export.denied', $canonical, ['format' => $format]);
            throw new InvalidArgumentException('permission_denied');
        }
        if (! in_array($format, ['xlsx', 'csv'], true)) {
            throw new InvalidArgumentException('invalid_export_format');
        }

        $columns = $this->columnsFor($canonical);
        $includeSensitive = ! $this->capabilities->isRestricted($canonical)
            && $this->capabilities->canViewSensitive($canonical);

        $scoped = $this->resolver->apply($query, $canonical)
            ->with([
                'commercialPlan:id,key,name_ar',
                'commercialPriceQuote:id,commercial_plan_id,name_snapshot',
                'classificationRecord:id,name',
                'entityRecord:id,name',
                'distributionPlaceRecord:id,name,public_code',
            ]);

        // Per format. Both stream a row at a time now, so both are bounded by
        // delivery time rather than memory, but they were measured separately
        // and XLSX costs more per row — see the numbers in config/accounts.php.
        $max = (int) config(
            $format === 'csv' ? 'accounts.export.csv_max_rows' : 'accounts.export.xlsx_max_rows',
        );
        $total = (clone $scoped)->count();
        if ($max > 0 && $total > $max) {
            throw new ExportTooLarge($total, $max, $format);
        }

        if ($format === 'csv') {
            return $this->writeStreamedCsv($scoped, $columns, $canonical, $total, $includeSensitive);
        }

        return $this->writeStreamedXlsx($scoped, $columns, $canonical, $total, $includeSensitive);
    }

    /**
     * The file's columns for this reader, key => Arabic header.
     *
     * A scoped role gets the fields its API returns and no others; everybody
     * else gets the full set, with the sensitive columns only behind their own
     * permission. Read from the capability service rather than decided here,
     * which is what keeps the file and the screen honest about each other —
     * and public so `ExportColumnParityTest` can hold them to it.
     *
     * @return array<string,string>
     */
    public function columnsFor(User $user): array
    {
        if ($this->capabilities->isRestricted($user)) {
            return self::RESTRICTED_COLUMNS;
        }

        return self::COLUMNS + ($this->capabilities->canViewSensitive($user) ? self::SENSITIVE_COLUMNS : []);
    }

    /**
     * Writes the XLSX a row at a time, holding no more than one chunk.
     *
     * PhpSpreadsheet is gone from this path for the reason it left the CSV
     * one: it holds the whole workbook until it saves. It needed +52 MB of its
     * own at 2,000 rows and +91 MB at 5,000, and a 128M test process died at
     * 3,000, so the 2,000-row cap was the most it could be trusted with — below
     * an estate of about 5,000 accounts. `StreamedXlsxWriter` keeps one row in
     * memory and writes the rest to disk.
     *
     * What the file looks like is unchanged: the same columns in the same
     * order, every value a text cell (so nothing becomes a formula and an
     * account number keeps its zeros), right to left, columns sized to their
     * content, and the owner's status colours on the same two cells.
     *
     * @param  Builder<StarlinkAccount>  $scoped
     * @param  array<string,string>  $columns
     * @return array{path:string,filename:string,rows:int}
     */
    private function writeStreamedXlsx(
        Builder $scoped,
        array $columns,
        User $canonical,
        int $total,
        bool $includeSensitive,
    ): array {
        $path = tempnam(sys_get_temp_dir(), 'acc-export-');
        if ($path === false) {
            throw new InvalidArgumentException('export_failed');
        }

        $keys = array_keys($columns);
        // The two colour-bearing columns, found once by key so a reordered
        // column set cannot shift the fills onto a neighbour.
        $numberColumn = array_search('account_number', $keys, true);
        $statusColumn = array_search('service_status', $keys, true);

        try {
            $sheet = StreamedXlsxWriter::open();
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        try {
            $sheet->addRow(array_values($columns));

            /*
             | chunk(), not cursor().
             |
             | cursor() silently DISCARDS the eager loads declared above. It streams
             | rows through a generator and never runs the relation queries, so every
             | `$account->classificationRecord` became its own SELECT. Measured at
             | 11,000 rows that was 33,012 queries — exactly three per row — while the
             | `with()` call above read as though it had already solved that. The bug
             | was invisible precisely because the code looked correct.
             |
             | chunk() honours eager loading, so hierarchy costs three queries per
             | chunk rather than three per row, and only one chunk of models is alive
             | at a time so memory stays bounded.
             */
            NaturalAccountNumberOrder::apply($scoped)->chunk(500, function ($accounts) use (
                $sheet, $keys, $numberColumn, $statusColumn
            ): void {
                foreach ($accounts as $account) {
                    $values = [];
                    foreach ($keys as $key) {
                        $values[] = $this->value($account, $key);
                    }

                    /*
                     * The owner's status-derived fills, on exactly two cells.
                     * Presentation only: the status decides, unspecified cells
                     * stay unfilled, and `row_color` plays no part. XLSX only —
                     * CSV has no styling channel.
                     */
                    $fills = [];
                    foreach ([
                        [$numberColumn, ServiceStatusCellPalette::accountNumberFill($account->service_status)],
                        [$statusColumn, ServiceStatusCellPalette::statusFill($account->service_status)],
                    ] as [$column, $rgb]) {
                        if ($column !== false && $rgb !== null) {
                            $fills[$column] = ServiceStatusCellPalette::argb($rgb);
                        }
                    }

                    $sheet->addRow($values, $fills);
                }
            });

            $sheet->save($path);
        } catch (Throwable $e) {
            // A half-written export is never returned. The caller gets an error
            // and the disk gets nothing — the writer's working files included.
            $sheet->discard();
            @unlink($path);
            throw $e;
        }

        $this->audit->success('accounts', 'accounts.export.performed', $canonical, [
            'format' => 'xlsx',
            'rows' => $total,
            'included_sensitive' => $includeSensitive,
            'streamed' => true,
        ]);

        return [
            'path' => $path,
            'filename' => 'accounts-'.now()->format('Ymd-His').'.xlsx',
            'rows' => $total,
        ];
    }

    /**
     * Writes the CSV a row at a time, holding no more than one chunk.
     *
     * PhpSpreadsheet is deliberately absent from this path. It builds the entire
     * sheet in memory before writing, which is why the export died outright at
     * 8,000 rows instead of slowing down — and no cap can make an approach that
     * scales with row count safe, it can only make it small.
     *
     * ## The output contract is byte-identical, and that is not incidental
     *
     * PhpSpreadsheet's CSV writer quotes *every* field, escapes a quote by
     * doubling it, and terminates lines with PHP_EOL. `fputcsv` does none of the
     * first two the same way — it quotes only when it must — so it was not an
     * option here. The formatting below reproduces the existing bytes exactly,
     * and a golden-file test proves it rather than asserting it.
     *
     * One deliberate difference: the line ending is a fixed CRLF rather than
     * PHP_EOL. The old behaviour produced CRLF on Windows and LF on Linux, so the
     * exported bytes depended on which machine ran the export. CRLF is also what
     * Excel expects, so pinning it fixes a portability bug rather than creating
     * one.
     *
     * @param  array<string,string>  $columns
     * @return array{path:string,filename:string,rows:int}
     */
    private function writeStreamedCsv(
        Builder $scoped,
        array $columns,
        User $canonical,
        int $total,
        bool $includeSensitive,
    ): array {
        $path = tempnam(sys_get_temp_dir(), 'acc-export-');
        if ($path === false) {
            throw new InvalidArgumentException('export_failed');
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            @unlink($path);
            throw new InvalidArgumentException('export_failed');
        }

        try {
            // Excel reads a UTF-8 CSV as the system codepage without this, which
            // turns every Arabic column heading into mojibake.
            fwrite($handle, "\xEF\xBB\xBF");
            fwrite($handle, $this->csvLine(array_values($columns)));

            $keys = array_keys($columns);

            NaturalAccountNumberOrder::apply($scoped)->chunk(500, function ($accounts) use ($handle, $keys): void {
                $buffer = '';
                foreach ($accounts as $account) {
                    $fields = [];
                    foreach ($keys as $key) {
                        // The same neutralisation the spreadsheet path applies, so
                        // a value beginning with =, +, - or @ cannot become a live
                        // formula in whatever opens the file.
                        $fields[] = SpreadsheetSafeCell::neutralise($this->value($account, $key));
                    }
                    $buffer .= $this->csvLine($fields);
                }
                // One write per chunk rather than per row: fewer syscalls, and the
                // buffer is bounded by the chunk, not by the result set.
                fwrite($handle, $buffer);
            });
        } catch (Throwable $e) {
            fclose($handle);
            // A half-written export is never returned. The caller gets an error
            // and the disk gets nothing.
            @unlink($path);
            throw $e;
        }

        fclose($handle);

        $this->audit->success('accounts', 'accounts.export.performed', $canonical, [
            'format' => 'csv',
            'rows' => $total,
            'included_sensitive' => $includeSensitive,
            'streamed' => true,
        ]);

        return [
            'path' => $path,
            'filename' => 'accounts-'.now()->format('Ymd-His').'.csv',
            'rows' => $total,
        ];
    }

    /**
     * One CSV line, formatted exactly as PhpSpreadsheet's writer formats it.
     *
     * Every field quoted, a literal quote doubled, CRLF terminator. Null and empty
     * both render as an empty quoted field, which is what the previous
     * implementation produced and what the importer reads back as absent.
     *
     * @param  list<string|null>  $fields
     */
    private function csvLine(array $fields): string
    {
        $quoted = array_map(
            static fn (?string $v): string => '"'.str_replace('"', '""', (string) $v).'"',
            $fields,
        );

        return implode(',', $quoted)."\r\n";
    }

    /**
     * May this caller invoke an export at all?
     *
     * Two permissions, one gate. `starlink-accounts.export` is the explicit,
     * per-person key and stays EXPLICIT_ONLY; `starlink-accounts.export.scoped`
     * is its role-grantable sibling, held by employee and classification
     * supervisor.
     *
     * This decides *whether* a file is produced. It decides nothing about
     * what goes in it: the rows are still whatever AccountScopeResolver
     * returns for this user, the columns are still whatever AccountCapabilities
     * allows, the activation-ready pool is still excluded for a scoped role,
     * and the sensitive financial columns still need their own permission.
     * Neither key widens any of those, which is what makes the split safe.
     */
    private function mayExport(User $user): bool
    {
        return $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_EXPORT)
            || $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED);
    }

    private function value(StarlinkAccount $account, string $key): string|int|float|null
    {
        return match ($key) {
            'classification' => $account->classificationRecord?->name,
            'entity' => $account->entityRecord?->name,
            'distribution_place' => $account->distributionPlaceRecord?->name,
            'distribution_place_public_code' => $account->distributionPlaceRecord?->public_code,
            'device_type' => $account->device_type?->value,
            'allocation_status' => $account->allocation_status->value,
            'availability_status' => $account->availability_status?->value,
            'is_active' => $account->is_active ? 'نعم' : 'لا',
            'payment_due_date' => $account->payment_due_date?->toDateString(),
            // Labelled as the table labels it. An unrecognised or missing value
            // is an empty cell — the table's dash — and never echoed back,
            // because a stray string must not read as a plan we sell.
            'package' => AccountPlanPresentation::label($account),
            'activated_at' => $account->activated_at?->toDateTimeString(),
            'updated_at' => $account->updated_at?->toDateTimeString(),
            // The table's key names no column: read through the default arm it
            // would be an empty cell on every row. The stored amount, as the
            // table prints it.
            'financial_value' => $account->financial_value_amount,
            default => $account->getAttribute($key),
        };
    }
}
