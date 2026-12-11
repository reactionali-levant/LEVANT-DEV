/**
 * The four lines that get pasted into the provider's page.
 *
 * Byte-exact, because they leave this application and are typed into somebody
 * else's form. A stray space or a reordered line is not a cosmetic difference
 * there — it is a record created against the wrong thing, found weeks later.
 *
 * Same harness as the other contract tests: the TypeScript compiler and Node,
 * no framework. A failing assertion throws and the process exits non-zero.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { copyTextFor, operationLabel, planChangeLine, planChangeSourceLine, supersededLine, type ActivationDataEntryTask } from '../../resources/js/api/activationDataEntryContract.js';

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

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) {
        throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
    }
}

function taskFor(number: string): ActivationDataEntryTask {
    return {
        id: 1,
        status: 'pending',
        // The queue holds four kinds of work now; the copy text is the same
        // four lines for all of them, which is what this file is about.
        operation: 'new_activation',
        reference: 'REQA1234',
        account: {
            id: 10,
            number,
            device_type: number.startsWith('M') ? 'mini' : 'standard',
            classification: 'شركة الشام',
            entity: 'المدير محمد',
            distribution_place: 'مدرسة الزهور',
            activated_at: '2026-08-04T00:00:00+00:00',
            service_status: 'فعال',
        },
        completed_at: null,
        completed_by: null,
        superseded: null,
    };
}

test('a standard account copies as the four required lines', () => {
    assertEqual(
        copyTextFor(taskFor('1300')),
        'التصنيف: شركة الشام\nالجهة: المدير محمد\nالجهة الفرعية: مدرسة الزهور\n1300',
        'exact copy text',
    );
});

test('a mini account copies with its M number', () => {
    // The fourth line is the canonical operational number, which for a mini
    // carries the `M`. Stripping it here would name a different account.
    assertEqual(
        copyTextFor(taskFor('M1514')),
        'التصنيف: شركة الشام\nالجهة: المدير محمد\nالجهة الفرعية: مدرسة الزهور\nM1514',
        'exact copy text',
    );
});

test('there are exactly four lines and no trailing newline', () => {
    // A trailing newline is invisible here and becomes an empty field in
    // whatever it is pasted into.
    const text = copyTextFor(taskFor('1300'));

    assertEqual(text.split('\n').length, 4, 'line count');
    assertEqual(text.endsWith('\n'), false, 'no trailing newline');
});

test('the labels are the exact required ones', () => {
    const [first, second, third] = copyTextFor(taskFor('1300')).split('\n');

    assertEqual(first.startsWith('التصنيف: '), true, 'first label');
    assertEqual(second.startsWith('الجهة: '), true, 'second label');
    assertEqual(third.startsWith('الجهة الفرعية: '), true, 'third label');
});

// ---- «مكتمل» is confirmed before it is sent -------------------------------
//
// There is no component-test harness here and this change does not justify
// introducing one, so the guard is asserted where it is actually written: in the
// page's source and in the string it shows. Crude, and it fails for the right
// reason — deleting the confirmation, or sending the request before it, breaks
// these.
//
// What makes it worth having: the action cannot be undone. No reopen exists, and
// a provider block arriving after a hand-close writes nothing (pinned in
// ActivationDataEntryTest). A one-click version of that is a data loss somebody
// discovers weeks later.

const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/ActivationDataEntryPage.tsx'), 'utf8');

test('the completion request is sent only after a confirmation', () => {
    const confirmAt = page.indexOf('window.confirm(ar.data_entry_complete_confirm)');
    const requestAt = page.indexOf('completeActivationDataEntry(taskId)');

    assertEqual(confirmAt > -1, true, 'the confirmation is gone');
    assertEqual(requestAt > -1, true, 'the completion request is gone');
    assertEqual(confirmAt < requestAt, true, 'the request is sent before the user confirms');
});

test('declining the confirmation returns without sending anything', () => {
    // The negation matters: `if (window.confirm(...))` around the call would
    // also pass the ordering test above while `if (window.confirm(...)) {}`
    // with an inverted body would not exist. This pins the early return.
    const guard = /if \(!window\.confirm\(ar\.data_entry_complete_confirm\)\) \{\s*return;\s*\}/;

    assertEqual(guard.test(page), true, 'cancel no longer returns before the request');
});

test('the confirmation names the consequence, not just the action', () => {
    const arabic = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');
    const line = arabic.split('\n').find((row) => row.includes('data_entry_complete_confirm:')) ?? '';

    // A bare "are you sure?" tells the reader nothing they did not already
    // know. These three are the parts that make the cost visible.
    assertEqual(line.includes('مكتمل'), true, 'the confirmation does not say what it does');
    assertEqual(line.includes('قيد الانتظار'), true, 'the confirmation does not say the row leaves the queue');
    assertEqual(line.includes('لن يتم تطبيقها'), true, 'the confirmation does not say later data is ignored');
});

// ---- superseded by a newer Starlink reading ----------------------------------

test('a superseded row says why it left the queue, when, and whose sync', () => {
    const task: ActivationDataEntryTask = {
        ...taskFor('1300'),
        status: 'superseded',
        superseded: { at: '2026-10-04T12:30:00+00:00', reason: 'provider_reports_active', by: 'سامي', sync_operation_id: 'abc' },
    };
    assertEqual(supersededLine(task), 'تم تجاوزه بسبب مزامنة أحدث من Starlink — 2026-10-04 12:30 (سامي)', 'the history line');
});

test('any other row has no superseded line', () => {
    assertEqual(supersededLine({ ...taskFor('1300'), status: 'completed', superseded: null }), null, 'a completed row');
    assertEqual(supersededLine({ ...taskFor('1300'), status: 'pending', superseded: null }), null, 'a pending row');
});

// ---- «تغيير الباقة» (2026-10-22) ------------------------------------------------

test('a plan change item is named, and shows the verified move the way Arabic reads', () => {
    const task: ActivationDataEntryTask = { ...taskFor('1300'), operation: 'plan_change', plan_change: { current_package: '100gb', target_package: 'unlimited' } };
    assertEqual(operationLabel('plan_change'), 'تغيير الباقة', 'the label');
    assertEqual(planChangeLine(task), 'باقة 100 GB ← الباقة المفتوحة', 'from the old package to the new one');
    assertEqual(
        planChangeLine({ ...task, plan_change: { current_package: 'unlimited', target_package: '100gb' } }),
        'الباقة المفتوحة ← باقة 100 GB',
        'the other move',
    );
    // The copy text is the same four lines as any other item.
    assertEqual(copyTextFor(task), copyTextFor(taskFor('1300')), 'copy text unchanged');
});

test('commercial data entry uses frozen names for any allowance', () => {
    const task: ActivationDataEntryTask = { ...taskFor('1300'), operation: 'plan_change', plan_change: {
        current_plan_id: 2, target_plan_id: 4, current_plan_name: 'باقة 200', target_plan_name: 'باقة 50', source: 'provider_verification',
    } };
    assertEqual(planChangeLine(task), 'باقة 200 ← باقة 50', 'commercial move');
});

test('no move is drawn without a plan change pair LEVANT has words for', () => {
    const base: ActivationDataEntryTask = { ...taskFor('1300'), operation: 'plan_change', plan_change: null };
    assertEqual(planChangeLine(base), null, 'no pair');
    assertEqual(planChangeLine({ ...base, plan_change: undefined }), null, 'absent');
    assertEqual(planChangeLine({ ...base, plan_change: { current_package: '100gb', target_package: 'cy-unknown' } }), null, 'unknown package');
    assertEqual(planChangeLine({ ...base, plan_change: { current_package: 'constructor', target_package: 'unlimited' } }), null, 'not a package');
    assertEqual(
        planChangeLine({ ...taskFor('1300'), operation: 'device_stop', plan_change: { current_package: '100gb', target_package: 'unlimited' } }),
        null,
        'only a plan change item draws one',
    );
});

test('manual completion and provider verification remain distinct for the same move', () => {
    const manual: ActivationDataEntryTask = {
        ...taskFor('1300'),
        operation: 'plan_change',
        plan_change: { current_package: '100gb', target_package: 'unlimited', source: 'manual_completion' },
    };
    const verified: ActivationDataEntryTask = {
        ...manual,
        plan_change: { current_package: '100gb', target_package: 'unlimited', source: 'provider_verification' },
    };

    assertEqual(planChangeLine(manual), planChangeLine(verified), 'the same recorded move');
    assertEqual(planChangeSourceLine(manual), 'المصدر: إنهاء يدوي للطلب', 'manual evidence');
    assertEqual(planChangeSourceLine(verified), 'المصدر: تحقق من Starlink', 'provider evidence');
    assertEqual(copyTextFor(manual), copyTextFor(verified), 'source does not enter the provider copy block');
});

test('missing or unrelated source information never implies provider verification', () => {
    const legacy: ActivationDataEntryTask = {
        ...taskFor('1300'),
        operation: 'plan_change',
        plan_change: { current_package: '100gb', target_package: 'unlimited' },
    };
    assertEqual(planChangeSourceLine(legacy), null, 'older response with no source');
    assertEqual(planChangeSourceLine({ ...legacy, plan_change: null }), null, 'no evidence');
    assertEqual(planChangeSourceLine({
        ...legacy, operation: 'device_stop',
        plan_change: { current_package: '100gb', target_package: 'unlimited', source: 'provider_verification' },
    }), null, 'an unrelated operation has no Plan Change source');
});

// ---- report ---------------------------------------------------------------

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`activationDataEntryContract: ${failures.length} failing, ${passed} passing`);
}

console.log(`activationDataEntryContract: ${passed} passing, 0 failing`);
