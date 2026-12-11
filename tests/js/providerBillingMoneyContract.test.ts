/*
 * The SPA does not compute money.
 *
 * The provider billing workspace renders exact decimal strings the server
 * computed in integer cents. A page that parsed one into a JavaScript number to
 * add, multiply or reformat it would reintroduce binary floating point into a
 * ledger — `115.00 * 100` is not always `11500` — and a reconciliation total
 * that disagrees with the ledger by a fraction of a cent sends somebody looking
 * for a discrepancy that does not exist.
 *
 * This reads the shipped source rather than exercising the component: what is
 * being asserted is the ABSENCE of a whole class of operation, and absence is
 * exactly what a rendering test cannot show.
 */

import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';

const files = [
    'resources/js/pages/ProviderBillingPage.tsx',
    'resources/js/api/providerBilling.ts',
];

/**
 * Comments are stripped first.
 *
 * Both files explain in prose why they do not do arithmetic, and a scan that
 * read those sentences as violations would make the honest comment the thing
 * that fails the build.
 */
function withoutComments(source: string): string {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

const MONEY = 'amount|subtotal|total|grand|usd|price|cents';

const patterns: Array<[string, RegExp]> = [
    ['numeric coercion of a money value', new RegExp(`(?:Number|parseFloat|parseInt)\\s*\\(\\s*[^)]*(?:${MONEY})`, 'i')],
    ['arithmetic on a money value', new RegExp(`(?:${MONEY})[A-Za-z_]*\\s*[*/]\\s*[A-Za-z0-9_.]`, 'i')],
    ['money accumulated with +=', new RegExp(`(?:${MONEY})[A-Za-z_]*\\s*\\+=`, 'i')],
    ['toFixed on anything', /\.toFixed\s*\(/],
    ['Intl.NumberFormat on money', /Intl\.NumberFormat/],
];

const failures: string[] = [];

for (const file of files) {
    const code = withoutComments(readFileSync(file, 'utf8'));

    for (const [label, pattern] of patterns) {
        const match = pattern.exec(code);
        if (match) {
            failures.push(`${file}: ${label} — ${match[0].trim()}`);
        }
    }
}

/*
 * The control.
 *
 * Every assertion above passes vacuously against an empty file list or a
 * pattern that never matches anything, which is the failure mode a scan like
 * this has. So: prove the patterns actually fire on code that deserves to fail.
 */
const deliberatelyBad = 'const total = Number(row.subtotal_usd) * 2;';
assert.ok(
    patterns.some(([, pattern]) => pattern.test(deliberatelyBad)),
    'the scan patterns do not detect obviously offending code',
);
assert.ok(files.length > 0);

if (failures.length > 0) {
    console.error('provider billing money contract: ' + failures.length + ' failure(s)');
    for (const failure of failures) console.error('  - ' + failure);
    process.exit(1);
}

console.log('provider billing money contract: ok');
