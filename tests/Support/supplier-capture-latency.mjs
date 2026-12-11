/*
 * How long Record is allowed to wait, executed rather than argued about.
 *
 * ## The defect this exists to prevent coming back
 *
 * The payment lookup slept on `[0, 2000, 3000, 5000]` for every operation —
 * ten seconds of `setTimeout` before a single byte of network time. Measured
 * against the shipped function with the provider stubbed to zero latency, the
 * supplier paid all ten of those seconds in exactly the three cases that
 * resolve NOTHING (no history, a declining card's newest failure, a settled
 * payment from last month) and one millisecond in the only case that works,
 * because a visible payment is found on the very first attempt.
 *
 * Under the approved workflow — register in LEVANT, then pay Starlink — the
 * payment being registered does not exist yet, so no amount of waiting can
 * reveal it. A new activation is the documented exception: Starlink is paid
 * first, so a payment may genuinely be propagating, and there the wait buys
 * the provider's own payment date instead of a fallback to the capture day.
 *
 * ## Why the sleep is injected rather than endured
 *
 * A suite that really slept would take a minute to prove a timing rule and
 * nobody would run it. `setTimeout` is passed in as a collaborator, so the
 * harness records exactly which delays the code ASKED for — which is the thing
 * under test — and returns immediately.
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';

const failures = [];

async function check(name, fn) {
    try {
        await fn();
    } catch (error) {
        failures.push(`${name}: ${error.message}`);
    }
}

/* ---- the shipped module and the shipped panel --------------------------- */

const attributionSource = readFileSync('extensions/levant-supplier-billing/invoice-attribution.js', 'utf8');
const g = {};
new Function('globalThis', attributionSource)(g);
const A = g.LSB_INVOICE_ATTRIBUTION;

const panel = readFileSync('extensions/levant-supplier-billing/content.js', 'utf8');

const lift = (startMarker, endMarker = '\n  };\n') => {
    const start = panel.indexOf(startMarker);
    assert.notEqual(start, -1, `${startMarker} was renamed or removed`);

    return panel.slice(start, panel.indexOf(endMarker, start) + endMarker.length);
};

// Lifted, not copied: if the shipped constant drifts from 'new_activation' the
// harness drifts with it, which is the only way this can keep testing the real
// rule rather than a second copy of it.
const constSource = lift("const NEW_ACTIVATION = 'new_activation';", ";\n");
const policySource = lift('const paymentRetryDelays = (operation) => {');
const readSource = lift('const readInvoiceAttribution = async (acc, delays) => {');

const paymentRetryDelays = new Function(
    'globalThis',
    `${constSource}\n${policySource}\nreturn paymentRetryDelays;`,
)(g);

/* ---- provider stand-ins -------------------------------------------------- */

const ACC = 'ACC-DF-10000001-20002-31';
const iso = (msAgo) => new Date(Date.now() - msAgo).toISOString().replace('Z', '');

const FRESH = { publicId: 'PAY-NEW', status: 'Settled', paidDate: iso(60 * 1000), paymentDate: null };
const STALE = { publicId: 'PAY-OLD', status: 'Settled', paidDate: iso(30 * 24 * 3600 * 1000), paymentDate: null };
const FAILED = { publicId: 'PAY-F', status: 'Failed', paidDate: null, paymentDate: iso(2 * 3600 * 1000) };

const CAPTURED = {
    publicId: 'PAY-NEW', status: 'Captured', amount: '115', currencyCode: 'EUR',
    paymentDate: iso(60 * 1000), appliedInvoiceNumbers: ['INV-1'],
};

/**
 * Run the SHIPPED payment read with the clock and the network both in hand.
 *
 * `rowsPerAttempt` lets a scenario say "nothing on the first pass, the payment
 * on the third" — which is the only thing the retry schedule exists for.
 */
const run = async (delays, rowsPerAttempt) => {
    const slept = [];
    const requests = [];
    let attempt = -1;

    const fakeSetTimeout = (fn, ms) => {
        slept.push(ms);
        fn();

        return 0;
    };

    const providerGet = async (path) => {
        requests.push(path.split('?')[0]);

        if (path.includes('/payments/account/')) {
            attempt += 1;
            const rows = rowsPerAttempt[Math.min(attempt, rowsPerAttempt.length - 1)];

            return { content: { results: rows, isLastPage: true } };
        }

        return { content: { results: [CAPTURED], isLastPage: true } };
    };

    const readInvoiceAttribution = new Function(
        'globalThis', 'providerGet', 'setTimeout',
        `${readSource}\nreturn readInvoiceAttribution;`,
    )(g, providerGet, fakeSetTimeout);

    const out = await readInvoiceAttribution(ACC, delays);

    return {
        out,
        slept,
        accountReads: requests.filter((p) => p.includes('/payments/account/')).length,
    };
};

const NORMAL = paymentRetryDelays('transfer_or_renewal');
const ACTIVATION = paymentRetryDelays('new_activation');

/* ---- the policy itself --------------------------------------------------- */

await check('an ordinary operation gets one immediate attempt and no sleep', () => {
    assert.deepEqual(NORMAL, [0]);
});

await check('a mailbox capture with no operation is ordinary, not an activation', () => {
    // `operation_type_required` is false on a mailbox login, so the pinned
    // operation is the empty string. It must not fall into the exception.
    assert.deepEqual(paymentRetryDelays(''), [0]);
    assert.deepEqual(paymentRetryDelays(undefined), [0]);
    assert.deepEqual(paymentRetryDelays(null), [0]);
});

await check('only the exact operation new_activation keeps the bounded schedule', () => {
    assert.deepEqual(ACTIVATION, [0, 2000, 3000, 5000]);

    // Nothing adjacent inherits it — not a prefix, not a case variant.
    for (const near of ['New_Activation', 'new_activation ', 'activation', 'new']) {
        assert.deepEqual(paymentRetryDelays(near), [0], `${near} was treated as an activation`);
    }
});

await check('the module still owns the schedule, unchanged', () => {
    // Requirement J: the shared representation is untouched; the DECISION moved
    // to the caller. If this array changes, the activation case changes with it.
    assert.deepEqual(A.retryDelays(), [0, 2000, 3000, 5000]);
});

/**
 * A missing policy must degrade to ONE attempt, never to none.
 *
 * The distinction is invisible in a diff and expensive in production: an empty
 * schedule would loop zero times, read no payment at all, and quietly move
 * `paid_on` and `billing_month` onto the capture day for an account whose
 * payment was sitting right there — a financial change nobody decided, caused
 * by a policy that failed to arrive.
 *
 * This case exists because a mutation proved the fallback was unguarded: the
 * harness passed only real schedules, so deleting the `length > 0` half changed
 * nothing that was being watched.
 */
await check('an absent or empty policy still reads the payment once', async () => {
    for (const policy of [[], undefined, null, 'nonsense']) {
        const { slept, accountReads, out } = await run(policy, [[FRESH]]);

        assert.equal(accountReads, 1, `policy ${JSON.stringify(policy)} skipped the payment read`);
        assert.deepEqual(slept, [], `policy ${JSON.stringify(policy)} slept`);
        assert.ok(out.payment, `policy ${JSON.stringify(policy)} lost a visible payment`);
    }
});

/* ---- A-D: the ordinary workflow never sleeps ----------------------------- */

await check('A. ordinary operation, no payment history: one attempt, no sleep', async () => {
    const { slept, accountReads, out } = await run(NORMAL, [[]]);

    assert.deepEqual(slept, [], 'the ordinary path slept');
    assert.equal(accountReads, 1);
    assert.equal(out.payment, null);
    assert.equal(out.note, 'no_payment_history');
});

await check('B. ordinary operation, newest row Failed: one attempt, no sleep', async () => {
    const { slept, accountReads, out } = await run(NORMAL, [[FAILED]]);

    assert.deepEqual(slept, []);
    assert.equal(accountReads, 1);
    assert.equal(out.payment, null, 'a failed attempt was recorded as a payment');
});

await check('C. ordinary operation, stale Settled payment: one attempt, not used', async () => {
    const { slept, accountReads, out } = await run(NORMAL, [[STALE]]);

    assert.deepEqual(slept, []);
    assert.equal(accountReads, 1);
    // The freshness guard is the only thing between "not propagated" and last
    // month, and it survives the policy change untouched.
    assert.equal(out.payment, null);
    assert.equal(out.note, 'current_payment_stale');
});

await check('D. ordinary operation, fresh payment already visible: resolved, no sleep', async () => {
    const { slept, accountReads, out } = await run(NORMAL, [[FRESH]]);

    assert.deepEqual(slept, [], 'the one case that works was made to wait');
    assert.equal(accountReads, 1);
    assert.ok(out.payment, 'the visible payment was lost');
    assert.equal(out.payment.publicId, 'PAY-NEW');
});

/* ---- E-G: the activation exception is intact ----------------------------- */

await check('E. new_activation: a payment appearing on a later attempt still resolves', async () => {
    // Nothing on the first two passes, the payment on the third — the only
    // situation the schedule exists for.
    const { slept, accountReads, out } = await run(ACTIVATION, [[], [], [FRESH]]);

    assert.deepEqual(slept, [2000, 3000], 'the bounded schedule was not honoured');
    assert.equal(accountReads, 3);
    assert.ok(out.payment, 'a propagating activation payment was missed');
});

await check('F. new_activation: a first-attempt payment does not sleep afterwards', async () => {
    const { slept, accountReads, out } = await run(ACTIVATION, [[FRESH]]);

    // CP1's rule still holds: once the payment exists there is nothing left to
    // wait for, because the invoice link is no longer collected.
    assert.deepEqual(slept, [], 'it slept after already having the answer');
    assert.equal(accountReads, 1);
    assert.ok(out.payment);
});

await check('G. new_activation: a payment that never appears is still bounded', async () => {
    const { slept, accountReads, out } = await run(ACTIVATION, [[FAILED]]);

    assert.deepEqual(slept, [2000, 3000, 5000]);
    assert.equal(slept.reduce((a, b) => a + b, 0), 10000, 'the worst case is no longer ten seconds');
    assert.equal(accountReads, 4, 'the attempts are not bounded');
    assert.equal(out.payment, null);
});

/* ---- H: the policy belongs to the submission, not to the panel ----------- */

/**
 * The select is rebuilt on every render and is NOT disabled while a submission
 * is in flight, so the supplier really can change it during the payment read.
 * Pinning is therefore not hypothetical hygiene: without it an activation
 * started under the bounded schedule could be recorded as a transfer, or a
 * transfer could inherit ten seconds of waiting it has no use for.
 */
const pinSource = lift(
    'const submitOperation = (state.context && state.context.operation_type_required)',
    'const submitDelays = paymentRetryDelays(submitOperation);',
);

await check('H. the operation and its policy are pinned before the first await', async () => {
    const state = { context: { operation_type_required: true }, operation: 'new_activation' };

    const pin = new Function(
        'state', 'paymentRetryDelays',
        `${pinSource}\nreturn { submitOperation, submitDelays };`,
    )(state, paymentRetryDelays);

    assert.equal(pin.submitOperation, 'new_activation');
    assert.deepEqual(pin.submitDelays, [0, 2000, 3000, 5000]);

    // The operator changes their mind mid-flight. The pinned values are the
    // submission's own and cannot be rewritten underneath it.
    state.operation = 'transfer_or_renewal';

    assert.equal(pin.submitOperation, 'new_activation', 'the pinned operation followed the panel');
    assert.deepEqual(pin.submitDelays, [0, 2000, 3000, 5000], 'the in-flight policy was rewritten');
});

await check('H2. a mailbox login pins no operation at all', async () => {
    const state = { context: { operation_type_required: false }, operation: 'new_activation' };

    const pin = new Function(
        'state', 'paymentRetryDelays',
        `${pinSource}\nreturn { submitOperation, submitDelays };`,
    )(state, paymentRetryDelays);

    // The server assigns the operation on the mailbox path, so a stale value
    // left in state must not reach the payload OR the policy.
    assert.equal(pin.submitOperation, '');
    assert.deepEqual(pin.submitDelays, [0]);
});

await check('the payload and the read both use the PINNED operation', () => {
    assert.ok(
        panel.includes('readInvoiceAttribution(submitAcc, submitDelays)'),
        'the read no longer receives the pinned policy',
    );
    assert.ok(
        panel.includes('operation_type: submitOperation || undefined'),
        'the payload reads the live select again instead of the pinned operation',
    );
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('supplier capture latency: all checks passed');
