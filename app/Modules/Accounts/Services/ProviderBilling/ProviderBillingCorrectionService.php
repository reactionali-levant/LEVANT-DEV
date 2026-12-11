<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A correction edits the row it corrects.
 *
 * ## This replaced an append-only design, deliberately
 *
 * «تصحيح» used to INSERT a superseding row and leave the original visible. That
 * kept both numbers in the table, which is a real virtue — and it put a second
 * line on the screen for one payment, which every person reading the ledger
 * understood as a second payment. The owner tested it against live invoices and
 * ruled: one payment, one row.
 *
 * So the amount is updated in place and the history moves to `audit_events`.
 * That is a genuine trade, not a free win: the table no longer carries its own
 * before-and-after. The audit row therefore is not optional decoration — it is
 * the only record that the number ever changed, which is why it is written
 * inside the same transaction as the update.
 *
 * ## What a correction may touch
 *
 * The amount and the reason. Nothing else, ever.
 *
 * Not the ACC, not the mailbox, not the billing month, not the due date, not
 * the operation type, not the provider login, not who recorded it or when. Those
 * describe WHICH payment this row is; changing them would not correct a record,
 * it would turn it into a different one — and the caller passes only an amount
 * and a reason, so there is nothing else to leak through.
 *
 * ## Legacy chains
 *
 * Rows already superseded by the old design stay exactly as they are. A
 * superseded row cannot be corrected — the current one is corrected instead —
 * which is the same rule the append-only version enforced and keeps old chains
 * reading correctly with no migration over historical money.
 */
final readonly class ProviderBillingCorrectionService
{
    public const ERR_ALREADY_SUPERSEDED = 'state_conflict';

    public function __construct(private AuditLogger $audit) {}

    /**
     * @throws InvalidArgumentException ERR_ALREADY_SUPERSEDED
     */
    public function correct(
        User $actor,
        ProviderBillingEntry $entry,
        string $amountUsd,
        string $reason,
    ): ProviderBillingEntry {
        return DB::transaction(function () use ($actor, $entry, $amountUsd, $reason): ProviderBillingEntry {
            /*
             * Re-read under a row lock.
             *
             * Two people correcting one entry at once would otherwise both read
             * the same "previous" amount and both write, and the audit trail
             * would claim two independent changes from the same starting value
             * — with one of them silently lost. The lock serialises them, so the
             * second correction's `previous_amount_usd` is the first's result.
             */
            $locked = ProviderBillingEntry::query()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Covers both a legacy superseded row and a deleted one. A
            // correction applies to the record that currently counts.
            if (! $locked->isCurrent()) {
                throw new InvalidArgumentException(self::ERR_ALREADY_SUPERSEDED);
            }

            $previousAmount = $locked->amount_usd;
            $previousReason = $locked->correction_reason;

            // `forceFill` with an explicit pair: the model's fillable list is
            // not consulted, and nothing a caller sent can reach a column that
            // is not named right here.
            $locked->forceFill([
                'amount_usd' => $amountUsd,
                'correction_reason' => $reason,
            ])->save();

            $this->audit->success('accounts', 'provider_billing.entry.corrected', $actor, [
                'entry_public_id' => $locked->public_id,
                'acc' => $locked->acc_snapshot,
                'billing_month' => $locked->billing_month,
                'billing_account' => $locked->billing_account,
                'operation_type' => $locked->operation_type,
                // The whole point. Updating in place means these two numbers
                // exist nowhere else.
                'previous_amount_usd' => $previousAmount,
                'amount_usd' => $amountUsd,
                'previous_reason' => $previousReason,
                'reason' => $reason,
                'changed_fields' => ['amount_usd', 'correction_reason'],
            ]);

            return $locked;
        });
    }
}
