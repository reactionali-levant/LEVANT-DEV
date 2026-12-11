/*
 * The payment-history walk is GONE, and this is the guard that keeps it gone.
 *
 * ## What this file used to be
 *
 * It ran the shipped `readPaymentHistory` against a stubbed provider, because
 * that function had been broken in every released version and nothing noticed:
 * it referenced `A.results(...)` while `A` was a `const` declared INSIDE
 * `readInvoiceAttribution` — a local of a different function. The first page
 * threw `ReferenceError: A is not defined`, the call site's blanket
 * `catch { history = [] }` swallowed it, the field was omitted, and every
 * capture resolved `no_payment_history`. A static scan could not see it; only
 * executing the function could.
 *
 * ## Why it is now the opposite assertion
 *
 * The attempt history stopped deciding anything when the cycle moved to
 * `/subscriptions/query`. It kept being SENT only so one build could work
 * against the old server and the new one, and the code said so: removed in the
 * version after that server lands, never before.
 *
 * It landed. `BillingPeriodResolver` is deleted, and no backend reader remains
 * for `provider_payment_history`, `provider_history_note`, or the top-level
 * `billing_day_of_month`. What remained was up to ten sequential provider
 * requests on every single Record, for data nothing consumes — paid by a
 * supplier working down a list of accounts.
 *
 * The reasoning is kept rather than deleted with the code, because the defect
 * it records is the one this file exists to prevent a repeat of: a provider read
 * whose failure is indistinguishable from an empty result.
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';

const failures = [];

function check(name, fn) {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${error.message}`);
    }
}

const panel = readFileSync('extensions/levant-supplier-billing/content.js', 'utf8');

/**
 * The panel with its prose removed.
 *
 * Every absence check below has to answer "is this still CALLED", and the file
 * explains each removal in a comment that necessarily names the thing removed.
 * Scanning the raw text makes those comments indistinguishable from code, so
 * the first version of this harness failed on its own explanation — a check
 * firing on the wrong evidence, which is worse than no check because it reads
 * as a real finding.
 */
const code = panel
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .split('\n')
    .filter((line) => !line.trim().startsWith('//'))
    .join('\n');

/* ---- the read itself ----------------------------------------------------- */

check('the payment-history read no longer exists', () => {
    assert.ok(
        !code.includes('readPaymentHistory'),
        'readPaymentHistory is back on the Record path',
    );
});

check('the account-scoped payments endpoint is reached once, for the payment only', () => {
    // `payments/account/{ACC}` is still used — it is how the CURRENT payment is
    // identified, and that payment is what the server turns into `paid_on`.
    // What must not return is a SECOND walk of the same endpoint for history.
    const uses = code.split('/api/webagg/v1/public/payments/account/').length - 1;

    assert.equal(uses, 1,
        `the account payments endpoint is requested from ${uses} places; the history walk is back`);
});

/* ---- the payload --------------------------------------------------------- */

check('the capture payload carries none of the three retired keys', () => {
    for (const key of ['provider_payment_history', 'provider_history_note', 'billing_day_of_month']) {
        assert.ok(!code.includes(key + ':'), `${key} is being sent again`);
    }
});

/*
 * The one that is NOT retired, and the reason this check sits beside the three
 * above rather than in another file.
 *
 * `billingDayOfMonth` inside `provider_current_cycle` is a different field from
 * the top-level `billing_day_of_month` key, read off a different response, and
 * it is the one the server has always snapshotted the column from. Removing the
 * transitional key while also dropping this would have emptied a column nobody
 * asked us to empty, and the two names are one character apart.
 */
check('the cycle document still forwards the provider billing day', () => {
    assert.ok(
        code.includes('billingDayOfMonth: c.billingDayOfMonth'),
        'the cycle no longer carries billingDayOfMonth — the snapshot column will go empty',
    );
});

/* ---- the invoice walk ---------------------------------------------------- */

check('the invoice-list walk is off the Record path', () => {
    assert.ok(
        !code.includes('balance/order-or-invoice'),
        'the invoice history walk is back on the capture path',
    );
    assert.ok(
        !code.includes('provider_invoices:'),
        'provider_invoices is being sent again',
    );
});

/*
 * The payment lookup SURVIVES, and saying so is half the point.
 *
 * Everything around it was removed for mentioning invoices; this one supplies
 * the verified payment the server turns into `paid_on`, `billing_month`,
 * `provider_paid_at` and the payment public id. Deleting it would have been a
 * financial semantics change wearing an invoice-shaped name.
 */
check('the payment lookup survives the invoice removal', () => {
    assert.ok(
        code.includes('payment/with-invoices'),
        'the payment snapshot lookup was removed with the invoice work',
    );
    assert.ok(
        code.includes('provider_payment: attribution.payment || undefined'),
        'the capture no longer sends the provider payment',
    );
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('supplier payment history: all checks passed');
