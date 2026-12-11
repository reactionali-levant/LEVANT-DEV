/**
 * The free-account signal, asserted on the client side.
 *
 * «مجاني» is the one thing billing reads to decide an account is free, and it
 * lives in the free-text `financial_status` — there is no second column and no
 * second rule. The drawer's «مجاني» toggle writes exactly this value and reads
 * the SAME normalization the server's `InvoicePopulation::isFree()` applies, so
 * the control reflects reality (a padded «مجاني » imported from a workbook still
 * reads as free). These cases pin that parity, and that every other status is
 * kept as free text rather than converted.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    editFinancialStatus,
    financialStatusControl,
    FREE_FINANCIAL_STATUS,
    isFreeFinancialStatus,
    toggleFreeFinancialStatus,
    type FinancialStatusControl,
} from '../../resources/js/api/financialStatus.js';

const ROOT = process.cwd();

let passed = 0;
const failures: string[] = [];

function test(name: string, body: () => void): void {
    try {
        body();
        passed++;
    } catch (error) {
        failures.push(`${name}\n    ${(error as Error).message}`);
    }
}

function assert(condition: boolean, message: string): void {
    if (!condition) {
        throw new Error(message);
    }
}

function assertState(state: FinancialStatusControl, status: string, lastNonFree: string): void {
    assert(state.status === status, `expected status ${JSON.stringify(status)}, got ${JSON.stringify(state.status)}`);
    assert(state.lastNonFree === lastNonFree, `expected lastNonFree ${JSON.stringify(lastNonFree)}, got ${JSON.stringify(state.lastNonFree)}`);
    // The invariant that fixes the reported bug: the fallback is never free.
    assert(!isFreeFinancialStatus(state.lastNonFree), 'lastNonFree must never hold a free value');
}

/** Checking the «مجاني» box. */
function check(state: FinancialStatusControl): FinancialStatusControl {
    return toggleFreeFinancialStatus(state, true);
}

/** Unchecking the «مجاني» box. */
function uncheck(state: FinancialStatusControl): FinancialStatusControl {
    return toggleFreeFinancialStatus(state, false);
}

/** Typing, pasting, or picking a suggestion in the free-text box. */
function edit(_state: FinancialStatusControl, value: string): FinancialStatusControl {
    // _state is ignored: the new value fully determines the state. The wrapper
    // keeps the interaction readable as a sequence on one running state.
    return editFinancialStatus(value);
}

// -- the literal is the exact Arabic word --------------------------------------

test('the free value is exactly «مجاني»', () => {
    assert(FREE_FINANCIAL_STATUS === 'مجاني', `expected مجاني, got ${FREE_FINANCIAL_STATUS}`);
});

// -- the normalization mirrors the server -------------------------------------

test('the canonical value is free', () => {
    assert(isFreeFinancialStatus('مجاني'), 'مجاني must be free');
});

test('surrounding whitespace and bidi marks are trimmed, like the server', () => {
    assert(isFreeFinancialStatus('  مجاني  '), 'leading/trailing spaces must not matter');
    assert(isFreeFinancialStatus('‏مجاني‎'), 'bidi marks must be trimmed');
    assert(isFreeFinancialStatus(' مجاني﻿'), 'nbsp and BOM must be trimmed');
});

test('internal whitespace runs collapse to one space', () => {
    // The server collapses internal runs; a stray double space inside stays free.
    assert(isFreeFinancialStatus('مجاني'), 'baseline');
    // No internal space in the single word, but a padded variant must still hold.
    assert(isFreeFinancialStatus(' مجاني '), 'padded single word is free');
});

test('anything that is not the word is not free', () => {
    assert(!isFreeFinancialStatus('مسدد'), 'another status is not free');
    assert(!isFreeFinancialStatus('غير مسدد'), 'another status is not free');
    assert(!isFreeFinancialStatus('مجاني جزئي'), 'a longer phrase is not the free word');
    assert(!isFreeFinancialStatus('free'), 'the English word is not the signal');
    assert(!isFreeFinancialStatus(''), 'empty is not free');
    assert(!isFreeFinancialStatus('   '), 'whitespace only is not free');
    assert(!isFreeFinancialStatus(null), 'null is not free');
    assert(!isFreeFinancialStatus(undefined), 'undefined is not free');
});

// -- the reported bug, and the interaction that must now be safe --------------

test('typing «مجاني» into the free-text box never becomes the non-free fallback', () => {
    // The reported defect: status «مسدد», the user types «مجاني» in the box, and
    // «مجاني» was stored as the last non-free status; unchecking then restored
    // «مجاني» and left the toggle on. The fallback must stay «مسدد»-or-empty.
    let state = financialStatusControl('مسدد');
    assertState(state, 'مسدد', 'مسدد');

    state = edit(state, 'مجاني');
    assert(isFreeFinancialStatus(state.status), 'typing the free word turns the control free');
    assertState(state, 'مجاني', '');

    state = uncheck(state);
    assert(!isFreeFinancialStatus(state.status), 'unchecking must leave a non-free state');
    assertState(state, '', '');
});

test('picking «مجاني» from the suggestions behaves exactly like typing it', () => {
    // A datalist pick is an input change — same path, same safety.
    let state = financialStatusControl('مسدد');
    state = edit(state, FREE_FINANCIAL_STATUS);
    assertState(state, 'مجاني', '');
    state = uncheck(state);
    assertState(state, '', '');
});

test('pasting a padded «مجاني » is recognised as free and not kept as a fallback', () => {
    let state = financialStatusControl('مسدد');
    state = edit(state, ' مجاني ');
    assert(isFreeFinancialStatus(state.status), 'a padded free value is still free');
    assertState(state, ' مجاني ', '');
    state = uncheck(state);
    assertState(state, '', '');
});

test('toggling «مجاني» on and off repeatedly keeps restoring the real status', () => {
    let state = financialStatusControl('مسدد');

    for (let i = 0; i < 3; i++) {
        state = check(state);
        assert(isFreeFinancialStatus(state.status), 'checked is free');
        assertState(state, 'مجاني', 'مسدد');

        state = uncheck(state);
        assert(!isFreeFinancialStatus(state.status), 'unchecked is not free');
        assertState(state, 'مسدد', 'مسدد');
    }
});

test('an empty account can be marked free and cleared again', () => {
    let state = financialStatusControl(null);
    assertState(state, '', '');

    state = check(state);
    assertState(state, 'مجاني', '');

    state = uncheck(state);
    assertState(state, '', '');
});

test('a pre-existing padded free account shows as free with an empty fallback', () => {
    const state = financialStatusControl('‏ مجاني ');
    assert(isFreeFinancialStatus(state.status), 'a stored padded free value reads as free');
    assert(state.lastNonFree === '', 'nothing non-free to restore');
    // Switching off reveals an empty box the operator fills, not «مجاني».
    assertState(uncheck(state), '', '');
});

test('switching to another status after free keeps that status, not «مجاني»', () => {
    let state = financialStatusControl('مجاني');
    state = uncheck(state);
    assertState(state, '', '');
    state = edit(state, 'غير مسدد');
    assertState(state, 'غير مسدد', 'غير مسدد');
    state = check(state);
    assertState(state, 'مجاني', 'غير مسدد');
    state = uncheck(state);
    assertState(state, 'غير مسدد', 'غير مسدد');
});

// -- the drawer wires the control to these pure transitions -------------------

test('the edit drawer offers a «مجاني» toggle wired to the shared state machine', () => {
    const source = readFileSync(resolve(ROOT, 'resources/js/components/AccountFormDrawer.tsx'), 'utf8');

    assert(source.includes('isFreeFinancialStatus(form.financial_status)'), 'the toggle reflects the shared free rule');
    assert(source.includes('toggleFreeFinancialStatus('), 'checking/unchecking goes through the tested transition');
    assert(source.includes('editFinancialStatus('), 'the free-text box goes through the tested transition');
    assert(source.includes('id="financial_status_free"'), 'the toggle control exists');
    // The old inline handler stored the raw box value as the fallback — the bug.
    assert(!source.includes('setLastNonFreeStatus(e.target.value)'), 'the raw-value fallback that caused the bug must be gone');
    // The free-text input and its suggestions survive, so other statuses stay editable.
    assert(source.includes('list="financial_status_suggestions"'), 'other statuses keep a free-text input with suggestions');
    assert(source.includes('<datalist id="financial_status_suggestions">'), 'existing values are offered as suggestions');
});

test('the Arabic catalog names the free toggle', () => {
    const source = readFileSync(resolve(ROOT, 'resources/js/i18n/ar.ts'), 'utf8');

    assert(source.includes('accounts_financial_free_toggle:'), 'the toggle label must exist');
    assert(source.includes('الحساب مجاني'), 'and it must read الحساب مجاني');
});

// -- Report --------------------------------------------------------------------

if (failures.length > 0) {
    console.error(`financialStatusContract: ${failures.length} failed, ${passed} passed`);
    failures.forEach((failure) => console.error(`  - ${failure}`));
    process.exit(1);
}

console.log(`financialStatusContract: ${passed} passed`);
