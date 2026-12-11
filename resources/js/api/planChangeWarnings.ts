/**
 * The edit form's plan-change warning, one sentence per consequence, written
 * from the server's facts (`GET …/commercial-plan/preview`) and nothing else.
 *
 * Kept apart from the component so the wording rules are testable: the change
 * month's unissued payments — including ones made before the change — are
 * priced on the new plan when the month is issued (today's rule, the change
 * month's calculation is not decided); an issued revision keeps its file and
 * amounts, and an issued payment keeps its frozen prices in later revisions
 * (its amount moves only with a supplier correction, and a deleted payment
 * leaves); the product issues the current month only; and what Starlink last
 * read decides whether the next live sync binds the account back.
 *
 * It says nothing about the plan of a month that has closed. Plan history is
 * evidence only from when it was recorded, so the product cannot show which
 * plan an earlier month was on (`AccountCommercialPlanHistory`).
 *
 * It imports nothing, so the contract suite can run it under Node: the strings
 * are handed in (the component passes `ar`).
 */

/** A fixed plan an account may be moved to, at its current USD price. */
export type CommercialPlanOption = {
    plan_id: number;
    plan_name: string;
    price_id: number;
    sell_price: string;
    currency: string;
    supplier_baseline_set: boolean;
};

/** What a plan change would do — the facts the warning is written from. */
export type CommercialPlanChangePreview = {
    account: { id: number; account_number: string; acc_number: string | null; account_name: string | null };
    current: { plan_id: number; plan_name: string; price_id: number | null; sell_price: string | null; currency: string | null } | null;
    target: CommercialPlanOption;
    expected: { commercial_plan_id: number | null; commercial_plan_price_id: number | null; commercial_price_quote_id: number | null };
    effective_from: string;
    /** The ledger's facts only for a person who may read the supplier ledger. */
    billing:
        | { business_month: string; ledger_visible: true; month_revision: number | null; issued_payments: number; unissued_payments: number; unissued_paid_on: string[] }
        | { business_month: string; ledger_visible: false };
    sync: {
        mode: 'off' | 'shadow' | 'live';
        outcome: 'no_reading' | 'matches_target' | 'differs_from_target' | 'reading_unmatched' | 'provider_change_pending';
        observed_at: string | null;
        read_plan_name: string | null;
    };
};

/** The catalog entries the warning is written in. */
export type PlanChangeText = Record<
    | 'plan_change_no_price' | 'plan_change_price' | 'plan_change_effective' | 'plan_change_unissued' | 'plan_change_unissued_none' | 'plan_change_unissued_unseen'
    | 'plan_change_issued' | 'plan_change_issued_rule' | 'plan_change_current_month_only' | 'plan_change_baseline_missing' | 'plan_change_sync_differs_live'
    | 'plan_change_sync_differs_idle' | 'plan_change_sync_matches' | 'plan_change_sync_none_live' | 'plan_change_sync_none_idle'
    | 'plan_change_sync_unmatched' | 'plan_change_sync_pending' | 'plan_change_no_provider_write',
    string
>;

/** `2026-11-14 10:05` from the server's business-calendar ISO string. */
export function shortInstant(iso: string | null): string {
    return iso === null ? '—' : iso.slice(0, 16).replace('T', ' ');
}

export function planPriceLabel(text: PlanChangeText, amount: string | null, currency: string | null): string {
    return amount === null ? text.plan_change_no_price : text.plan_change_price.replace(':amount', amount).replace(':currency', currency ?? '');
}

/**
 * Fill `:name` placeholders. Longer names first: `:from` filled before
 * `:from_price` turned the price into the plan's name followed by `_price`.
 */
export function fillPlanChangeText(template: string, values: Record<string, string | number>): string {
    return Object.entries(values)
        .sort(([a], [b]) => b.length - a.length)
        .reduce((text, [key, value]) => text.split(`:${key}`).join(String(value)), template);
}

export function planChangeWarnings(text: PlanChangeText, preview: CommercialPlanChangePreview): string[] {
    const { billing, sync, target } = preview;
    const lines = [text.plan_change_effective];
    if (!billing.ledger_visible) {
        lines.push(fillPlanChangeText(text.plan_change_unissued_unseen, { month: billing.business_month }));
    } else if (billing.unissued_payments > 0) {
        lines.push(fillPlanChangeText(text.plan_change_unissued, { month: billing.business_month, count: billing.unissued_payments, dates: billing.unissued_paid_on.join('، ') }));
    } else {
        lines.push(fillPlanChangeText(text.plan_change_unissued_none, { month: billing.business_month }));
    }
    if (billing.ledger_visible && billing.issued_payments > 0) {
        lines.push(fillPlanChangeText(text.plan_change_issued, { count: billing.issued_payments, month: billing.business_month, revision: billing.month_revision ?? '—' }));
    }
    lines.push(text.plan_change_issued_rule, text.plan_change_current_month_only);
    if (!target.supplier_baseline_set) lines.push(text.plan_change_baseline_missing);

    const at = { observed: shortInstant(sync.observed_at), read: sync.read_plan_name ?? '—' };
    switch (sync.outcome) {
        case 'differs_from_target':
            lines.push(fillPlanChangeText(sync.mode === 'live' ? text.plan_change_sync_differs_live : text.plan_change_sync_differs_idle, at));
            break;
        case 'matches_target':
            lines.push(fillPlanChangeText(text.plan_change_sync_matches, at));
            break;
        case 'no_reading':
            lines.push(sync.mode === 'live' ? text.plan_change_sync_none_live : text.plan_change_sync_none_idle);
            break;
        case 'reading_unmatched':
            lines.push(fillPlanChangeText(text.plan_change_sync_unmatched, at));
            break;
        case 'provider_change_pending':
            lines.push(fillPlanChangeText(text.plan_change_sync_pending, at));
            break;
    }
    lines.push(text.plan_change_no_provider_write);

    return lines;
}
