/*
 * The per-account amount chips, and the line between local and global.
 *
 * Two properties carry the feature. A chip must be a toggle the operator can
 * get back out of, and selecting one must not become the page's own filter —
 * two financial filters where only one is visible is how somebody reads a total
 * that does not mean what they think.
 *
 * The second half is asserted against the shipped page source, because what is
 * being proved is the ABSENCE of a call, and absence is exactly what exercising
 * a component cannot show.
 */

import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';

import {
    amountCents,
    bucketQuery,
    isSameBucket,
    toggleAmountBucket,
} from '../../resources/js/api/providerBillingBucketContract.js';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

/* ---- 9-10. the chip is a toggle ------------------------------------------ */

check('clicking a chip selects that account and amount', () => {
    assert.deepEqual(toggleAmountBucket(null, 'bg.10', '115.00'), {
        billingAccount: 'bg.10',
        amountUsd: '115.00',
    });
});

check('clicking the active chip again clears the local selection', () => {
    const open = { billingAccount: 'bg.10', amountUsd: '115.00' };

    assert.equal(toggleAmountBucket(open, 'bg.10', '115.00'), null);
});

check('clicking a different amount in the same account switches to it', () => {
    const open = { billingAccount: 'bg.10', amountUsd: '115.00' };

    assert.deepEqual(toggleAmountBucket(open, 'bg.10', '55.00'), {
        billingAccount: 'bg.10',
        amountUsd: '55.00',
    });
});

check('the same amount in a different account is a different chip', () => {
    // The bug this guards: keying the selection on the amount alone would light
    // up $115 in every mailbox that has one, and open the wrong rows.
    const open = { billingAccount: 'bg.10', amountUsd: '115.00' };

    assert.equal(isSameBucket(open, 'bg.6', '115.00'), false);
    assert.deepEqual(toggleAmountBucket(open, 'bg.6', '115.00'), {
        billingAccount: 'bg.6',
        amountUsd: '115.00',
    });
});

check('one amount spelled two ways is one chip', () => {
    const open = { billingAccount: 'bg.10', amountUsd: '115.00' };

    assert.equal(isSameBucket(open, 'bg.10', '115'), true);
    assert.equal(toggleAmountBucket(open, 'bg.10', '115'), null, 'the chip could not be switched off');
});

check('money is never parsed into a JavaScript number', () => {
    // `parseFloat('115.10') * 100` is 11509.999999999998.
    assert.equal(amountCents('115.10'), 11510);
    assert.equal(amountCents('115'), 11500);
    assert.equal(amountCents('115.5'), 11550);
    assert.equal(amountCents('0.05'), 5);
});

/* ---- the request ---------------------------------------------------------- */

check('the bucket request names the day, the account and the amount', () => {
    const parsed = new URLSearchParams(
        bucketQuery('2026-09-08', { billingAccount: 'bg.10', amountUsd: '115.00' }, {}),
    );

    assert.equal(parsed.get('date'), '2026-09-08');
    assert.equal(parsed.get('billing_account'), 'bg.10');
    assert.equal(parsed.get('amount_usd'), '115.00');
});

check('the direct bucket still SENDS the mailbox key, empty', () => {
    // The server separates "the direct-capture bucket" from "no mailbox was
    // sent" by the key existing. Dropping it would make one chip open the
    // whole day.
    const query = bucketQuery('2026-09-08', { billingAccount: '', amountUsd: '115.00' }, {});

    assert.ok(query.includes('billing_account='), query);
});

check('the page filters travel with the bucket, and the month does not', () => {
    // Every WORKSPACE filter, not a chosen subset: the bucket explains rows the
    // breakdown counted, and the breakdown was computed under all of them. One
    // left behind opens more rows than the chip printed.
    const parsed = new URLSearchParams(
        bucketQuery('2026-09-08', { billingAccount: 'bg.10', amountUsd: '115.00' }, {
            operation_type: 'new_activation',
            search: 'M204',
            acc: 'ACC-1',
        }),
    );

    assert.equal(parsed.get('operation_type'), 'new_activation');
    assert.equal(parsed.get('search'), 'M204');
    assert.equal(parsed.get('acc'), 'ACC-1');
    // Derived from the date on the server. Two fields that must agree are a bug
    // waiting for a mismatch.
    assert.equal(parsed.get('month'), null);
});

check('a table-only drilldown never travels with the bucket', () => {
    // The control for the case above, and the line it must not cross.
    // `settlement_status` and `needs_review` narrow the TABLE and nothing
    // else, so the server does not read them here — forwarding one would open
    // a subset of the rows the chip counted and label it with the chip's own
    // number. `match_state` was the control filter and `review_reason` a third
    // drilldown until both were retired (2026-10-14); neither may travel now.
    const parsed = new URLSearchParams(
        bucketQuery('2026-09-08', { billingAccount: 'bg.10', amountUsd: '115.00' }, {
            operation_type: 'new_activation',
            match_state: 'matched',
            settlement_status: 'unpaid',
            review_reason: 'billing_cycle_unresolved',
            needs_review: true,
        } as Parameters<typeof bucketQuery>[2]),
    );

    assert.equal(parsed.get('operation_type'), 'new_activation', 'the control filter stopped travelling');
    assert.equal(parsed.get('match_state'), null);
    assert.equal(parsed.get('settlement_status'), null);
    assert.equal(parsed.get('review_reason'), null);
    assert.equal(parsed.get('needs_review'), null);
});

/* ---- 11-12. local is not global ------------------------------------------ */

const PAGE = 'resources/js/pages/ProviderBillingPage.tsx';

/** Comments are stripped: this file explains the rule in prose it must not fail on. */
function withoutComments(source: string): string {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

const page = withoutComments(readFileSync(PAGE, 'utf8'));

check('selecting a bucket never writes the page-wide filter state', () => {
    // The handler that owns the chip. Whatever it does, it may not reach the
    // form the operator applies with the Apply button.
    const handler = page.match(/function openAmountBucket\b[\s\S]*?\n {4}\}/);
    assert.ok(handler, 'openAmountBucket not found — was it renamed?');

    // `setMatchState(` was here until the match-state filter was retired
    // (2026-10-14); the page has no such setter to reach any more.
    for (const setter of [
        'setBillingAccount(',
        // Was `setAcc(`. The ACC-only box became the operator's search box,
        // which covers the ACC and three more fields; the boundary it names is
        // unchanged — this is still the page's own typed filter.
        'setSearch(',
        'setOperationType(',
        'setMonth(',
        'setExportDays(',
    ]) {
        assert.ok(
            !handler[0].includes(setter),
            `the chip handler calls ${setter} — a local selection became a page-wide filter`,
        );
    }
});

check('the global filter form still owns the page filters', () => {
    // The control: proving the chip does not touch them is only meaningful if
    // they still exist and are still wired.
    for (const setter of [
        'setBillingAccount(',
        'setSearch(',
        'setOperationType(',
        'setMonth(',
    ]) {
        assert.ok(page.includes(setter), `${setter} disappeared from the page`);
    }
});

check('the bucket never reaches the Excel export URL', () => {
    // The multi-day export is a separate contract. A chip narrowing the
    // downloaded file without saying so would be exactly the hidden financial
    // filtering this feature must not create.
    const exportCall = page.match(/providerBillingExportUrl\([\s\S]*?\)/);
    assert.ok(exportCall, 'the export link was not found');
    assert.ok(!exportCall[0].includes('amountBucket'), exportCall[0]);
    assert.ok(!exportCall[0].includes('bucket'), exportCall[0]);
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingBucketContract: ok');
