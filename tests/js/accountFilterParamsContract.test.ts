/**
 * The account filters as the API reads them.
 *
 * Laravel's `boolean` rule accepts 1 / 0 and refuses the strings `true` /
 * `false` — which is what axios and URLSearchParams write for a boolean, so the
 * table's toggles answered 422 until the page sent 1 / 0 (found 2026-11-14).
 */

import { filterParams } from '../../resources/js/api/accountFilterParams.js';

let passed = 0;
const failures: string[] = [];

function test(name: string, body: () => void): void {
    try {
        body();
        passed++;
    } catch (error) {
        failures.push(`${name}: ${error instanceof Error ? error.message : String(error)}`);
    }
}

function same(actual: unknown, expected: unknown): void {
    const a = JSON.stringify(actual);
    const e = JSON.stringify(expected);
    if (a !== e) throw new Error(`expected ${e}, got ${a}`);
}

test('a toggle is sent as 1 or 0, never as true or false', () => {
    same(filterParams({ has_notes: true, is_active: false, has_unresolved_hierarchy: true }), { has_notes: 1, is_active: 0, has_unresolved_hierarchy: 1 });
});

test('the URL the export link builds carries 1 / 0 too', () => {
    const query = new URLSearchParams(Object.entries(filterParams({ is_active: false })).map(([k, v]) => [k, String(v)])).toString();
    same(query, 'is_active=0');
});

test('an empty value is no filter', () => {
    same(filterParams({ search: '', ownership_type: undefined, payment_date: '20' }), { payment_date: '20' });
});

test('text and numbers pass through unchanged', () => {
    same(filterParams({ ownership_type: 'ملك الجهة', entity_id: 7, payment_due_date: '2026-11-20' }), { ownership_type: 'ملك الجهة', entity_id: 7, payment_due_date: '2026-11-20' });
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}
console.log(`accountFilterParamsContract: ${passed} passed`);
