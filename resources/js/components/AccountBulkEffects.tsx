import { type BulkBillingAccountEffect, type BulkDueDateEffect, type BulkPlanEffect, type BulkPlanOutcome } from '../api/accounts';
import { planPriceLabel } from '../api/planChangeWarnings';
import { ar } from '../i18n/ar';

/*
 * What a due-date, billing-account or plan change does beyond the rows it
 * writes, said before it is confirmed. None of it refuses anything — the
 * owner left each judgment to the employee (2026-11-15) — so these are
 * warnings, not errors: the facts the server read (AccountBulkEffects).
 */

const count = (n: number) => n.toLocaleString('ar');

/** The due date and the billing day it brings, and what the refresh and the sync do to them later. */
export function DueDateEffect({ effect }: { effect: BulkDueDateEffect }) {
    // Omitted for a person without the sensitive-field key: the counts are
    // read from the billing account. The advice to review it still stands.
    const counts = effect.billing_review;
    const review = counts ? counts.other_day_mailbox + counts.no_mailbox : 0;

    return (
        <div className="alert alert-warn account-bulk__effect" role="note">
            <strong>{ar.accounts_bulk_due_title}</strong>
            <ul>
                <li>{ar.accounts_bulk_due_day.replace(':day', count(effect.payment_day)).replace(':count', count(effect.billing_day_changes))}</li>
                {effect.moves_at_refresh && effect.this_month !== null && (
                    <li>{ar.accounts_bulk_due_refresh.replace(':date', effect.date).replace(':this_month', effect.this_month)}</li>
                )}
                {effect.short_months && <li>{ar.accounts_bulk_due_short.replace(':day', count(effect.payment_day))}</li>}
                <li>{ar.accounts_bulk_due_sync}</li>
                <li><strong>{ar.accounts_bulk_due_billing_review}</strong>
                    {counts && review > 0 && ` ${ar.accounts_bulk_due_billing_review_count
                        .replace(':other', count(counts.other_day_mailbox))
                        .replace(':none', count(counts.no_mailbox))}`}
                </li>
            </ul>
        </div>
    );
}

/** The mailbox, and past 75 the count it would reach — said, not refused. */
export function BillingAccountEffect({ effect }: { effect: BulkBillingAccountEffect }) {
    const over = effect.count_visible && effect.over_capacity === true;

    return (
        <div className={`alert${over ? ' alert-warn' : ''} account-bulk__effect`} role="note">
            <strong>{ar.accounts_bulk_billing_account_title.replace(':mailbox', effect.mailbox)}</strong>
            <ul>
                {effect.count_visible ? (
                    <li className={over ? 'account-bulk__over' : undefined}>
                        {(over ? ar.accounts_bulk_billing_account_over : ar.accounts_bulk_billing_account_count)
                            .replace(':mailbox', effect.mailbox)
                            .replace(':current', count(effect.current ?? 0))
                            .replace(':joining', count(effect.joining))
                            .replace(':resulting', count(effect.resulting ?? 0))
                            .replace(':capacity', count(effect.capacity))}
                    </li>
                ) : (
                    <li>{ar.accounts_bulk_billing_account_hidden.replace(':capacity', count(effect.capacity))}</li>
                )}
                {effect.other_day > 0 && (
                    <li>{ar.accounts_bulk_billing_account_other_day.replace(':count', count(effect.other_day)).replace(':day', count(effect.mailbox_day))}</li>
                )}
                <li>{ar.accounts_bulk_billing_account_no_starlink}</li>
            </ul>
        </div>
    );
}

const OUTCOME: Record<BulkPlanOutcome, string> = {
    matches_target: ar.accounts_bulk_plan_matches,
    differs_from_target: ar.accounts_bulk_plan_differs,
    reading_unmatched: ar.accounts_bulk_plan_unmatched,
    no_reading: ar.accounts_bulk_plan_no_reading,
    provider_change_pending: ar.accounts_bulk_plan_pending,
};

/** One row's reading, when it names no plan. */
const ROW_OUTCOME: Record<BulkPlanOutcome, string> = {
    matches_target: '',
    differs_from_target: '',
    reading_unmatched: ar.accounts_bulk_plan_row_unmatched,
    no_reading: ar.accounts_bulk_plan_row_no_reading,
    provider_change_pending: ar.accounts_bulk_plan_row_pending,
};

/** The plan and price, what Starlink last read for each row, and what billing and the next sync do. */
export function PlanEffect({ effect }: { effect: BulkPlanEffect }) {
    const toCheck = effect.rows.filter((row) => row.outcome !== 'matches_target');

    return (
        <div className={`alert${toCheck.length > 0 ? ' alert-warn' : ''} account-bulk__effect`} role="note">
            <strong>{ar.accounts_bulk_plan_title
                .replace(':plan', effect.target.plan_name)
                .replace(':price', planPriceLabel(ar, effect.target.sell_price, effect.target.currency))}</strong>
            <ul>
                {(Object.keys(OUTCOME) as BulkPlanOutcome[]).filter((key) => (effect.outcomes[key] ?? 0) > 0).map((key) => (
                    <li key={key}>{OUTCOME[key].replace(':count', count(effect.outcomes[key]))}</li>
                ))}
            </ul>
            {toCheck.length > 0 && (
                <>
                    <p>{ar.accounts_bulk_plan_check}</p>
                    <ul className="account-bulk__plan-rows">
                        {toCheck.map((row) => (
                            <li key={row.account_id}>
                                <bdi className="accounts-mono">{row.account_number}</bdi>
                                {' — '}
                                {row.read_plan_name !== null
                                    ? ar.accounts_bulk_plan_row_read.replace(':plan', row.read_plan_name)
                                    : ROW_OUTCOME[row.outcome]}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            <ul>
                <li>{ar.accounts_bulk_plan_sync}</li>
                <li>{ar.accounts_bulk_plan_not_starlink}</li>
                <li>{effect.billing.ledger_visible
                    ? ar.accounts_bulk_plan_billing
                        .replace(':unissued', count(effect.billing.unissued_payments ?? 0))
                        .replace(':issued', count(effect.billing.issued_payments ?? 0))
                    : ar.accounts_bulk_plan_billing_rule}</li>
            </ul>
        </div>
    );
}
