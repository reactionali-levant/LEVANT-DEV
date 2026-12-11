/*
 * The current-cycle read, run as shipped.
 *
 * ## Why this harness exists
 *
 * The last time a provider read was added to this file, `readPaymentHistory`
 * referenced a `const` belonging to a different function. The identifier existed
 * in the file on a line that read correctly, so every static scan passed — and
 * the call site's blanket catch turned the `ReferenceError` into an empty
 * result that looked exactly like an account with no payments. It never worked,
 * in any release, and nothing failed.
 *
 * Only EXECUTING the function finds that. So this loads the shipped
 * `content.js`, extracts `readCurrentCycle` from it, and runs it against a
 * stubbed provider using the shapes really observed.
 *
 * ## The fixtures are recordings, not inventions
 *
 * The previous generation of fixtures gave every payment row a `paidDate`,
 * including the failures. That shape does not exist, and inventing it is what
 * let a harness stay green while production refused every real history. Each
 * shape below is one the owner recorded from a live account.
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

/* ---- recorded provider shapes ------------------------------------------- */

/** A healthy account mid-cycle. `ACC-DF-12985940-93382-59`, after reactivation. */
const HEALTHY = {
    content: {
        customerAccountId: 'ACC-DF-12985940-93382-59',
        subscriptionNumber: 'ACC-DF-12985940-93382-59',
        previousDueDate: '2026-08-28T00:00:00',
        nextDueDate: '2026-09-28T00:00:00',
        billingDayOfMonth: 28,
        status: 1,
    },
};

/**
 * A suspended account with no current cycle. `ACC-6762176-14515-16`.
 *
 * `previousDueDate` kept rolling a year past the end of real billing while
 * `nextDueDate` stayed null — the exact pair that makes the boundary the guard.
 */
const NO_CYCLE = {
    content: {
        customerAccountId: 'ACC-6762176-14515-16',
        subscriptionNumber: 'ACC-6762176-14515-16',
        previousDueDate: '2026-08-14T00:00:00',
        nextDueDate: null,
        billingDayOfMonth: 14,
        status: 3,
    },
};

/** A genuinely new activation. `ACC-DF-16020911-11711-27`. */
const NEW_ACTIVATION = {
    content: {
        customerAccountId: 'ACC-DF-16020911-11711-27',
        subscriptionNumber: 'ACC-DF-16020911-11711-27',
        previousDueDate: '2026-09-13T00:00:00',
        nextDueDate: '2026-10-13T00:00:00',
        billingDayOfMonth: 13,
        status: 1,
    },
};

/* ---- load the SHIPPED function ------------------------------------------ */

const panel = readFileSync('extensions/levant-supplier-billing/content.js', 'utf8');

/*
 * `readCurrentCycle` is an internal of an IIFE and cannot be imported, so its
 * source is lifted out and rebuilt with only the collaborators it is allowed to
 * have. If it ever reaches for anything else, this throws — which is the whole
 * point.
 */
const START = 'const readCurrentCycle = async (acc) => {';
const END = '\n  };\n';

const start = panel.indexOf(START);
const asTextStart = panel.indexOf('const asText = (v) =>');

await check('readCurrentCycle is still present under its own name', () => {
    assert.notEqual(start, -1, 'readCurrentCycle was renamed or removed');
    assert.notEqual(asTextStart, -1, 'asText was renamed or removed');
});

if (start === -1 || asTextStart === -1) {
    console.error(failures.join('\n'));
    process.exit(1);
}

const body = panel.slice(start, panel.indexOf(END, start) + END.length);
const asText = panel.slice(asTextStart, panel.indexOf('\n', asTextStart) + 1);
const source = `${asText}\n${body}`;

const build = (providerGet) =>
    new Function('providerGet', `${source}\nreturn readCurrentCycle;`)(providerGet);

/* ---- the read actually runs --------------------------------------------- */

await check('a healthy cycle is forwarded field for field', async () => {
    const read = build(async () => HEALTHY);
    const out = await read('ACC-DF-12985940-93382-59');

    assert.equal(out.customerAccountId, 'ACC-DF-12985940-93382-59');
    assert.equal(out.previousDueDate, '2026-08-28T00:00:00');
    assert.equal(out.nextDueDate, '2026-09-28T00:00:00');
    assert.equal(out.billingDayOfMonth, 28);
});

await check('a new activation is forwarded field for field', async () => {
    const read = build(async () => NEW_ACTIVATION);
    const out = await read('ACC-DF-16020911-11711-27');

    assert.equal(out.previousDueDate, '2026-09-13T00:00:00');
    assert.equal(out.nextDueDate, '2026-10-13T00:00:00');
});

/*
 * The single most important assertion in this file.
 *
 * `String(null)` is `'null'`. If the reader stringified blindly, an absent
 * boundary would reach the server as a four-character string it cannot parse,
 * and the row would be filed as an UNREADABLE date when the provider had
 * actually answered "there is no current cycle". Two different diagnostics,
 * and the distinction is the whole reason the boundary is a separate reason
 * code on the server.
 */
await check('an absent boundary stays null and never becomes the string "null"', async () => {
    const read = build(async () => NO_CYCLE);
    const out = await read('ACC-6762176-14515-16');

    assert.equal(out.nextDueDate, null, 'the boundary was stringified');
    assert.notEqual(out.nextDueDate, 'null');
    assert.equal(out.previousDueDate, '2026-08-14T00:00:00', 'the rolling start is still reported');
});

await check('the echoed account is forwarded untouched, never replaced by the requested one', async () => {
    const read = build(async () => ({
        content: { ...HEALTHY.content, customerAccountId: 'ACC-SOMEONE-ELSE' },
    }));
    const out = await read('ACC-DF-12985940-93382-59');

    // The panel does not correct, drop or second-guess a mismatch. The SERVER
    // compares the two and refuses; an extension that "helpfully" substituted
    // the requested ACC would destroy the only evidence of a stale response.
    assert.equal(out.customerAccountId, 'ACC-SOMEONE-ELSE');
});

await check('an array-shaped content answers from its first entry', async () => {
    const read = build(async () => ({ content: [HEALTHY.content] }));
    const out = await read('ACC-DF-12985940-93382-59');

    assert.equal(out.previousDueDate, '2026-08-28T00:00:00');
});

await check('an empty response is an absence, not a crash', async () => {
    for (const body of [{}, { content: null }, { content: [] }]) {
        const read = build(async () => body);
        assert.equal(await read('ACC-DF-12985940-93382-59'), null);
    }
});

/*
 * A failure must PROPAGATE so the caller can record `cycle_read_failed`. If this
 * function swallowed it and returned null, a broken read would be indis-
 * tinguishable from a provider that published no cycle — which is precisely the
 * defect that survived three releases.
 */
await check('a provider failure throws rather than returning an absence', async () => {
    const read = build(async () => {
        throw new Error('HTTP 500');
    });

    await assert.rejects(() => read('ACC-DF-12985940-93382-59'), /HTTP 500/);
});

await check('no account selected is refused before any request is made', async () => {
    let called = false;
    const read = build(async () => {
        called = true;
        return HEALTHY;
    });

    await assert.rejects(() => read(''), /cycle_no_account_selected/);
    assert.equal(called, false, 'a request was made with no account selected');
});

/* ---- the endpoint is the proven one ------------------------------------- */

await check('it reads the subscriptions endpoint and not the rejected account document', async () => {
    let seen = '';
    const read = build(async (path) => {
        seen = path;
        return HEALTHY;
    });
    await read('ACC-DF-12985940-93382-59');

    assert.ok(
        seen.includes('/api/webagg/v1/public/subscriptions/query'),
        `read the wrong endpoint: ${seen}`,
    );
    assert.ok(
        !seen.includes('/api/accounts/v2/accounts'),
        'read /accounts/v2/accounts, which returned a fictional cycle for a dead subscription',
    );
});

/* ---- the shipped payload ------------------------------------------------- */

await check('the capture payload forwards the cycle and omits subscriptionNumber', () => {
    assert.ok(
        panel.includes('provider_current_cycle: state.cycle || undefined'),
        'the cycle is not in the capture payload',
    );
    assert.ok(
        panel.includes('provider_current_cycle_note:'),
        'the diagnostic note is not in the capture payload',
    );
    // The server resolves nothing with it, so the extension does not carry it.
    const reader = panel.slice(start, panel.indexOf(END, start));
    assert.ok(
        !reader.includes('subscriptionNumber'),
        'subscriptionNumber is carried but nothing reads it',
    );
});

/*
 * This asserted the OPPOSITE until the cycle server landed.
 *
 * While the old payment-attempt server was still live, dropping the history
 * early would have turned every capture from an updated extension into a review
 * item — so the harness pinned the history IN, deliberately, and said so.
 *
 * That server is merged. `BillingPeriodResolver` is deleted, no backend reader
 * remains for any of the three keys, and the read cost up to ten sequential
 * provider requests on every Record. The boundary therefore flipped, and the
 * assertion flipped with it rather than being quietly removed: the risk now runs
 * the other way, and a reintroduced history would put that cost back for data
 * nothing consumes.
 */
await check('the deprecated transition payload is gone from the capture', () => {
    for (const key of ['provider_payment_history', 'provider_history_note']) {
        assert.ok(!panel.includes(key + ':'), `${key} is still being sent`);
    }

    // The top-level transitional key only. The cycle document's own
    // `billingDayOfMonth` is a different field, is still forwarded inside
    // `provider_current_cycle`, and is what the server actually snapshots.
    assert.ok(
        !panel.includes('billing_day_of_month:'),
        'the transitional top-level billing_day_of_month is still being sent',
    );
    assert.ok(
        panel.includes('billingDayOfMonth: c.billingDayOfMonth'),
        'the cycle document no longer carries the provider billing day',
    );
});

/* ---- the stale-write race, exercised rather than grepped ----------------- */

/*
 * Asserting that the guard's SOURCE TEXT exists proves only that somebody typed
 * it. It cannot fail if the guard is present but checked in the wrong PLACE —
 * which is exactly the defect this replaced: the caller checked `current()`
 * after `refreshContext()` had already returned, by which time the stale write
 * had landed.
 *
 * So the shape is reproduced and RUN: A starts, B becomes current, A resolves
 * late. Deferred promises are enough; no browser and no DOM.
 *
 * These model the guard pattern rather than executing the shipped `submit()`,
 * which sits inside an IIFE behind the DOM, the panel state and four network
 * collaborators. The source assertions below are what bind the shipped file to
 * the pattern proven here. Neither half is sufficient alone, and that is stated
 * rather than implied.
 */
const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
    // Swallow the unhandled-rejection warning; every case awaits it explicitly.
    promise.catch(() => {});
    return { promise, resolve, reject };
};

const runSelection = async (state, generationRef, acc, request) => {
    const generation = ++generationRef.value;
    const current = () => generation === generationRef.value;

    state.acc = acc;
    const result = await request;
    if (!current()) return;
    state.committed = result;
};

await check('a late response for the previous account cannot overwrite the current one', async () => {
    const state = { acc: null, committed: null };
    const generationRef = { value: 0 };

    const slowA = deferred();
    const fastB = deferred();

    const a = runSelection(state, generationRef, 'ACC-A', slowA.promise);
    const b = runSelection(state, generationRef, 'ACC-B', fastB.promise);

    fastB.resolve('evidence-for-B');
    await b;
    assert.equal(state.committed, 'evidence-for-B');

    // A answers late, after the operator has already moved on.
    slowA.resolve('evidence-for-A');
    await a;

    assert.equal(state.acc, 'ACC-B', 'the selection moved');
    assert.equal(
        state.committed,
        'evidence-for-B',
        'account A overwrote account B after resolving late',
    );
});

/*
 * The financial half, and the one that matters most.
 *
 * A submission pins its account before its first await. If the operator
 * switches mid-flight it is ABANDONED — it must never post a payload mixing
 * evidence read for A with an ACC naming B.
 */
const runSubmit = async (state, generationRef, providerRead, startHistoryRead, post) => {
    const submitGeneration = generationRef.value;
    const submitAcc = state.acc;
    const stillCurrent = () => submitGeneration === generationRef.value && state.acc === submitAcc;

    const evidence = await providerRead;
    if (!stillCurrent()) return 'aborted';

    await startHistoryRead();
    // Checked again immediately before the post, because the shipped flow has a
    // second await between these two points.
    if (!stillCurrent()) return 'aborted';

    return post({ acc: submitAcc, evidence });
};

await check('a submission started on one account never posts against another', async () => {
    const state = { acc: 'ACC-A' };
    const generationRef = { value: 1 };
    const posted = [];

    const slowRead = deferred();
    const submission = runSubmit(
        state, generationRef, slowRead.promise, async () => {},
        (payload) => { posted.push(payload); return 'posted'; },
    );

    // The operator switches accounts while the provider read is in flight.
    generationRef.value += 1;
    state.acc = 'ACC-B';

    slowRead.resolve('evidence-for-A');

    assert.equal(await submission, 'aborted', 'the submission completed after the account changed');
    assert.equal(posted.length, 0, 'a capture was posted for an account the operator had left');
});

/*
 * What the FIRST guard is independently for.
 *
 * Mutation testing showed the two guards are redundant for aborting — the
 * generation counter only ever moves forward, so the second catches everything
 * the first does. Left at that, the first would be a check that cannot fail,
 * which this project treats as worse than no check.
 *
 * It earns its place by stopping the SECOND provider read from ever starting:
 * once the operator has moved on, that request is pure waste against a provider
 * we are a guest on, and every extra in-flight read is another chance to write
 * something stale. So the assertion is about the request not happening, not
 * about the outcome.
 */
await check('a switch during the first read stops the second read from starting', async () => {
    const state = { acc: 'ACC-A' };
    const generationRef = { value: 1 };
    let historyStarted = false;

    const slowRead = deferred();
    const submission = runSubmit(
        state, generationRef, slowRead.promise,
        async () => { historyStarted = true; },
        () => 'posted',
    );

    generationRef.value += 1;
    state.acc = 'ACC-B';
    slowRead.resolve('evidence-for-A');

    assert.equal(await submission, 'aborted');
    assert.equal(historyStarted, false, 'a second provider read ran for an abandoned submission');
});

await check('a switch between the two reads still aborts before the post', async () => {
    const state = { acc: 'ACC-A' };
    const generationRef = { value: 1 };
    const posted = [];

    const history = deferred();
    const submission = runSubmit(
        state, generationRef, Promise.resolve('evidence-for-A'), () => history.promise,
        (payload) => { posted.push(payload); return 'posted'; },
    );

    await Promise.resolve();
    generationRef.value += 1;
    state.acc = 'ACC-B';
    history.resolve();

    assert.equal(await submission, 'aborted');
    assert.equal(posted.length, 0);
});

await check('an undisturbed submission still posts, against its own account', async () => {
    const state = { acc: 'ACC-A' };
    const generationRef = { value: 1 };
    const posted = [];

    const read = deferred();
    const submission = runSubmit(
        state, generationRef, read.promise, async () => {},
        (payload) => { posted.push(payload); return 'posted'; },
    );

    read.resolve('evidence-for-A');

    assert.equal(await submission, 'posted');
    assert.equal(posted.length, 1);
    assert.equal(posted[0].acc, 'ACC-A');
    assert.equal(posted[0].evidence, 'evidence-for-A');
});

/*
 * The window a pre-POST guard cannot close.
 *
 * The three cases above all switch accounts BEFORE the capture is sent. This is
 * the complementary one: the submission passes its final guard, the POST goes
 * out, and only THEN does the operator move on. The request is already in
 * flight, so nothing can stop it — what has to be controlled is what its answer
 * is allowed to touch when it comes back.
 */
const runPost = async (state, generationRef, post) => {
    const submitGeneration = generationRef.value;
    const submitAcc = state.acc;
    const stillCurrent = () => submitGeneration === generationRef.value && state.acc === submitAcc;

    if (!state.uuids[submitAcc]) state.uuids[submitAcc] = `uuid-for-${submitAcc}`;

    let out;
    try {
        out = await post();
    } catch {
        // The outcome is UNKNOWN. The key is kept so a deliberate retry of THIS
        // account is the same submission rather than a second payment.
        if (stillCurrent()) state.error = 'uncertain';

        return 'uncertain';
    }

    const landedOnItsOwnAccount = stillCurrent();

    // A fact about the account that was paid, not a UI update: it happens
    // whichever account is on screen.
    delete state.uuids[submitAcc];

    if (!landedOnItsOwnAccount) return 'committed-elsewhere';

    state.confirmed = { acc: submitAcc, amount: out.amount };

    return 'committed';
};

await check('an in-flight capture that resolves after a switch cannot touch the new account', async () => {
    const state = { acc: 'ACC-A', uuids: {}, confirmed: null, error: '' };
    const generationRef = { value: 1 };

    const post = deferred();
    const submission = runPost(state, generationRef, () => post.promise);

    // The POST is already gone. The operator moves on while it is in flight.
    await Promise.resolve();
    generationRef.value += 1;
    state.acc = 'ACC-B';

    post.resolve({ amount: '115' });
    assert.equal(await submission, 'committed-elsewhere');

    assert.equal(state.confirmed, null, "A's success was reported over B's panel");
    assert.equal(state.error, '', "A's outcome wrote an error onto B");
});

await check('a success is never confirmed against the account that happens to be on screen', async () => {
    const state = { acc: 'ACC-A', uuids: {}, confirmed: null, error: '' };
    const generationRef = { value: 1 };

    const post = deferred();
    const submission = runPost(state, generationRef, () => post.promise);
    post.resolve({ amount: '115' });

    assert.equal(await submission, 'committed');
    assert.equal(state.confirmed.acc, 'ACC-A', 'the confirmation named the live selection');
});

/*
 * Why the confirmation pins `submitAcc` even though the guard above already
 * makes it equal to `state.acc`.
 *
 * Mutation testing showed the two are indistinguishable while the response
 * guard holds — so on its own that assertion could not fail. The pinning is
 * defence in depth, and this is what it defends: with the guard REMOVED, the
 * committed fact is still A. A confirmation reading the live selection would
 * print B's ACC over a payment made against A, which is a lie about money
 * rather than a cosmetic slip.
 */
const runPostWithoutResponseGuard = async (state, generationRef, post) => {
    const submitAcc = state.acc;
    const out = await post();

    state.confirmed = { acc: submitAcc, amount: out.amount };
};

await check('the confirmation records the paid account even with no response guard at all', async () => {
    const state = { acc: 'ACC-A', uuids: {}, confirmed: null, error: '' };
    const generationRef = { value: 1 };

    const post = deferred();
    const submission = runPostWithoutResponseGuard(state, generationRef, () => post.promise);

    await Promise.resolve();
    state.acc = 'ACC-B';
    post.resolve({ amount: '115' });
    await submission;

    assert.equal(state.confirmed.acc, 'ACC-A', 'a payment made against A was confirmed as B');
});

await check('an uncertain capture keeps its key, bound to its own account', async () => {
    const state = { acc: 'ACC-A', uuids: {}, confirmed: null, error: '' };
    const generationRef = { value: 1 };

    const post = deferred();
    const submission = runPost(state, generationRef, () => post.promise);

    await Promise.resolve();
    generationRef.value += 1;
    state.acc = 'ACC-B';

    post.reject(new Error('network'));
    assert.equal(await submission, 'uncertain');

    // Invariant 2: a deliberate retry of A must be the SAME submission.
    assert.equal(state.uuids['ACC-A'], 'uuid-for-ACC-A', "A's key was lost by the switch");
    // Invariant 3: B must never inherit it.
    assert.equal(state.uuids['ACC-B'], undefined, 'B inherited a key it never minted');
    assert.equal(state.error, '', 'B was told a payment it never made is in doubt');
});

await check('a committed capture drops its key even when the panel has moved on', async () => {
    const state = { acc: 'ACC-A', uuids: {}, confirmed: null, error: '' };
    const generationRef = { value: 1 };

    const post = deferred();
    const submission = runPost(state, generationRef, () => post.promise);

    await Promise.resolve();
    generationRef.value += 1;
    state.acc = 'ACC-B';

    post.resolve({ amount: '115' });
    await submission;

    // Left alive, a later visit to A could replay a payment the server already
    // recorded — the key's whole purpose, inverted.
    assert.equal(state.uuids['ACC-A'], undefined, 'a committed payment kept a live key');
});

/* ---- and the shipped file really carries that shape ---------------------- */

await check('the shipped submit pins its account and guards before the post', () => {
    assert.ok(panel.includes('const submitAcc = state.acc;'), 'submit does not pin its account');
    assert.ok(panel.includes('acc: submitAcc,'), 'the capture posts the live selection');
    assert.ok(
        panel.includes('submission_uuid: submissionUuid,'),
        'the capture does not post the key pinned at the start of the submission',
    );
    assert.ok(
        !panel.includes('submissionUuids[state.acc]'),
        'a submission key is read from the live selection rather than its own account',
    );
    assert.ok(
        panel.includes('delete state.submissionUuids[submitAcc];'),
        'a committed payment does not drop its own key',
    );
    assert.ok(
        !panel.includes('readInvoiceAttribution(state.acc)'),
        'a provider read inside submit still uses the live selection',
    );
    assert.ok(
        !panel.includes('readPaymentHistory(state.acc)'),
        'a provider read inside submit still uses the live selection',
    );
});

await check('the refreshers check the guard themselves rather than trusting the caller', () => {
    assert.ok(
        panel.includes('const refreshContext = async (stillCurrent = () => true)'),
        'refreshContext does not accept a guard',
    );
    assert.ok(
        panel.includes('const refreshDaily = async (stillCurrent = () => true)'),
        'refreshDaily does not accept a guard',
    );
    assert.ok(
        panel.includes('await refreshContext(current)') && panel.includes('await refreshDaily(current)'),
        'the selection does not pass its guard down',
    );
});

await check('account selection still takes a generation', () => {
    assert.ok(panel.includes('let selectionGeneration = 0;'), 'no generation counter');
    assert.ok(
        panel.includes('const generation = ++selectionGeneration;'),
        'the generation is not taken at the start of a selection',
    );
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('ok');
