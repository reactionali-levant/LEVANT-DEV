/*
 * The supplier's manual cycle start, run as shipped.
 *
 * ## What this proves
 *
 * It loads the shipped `cycle-fallback.js` and executes its decisions, and it
 * lifts the panel's own `inFallbackMode`, `chosenFallbackDate`,
 * `recordBlockedReason` and the payload assembly out of the shipped
 * `content.js` and runs them against stubbed state. So "the controls appear",
 * "Record is blocked" and "the payload carries the date" are exercised rather
 * than grepped.
 *
 * Live sideload stays a manual pre-merge item; this does not claim to be a
 * browser test.
 *
 * ## Why the panel halves are executed
 *
 * The visibility rule and the payload rule have to agree about the same
 * account. If they drift, a control appears for a capture the server then
 * refuses with a 422, or a date reaches a payload the panel never offered. A
 * static check reads both as present and says nothing about whether they agree.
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

const moduleSource = readFileSync('extensions/levant-supplier-billing/cycle-fallback.js', 'utf8');
const win = {};
new Function('window', moduleSource)(win);
const FALLBACK = win.LSB_CYCLE_FALLBACK;

await check('the module publishes itself under the expected name', () => {
    assert.ok(FALLBACK, 'LSB_CYCLE_FALLBACK was renamed or is not published');
});

if (!FALLBACK) {
    console.error(failures.join('\n'));
    process.exit(1);
}

/* ---- recorded provider shapes ------------------------------------------- */

const ACC_A = 'ACC-DF-10000001-20002-31';
const ACC_B = 'ACC-DF-20000002-20002-31';

/** A healthy account mid-cycle: the provider has an answer. */
const HEALTHY = {
    customerAccountId: ACC_A,
    previousDueDate: '2026-08-28T00:00:00',
    nextDueDate: '2026-09-28T00:00:00',
    billingDayOfMonth: 28,
};

/** The rolling ghost: a start that keeps moving, and no boundary. */
const NO_BOUNDARY = {
    customerAccountId: ACC_A,
    previousDueDate: '2026-08-14T00:00:00',
    nextDueDate: null,
    billingDayOfMonth: 14,
};

/* ---- when the controls may appear --------------------------------------- */

await check('a published cycle offers no manual controls', () => {
    assert.equal(FALLBACK.isEligible(HEALTHY, '', ACC_A), false);
});

await check('cycle_absent is eligible', () => {
    assert.equal(FALLBACK.isEligible(null, 'cycle_absent', ACC_A), true);
});

await check('a response with no boundary is eligible', () => {
    assert.equal(FALLBACK.isEligible(NO_BOUNDARY, '', ACC_A), true);
});

await check('an empty-string boundary is eligible too', () => {
    // Some providers answer with "" rather than null; the server treats both as
    // "no boundary", so the panel must not disagree about one of them.
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, nextDueDate: '' }, '', ACC_A), true);
});

await check('a read that FAILED is never eligible', () => {
    assert.equal(FALLBACK.isEligible(null, 'cycle_read_failed:timeout', ACC_A), false);
});

await check('a script error is never eligible', () => {
    assert.equal(FALLBACK.isEligible(null, 'cycle_script_error:TypeError', ACC_A), false);
});

await check('no evidence and no note is never eligible', () => {
    // The installed 0.8.5 client sends exactly this on every capture.
    assert.equal(FALLBACK.isEligible(null, '', ACC_A), false);
});

await check('a response about another account is never eligible', () => {
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, customerAccountId: ACC_B }, '', ACC_A), false);
});

await check('an unreadable start is never eligible', () => {
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, previousDueDate: 'not-a-date' }, '', ACC_A), false);
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, previousDueDate: null }, '', ACC_A), false);
});

await check('an impossible provider start is never eligible', () => {
    // `2026-02-31` is a date the SERVER refuses to read, so offering the
    // control here would show it for a row the server then refuses.
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, previousDueDate: '2026-02-31' }, '', ACC_A), false);
});

await check('an unreadable BOUNDARY is not treated as an absent one', () => {
    // The server calls this cycle_dates_unreadable, which does not qualify.
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, nextDueDate: 'not-a-date' }, '', ACC_A), false);
});

/*
 * Absence is the three values the SERVER calls absence, and nothing else.
 *
 * `!cycle.nextDueDate` reads identically for null, undefined and '' — and also
 * swallows `0`, which the server does NOT treat as an absent boundary: it falls
 * through to the date reader and comes back cycle_dates_unreadable. The panel
 * would then offer a control for a row the server refuses. Exotic, and exactly
 * the kind of divergence that only appears once a provider changes a field.
 */
await check('a falsy NON-absent boundary is not an absence', () => {
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, nextDueDate: 0 }, '', ACC_A), false);
    assert.equal(FALLBACK.isEligible({ ...NO_BOUNDARY, nextDueDate: false }, '', ACC_A), false);
});

/* ---- composing the three controls --------------------------------------- */

await check('three real numbers compose one padded date', () => {
    assert.equal(FALLBACK.composeDate('8', '2', '2026'), '2026-02-08');
    assert.equal(FALLBACK.composeDate('28', '8', '2026'), '2026-08-28');
});

await check('an incomplete choice composes nothing', () => {
    assert.equal(FALLBACK.composeDate('', '8', '2026'), null);
    assert.equal(FALLBACK.composeDate('28', '', '2026'), null);
    assert.equal(FALLBACK.composeDate('28', '8', ''), null);
    assert.equal(FALLBACK.composeDate('', '', ''), null);
});

await check('an impossible day composes nothing', () => {
    // The whole reason the composition is not string concatenation: `new Date`
    // turns 31 February into 3 March without complaint.
    assert.equal(FALLBACK.composeDate('31', '2', '2026'), null);
    assert.equal(FALLBACK.composeDate('31', '4', '2026'), null);
    assert.equal(FALLBACK.composeDate('30', '2', '2026'), null);
});

await check('a leap day is real in a leap year and not otherwise', () => {
    assert.equal(FALLBACK.composeDate('29', '2', '2028'), '2028-02-29');
    assert.equal(FALLBACK.composeDate('29', '2', '2026'), null);
});

await check('nonsense composes nothing', () => {
    assert.equal(FALLBACK.composeDate('x', '8', '2026'), null);
    assert.equal(FALLBACK.composeDate('0', '8', '2026'), null);
    assert.equal(FALLBACK.composeDate('28', '13', '2026'), null);
});

/* ---- the shipped panel halves, executed ---------------------------------- */

const panel = readFileSync('extensions/levant-supplier-billing/content.js', 'utf8');

const lift = (startMarker, endMarker = '\n  };\n') => {
    const start = panel.indexOf(startMarker);
    assert.notEqual(start, -1, `${startMarker} was renamed or removed`);
    const end = panel.indexOf(endMarker, start) + endMarker.length;

    return panel.slice(start, end);
};

const modeSource = lift('const inFallbackMode = () =>', ';\n');
const chosenSource = lift('const chosenFallbackDate = () =>', ';\n');
const blockedSource = lift('const recordBlockedReason = () => {');

/**
 * Rebuild the panel's three fallback decisions with only the collaborators they
 * are allowed to have. Anything else they reach for is a ReferenceError here.
 */
const buildPanel = (state, S) => new Function(
    'FALLBACK', 'state', 'S',
    `${modeSource}\n${chosenSource}\n${blockedSource}\n`
    + 'return { inFallbackMode, chosenFallbackDate, recordBlockedReason };',
)(FALLBACK, state, S);

const STRINGS = {
    fallbackNeeded: 'choose all three',
    fallbackInvalid: 'that day does not exist',
    cyclePending: 'reading the cycle',
};

const stateFor = (over = {}) => ({
    acc: ACC_A,
    cycleReadPending: false,
    cycle: null,
    cycleNote: 'cycle_absent',
    fallbackDay: '',
    fallbackMonth: '',
    fallbackYear: '',
    ...over,
});

await check('the panel enters fallback mode for an absent cycle', () => {
    const p = buildPanel(stateFor(), STRINGS);
    assert.equal(p.inFallbackMode(), true);
});

await check('the panel stays out of fallback mode for a published cycle', () => {
    const p = buildPanel(stateFor({ cycle: HEALTHY, cycleNote: '' }), STRINGS);
    assert.equal(p.inFallbackMode(), false);
    assert.equal(p.recordBlockedReason(), '', 'an ordinary capture was blocked');
});

await check('the panel stays out of fallback mode for a failed read', () => {
    const p = buildPanel(stateFor({ cycleNote: 'cycle_read_failed:timeout' }), STRINGS);
    assert.equal(p.inFallbackMode(), false);
    assert.equal(p.recordBlockedReason(), '', 'a failed read blocked the Record button');
});

await check('Record is blocked until all three controls are chosen', () => {
    const state = stateFor();
    const p = buildPanel(state, STRINGS);

    assert.equal(p.recordBlockedReason(), STRINGS.fallbackNeeded);

    state.fallbackDay = '28';
    state.fallbackMonth = '8';
    assert.equal(p.recordBlockedReason(), STRINGS.fallbackNeeded, 'a partial choice was accepted');

    state.fallbackYear = '2026';
    assert.equal(p.recordBlockedReason(), '');
    assert.equal(p.chosenFallbackDate(), '2026-08-28');
});

await check('Record is blocked for a complete but impossible date, and says so', () => {
    const state = stateFor({ fallbackDay: '31', fallbackMonth: '2', fallbackYear: '2026' });
    const p = buildPanel(state, STRINGS);

    // A different sentence from the unfinished one: "you are not done" and
    // "that day does not exist" are different mistakes.
    assert.equal(p.recordBlockedReason(), STRINGS.fallbackInvalid);
    assert.equal(p.chosenFallbackDate(), null);
});

/* ---- the window while the cycle is still being read ---------------------- */

/**
 * The timing bypass.
 *
 * Between selecting an account and the cycle read returning, `state.cycle` is
 * null and `state.cycleNote` is empty — which is byte-for-byte the state of an
 * account the provider answered nothing about, and byte-for-byte what the
 * installed 0.8.5 client sends on every capture. So the panel could not tell
 * "no cycle" from "not asked yet", and a supplier who typed an amount and hit
 * Record inside that window recorded the payment with no cycle and no manual
 * date: the exact gap this feature exists to close, walked straight through on
 * speed alone.
 *
 * Not a security hole — the money is still correct and the row is still
 * reviewable — but it makes the feature optional in practice, which is worse
 * than it sounds for a supplier working down a list at speed.
 */
await check('Record is blocked while the cycle read is still in flight', () => {
    const p = buildPanel(stateFor({ cycleReadPending: true, cycleNote: '' }), STRINGS);

    assert.equal(p.recordBlockedReason(), STRINGS.cyclePending,
        'the panel let a capture through before it knew whether a cycle exists');
});

await check('the pending block applies even before fallback mode is known', () => {
    // Pending is asked FIRST, because during the read the panel does not yet
    // know whether this will be a fallback account at all.
    const p = buildPanel(stateFor({ cycleReadPending: true, cycle: HEALTHY, cycleNote: '' }), STRINGS);

    assert.equal(p.recordBlockedReason(), STRINGS.cyclePending);
});

await check('a resolved cycle_absent read requires the manual date, not the pending message', () => {
    const p = buildPanel(stateFor({ cycleReadPending: false, cycleNote: 'cycle_absent' }), STRINGS);

    assert.equal(p.recordBlockedReason(), STRINGS.fallbackNeeded);
});

await check('a FAILED read clears pending and allows the ordinary fail-closed capture', () => {
    const p = buildPanel(
        stateFor({ cycleReadPending: false, cycleNote: 'cycle_read_failed:timeout' }),
        STRINGS,
    );

    // No manual fallback for a read that failed, and no block either: the
    // capture records and the row stays unresolved, exactly as today.
    assert.equal(p.inFallbackMode(), false);
    assert.equal(p.recordBlockedReason(), '');
});

await check('a published cycle after the read allows recording immediately', () => {
    const p = buildPanel(stateFor({ cycleReadPending: false, cycle: HEALTHY, cycleNote: '' }), STRINGS);

    assert.equal(p.recordBlockedReason(), '');
});

/**
 * The button and the submit share one authority.
 *
 * A disabled button is a rendering fact, and `submit()` is reachable without
 * it — an Enter key, a re-entrant call, a render that has not run yet. If the
 * two disagree the guard is decorative.
 */
await check('submit refuses on the same guard rather than trusting the button', () => {
    const submitSource = panel.slice(
        panel.indexOf('const submit = async () => {'),
        panel.indexOf('const submit = async () => {') + 1200,
    );

    assert.ok(submitSource.includes('recordBlockedReason()'),
        'submit trusts the disabled button instead of re-checking the guard');
});

await check('no account selected is never fallback mode', () => {
    const p = buildPanel(stateFor({ acc: null }), STRINGS);
    assert.equal(p.inFallbackMode(), false);
});

/* ---- the payload --------------------------------------------------------- */

const payloadSource = panel.slice(
    panel.indexOf('provider_current_cycle_note:'),
    panel.indexOf('supplier_cycle_start:') + 200,
);

await check('the payload sends the date only in fallback mode', () => {
    assert.ok(
        payloadSource.includes('supplier_cycle_start: inFallbackMode() ? (chosenFallbackDate() || undefined) : undefined'),
        'the payload stopped gating the manual date on fallback mode',
    );
});

/**
 * The account-switch guard, executed rather than read.
 *
 * A date chosen while looking at A must be impossible to submit against B. The
 * panel clears the three controls on every selection, so this drives the real
 * reset block from the shipped file.
 */
await check('switching accounts erases the manual date so it cannot reach B', () => {
    const resetSource = panel.slice(
        panel.indexOf("state.error = '';\n    state.note = '';"),
        panel.indexOf('if (amountInput) amountInput.value', panel.indexOf("state.error = '';\n    state.note = '';")),
    );

    const state = stateFor({ fallbackDay: '28', fallbackMonth: '8', fallbackYear: '2026' });
    const amountInput = null;
    new Function('state', 'amountInput', 'render', `${resetSource}`)(state, amountInput, () => {});

    assert.equal(state.fallbackDay, '', "A's day survived the switch");
    assert.equal(state.fallbackMonth, '', "A's month survived the switch");
    assert.equal(state.fallbackYear, '', "A's year survived the switch");

    // And with the state cleared, B cannot compose a date at all.
    const p = buildPanel({ ...state, acc: ACC_B }, STRINGS);
    assert.equal(p.chosenFallbackDate(), null, "A's date composed against B");
});

/* ---- the flag's lifecycle, driven through the real selection -------------- */

/**
 * Raised before the first render, lowered on every outcome.
 *
 * Asserting that `recordBlockedReason()` honours the flag proves nothing if
 * nothing ever raises it — the guard is then dead code that reads correctly —
 * and nothing catches a flag that is never lowered, which blocks the panel
 * forever. Both are one deleted line, and both survived the first mutation run
 * of this file.
 *
 * So this lifts the shipped `onAccountSelected` and runs it with stubs, which
 * also proves the ORDER: the flag is up before anything is drawn.
 */
const selectionSource = lift('const onAccountSelected = async (acc) => {');

const runSelection = async (readCycle) => {
    const state = stateFor({ acc: null, cycleReadPending: false });
    const renders = [];
    const generationBox = { value: 0 };

    const build = new Function(
        'state', 'generationBox', 'render', 'amountInput',
        'readSelectedAccount', 'readCurrentCycle', 'readProviderUser',
        'refreshContext', 'refreshDaily',
        `${selectionSource.replace(/selectionGeneration/g, 'generationBox.value')}\n`
        + 'return onAccountSelected;',
    );

    const onAccountSelected = build(
        state,
        generationBox,
        () => { renders.push(state.cycleReadPending); },
        null,
        async () => ({}),
        readCycle,
        async () => ({ email: 'bg-9@example.test' }),
        async () => {},
        async () => {},
    );

    await onAccountSelected(ACC_A);

    return { state, renders };
};

await check('the flag is raised before the first render of a new selection', async () => {
    const { renders } = await runSelection(async () => null);

    assert.ok(renders.length > 0, 'the selection never rendered');
    assert.equal(renders[0], true,
        'a frame was drawn before the panel knew whether a cycle exists');
});

await check('an absent cycle lowers the flag and asks for the manual date', async () => {
    const { state } = await runSelection(async () => null);

    assert.equal(state.cycleReadPending, false, 'the panel is blocked forever');
    assert.equal(state.cycleNote, 'cycle_absent');

    const p = buildPanel(state, STRINGS);
    assert.equal(p.inFallbackMode(), true);
    assert.equal(p.recordBlockedReason(), STRINGS.fallbackNeeded);
});

await check('a published cycle lowers the flag and blocks nothing', async () => {
    const { state } = await runSelection(async () => HEALTHY);

    assert.equal(state.cycleReadPending, false);

    const p = buildPanel(state, STRINGS);
    assert.equal(p.inFallbackMode(), false);
    assert.equal(p.recordBlockedReason(), '');
});

await check('a read that THROWS still lowers the flag', async () => {
    const { state } = await runSelection(async () => { throw new Error('timeout'); });

    // The one that would strand the panel: an exception is exactly when a
    // naive implementation forgets to clear its own in-flight marker.
    assert.equal(state.cycleReadPending, false, 'a failed read left the panel blocked forever');
    assert.ok(state.cycleNote.startsWith('cycle_read_failed:'));

    const p = buildPanel(state, STRINGS);
    assert.equal(p.inFallbackMode(), false, 'a failed read offered the manual fallback');
    assert.equal(p.recordBlockedReason(), '', 'a failed read blocked the ordinary capture');
});

/* ---- source contract ----------------------------------------------------- */

/*
 * The Record button itself, pinned to its exact expression.
 *
 * `recordBlockedReason()` returning a sentence proves nothing if the button
 * ignores it — and the harness cannot execute the render, which is DOM code.
 * Pinned to the whole assignment rather than a substring, because the previous
 * workstream produced a source assertion satisfied by the same call appearing
 * somewhere else entirely.
 */
await check('the Record button is actually disabled by the blocked reason', () => {
    assert.ok(panel.includes('const blocked = recordBlockedReason();'),
        'the render stopped asking whether Record is blocked');
    assert.ok(panel.includes("button.disabled = state.busy || blocked !== '';"),
        'the Record button stopped honouring the blocked reason');
});

await check('the panel decides visibility through the module, not inline', () => {
    assert.ok(panel.includes('FALLBACK.isEligible(state.cycle, state.cycleNote, state.acc)'),
        'the eligibility gate was inlined or removed');
    assert.ok(panel.includes('FALLBACK.composeDate('), 'the date composition was inlined');
});

await check('the panel defines no cycle vocabulary of its own', () => {
    // A second definition of what counts as "no cycle", shipped to a supplier's
    // machine, would be free to drift from the server's.
    assert.ok(!panel.includes("=== 'cycle_absent'"), 'the panel grew its own eligibility comparison');
});

await check('nothing about the fallback polls or retries on a timer', () => {
    const fallbackSource = [modeSource, chosenSource, blockedSource].join('\n');
    assert.ok(!/setInterval|setTimeout/.test(fallbackSource), 'the fallback grew a timer');
    assert.ok(fallbackSource.includes('FALLBACK.isEligible'), 'the guard is scanning the wrong text');
});

await check('the module ships, before the panel that reads it', () => {
    const manifest = JSON.parse(readFileSync('extensions/levant-supplier-billing/manifest.json', 'utf8'));
    const js = manifest.content_scripts[0].js;

    // At least the release that introduced the fallback (0.12.0); later
    // releases (0.12.1: the LEVANT spelling) keep it.
    const [major, minor] = manifest.version.split('.').map(Number);
    assert.ok(major > 0 || minor >= 12, `the feature version was not bumped (${manifest.version})`);
    assert.ok(js.includes('cycle-fallback.js'), 'the module is not in the manifest');
    assert.ok(js.indexOf('cycle-fallback.js') < js.indexOf('content.js'),
        'the panel would load before the module it reads');

    const packaging = readFileSync('config/extensions_packaging.php', 'utf8');
    assert.ok(packaging.includes("'cycle-fallback.js'"),
        'the module is not in the build allow-list and would be excluded from the ZIP');
});

/* ---- report -------------------------------------------------------------- */

if (failures.length > 0) {
    console.error(`${failures.length} failure(s):\n` + failures.map((f) => `  - ${f}`).join('\n'));
    process.exit(1);
}

console.log('supplier cycle fallback: all checks passed');
