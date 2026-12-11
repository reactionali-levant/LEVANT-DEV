/*
 * The Provider Billing page presents ONE current attention answer, in words.
 *
 * The owner's report (2026-10-14): the workspace taught employees its
 * internals — «غير مطابق», «اختلاف حساب الفوترة», «يحتاج مراجعة» as three
 * overlapping figures, and «متطابق» / «من حساب الدخول» as badges on الرقم —
 * and a row filtered as unmatched could show a number badged «متطابق». The
 * server now decides what a row needs (`ProviderBillingAttention`), and the
 * page renders its sentences and nothing of its own.
 *
 * What is proved here is an ABSENCE in the page source — a vocabulary, a field
 * the page no longer reads, a filter it no longer sends — which exercising
 * functions cannot show. The server side is held by
 * `ProviderBillingCurrentAttentionTest`.
 */

import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

/** Comments are stripped: the files explain the retired concepts in prose. */
function withoutComments(source: string): string {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/\{\/\*[\s\S]*?\*\/\}/g, '')
        .replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

const PAGE = 'resources/js/pages/ProviderBillingPage.tsx';
const page = withoutComments(readFileSync(PAGE, 'utf8'));
const api = withoutComments(readFileSync('resources/js/api/providerBilling.ts', 'utf8'));
const strings = withoutComments(readFileSync('resources/js/i18n/ar.ts', 'utf8'));

check('the page reads no capture-time state and no number source', () => {
    for (const field of ['match_state', 'account_number_source', 'account_billing_account', 'review_reason:']) {
        assert.ok(!page.includes(field), `${PAGE} still reads ${field}`);
        assert.ok(!api.includes(field), `providerBilling.ts still carries ${field}`);
    }
});

check('the retired badges and filters have no words left to show', () => {
    for (const retired of ["'من حساب الدخول'", "'متطابق'", "'حالة المطابقة'", "'سبب المراجعة'", "'اختلاف حساب الفوترة'"]) {
        assert.ok(!strings.includes(retired), `ar.ts still carries ${retired}`);
    }
    for (const key of ['pb_number_login', 'pb_number_levent', 'pb_unmatched', 'pb_match_state', 'pb_review_reason', 'pb_state_']) {
        assert.ok(!page.includes(`ar.${key}`), `${PAGE} still renders ${key}`);
    }
});

check('the attention figure has one name, the plain one', () => {
    assert.ok(strings.includes("pb_needs_review:             'مشاكل تحتاج متابعة'"), 'the attention card lost its label');
    assert.ok(page.includes('summary?.needs_review_count'), 'the card no longer shows the server figure');
});

check('a row says what it needs in the server\'s sentences, never in codes', () => {
    assert.ok(page.includes('entry.review_reason_texts.map('), 'the row no longer lists the server sentences');
    assert.ok(!page.includes('entry.review_reasons'), 'the page renders reason codes, or decides on them itself');
});

check('the attention line spans exactly the ledger\'s columns', () => {
    // The line under a row spans the table; a constant that drifted from the
    // header would draw it short or push a phantom column onto the table.
    const constant = /const LEDGER_COLUMNS = (\d+);/.exec(readFileSync(PAGE, 'utf8'));
    assert.ok(constant, 'LEDGER_COLUMNS is gone');

    const table = page.slice(page.indexOf('<table className="pb-table">'));
    const head = table.slice(0, table.indexOf('</thead>'));
    const headers = head.match(/<th>\{ar\./g) ?? [];

    assert.equal(headers.length, Number(constant[1]), 'the header and LEDGER_COLUMNS disagree');
    assert.ok(head.includes('{(canCorrect || canDelete) && <th></th>}'), 'the optional action column changed shape');
    assert.ok(page.includes('colSpan={LEDGER_COLUMNS + (canCorrect || canDelete ? 1 : 0)}'));
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingAttentionContract: ok');
