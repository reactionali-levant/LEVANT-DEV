/*
 * «سجل عمليات Starlink» reads correctly to a person.
 *
 * A change made OUTSIDE LEVANT (found by a sync) used to render as an empty
 * performer beside the observer's name — which read as though the observer
 * had done it. The view must say the performer is unknown and name the
 * observer only as who DETECTED it. Values are «from» and «to», never an
 * arrow, and a value the reader may not see stays hidden on both sides.
 *
 * The second half reads the shipped page source, because the defect being
 * prevented — an arrow between the values, the observer shown as the
 * performer — is an absence that exercising the helper cannot show.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { strict as assert } from 'node:assert';

import { describeOperationRow } from '../../resources/js/api/starlinkOperationsView.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

const employee = { id: 7, name: 'موظف LEVANT' };
const syncer = { id: 9, name: 'موظف المزامنة' };

const extensionPause = {
    external_change: false, performed_by: employee, observed_by: null,
    previous_value: 'فعال', new_value: 'إيقاف مؤقت من 2026-10-26', values_hidden: false,
};
const externalState = {
    external_change: true, performed_by: null, observed_by: syncer,
    previous_value: 'إيقاف مؤقت', new_value: 'فعال', values_hidden: false,
};
const stopReading = {
    external_change: false, provider_reading: true, performed_by: null, observed_by: syncer,
    previous_value: null, new_value: 'إيقاف مؤقت', values_hidden: false,
};
const externalPlanHidden = {
    external_change: true, performed_by: null, observed_by: syncer,
    previous_value: null, new_value: null, values_hidden: true,
};

check('an external change has an UNKNOWN performer and names the observer as who detected it', () => {
    const view = describeOperationRow(externalState);
    assert.equal(view.external, true);
    assert.deepEqual(view.performer, { kind: 'unknown_external' });
    assert.deepEqual(view.detectedBy, syncer);
});

check('the observer is never presented as the performer, even if a performer were somehow set', () => {
    const view = describeOperationRow({ ...externalState, performed_by: syncer });
    assert.deepEqual(view.performer, { kind: 'unknown_external' });
});

check('an operation the Extension performed shows its real performer, and nobody as a detector', () => {
    const view = describeOperationRow(extensionPause);
    assert.equal(view.external, false);
    assert.deepEqual(view.performer, { kind: 'person', person: employee });
    assert.equal(view.detectedBy, null);
});

check('a reading of Starlink\'s state is nobody\'s operation and never an outside change', () => {
    const view = describeOperationRow(stopReading);
    assert.equal(view.external, false, 'a reading is shown as a change made outside LEVANT');
    assert.equal(view.reading, true);
    assert.deepEqual(view.performer, { kind: 'provider_reading' });
    assert.deepEqual(view.detectedBy, syncer, 'who read it is not named');
    assert.deepEqual(view.change, { kind: 'values', from: null, to: 'إيقاف مؤقت' });
});

check('a row the server marks external stays external even if a reading flag were set', () => {
    const view = describeOperationRow({ ...externalState, provider_reading: true });
    assert.equal(view.external, true);
    assert.equal(view.reading, false);
    assert.deepEqual(view.performer, { kind: 'unknown_external' });
});

check('values are an explicit from and to', () => {
    assert.deepEqual(describeOperationRow(externalState).change, { kind: 'values', from: 'إيقاف مؤقت', to: 'فعال' });
    assert.deepEqual(describeOperationRow({ ...externalState, previous_value: null }).change, { kind: 'values', from: null, to: 'فعال' });
});

check('a hidden financial value stays hidden on both sides', () => {
    assert.deepEqual(describeOperationRow(externalPlanHidden).change, { kind: 'hidden' });
    assert.deepEqual(describeOperationRow({ ...externalPlanHidden, previous_value: '65', new_value: '130' }).change, { kind: 'hidden' });
});

check('a row with no values says so', () => {
    assert.deepEqual(describeOperationRow({ ...extensionPause, previous_value: null, new_value: null }).change, { kind: 'none' });
});

/* ---- the shipped page ----------------------------------------------------- */

const page = readFileSync(resolve(process.cwd(), 'resources/js/pages/AdminStarlinkOperationsPage.tsx'), 'utf8');
const strings = readFileSync(resolve(process.cwd(), 'resources/js/i18n/ar.ts'), 'utf8');

check('the page renders through the view, not raw performer and observer fields', () => {
    assert.ok(page.includes('describeOperationRow(row)'));
    assert.ok(!page.includes('row.performed_by?.name'), 'the page reads the performer directly again');
    assert.ok(!page.includes('row.observed_by?.name'), 'the page reads the observer directly again');
});

check('no value is joined by an arrow', () => {
    assert.ok(!page.includes(' ← '), 'an arrow between values is back on the page');
    const solValues = strings.split('\n').filter((line) => line.trim().startsWith('sol_'));
    assert.ok(!solValues.some((line) => line.includes('←')), 'a log label still carries an arrow');
});

check('the log says LEVANT, and explains an external change in plain words', () => {
    const sol = strings.split('\n').filter((line) => line.trim().startsWith('sol_'));
    // The misspelling must not come back; built from parts so a repository-wide
    // spelling sweep cannot turn this absence check into its opposite again.
    const misspelt = 'LEV' + 'ENT';
    assert.ok(!sol.some((line) => line.includes(misspelt)), `the log still spells the product ${misspelt}`);
    assert.ok(strings.includes("sol_performer_unknown_external: 'غير معروف — التغيير تم خارج LEVANT'"));
    assert.ok(strings.includes('لم يسجل LEVANT من نفّذ هذا التغيير. اكتشفته المزامنة عند مقارنة بيانات Starlink ببيانات LEVANT.'));
    assert.ok(strings.includes("sol_col_detected_by:         'اكتشفه'"));
});

check('a stop reading has its own label and explanation, and neither says «خارج LEVANT»', () => {
    const label = strings.split('\n').find((line) => line.trim().startsWith('sol_op_service_stop_observed:'));
    const explain = strings.split('\n').find((line) => line.trim().startsWith('sol_reading_explanation:'));
    const performer = strings.split('\n').find((line) => line.trim().startsWith('sol_performer_provider_reading:'));
    for (const line of [label, explain, performer]) {
        assert.ok(line, 'a reading string is missing');
        assert.ok(!line.includes('خارج LEVANT'), `a reading reads as an outside change: ${line}`);
    }
    assert.ok(page.includes('service_stop_observed: ar.sol_op_service_stop_observed'));
    assert.ok(page.includes('{view.reading && <p className="alert sol-drawer__explain">{ar.sol_reading_explanation}</p>}'));
});

check('a billing-hold reading has its own label, and it is not a pause nor an outside change', () => {
    const label = strings.split('\n').find((line) => line.trim().startsWith('sol_op_service_billing_suspension_observed:'));
    assert.ok(label, 'the billing-hold reading has no label');
    assert.ok(label.includes('الفوترة'), 'the label does not say it is the billing hold');
    assert.ok(!label.includes('خارج LEVANT') && !label.includes('إيقاف مؤقت'), `the reading reads as a pause or an outside change: ${label}`);
    assert.ok(page.includes('service_billing_suspension_observed: ar.sol_op_service_billing_suspension_observed'));
});

check('an unconfirmed-suspension reading has its own label: not billing, not a pause, not an outside change', () => {
    const label = strings.split('\n').find((line) => line.trim().startsWith('sol_op_service_suspension_unconfirmed_observed:'));
    assert.ok(label, 'the unconfirmed-suspension reading has no label');
    assert.ok(label.includes('غير مؤكد'), 'the label does not say the reason is unconfirmed');
    assert.ok(!label.includes('الفوترة'), `the label claims a billing hold: ${label}`);
    assert.ok(!label.includes('خارج LEVANT') && !label.includes('إيقاف مؤقت'), `the reading reads as a pause or an outside change: ${label}`);
    assert.ok(page.includes('service_suspension_unconfirmed_observed: ar.sol_op_service_suspension_unconfirmed_observed'));
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}
console.log('starlinkOperationsView: ok');
