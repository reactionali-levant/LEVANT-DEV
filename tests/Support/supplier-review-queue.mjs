/*
 * The Needs Review queue, run as shipped.
 *
 * ## What this proves and what it does not
 *
 * It is NOT an end-to-end browser test and does not claim to be. It loads the
 * shipped `review-queue.js` and executes its decisions, and it lifts
 * `recheckRow` and `applyProposal` out of the shipped `content.js` and runs
 * them against stubbed collaborators — so the account-switch race, the
 * evidence-to-row binding and the refusal branches are exercised rather than
 * pattern-matched. Live sideload verification stays a manual pre-merge item.
 *
 * ## Why the async ones are executed rather than grepped
 *
 * Checkpoint 2 cost two rounds on exactly this: a guard that read correctly in
 * the diff and sat in the wrong function, and a second one that was redundant
 * with the first while the real write went unguarded. A static check would pass
 * on both. Only running the thing with a switch in the middle answers the
 * question.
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

/* ---- the shipped decision module ---------------------------------------- */

const moduleSource = readFileSync('extensions/levant-supplier-billing/review-queue.js', 'utf8');
const win = {};
new Function('window', moduleSource)(win);
const REVIEW = win.LSB_REVIEW;

await check('the module publishes itself under the expected name', () => {
    assert.ok(REVIEW, 'LSB_REVIEW was renamed or is not published');
});

if (!REVIEW) {
    console.error(failures.join('\n'));
    process.exit(1);
}

/* ---- recorded server shapes --------------------------------------------- */

const ACC_A = 'ACC-DF-10000001-20002-31';
const ACC_B = 'ACC-DF-20000002-20002-31';

/** Two rows on ONE account, which is the case the row-as-unit rule exists for. */
const TWO_ON_ONE_ACC = {
    entries: [
        {
            entry_id: 'ENTRY-ONE',
            acc: ACC_A,
            amount_usd: '115.00',
            billing_account: 'bg.9',
            billing_period_month: null,
            billing_due_date: null,
            billing_period_state: 'unresolved',
            review_reasons: ['billing_cycle_unresolved'],
            review_reason_texts: ['لم تنشر ستارلينك دورة فوترة حالية لهذا الحساب.'],
            billing_period_reason_text: 'لم تنشر ستارلينك دورة فوترة حالية لهذا الحساب.',
        },
        {
            entry_id: 'ENTRY-TWO',
            acc: ACC_A,
            amount_usd: '80.00',
            billing_account: 'bg.9',
            billing_period_month: null,
            billing_due_date: null,
            billing_period_state: 'unresolved',
            review_reasons: ['billing_cycle_unresolved'],
            review_reason_texts: ['لم تنشر ستارلينك دورة فوترة حالية لهذا الحساب.'],
            billing_period_reason_text: 'لم تنشر ستارلينك دورة فوترة حالية لهذا الحساب.',
        },
    ],
    meta: { current_page: 1, last_page: 2, total: 25 },
};

/**
 * A row whose CYCLE is fine, queued for a contradicted invoice attribution.
 *
 * This is the row the recheck must not touch: applying today's provider cycle
 * to it would overwrite a period that was true when the payment was made.
 */
const CYCLE_FINE_BUT_IN_REVIEW = {
    entry_id: 'ENTRY-INVOICE',
    acc: ACC_A,
    amount_usd: '115.00',
    billing_period_month: '2026-06',
    billing_due_date: '2026-06-28',
    billing_period_state: 'resolved',
    review_reasons: ['invoice_attribution_conflict'],
    review_reason_texts: ['الفاتورة المرتبطة بهذه الدفعة تخص حسابًا آخر — المطابقة متناقضة وتحتاج مراجعة.'],
    billing_period_reason_text: null,
};

/** Two independent jobs on one row. Showing one and hiding the other loses it. */
const TWO_REASONS = {
    entry_id: 'ENTRY-BOTH',
    acc: ACC_A,
    amount_usd: '55.00',
    billing_period_state: 'unresolved',
    review_reasons: ['account_not_matched', 'billing_cycle_unresolved'],
    review_reason_texts: [
        'لا يوجد حساب في ليفانت بهذا الرقم — تحقق من رقم الحساب أو أبلغ الإدارة.',
        'لم تنشر ستارلينك دورة فوترة حالية لهذا الحساب.',
    ],
    billing_period_reason_text: 'لم تنشر ستارلينك دورة فوترة حالية لهذا الحساب.',
};

const PROPOSAL_RESOLVED = {
    entry_id: 'ENTRY-ONE',
    acc: ACC_A,
    current: { billing_period_month: null, billing_due_date: null, billing_period_state: 'unresolved' },
    proposed: { billing_period_month: '2026-08', billing_due_date: '2026-08-28', billing_period_state: 'resolved' },
    unresolved_reason: null,
    differs: true,
    manual_correction_stands: false,
};

const PROPOSAL_UNRESOLVED = {
    entry_id: 'ENTRY-ONE',
    acc: ACC_A,
    current: { billing_period_month: null, billing_due_date: null, billing_period_state: 'unresolved' },
    proposed: null,
    unresolved_reason: 'cycle_not_current',
    differs: false,
    manual_correction_stands: false,
};

const PROPOSAL_MANUAL = {
    entry_id: 'ENTRY-ONE',
    acc: ACC_A,
    current: { billing_period_month: '2026-07', billing_due_date: '2026-07-15', billing_period_state: 'resolved' },
    proposed: { billing_period_month: '2026-08', billing_due_date: '2026-08-28', billing_period_state: 'resolved' },
    unresolved_reason: null,
    differs: true,
    manual_correction_stands: true,
};

const PROPOSAL_SAME = {
    entry_id: 'ENTRY-ONE',
    acc: ACC_A,
    current: { billing_period_month: '2026-08', billing_due_date: '2026-08-28', billing_period_state: 'resolved' },
    proposed: { billing_period_month: '2026-08', billing_due_date: '2026-08-28', billing_period_state: 'resolved' },
    unresolved_reason: null,
    differs: false,
    manual_correction_stands: false,
};

const CYCLE_A = {
    customerAccountId: ACC_A,
    previousDueDate: '2026-08-28T00:00:00',
    nextDueDate: '2026-09-28T00:00:00',
    billingDayOfMonth: 28,
};

/* ---- the row is the unit of work ---------------------------------------- */

await check('two rows on one ACC stay two separate items', () => {
    const rows = REVIEW.rows(TWO_ON_ONE_ACC);

    assert.equal(rows.length, 2, 'rows were collapsed by account');
    assert.equal(rows[0].id, 'ENTRY-ONE');
    assert.equal(rows[1].id, 'ENTRY-TWO');
    assert.equal(rows[0].acc, rows[1].acc, 'the fixture is not testing what it claims');
});

await check('a row with no entry id is dropped rather than rendered unactionable', () => {
    const rows = REVIEW.rows({ entries: [{ acc: ACC_A }, { entry_id: 'OK', acc: ACC_A }] });

    assert.equal(rows.length, 1);
    assert.equal(rows[0].id, 'OK');
});

/* ---- the recheck reads the SELECTED account ----------------------------- */

await check('a row is recheckable only when its own account is selected', () => {
    const row = REVIEW.rows(TWO_ON_ONE_ACC)[0];

    assert.equal(REVIEW.recheckability(row, ACC_A), 'ready');
    assert.equal(REVIEW.recheckability(row, ACC_B), 'other_account');
    assert.equal(REVIEW.recheckability(row, null), 'no_selection');
});

/*
 * The queue carries four independent reasons and three of them have nothing to
 * do with the cycle. Reading today's provider cycle for a row whose cycle is
 * already answered and writing it would replace a period that was true when the
 * payment was made with one that is true now.
 */
await check('a row with no cycle problem is never recheckable, even on its own account', () => {
    const row = REVIEW.rows({ entries: [CYCLE_FINE_BUT_IN_REVIEW], meta: {} })[0];

    assert.equal(REVIEW.recheckability(row, ACC_A), 'no_cycle_problem');
});

await check('the cycle reason decides before the account does', () => {
    const row = REVIEW.rows({ entries: [CYCLE_FINE_BUT_IN_REVIEW], meta: {} })[0];

    // Not 'other_account': opening the account would not make this row
    // actionable, so advice to open it would lead nowhere.
    assert.equal(REVIEW.recheckability(row, ACC_B), 'no_cycle_problem');
    assert.equal(REVIEW.recheckability(row, null), 'no_cycle_problem');
});

await check('a row carrying the cycle reason among others is still recheckable', () => {
    const row = REVIEW.rows({ entries: [TWO_REASONS], meta: {} })[0];

    assert.equal(REVIEW.recheckability(row, ACC_A), 'ready');
});

await check('one ACC, two rows, only the unresolved one is actionable', () => {
    const rows = REVIEW.rows({
        entries: [TWO_ON_ONE_ACC.entries[0], CYCLE_FINE_BUT_IN_REVIEW],
        meta: {},
    });

    assert.equal(REVIEW.recheckability(rows[0], ACC_A), 'ready');
    assert.equal(REVIEW.recheckability(rows[1], ACC_A), 'no_cycle_problem');
});

await check('every reason carries its own sentence, and none is hidden', () => {
    const row = REVIEW.rows({ entries: [TWO_REASONS], meta: {} })[0];

    assert.equal(row.reasons.length, 2);
    assert.equal(row.reasonTexts.length, 2, 'a reason was rendered without its sentence');
    assert.ok(row.reasonTexts[0].includes('لا يوجد حساب'));
    assert.ok(row.reasonTexts[1].includes('دورة فوترة'));
});

await check('a row whose only reason is not the cycle still explains itself', () => {
    const row = REVIEW.rows({ entries: [CYCLE_FINE_BUT_IN_REVIEW], meta: {} })[0];

    // The old payload gave this row NOTHING: `billing_period_reason_text` is
    // null unless the cycle is unresolved.
    assert.equal(row.reasonTexts.length, 1);
    assert.ok(row.reasonTexts[0].includes('الفاتورة'));
});

await check('a non-string sentence is dropped rather than rendered', () => {
    const row = REVIEW.rows({
        entries: [{ entry_id: 'X', acc: ACC_A, review_reason_texts: ['ok', 42, null, ''] }],
        meta: {},
    })[0];

    assert.deepEqual(row.reasonTexts, ['ok']);
});

await check('the account comparison is exact', () => {
    const row = REVIEW.rows(TWO_ON_ONE_ACC)[0];

    assert.equal(REVIEW.recheckability(row, ACC_A.toLowerCase()), 'other_account');
    assert.equal(REVIEW.recheckability(row, ACC_A + ' '), 'other_account');
});

/* ---- what a proposal permits -------------------------------------------- */

await check('a resolved, differing proposal on a machine-sourced row may be applied', () => {
    assert.equal(REVIEW.applyability(PROPOSAL_RESOLVED), 'apply');
});

await check('an unresolved proposal offers nothing to apply', () => {
    assert.equal(REVIEW.applyability(PROPOSAL_UNRESOLVED), 'unresolved');
});

await check('a manual correction is shown and never offered for apply', () => {
    // Even though it RESOLVED and DIFFERS, which is the whole trap: the server
    // would refuse it, and a button that invites a refusal teaches the operator
    // that the panel is broken.
    assert.equal(PROPOSAL_MANUAL.differs, true);
    assert.equal(REVIEW.applyability(PROPOSAL_MANUAL), 'manual_stands');
});

await check('a proposal that changes nothing is not offered as a fix', () => {
    assert.equal(REVIEW.applyability(PROPOSAL_SAME), 'no_change');
});

/* ---- the expected snapshot ---------------------------------------------- */

await check('the apply snapshot is COMPLETE, with null carried as a value', () => {
    const expected = REVIEW.expectedFrom(PROPOSAL_RESOLVED);

    assert.deepEqual(Object.keys(expected).sort(), [
        'billing_due_date', 'billing_period_month', 'billing_period_state',
    ]);
    // The server refuses an incomplete snapshot because "missing" must never be
    // able to mean "matches"; a null month is the ORDINARY case here.
    assert.equal(expected.billing_period_month, null);
    assert.ok(Object.prototype.hasOwnProperty.call(expected, 'billing_period_month'));
});

await check('a proposal with a truncated current still yields all three keys', () => {
    const expected = REVIEW.expectedFrom({ current: { billing_period_state: 'unresolved' } });

    assert.equal(Object.keys(expected).length, 3);
    assert.equal(expected.billing_due_date, null);
});

/* ---- paging comes from the server --------------------------------------- */

await check('paging is read from the server meta, never inferred from the rows', () => {
    const paging = REVIEW.paging(TWO_ON_ONE_ACC);

    // Two rows on screen, twenty-five in the workspace. Inferring from length
    // is what would hide pages two onward.
    assert.equal(paging.page, 1);
    assert.equal(paging.last, 2);
    assert.equal(paging.total, 25);
    assert.equal(paging.hasNext, true);
    assert.equal(paging.hasPrev, false);
});

await check('the last page offers no next', () => {
    const paging = REVIEW.paging({ entries: [], meta: { current_page: 2, last_page: 2, total: 25 } });

    assert.equal(paging.hasNext, false);
    assert.equal(paging.hasPrev, true);
});

/* ---- the shipped async actions, executed --------------------------------- */

const panel = readFileSync('extensions/levant-supplier-billing/content.js', 'utf8');

const lift = (startMarker) => {
    const start = panel.indexOf(startMarker);
    assert.notEqual(start, -1, `${startMarker} was renamed or removed`);
    const end = panel.indexOf('\n  };\n', start) + '\n  };\n'.length;

    return panel.slice(start, end);
};

const recheckSource = lift('const recheckRow = async (row) => {');
const applySource = lift('const applyProposal = async (row) => {');

/**
 * Rebuild the two actions with only the collaborators they are allowed to have.
 *
 * Anything else they reach for is a ReferenceError here, which is the point:
 * the last provider read added to this file referenced a local of a different
 * function and shipped broken in every release because nothing executed it.
 */
const buildActions = (deps) => {
    /*
     * `selectionGeneration` is a mutable `let` in the panel's closure, and a
     * plain argument would be a copy — the switch the race test performs would
     * then be invisible to the guard, and the test would pass while proving
     * nothing. It is rewritten to a shared box so the harness can move it the
     * way an account switch does.
     */
    const src = `${recheckSource}\n${applySource}\nreturn { recheckRow, applyProposal };`
        .replace(/selectionGeneration\b/g, 'generationBox.value');

    return new Function(
        'REVIEW', 'state', 'S', 'render', 'levent', 'readCurrentCycle', 'generationBox', 'refreshReview',
        src,
    )(
        REVIEW,
        deps.state,
        deps.S,
        deps.render,
        deps.levent,
        deps.readCurrentCycle,
        deps.generation,
        deps.refreshReview,
    );
};

const freshState = (acc) => ({
    acc,
    proposals: {},
    review: { entries: [], meta: { current_page: 1, last_page: 1, total: 0 } },
    reviewBusy: false,
    reviewError: '',
});

const STRINGS = {
    notPaired: 'not paired',
    reviewFailed: 'failed',
    reviewReadFailed: 'read failed',
    reviewApplyFailed: 'apply failed',
    reviewApplyUnknown: 'outcome unknown',
};

/** A row as the module hands it to the panel: unresolved, so actionable. */
const actionable = (id = 'ENTRY-ONE', acc = ACC_A) => ({
    id, acc, reasons: ['billing_cycle_unresolved'], reasonTexts: [],
});

await check('a recheck sends the evidence it read, for the row it was asked about', async () => {
    const state = freshState(ACC_A);
    const calls = [];
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async (path, body) => {
            calls.push({ path, body });
            return { status: 200, json: { proposal: PROPOSAL_RESOLVED } };
        },
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    assert.equal(calls.length, 1);
    assert.ok(calls[0].path.includes('ENTRY-ONE'), 'the proposal was not asked for this row');
    assert.ok(calls[0].path.endsWith('/cycle-proposal'));
    assert.deepEqual(calls[0].body.provider_current_cycle, CYCLE_A);
    assert.equal(state.proposals['ENTRY-ONE'].proposal, PROPOSAL_RESOLVED);
    assert.deepEqual(state.proposals['ENTRY-ONE'].evidence, CYCLE_A);
});

await check('a recheck is refused outright for a row that is not the open account', async () => {
    const state = freshState(ACC_B);
    let called = false;
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => { called = true; return CYCLE_A; },
        levent: async () => { called = true; return { status: 200, json: {} }; },
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    // Not merely "the server would have refused it" — the read never happens,
    // so the wrong account's cycle is never even fetched.
    assert.equal(called, false, 'another account was read for this row');
    assert.equal(state.proposals['ENTRY-ONE'], undefined);
});

await check('a switch mid-read cannot land account A evidence on the panel showing B', async () => {
    const state = freshState(ACC_A);
    const generation = { value: 0 };
    let proposalCalls = 0;

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation,
        readCurrentCycle: async () => {
            // The operator switches accounts while the provider read is in
            // flight. This is the Checkpoint 2 shape exactly.
            generation.value += 1;
            state.acc = ACC_B;
            return CYCLE_A;
        },
        levent: async () => { proposalCalls += 1; return { status: 200, json: { proposal: PROPOSAL_RESOLVED } }; },
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    assert.equal(proposalCalls, 0, 'stale evidence was sent after the account changed');

    /*
     * This assertion used to read `busy === true`, and that was the bug pinned
     * as if it were the rule: the abandoned recheck returned without clearing
     * its own spinner, so the row said «جارٍ القراءة…» until a reload. An
     * abandoned operation must clean up after itself — the slot goes back to
     * having no proposal at all, exactly where it was before the press.
     */
    assert.equal(state.proposals['ENTRY-ONE'], undefined,
        'the abandoned recheck left the row spinning forever');
});

await check('a proposal arriving after a switch is not written to the panel', async () => {
    const state = freshState(ACC_A);
    const generation = { value: 0 };

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation,
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => {
            generation.value += 1;
            state.acc = ACC_B;
            return { status: 200, json: { proposal: PROPOSAL_RESOLVED } };
        },
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    assert.equal(state.proposals['ENTRY-ONE'], undefined,
        'a stale proposal overwrote the panel, or left the row spinning');
});

await check('an apply carries the complete expected snapshot and the evidence it was shown', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };
    const calls = [];
    let refreshed = 0;

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => { throw new Error('apply must not re-read the provider'); },
        levent: async (path, body) => { calls.push({ path, body }); return { status: 200, json: { entry: {} } }; },
        refreshReview: async () => { refreshed += 1; },
    });

    await actions.applyProposal(actionable());

    assert.equal(calls.length, 1);
    assert.ok(calls[0].path.endsWith('/cycle-corrections'));
    assert.deepEqual(calls[0].body.provider_current_cycle, CYCLE_A);
    assert.deepEqual(Object.keys(calls[0].body.expected).sort(), [
        'billing_due_date', 'billing_period_month', 'billing_period_state',
    ]);
    assert.equal(refreshed, 1, 'the queue was not re-read from the server after the apply');
    assert.equal(state.proposals['ENTRY-ONE'], undefined, 'the spent proposal was left on screen');
});

await check('a successful apply re-reads the queue instead of removing the row locally', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };
    // The server still considers the row in review — a cycle correction resolves
    // ONE reason, and this row is also unmatched.
    const afterApply = {
        entries: [{
            entry_id: 'ENTRY-ONE',
            acc: ACC_A,
            amount_usd: '115.00',
            review_reasons: ['account_not_matched'],
            billing_period_state: 'resolved',
        }],
        meta: { current_page: 1, last_page: 1, total: 1 },
    };

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => ({ status: 200, json: { entry: {} } }),
        refreshReview: async () => { state.review = afterApply; },
    });

    await actions.applyProposal(actionable());

    const rows = REVIEW.rows(state.review);
    assert.equal(rows.length, 1, 'the row was dropped locally despite still needing review');
    assert.deepEqual(rows[0].reasons, ['account_not_matched']);
});

await check('an apply is refused for a proposal the module would not offer', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_MANUAL, evidence: CYCLE_A,
    };
    let called = false;

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => { called = true; return { status: 200, json: {} }; },
        refreshReview: async () => {},
    });

    await actions.applyProposal(actionable());

    assert.equal(called, false, 'a manual-correction row was sent for apply anyway');
});

await check('a failed apply keeps the proposal so the operator can see what happened', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => ({ status: 409, json: { code: 'state_conflict' } }),
        refreshReview: async () => { throw new Error('a failed apply must not refresh as if it worked'); },
    });

    await actions.applyProposal(actionable());

    assert.equal(state.proposals['ENTRY-ONE'].error, STRINGS.reviewApplyFailed);
    assert.equal(state.proposals['ENTRY-ONE'].busy, false);
});

/* ---- nothing is ever left spinning --------------------------------------- */

await check('a row with no cycle problem is never read from the provider', async () => {
    const state = freshState(ACC_A);
    let touched = false;
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => { touched = true; return CYCLE_A; },
        levent: async () => { touched = true; return { status: 200, json: {} }; },
        refreshReview: async () => {},
    });

    await actions.recheckRow({
        id: 'ENTRY-INVOICE', acc: ACC_A, reasons: ['invoice_attribution_conflict'], reasonTexts: [],
    });

    // Not "the server refused it" — the provider is never even read, so today's
    // cycle can never reach a row whose period was already answered.
    assert.equal(touched, false, "a row with a resolved cycle was rechecked anyway");
    assert.equal(state.proposals['ENTRY-INVOICE'], undefined);
});

await check('a provider read that throws leaves the row usable, not spinning', async () => {
    const state = freshState(ACC_A);
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => { throw new Error('provider unreachable'); },
        levent: async () => ({ status: 200, json: { proposal: PROPOSAL_RESOLVED } }),
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    assert.equal(state.proposals['ENTRY-ONE'].busy, false, 'the row is stuck on «جارٍ القراءة…»');
    assert.equal(state.proposals['ENTRY-ONE'].error, STRINGS.reviewReadFailed);
});

await check('a proposal request that REJECTS leaves the row usable, not spinning', async () => {
    const state = freshState(ACC_A);
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        // `levent` is `fetch`, which rejects on a dropped connection rather than
        // resolving with a status. Nothing was written, so the row recovers.
        levent: async () => { throw new TypeError('Failed to fetch'); },
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    assert.equal(state.proposals['ENTRY-ONE'].busy, false, 'a network throw left the row spinning');
    assert.equal(state.proposals['ENTRY-ONE'].error, STRINGS.reviewFailed);
});

await check('an apply that REJECTS is reported as unknown, never replayed', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };
    let refreshed = 0;

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => { throw new TypeError('Failed to fetch'); },
        refreshReview: async () => { refreshed += 1; },
    });

    await actions.applyProposal(actionable());

    /*
     * The POST may have COMMITTED before the connection died. Re-offering Apply
     * would invite a second identical correction on a row that may already
     * carry the first, so the proposal is dropped and the queue is re-read.
     */
    assert.equal(state.proposals['ENTRY-ONE'], undefined, 'a possibly-committed apply was left replayable');
    assert.equal(refreshed, 1, 'the queue was not re-read after an unknown outcome');

    /*
     * And the message SURVIVES that re-read.
     *
     * It lived on `reviewError` once, which `refreshReview()` blanks as it
     * starts — so the one message the operator actually had to see was written
     * and erased in the same tick. The queue's loading state and a notice about
     * a write are different facts; sharing one slot meant the newer always won.
     */
    assert.equal(state.reviewNotice, STRINGS.reviewApplyUnknown,
        'the unknown-outcome notice was erased before anybody could read it');
});

await check('the unknown-outcome notice outlives the queue refresh it triggers', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => { throw new TypeError('Failed to fetch'); },
        // The REAL refresh blanks `reviewError` on the way in. Reproduced here
        // so the test fails if the notice ever moves back onto that field.
        refreshReview: async () => { state.reviewBusy = true; state.reviewError = ''; },
    });

    await actions.applyProposal(actionable());

    assert.equal(state.reviewNotice, STRINGS.reviewApplyUnknown);
});

await check('a new action supersedes the previous notice', async () => {
    const state = freshState(ACC_A);
    state.reviewNotice = STRINGS.reviewApplyUnknown;

    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => ({ status: 200, json: { proposal: PROPOSAL_RESOLVED } }),
        refreshReview: async () => {},
    });

    await actions.recheckRow(actionable());

    assert.equal(state.reviewNotice, '', 'a stale notice outlived the action that replaced it');
});

/* ---- a proposal answers a question the row may stop asking ---------------- */

/**
 * The exact transition the review named.
 *
 * A held proposal lives in its own slot and survives a queue refresh, so a row
 * whose cycle was resolved in between — by another operator, or by this
 * operator's own earlier apply — could still sit under a stale Apply built from
 * an answer that is no longer about a question.
 */
await check('a held proposal stops being actionable once the row loses its cycle problem', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };

    // The SAME entry_id comes back carrying only the invoice conflict.
    const refreshedRow = {
        entry_id: 'ENTRY-ONE',
        acc: ACC_A,
        amount_usd: '115.00',
        billing_period_state: 'resolved',
        review_reasons: ['invoice_attribution_conflict'],
        review_reason_texts: ['الفاتورة المرتبطة بهذه الدفعة تخص حسابًا آخر — المطابقة متناقضة وتحتاج مراجعة.'],
    };
    const fresh = REVIEW.rows({ entries: [refreshedRow], meta: {} })[0];

    assert.equal(fresh.id, 'ENTRY-ONE', 'the fixture is not testing the same row');
    assert.equal(REVIEW.hasCycleProblem(fresh), false);

    // The panel would not render the proposal for it...
    assert.equal(REVIEW.recheckability(fresh, ACC_A), 'no_cycle_problem');

    // ...and asking anyway reaches LEVANT zero times.
    let calls = 0;
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => { calls += 1; return { status: 200, json: { entry: {} } }; },
        refreshReview: async () => {},
    });

    await actions.applyProposal(fresh);

    assert.equal(calls, 0, 'a stale proposal was applied to a row that no longer has a cycle problem');
    assert.ok(state.proposals['ENTRY-ONE'], 'the held proposal was silently discarded instead of refused');
});

await check('the same held proposal is still actionable while the row keeps the cycle reason', async () => {
    const state = freshState(ACC_A);
    state.proposals['ENTRY-ONE'] = {
        busy: false, error: '', proposal: PROPOSAL_RESOLVED, evidence: CYCLE_A,
    };

    // The control: without it, a refusal that always fires would look identical.
    let calls = 0;
    const actions = buildActions({
        state,
        S: STRINGS,
        render: () => {},
        generation: { value: 0 },
        readCurrentCycle: async () => CYCLE_A,
        levent: async () => { calls += 1; return { status: 200, json: { entry: {} } }; },
        refreshReview: async () => {},
    });

    await actions.applyProposal(actionable());

    assert.equal(calls, 1, 'a legitimate apply was refused');
});

await check('a queue read that REJECTS clears its own spinner', async () => {
    const source = lift('const refreshReview = async (page = 1) => {');
    const state = freshState(ACC_A);
    state.review = null;

    const refresh = new Function(
        'REVIEW', 'state', 'S', 'render', 'levent', 'generationBox',
        `${source}\nreturn refreshReview;`.replace(/reviewGeneration\b/g, 'generationBox.value'),
    )(REVIEW, state, STRINGS, () => {}, async () => { throw new TypeError('Failed to fetch'); }, { value: 0 });

    await refresh(1);

    assert.equal(state.reviewBusy, false, 'the queue is stuck on «جارٍ التحميل…»');
    assert.equal(state.reviewError, STRINGS.reviewFailed);
});

/* ---- source contract ----------------------------------------------------- */

await check('the shipped panel calls the real review routes', () => {
    assert.ok(panel.includes("'/api/starlink/provider-billing/review'"), 'the queue route is gone');
    assert.ok(panel.includes("'/cycle-proposal'"), 'the proposal route is gone');
    assert.ok(panel.includes("'/cycle-corrections'"), 'the correction route is gone');
});

/*
 * Scoped to the review code itself, not to "everything after it".
 *
 * The panel legitimately holds two timers that predate this work — a retry
 * sleep and the 2s re-mount watchdog — so a file-wide assertion would either
 * fail on arrival or have to be written loosely enough to miss a real poll.
 * The rule is about THIS feature: no background recheck, no polling queue.
 */
await check('the review queue never polls or rechecks on a timer', () => {
    const reviewSource = [
        lift('const refreshReview = async (page = 1) => {'),
        recheckSource,
        applySource,
    ].join('\n');

    assert.ok(!/setInterval|setTimeout/.test(reviewSource),
        'the review queue grew a timer — polling and background recheck are out of scope');
    assert.ok(reviewSource.includes('await levent'), 'the guard is scanning the wrong text');
});

await check('the panel never bulk-applies across an account', () => {
    assert.ok(!/applyAll|recheckAll|forEach\(\s*\(?row\)?\s*=>\s*applyProposal/.test(panel),
        'a bulk apply appeared');
});

await check('the recheck is gated by the module rather than by an inline comparison', () => {
    assert.ok(panel.includes("REVIEW.recheckability(row, state.acc) !== 'ready'"),
        'the selected-account gate was inlined or removed');
});

await check('the apply builds its snapshot through the module', () => {
    assert.ok(panel.includes('REVIEW.expectedFrom(held.proposal)'),
        'the apply stopped using the complete-snapshot builder');
});

/*
 * Pinned to the RENDER site specifically.
 *
 * The first version of this assertion looked for `REVIEW.hasCycleProblem(row)`
 * anywhere in the file — and the apply path contains that same call, so
 * deleting the render gate left it green. An assertion satisfied by the wrong
 * occurrence is not an assertion about the thing it names.
 */
await check('the panel gates the held proposal on the row it is rendering', () => {
    assert.ok(panel.includes('if (held && held.proposal && REVIEW.hasCycleProblem(row)) {'),
        'a held proposal can be rendered for a row that no longer has a cycle problem');
});

await check('the panel renders the server sentences and defines none of its own', () => {
    assert.ok(panel.includes('row.reasonTexts.forEach'),
        'the panel stopped rendering every reason');

    // A second mapping of reason code to wording, shipped to a supplier's
    // machine, would be free to drift from the website's wording for one row.
    assert.ok(!panel.includes("'account_not_matched'") && !panel.includes("'invoice_attribution_conflict'"),
        'the panel grew its own reason vocabulary');
});

/* ---- packaging ----------------------------------------------------------- */

await check('the module ships, before the panel that reads it', () => {
    const manifest = JSON.parse(readFileSync('extensions/levant-supplier-billing/manifest.json', 'utf8'));
    const js = manifest.content_scripts[0].js;

    assert.ok(js.includes('review-queue.js'), 'the module is not in the manifest');
    assert.ok(js.indexOf('review-queue.js') < js.indexOf('content.js'),
        'the panel would load before the module it reads');

    const packaging = readFileSync('config/extensions_packaging.php', 'utf8');
    assert.ok(packaging.includes("'review-queue.js'"),
        'the module is not in the build allow-list and would be excluded from the ZIP');
});

/* ---- report -------------------------------------------------------------- */

if (failures.length > 0) {
    console.error(`${failures.length} failure(s):\n` + failures.map((f) => `  - ${f}`).join('\n'));
    process.exit(1);
}

console.log('supplier review queue: all checks passed');
