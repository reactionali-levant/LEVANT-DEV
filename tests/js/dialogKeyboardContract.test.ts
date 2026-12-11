/**
 * The form dialog's keyboard rules, asserted rather than assumed.
 *
 * The account drawer let Tab walk out into the table behind it and gave
 * Escape no meaning. The rules that replaced that are pure functions
 * (`resources/js/lib/dialogKeyboard.ts`); the browser suite checks the
 * wiring (tests/e2e/account-form-layout.spec.ts), this checks every branch.
 */

import { escapeDecision, wrapFocus } from '../../resources/js/lib/dialogKeyboard.js';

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

function equal<T>(actual: T, expected: T, message: string): void {
    if (actual !== expected) throw new Error(`${message}: expected ${String(expected)}, got ${String(actual)}`);
}

// -- Escape --------------------------------------------------------------

test('a clean form closes', () => {
    equal(escapeDecision({ handled: false, busy: false, dirty: false }), 'close', 'clean');
});

test('unsaved edits are never thrown away by a key press', () => {
    equal(escapeDecision({ handled: false, busy: false, dirty: true }), 'warn', 'dirty');
});

test('a key an open list already used is left to it, clean or not', () => {
    equal(escapeDecision({ handled: true, busy: false, dirty: false }), 'ignore', 'handled, clean');
    equal(escapeDecision({ handled: true, busy: false, dirty: true }), 'ignore', 'handled, dirty');
});

test('nothing closes while a write is in flight — the save or the plan change', () => {
    equal(escapeDecision({ handled: false, busy: true, dirty: false }), 'ignore', 'busy, clean');
    equal(escapeDecision({ handled: false, busy: true, dirty: true }), 'ignore', 'busy, dirty');
});

// -- Tab -----------------------------------------------------------------

const controls = ['close', 'name', 'type', 'save'];

test('Tab from the last control wraps to the first', () => {
    equal(wrapFocus(controls, 'save', false), 'close', 'forward wrap');
});

test('Shift+Tab from the first control wraps to the last', () => {
    equal(wrapFocus(controls, 'close', true), 'save', 'backward wrap');
});

test('in the middle the browser keeps its own order', () => {
    equal(wrapFocus(controls, 'name', false), null, 'forward middle');
    equal(wrapFocus(controls, 'type', true), null, 'backward middle');
    // The edges only wrap in their own direction.
    equal(wrapFocus(controls, 'save', true), null, 'backward from last');
    equal(wrapFocus(controls, 'close', false), null, 'forward from first');
});

test('focus outside the dialog is brought in', () => {
    equal(wrapFocus(controls, null, false), 'close', 'nothing focused, forward');
    equal(wrapFocus(controls, 'table-row', false), 'close', 'the page behind, forward');
    equal(wrapFocus(controls, 'table-row', true), 'save', 'the page behind, backward');
});

test('a dialog with nothing to focus asks for nothing', () => {
    equal(wrapFocus([], null, false), null, 'empty');
});

test('one control keeps the focus where it is', () => {
    equal(wrapFocus(['save'], 'save', false), 'save', 'single forward');
    equal(wrapFocus(['save'], 'save', true), 'save', 'single backward');
});

// -- Report ---------------------------------------------------------------

if (failures.length > 0) {
    console.error(`dialogKeyboardContract: ${failures.length} failed, ${passed} passed`);
    failures.forEach((failure) => console.error(`  - ${failure}`));
    process.exit(1);
}

console.log(`dialogKeyboardContract: ${passed} passed`);
