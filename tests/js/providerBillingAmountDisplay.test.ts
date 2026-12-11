/*
 * Supplier amounts read as ordinary numbers, and a real fraction never hides.
 *
 * Two halves. The helper itself is exercised directly: `115.00` must read
 * `115`, and `115.50` must NOT — a display that rounds a real half-dollar away
 * is a wrong figure on a financial page, not a tidier one.
 *
 * The second half is asserted against the shipped page source, because the
 * defect being prevented is a display site that renders the raw server string
 * with a `$` in front of it. That is an absence, and absence is what exercising
 * one component cannot show.
 */

import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';

import { formatUsdAmount } from '../../resources/js/lib/usdDisplay.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

/* ---- the helper ----------------------------------------------------------- */

check('a whole amount loses its empty cents', () => {
    assert.equal(formatUsdAmount('115.00'), '115');
    assert.equal(formatUsdAmount('55.00'), '55');
    assert.equal(formatUsdAmount('6430.00'), '6430');
});

check('zero reads as zero, not as nothing', () => {
    assert.equal(formatUsdAmount('0.00'), '0');
    assert.equal(formatUsdAmount('0'), '0');
});

check('any number of trailing zeros is still an empty fraction', () => {
    assert.equal(formatUsdAmount('130.000'), '130');
    assert.equal(formatUsdAmount('130.0'), '130');
    assert.equal(formatUsdAmount('130'), '130');
});

check('a real fraction stays visible, exactly as the server wrote it', () => {
    assert.equal(formatUsdAmount('115.50'), '115.50');
    assert.equal(formatUsdAmount('115.05'), '115.05');
    assert.equal(formatUsdAmount('0.01'), '0.01');
    assert.notEqual(formatUsdAmount('115.50'), '115');
});

check('surrounding space is tolerated', () => {
    assert.equal(formatUsdAmount(' 115.00 '), '115');
});

check('anything that is not a plain decimal is shown as it arrived', () => {
    assert.equal(formatUsdAmount('—'), '—');
    assert.equal(formatUsdAmount(''), '');
    assert.equal(formatUsdAmount('1e5'), '1e5');
    assert.equal(formatUsdAmount('1,150.00'), '1,150.00');
});

/* ---- the page ------------------------------------------------------------- */

const page = readFileSync('resources/js/pages/ProviderBillingPage.tsx', 'utf8');

/*
 * `$` followed straight by a `{…_usd}` expression is a raw amount on screen:
 * JSX `${row.amount_usd}` and the template literal `` `$${total_usd}` `` both
 * produce exactly that sequence. `{'$'}{…_usd}` is the same thing written the
 * other way. Keys (`key={row.amount_usd}`) and handler arguments have no `$`
 * in front of them and are deliberately not matched — they must stay raw.
 */
const RAW_DOLLAR_AMOUNT = /\$\{\s*[A-Za-z_][\w.]*_usd\s*\}/g;
const RAW_QUOTED_DOLLAR_AMOUNT = /\{'\$'\}\{\s*[A-Za-z_][\w.]*_usd\s*\}/g;

check('the scan patterns catch the raw forms (control)', () => {
    assert.ok(RAW_DOLLAR_AMOUNT.test('<td>${row.amount_usd}</td>'));
    RAW_DOLLAR_AMOUNT.lastIndex = 0;
    assert.ok(RAW_DOLLAR_AMOUNT.test('`$${summary.total_amount_usd}`'));
    RAW_DOLLAR_AMOUNT.lastIndex = 0;
    assert.ok(RAW_QUOTED_DOLLAR_AMOUNT.test("{'$'}{deleting.amount_usd}"));
    RAW_QUOTED_DOLLAR_AMOUNT.lastIndex = 0;
    assert.ok(!/\$\{\s*[A-Za-z_][\w.]*_usd\s*\}/.test('${formatUsdAmount(row.amount_usd)}'));
});

check('no supplier amount reaches the screen unformatted', () => {
    const raw = [...(page.match(RAW_DOLLAR_AMOUNT) ?? []), ...(page.match(RAW_QUOTED_DOLLAR_AMOUNT) ?? [])];
    assert.deepEqual(raw, [], `raw amount rendered: ${raw.join(', ')}`);
});

check('every amount card and table the audit found goes through the helper', () => {
    for (const expression of [
        'formatUsdAmount(summary.total_amount_usd)',
        'formatUsdAmount(summary.remaining_amount_usd)',
        'formatUsdAmount(d.total_usd)',
        'formatUsdAmount(day.grand_total_usd)',
        'formatUsdAmount(row.amount_usd)',
        'formatUsdAmount(row.subtotal_usd)',
        'formatUsdAmount(bucket.amount_usd)',
        'formatUsdAmount(group.subtotal_usd)',
        'formatUsdAmount(entry.amount_usd)',
        'formatUsdAmount(deleting.amount_usd)',
        'formatUsdAmount(amountBucket.amountUsd)',
    ]) {
        assert.ok(page.includes(expression), `missing ${expression}`);
    }
});

check('chip identity and the bucket query keep the raw string', () => {
    // The chip opens and closes by comparing the server's own spelling; a
    // formatted `115` passed here would still compare equal through
    // amountCents, but the query sent to the server must be what the server
    // sent, so the handler arguments are pinned raw.
    const handlers = page.match(/openAmountBucket\([\s\S]*?\)/g) ?? [];
    assert.ok(handlers.length > 0, 'openAmountBucket call not found');
    for (const handler of handlers) {
        assert.ok(!handler.includes('formatUsdAmount'), handler);
    }
    assert.ok(!/key=\{formatUsdAmount/.test(page), 'a React key was formatted');
    assert.ok(!/isSameBucket\([^)]*formatUsdAmount/.test(page), 'bucket identity was formatted');
});

check('the correction form and the customer-due figure are untouched', () => {
    // Different contracts: the correction input is sent back to the server,
    // and the invoice total is the customer-due number, not a supplier amount.
    assert.ok(page.includes('toWholeDollars(entry.amount_usd)'));
    assert.ok(!page.includes('formatUsdAmount(invStatus'));
    assert.ok(!page.includes('formatUsdAmount(entry.provider_amount'));
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingAmountDisplay: ok');
