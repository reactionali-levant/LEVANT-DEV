<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\SpreadsheetSafeCell;
use App\Modules\Accounts\ValueObjects\ArabicMonth;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * One month of supplier cost, as a real .xlsx.
 *
 * The first four columns are the contract the owner specified and are not
 * reorderable; anything after them is operational convenience. Every cell goes
 * through `SpreadsheetSafeCell`, including the ones that look safe: an ACC
 * arrives from the provider and a mailbox from a parser, but the column list
 * grows and a value added next year would otherwise have to remember this on
 * its own.
 *
 * The rows are the snapshots, never a join back to the account. That is the
 * whole point of the ledger: `starlink_accounts.acc_number` changes when
 * Starlink transfers a device, and September's file must still say what
 * September said.
 */
final readonly class ProviderBillingExportService
{
    public const ERR_ROW_LIMIT = 'row_limit_exceeded';

    /** Four required, then the useful rest. Order is the contract. */
    /** Display names for the sheet. Unknown values fall through as-is. */
    private const OPERATION_LABELS = [
        ProviderBillingEntry::OPERATION_BILLING_ACCOUNT => 'حساب فوترة',
        ProviderBillingEntry::OPERATION_NEW_ACTIVATION => 'تفعيل جديد',
        ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL => 'نقل أو تجديد',
    ];

    /**
     * The manager's eleven, in their order — then everything LEVANT keeps.
     *
     * The order is a contract with a person reading a spreadsheet beside a
     * supplier invoice, not with a parser, so the eleven lead and nothing is
     * inserted among them. Internal and audit columns are appended after, which
     * is where every previous addition went and for the same reason: a consumer
     * reading by position must not start reading a different column.
     *
     * Two of the eleven changed meaning with the register-then-pay workflow and
     * are NOT the columns that used to carry those headings:
     *
     *   شهر الفوترة      the billing CYCLE (`billing_period_month`) — the
     *                     month the cycle Starlink publishes for the account
     *                     STARTS in. Not `billing_month`, which is the month
     *                     the money is filed under and is now an internal
     *                     column.
     *   تاريخ الاستحقاق  the cycle's own start date, as the provider stated
     *                     it. Not the legacy `due_date` scalar, which is invoice
     *                     evidence and is now an internal column.
     *
     * And one is deliberately not what its name suggests to an engineer:
     * تاريخ دفع المورد is the LEVANT REGISTRATION time. See `value()`.
     */
    private const MANAGER_COLUMNS = [
        'acc' => 'ACC',
        'ameen_code' => 'رمز الأمين',
        'amount_usd' => 'المبلغ بالدولار',
        'billing_due_date' => 'تاريخ الاستحقاق',
        'billing_account' => 'حساب الفوترة',
        'operation_type' => 'نوع العملية',
        'billing_period_month' => 'شهر الفوترة',
        'account_number' => 'الرقم',
        'recorded_at' => 'تاريخ دفع المورد',
        'supplier_note' => 'ملاحظات',
        'recorded_by' => 'سجله',
    ];

    /*
     * There is no second group of columns, and that is the contract.
     *
     * This file used to append fourteen LEVANT columns after the manager's
     * eleven — the legacy invoice due date, Starlink's own payment instant, the
     * registration day and month, the match state, the number source, the
     * invoice evidence, the cycle diagnostic. Every one of them is still
     * recorded and still reachable on the website's detail surfaces; none of
     * them belongs in a file somebody reconciles an invoice against.
     *
     * Two of them were actively harmful next to the business columns:
     * `استحقاق الفاتورة (قديم)` put a second date under a heading containing
     * the same word as `تاريخ الاستحقاق` and frequently disagreed with it,
     * and `تاريخ الدفع لدى Starlink` sat beside `تاريخ دفع المورد` — two
     * "payment dates" that are deliberately different facts.
     */
    private const COLUMNS = self::MANAGER_COLUMNS;

    public function __construct(
        private ProviderBillingLedger $ledger,
        private ProviderBillingAccountNumberResolver $accountNumbers,
        private ProviderBillingInvoiceContext $invoiceContext,
        private ProviderBillingAmeenCodes $ameenCodes,
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return array{path:string,filename:string}
     *
     * @throws InvalidArgumentException ERR_ROW_LIMIT | ProviderBillingLedger::ERR_INVALID_MONTH
     */
    public function export(User $actor, array $filters): array
    {
        $query = $this->ledger->query($filters);

        $limit = (int) config('accounts.provider_billing.export_row_limit', 20000);
        $count = (clone $query)->count();
        if ($count > $limit) {
            // Refused before a single row is read into memory. A file this big
            // is a filter that did not narrow, not a month somebody wants.
            throw new InvalidArgumentException(self::ERR_ROW_LIMIT);
        }

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('provider-billing');
        $sheet->setRightToLeft(true);

        $column = 1;
        foreach (self::COLUMNS as $header) {
            SpreadsheetSafeCell::put($sheet, $column++, 1, $header, 'xlsx');
        }

        /*
         * رمز الأمين is a SENSITIVE field and the supplier reads this file too.
         *
         * `ameen_code` is in `StarlinkAccount::SENSITIVE_FIELDS`, and
         * `starlink-accounts.sensitive-fields.view` was deliberately revoked
         * from the `billing` role — the supplier's — because it exposes the
         * estate's financial columns. The manager's template needs the column,
         * so the column is always there and only its CONTENTS are gated: one
         * file shape for everybody, and no sensitive value handed to an
         * external party through a door the account export already closed.
         */
        $showsAmeen = $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);

        $row = 2;
        $query->with('recordedBy')->chunk(500, function ($entries) use ($sheet, &$row, $showsAmeen): void {
            // Per chunk, so a twenty-thousand-row export costs two account
            // queries per five hundred rows rather than two per row.
            $numbers = $this->accountNumbers->resolveMany($entries->all());
            // One query per chunk rather than one per row, and skipped entirely
            // when the caller may not read the value.
            $ameen = $showsAmeen ? $this->ameenCodes->forEntries($entries->all(), $numbers) : [];

            foreach ($entries as $entry) {
                $resolved = $numbers[(int) $entry->id] ?? null;
                $code = $ameen[(int) $entry->id] ?? null;
                $column = 1;
                foreach (array_keys(self::COLUMNS) as $key) {
                    SpreadsheetSafeCell::put(
                        $sheet, $column++, $row, $this->value($entry, $key, $resolved, [], $code), 'xlsx',
                    );
                }
                $row++;
            }
        });

        $month = (string) $filters['month'];
        $path = tempnam(sys_get_temp_dir(), 'pbexp');

        try {
            (new Xlsx($spreadsheet))->save($path);
        } catch (Throwable $e) {
            // A half-written export is never returned.
            @unlink($path);
            throw $e;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        $days = is_array($filters['paid_on_dates'] ?? null) ? $filters['paid_on_dates'] : [];

        $this->audit->success('accounts', 'provider_billing.exported', $actor, [
            'billing_month' => $month,
            'row_count' => $count,
            'billing_account' => is_string($filters['billing_account'] ?? null) ? $filters['billing_account'] : null,
            // Which days the file actually held. The row count alone cannot say
            // whether a small export was a quiet month or a narrow selection,
            // and that is the question asked when a total is disputed.
            'paid_on_dates' => $days === [] ? null : $days,
        ]);

        return ['path' => $path, 'filename' => $this->filename($month, $days)];
    }

    /**
     * `provider-billing-2026-09.xlsx`, or the days it was narrowed to.
     *
     * The whole-month name is unchanged. A day selection has to change it,
     * though: the name already carries the month, so downloading the 8th and
     * then the 9th would otherwise produce that same filename twice and leave a
     * reconciler with two files and no way to tell which held which day.
     *
     * Day numbers rather than full dates, because the month is already in the
     * name. The list is sorted and deduplicated upstream, so one selection
     * always names one file however the page ordered the clicks.
     *
     * @param  list<string>  $days  `Y-m-d`, all inside `$month`
     */
    private function filename(string $month, array $days): string
    {
        if ($days === []) {
            return "provider-billing-{$month}.xlsx";
        }

        $numbers = array_map(static fn (string $day): string => substr($day, 8, 2), $days);

        return "provider-billing-{$month}-days-".implode('-', $numbers).'.xlsx';
    }

    /**
     * Money and dates stay strings.
     *
     * `amount_usd` written as a number would let the spreadsheet re-render it at
     * its own precision, and a due date as a serial would print differently in
     * every locale that opens the file. The reader is accounting; what they see
     * has to be what was captured.
     */
    private function value(
        ProviderBillingEntry $entry,
        string $key,
        ?ResolvedAccountNumber $number = null,
        array $invoiceContext = [],
        ?string $ameenCode = null,
    ): ?string {
        return match ($key) {
            'acc' => $entry->acc_snapshot,
            // The estate's identifier in الأمين. Null unless the caller holds
            // the sensitive-fields permission — see the gate in export().
            'ameen_code' => $ameenCode,
            'amount_usd' => $entry->amount_usd,
            /*
             * تاريخ الاستحقاق — the CYCLE's due date, and the only one here.
             *
             * The legacy `due_date` scalar is invoice evidence and often names
             * the invoice a payment provably did not settle; exporting both put
             * two disagreeing dates under headings sharing a word.
             */
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            // Blank beside a direct capture, which has no mailbox by contract.
            // Fabricating one would be the lie this column exists to avoid.
            'billing_account' => $entry->billing_account,
            // Arabic, from the labels the rest of the application already uses.
            'operation_type' => $entry->operation_type === null
                ? null
                : (self::OPERATION_LABELS[$entry->operation_type] ?? $entry->operation_type),
            // `سبتمبر 2026`, not `2026-09`. The stored value is unchanged.
            'billing_period_month' => ArabicMonth::format($entry->billing_period_month),
            // Through SpreadsheetSafeCell like every other cell: `account_number`
            // carries no grammar at the column level, so a leading `=` can reach
            // it from an import.
            'account_number' => $number?->number,
            /*
             * تاريخ دفع المورد — when the SUPPLIER REGISTERED with LEVANT.
             *
             * An internal accounting convention, deliberately allowed to precede
             * the Starlink payment: the supplier registers every device between
             * 21:00 and 21:30 and pays the whole mailbox at 21:35. Never
             * `provider_paid_at`, which is the provider's own instant and is no
             * longer exported at all.
             *
             * The DAY only. The owner reconciles this file against a supplier
             * invoice that carries a date and no clock time, and a 21:05:00
             * beside every row is noise in the one column somebody reads down.
             * The stored value keeps its time — this is presentation, and the
             * instant is still on the row for anybody who opens it.
             */
            // On the business calendar, the day `paid_on` is filed under —
            // in UTC a 00:30 registration read as the previous day.
            'recorded_at' => $entry->recorded_at === null ? null
                : ProviderBillingBusinessTime::local($entry->recorded_at)->toDateString(),
            // The one column a supplier types, so a leading `=` here is the
            // formula-injection case SpreadsheetSafeCell exists for.
            'supplier_note' => $entry->supplier_note,
            'recorded_by' => $entry->recordedBy?->name,
            default => null,
        };
    }
}
