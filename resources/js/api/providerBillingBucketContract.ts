/*
 * Inspecting what one Billing Account's devices cost.
 *
 * «bg.10 — 66 جهاز — $6,430» is an aggregate nobody can act on. The
 * composition — twenty at $115, twenty-six at $80, twenty at $55 — is what the
 * supplier reconciles against, and the rows behind one of those numbers are
 * what they check when it looks wrong.
 *
 * ## LOCAL, and that is the whole point
 *
 * Selecting a bucket inspects ONE account inside the open day. It is not the
 * page's filter set and must never become it: the workspace's own filters are
 * typed into a form, applied with a button and describe the whole month, while
 * this is a click on one chip that describes one account on one day.
 *
 * Two different financial filters where only one is visible is how somebody
 * reads a total that does not mean what they think. So the bucket lives in its
 * own state, travels on its own request, and touches none of the form fields.
 *
 * Pure functions in their own module because the page imports axios and cannot
 * be loaded by the Node contract runner.
 */

/** Which account, and which amount inside it. `null` mailbox = the direct captures. */
export interface AmountBucket {
    billingAccount: string;
    amountUsd: string;
}

/**
 * Single selection: pick one, or press the same one again to go back.
 *
 * Deliberately not multi-select. The question a chip answers is "which twenty
 * rows are these", and a union of buckets answers a question nobody asked while
 * making the panel heading impossible to write honestly.
 */
export function toggleAmountBucket(
    current: AmountBucket | null,
    billingAccount: string,
    amountUsd: string,
): AmountBucket | null {
    return isSameBucket(current, billingAccount, amountUsd)
        ? null
        : { billingAccount, amountUsd };
}

export function isSameBucket(
    current: AmountBucket | null,
    billingAccount: string,
    amountUsd: string,
): boolean {
    if (current === null) return false;

    return current.billingAccount === billingAccount
        // Compared in cents, so `115` and `115.00` are the same chip. The
        // server groups by cents too; comparing the strings here would leave a
        // chip that cannot be switched off after a redeploy changed a spelling.
        && amountCents(current.amountUsd) === amountCents(amountUsd);
}

/**
 * Cents from a decimal string, by string surgery.
 *
 * The mirror of the server's `MoneyCents`. `parseFloat('115.10') * 100` is
 * `11509.999999999998`, and money is never parsed into a JavaScript number
 * anywhere in this workspace.
 */
export function amountCents(amount: string): number {
    const [whole = '', fraction = ''] = amount.trim().split('.', 2);
    const w = Number.parseInt(whole.replace(/\D/g, '') || '0', 10);
    const f = Number.parseInt((fraction.replace(/\D/g, '') + '00').slice(0, 2), 10);

    return w * 100 + f;
}

/**
 * The query for the rows behind one bucket.
 *
 * `billing_account` is always present, even when empty — the server separates
 * "the direct-capture bucket" from "no mailbox was sent" by the key existing,
 * and an absent key is refused rather than read as every mailbox.
 *
 * The page's own WORKSPACE filters travel along so the rows agree with the
 * breakdown they were opened from — `operation_type`, the operator's
 * `search`, and the older `acc`. `month` does NOT: the server
 * derives the span from the date, and sending both would be two fields that
 * have to agree.
 */
export function bucketQuery(
    date: string,
    bucket: AmountBucket,
    filters: {
        operation_type?: string;
        search?: string;
        acc?: string;
        per_page?: number;
        page?: number;
    },
): string {
    const query = new URLSearchParams({
        date,
        billing_account: bucket.billingAccount,
        amount_usd: bucket.amountUsd,
    });

    if (filters.operation_type) query.append('operation_type', filters.operation_type);
    if (filters.search) query.append('search', filters.search);
    if (filters.acc) query.append('acc', filters.acc);
    if (filters.per_page) query.append('per_page', String(filters.per_page));
    if (filters.page && filters.page > 1) query.append('page', String(filters.page));

    return query.toString();
}
