/**
 * The status-colour palette exists exactly once, in PHP; this file proves the
 * TypeScript mirror never drifts from it.
 *
 * The backend (`ServiceStatusCellPalette`) paints the XLSX export; the mirror
 * paints the accounts table. A colour changed on one side and not the other
 * would ship a website that disagrees with the file it exports — this test
 * reads the PHP palette literally and compares value for value.
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    SERVICE_STATUS_COLORS,
    statusCellColors,
    statusCellStyle,
} from '../../resources/js/api/serviceStatusColors.js';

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
    if (!condition) throw new Error(message);
}

function assertEqual(actual: unknown, expected: unknown, message: string): void {
    const a = JSON.stringify(actual);
    const b = JSON.stringify(expected);
    if (a !== b) throw new Error(`${message}\n    expected: ${b}\n    actual:   ${a}`);
}

test('the mirror matches the backend palette value for value', () => {
    const php = readFileSync(
        resolve(process.cwd(), 'app/Modules/Accounts/Services/ServiceStatusCellPalette.php'),
        'utf8',
    );

    const rows = [...php.matchAll(/'([^']+)' => \['([0-9A-F]{6})', (?:'([0-9A-F]{6})'|null)\]/g)];
    assert(rows.length === 5, `expected five palette rows in PHP, found ${rows.length}`);

    for (const [, status, accountRgb, statusRgb] of rows) {
        const mirror = SERVICE_STATUS_COLORS[status];
        assert(mirror !== undefined, `the mirror lost the '${status}' row`);
        assertEqual(mirror.accountCell, `#${accountRgb}`, `account-cell colour drifted for ${status}`);
        assertEqual(
            mirror.statusCell,
            statusRgb === undefined ? undefined : `#${statusRgb}`,
            `status-cell colour drifted for ${status}`,
        );
    }
});

test('unspecified statuses get no colours at all', () => {
    assertEqual(statusCellColors('جاهز للتفعيل'), {}, 'the ready pool must stay unfilled');
    assertEqual(statusCellColors('محجوز'), {}, 'a retired status gained a colour');
    assertEqual(statusCellColors('عطل كهربائي'), {}, 'legacy free text gained a colour');
    assertEqual(statusCellColors(null), {}, 'null gained a colour');
});

test('the status cell of غير مفعل بعد is deliberately unfilled', () => {
    assertEqual(statusCellStyle('غير مفعل بعد', 'statusCell'), undefined, 'no colour was specified for this cell');
    assertEqual(statusCellStyle('غير مفعل بعد', 'accountCell')?.backgroundColor, '#92D050', 'the account cell keeps its light green');
});

test('light fills get dark text, dark fills get white', () => {
    assertEqual(statusCellStyle('غير مفعل بعد', 'accountCell')?.color, '#1F2937', 'light green needs dark text');
    assertEqual(statusCellStyle('محظور', 'statusCell')?.color, '#FFFFFF', 'dark red needs white text');
});

if (failures.length > 0) {
    console.log(`\n${failures.length} failing:\n`);
    for (const failure of failures) {
        console.log(`  ✗ ${failure}\n`);
    }
    throw new Error(`serviceStatusColors: ${failures.length} failing, ${passed} passing`);
}

console.log(`serviceStatusColors: ${passed} passing, 0 failing`);
