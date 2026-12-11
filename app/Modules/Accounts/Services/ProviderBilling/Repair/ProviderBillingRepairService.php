<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Repair;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writing one proven historical repair.
 *
 * ## What it may touch, and what it may never touch
 *
 * Attribution and dates. `provider_payment_public_id`, `provider_paid_at`,
 * `paid_on`, `billing_month`, `due_date`, the two attribution columns, and the
 * child invoice rows.
 *
 * Not the ACC, the amount, the operation type, the mailbox, who recorded it or
 * when, the note, or the match state. A maintenance pass that could move any of
 * those would be a financial rewrite wearing a maintenance label, and the
 * columns are named one by one here so widening it takes a deliberate edit
 * rather than a careless one.
 *
 * ## The audit row is the only history
 *
 * These columns are being overwritten, so their previous values exist nowhere
 * else afterwards. The audit row carries both sides and is written inside the
 * same transaction — if it cannot be written, the repair does not happen.
 *
 * ## It refuses anything unproven
 *
 * Only a `REPAIRED` decision reaches the database. Every other result throws,
 * so a caller that forgets to filter cannot half-apply a guess — the planner's
 * refusals are load-bearing and this is the second place that is enforced.
 */
final readonly class ProviderBillingRepairService
{
    public const ACTION = 'provider_billing.entry.attribution_repaired';

    public const REASON = 'historical_invoice_attribution_repair';

    /** The columns a repair is allowed to write. Nothing else is reachable. */
    private const REPAIRABLE = [
        'provider_payment_public_id',
        'provider_paid_at',
        'paid_on',
        'billing_month',
        'due_date',
        'invoice_attribution_state',
        'invoice_attribution_note',
    ];

    public function __construct(private AuditLogger $audit) {}

    /**
     * @throws InvalidArgumentException when the decision is not a proven repair
     */
    public function apply(User $actor, ProviderBillingEntry $entry, RepairDecision $decision): void
    {
        if (! $decision->isRepairable()) {
            throw new InvalidArgumentException(
                "refusing to write a '{$decision->result}' decision",
            );
        }

        DB::transaction(function () use ($actor, $entry, $decision): void {
            /*
             * Re-read under a row lock.
             *
             * The maintenance window says no supplier is capturing, and the
             * lock is here anyway: a window is an intention rather than a
             * guarantee, and this rewrites committed financial attribution.
             */
            $locked = ProviderBillingEntry::query()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $previous = $this->snapshotOf($locked);

            $locked->forceFill([
                'provider_payment_public_id' => $decision->paymentPublicId,
                'provider_paid_at' => ProviderBillingBusinessTime::forStorage($decision->paidAt),
                'paid_on' => $decision->paidOn,
                'billing_month' => $decision->billingMonth,
                // Left exactly as it was when the attribution yielded no date:
                // a repair with nothing better to say must not blank a column.
                'due_date' => $decision->dueDate ?? $locked->due_date,
                'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED,
                'invoice_attribution_note' => self::REASON,
            ])->save();

            foreach ($decision->invoices as $invoice) {
                $row = new ProviderBillingEntryInvoice;
                $row->provider_billing_entry_id = $locked->id;
                foreach ($invoice as $column => $value) {
                    $row->{$column} = $value;
                }
                $row->save();
            }

            $this->audit->success('accounts', self::ACTION, $actor, [
                'entry_public_id' => $locked->public_id,
                'acc' => $locked->acc_snapshot,
                'repair_reason' => self::REASON,
                'repaired_fields' => self::REPAIRABLE,
                // Both sides. After this the previous values exist nowhere else.
                'previous' => $previous,
                'new' => $this->snapshotOf($locked->fresh() ?? $locked),
                'invoice_numbers' => array_column($decision->invoices, 'invoice_number'),
            ]);
        });

        $entry->refresh();
    }

    /**
     * The repairable columns as plain scalars, for the audit trail.
     *
     * @return array<string,string|null>
     */
    private function snapshotOf(ProviderBillingEntry $entry): array
    {
        return [
            'provider_payment_public_id' => $entry->provider_payment_public_id,
            'provider_paid_at' => $entry->provider_paid_at?->toDateTimeString(),
            'paid_on' => $entry->paid_on?->toDateString(),
            'billing_month' => $entry->billing_month,
            'due_date' => $entry->due_date?->toDateString(),
            'invoice_attribution_state' => $entry->invoice_attribution_state,
            'invoice_attribution_note' => $entry->invoice_attribution_note,
        ];
    }
}
