/*
 * Picking payment days for the export.
 *
 * The two properties that matter are both about a FILE somebody reconciles
 * money against: an empty selection must still mean the whole month, and one
 * selection must always produce one URL. Everything else here is the toggle
 * behaving like a toggle.
 */

import { strict as assert } from 'node:assert';

import {
    EXPORT_DAYS_PARAM,
    providerBillingExportQuery,
    pruneExportDays,
    toggleExportDay,
} from '../../resources/js/api/providerBillingExportContract.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

/* ---- the toggle ---------------------------------------------------------- */

check('a day can be selected', () => {
    assert.deepEqual(toggleExportDay([], '2026-09-08'), ['2026-09-08']);
});

check('several days stay selected at once', () => {
    let days = toggleExportDay([], '2026-09-08');
    days = toggleExportDay(days, '2026-09-09');
    days = toggleExportDay(days, '2026-09-20');

    assert.deepEqual(days, ['2026-09-08', '2026-09-09', '2026-09-20']);
});

check('a selected day can be deselected', () => {
    const days = toggleExportDay(['2026-09-08', '2026-09-09'], '2026-09-08');

    assert.deepEqual(days, ['2026-09-09']);
});

check('deselecting the last day returns to the whole month', () => {
    assert.deepEqual(toggleExportDay(['2026-09-08'], '2026-09-08'), []);
});

check('the result is sorted whatever order the clicks came in', () => {
    // Two people checking the same two days must get the same file, not two
    // files they then have to compare.
    let a = toggleExportDay([], '2026-09-20');
    a = toggleExportDay(a, '2026-09-02');

    let b = toggleExportDay([], '2026-09-02');
    b = toggleExportDay(b, '2026-09-20');

    assert.deepEqual(a, b);
    assert.deepEqual(a, ['2026-09-02', '2026-09-20']);
});

check('the selection never mutates the array it was given', () => {
    const original = ['2026-09-08'];
    toggleExportDay(original, '2026-09-09');

    assert.deepEqual(original, ['2026-09-08'], 'the caller’s state was rewritten in place');
});

check('a day number is not a day', () => {
    // `8` is a different day in every month. Nothing ambiguous reaches a
    // financial filter.
    assert.deepEqual(toggleExportDay([], '8'), []);
    assert.deepEqual(toggleExportDay([], '2026-09'), []);
});

/* ---- pruning ------------------------------------------------------------- */

check('a day the result set no longer offers is dropped', () => {
    const kept = pruneExportDays(['2026-09-08', '2026-09-09'], ['2026-09-09', '2026-09-20']);

    assert.deepEqual(kept, ['2026-09-09']);
});

check('a month with no days clears the selection entirely', () => {
    assert.deepEqual(pruneExportDays(['2026-09-08'], []), []);
});

/* ---- the URL ------------------------------------------------------------- */

const base = { month: '2026-09', billing_account: 'bg.6', page: 3 };

check('no selection sends no day parameter at all', () => {
    const query = providerBillingExportQuery(base, []);

    assert.ok(!query.includes('paid_on_dates'), `absent means the whole month: ${query}`);
    assert.ok(query.includes('month=2026-09'));
});

check('the page number never reaches the export', () => {
    assert.ok(!providerBillingExportQuery(base, []).includes('page='));
});

check('every selected day is appended, and the other filters survive', () => {
    const query = providerBillingExportQuery(base, ['2026-09-09', '2026-09-08']);
    const parsed = new URLSearchParams(query);

    assert.deepEqual(parsed.getAll(EXPORT_DAYS_PARAM), ['2026-09-08', '2026-09-09']);
    assert.equal(parsed.get('month'), '2026-09');
    assert.equal(parsed.get('billing_account'), 'bg.6');
});

check('the brackets are encoded the way PHP reads back as an array', () => {
    const query = providerBillingExportQuery(base, ['2026-09-08']);

    assert.ok(query.includes('paid_on_dates%5B%5D=2026-09-08'), query);
});

check('one selection is always one URL', () => {
    const a = providerBillingExportQuery(base, ['2026-09-20', '2026-09-02', '2026-09-20']);
    const b = providerBillingExportQuery(base, ['2026-09-02', '2026-09-20']);

    assert.equal(a, b);
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingExportDaysContract: ok');
