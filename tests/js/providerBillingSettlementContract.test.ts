/*
 * Who sees the settlement, and who can change it.
 *
 * The state is read by everybody who can read the page and written only by an
 * administrator. Both halves are asserted against the shipped page source,
 * because what matters most here is the ABSENCE of an action for two roles —
 * and absence is exactly what exercising a component cannot show.
 *
 * Hiding the button is not the control; the server refuses the write. This
 * checks the page does not offer an action that would 403, and that it decides
 * from a server CAPABILITY rather than a role name read on the client.
 */

import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';

const failures: string[] = [];

function check(name: string, fn: () => void): void {
    try {
        fn();
    } catch (error) {
        failures.push(`${name}: ${(error as Error).message}`);
    }
}

const PAGE = 'resources/js/pages/ProviderBillingPage.tsx';
const STRINGS = 'resources/js/i18n/ar.ts';

/** Comments are stripped: this page explains the rules in prose it must not fail on. */
function withoutComments(source: string): string {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/\{\/\*[\s\S]*?\*\/\}/g, '')
        .replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

const page = withoutComments(readFileSync(PAGE, 'utf8'));
const strings = readFileSync(STRINGS, 'utf8');

/* ---- 21-22. the day card states it ---------------------------------------- */

check('both wordings exist and are distinct', () => {
    assert.match(strings, /pb_settled:\s*'تم الدفع'/);
    assert.match(strings, /pb_unsettled:\s*'لم يتم الدفع'/);
});

check('every day card renders one of the two', () => {
    // On the CARD, not only in the detail: the supplier scans a month and must
    // not have to open thirty days to find the unpaid ones.
    const card = page.match(/pb-settle-chip[\s\S]{0,220}/);
    assert.ok(card, 'the day card has no settlement chip');
    assert.ok(card[0].includes('d.is_paid'), card[0]);
    assert.ok(card[0].includes('ar.pb_settled'), card[0]);
    assert.ok(card[0].includes('ar.pb_unsettled'), card[0]);
});

/* ---- 23-26. who gets the action ------------------------------------------- */

check('the action is gated on a server capability, not a role name', () => {
    assert.match(
        page,
        /const canSettleDays = workspace\?\.capabilities\?\.can_settle_provider_billing_days === true;/,
        'the settle gate is not read from the workspace capabilities',
    );

    // The failure this prevents: `user.role === 'admin'` on the client, which
    // is a second authorization model that drifts from the server's.
    const gate = page.match(/const canSettleDays[^\n]*/);
    assert.ok(gate && !gate[0].includes('role'), gate ? gate[0] : 'no gate');
});

check('both actions render only behind that capability', () => {
    const block = page.match(/\{canSettleDays && \([\s\S]*?\n {40}\)\}/);
    assert.ok(block, 'the settle actions are not wrapped in the capability check');

    assert.ok(block[0].includes('ar.pb_mark_settled'), 'mark-paid is outside the gate');
    assert.ok(block[0].includes('ar.pb_revert_settled'), 'revert is outside the gate');
});

check('the status itself is NOT behind the capability', () => {
    // Supplier and Finance must SEE the state. If the status were inside the
    // same gate they would see nothing at all, which is the opposite of the
    // requirement.
    const section = page.match(/\{day\.settlement\.is_paid !== null && \([\s\S]{0,400}/);
    assert.ok(section, 'the settlement section is missing');
    assert.ok(!section[0].includes('canSettleDays'), 'the status was hidden behind the write gate');
    assert.ok(section[0].includes('ar.pb_settlement_title'), section[0]);
});

check('a day the caller may not be told about renders nothing', () => {
    // `is_paid === null` is the server declining to answer. Rendering it as
    // false would tell a supplier a foreign day is unpaid.
    assert.match(page, /day\.settlement\.is_paid !== null/);
});

/* ---- 27. confirmation ----------------------------------------------------- */

check('neither direction writes on a single click', () => {
    // The button sets a pending direction; only the confirm button calls the
    // API. Marking a day paid is a financial declaration.
    const trigger = page.match(/setSettling\(day\.settlement\.is_paid \? 'revert' : 'pay'\)/);
    assert.ok(trigger, 'the action does not open a confirmation');

    const calls = page.match(/applySettlement\(/g) ?? [];
    assert.equal(calls.length, 2, 'applySettlement is called from somewhere other than the confirm button');
});

check('the confirmation quotes the day it is settling', () => {
    assert.match(page, /ar\.pb_settle_confirm\(arabicDate\(selectedDate\)\)/);
    assert.match(page, /ar\.pb_settle_total/);
    assert.match(page, /ar\.pb_settle_count/);
});

check("the confirmation's figures come from the server's day", () => {
    // `day.grand_total_usd` and `day.entry_count` are the authoritative
    // breakdown. The page must not compute them, and must not send them back —
    // a browser figure is not settlement evidence.
    const confirm = page.match(/pb-settle-confirm[\s\S]*?pb-settle-buttons/);
    assert.ok(confirm, 'no confirmation block');
    assert.ok(confirm[0].includes('day.grand_total_usd'), confirm[0]);
    assert.ok(confirm[0].includes('day.entry_count'), confirm[0]);

    const call = page.match(/settleProviderBillingDay\([^)]*\)/);
    assert.ok(call, 'the settle call is missing');
    assert.ok(!call[0].includes('total'), call[0]);
    assert.ok(!call[0].includes('count'), call[0]);
});

/* ---- 28. the page does not lose the operator's place ---------------------- */

/*
 * This rule MOVED, and the old one is stated here because it was right when it
 * was written.
 *
 * It said a settlement must not reload the page, and spliced the server's
 * answer into both the day and the card strip — correct while settling changed
 * exactly one badge. «المبلغ المتبقي للدفع» made that false: the click now
 * changes a MONEY figure, and under `settlement_status` it changes which rows
 * are in the table at all. A splice can carry a badge; it cannot carry either
 * of those without the browser computing money, which is the one thing this
 * page may never do.
 *
 * So the new boundary is narrower rather than looser — re-read the
 * authoritative totals, and keep every single thing the old rule protected.
 */

check('a settlement re-reads the authoritative totals', () => {
    const fn = page.match(/async function applySettlement[\s\S]*?\n {4}\}/);
    assert.ok(fn, 'applySettlement not found');

    assert.ok(fn[0].includes('load('), 'the remaining amount is no longer re-read from the server');
    // And never arrives at a figure of its own. `setSummary(` here would be a
    // second source for money the server has already answered.
    assert.ok(!fn[0].includes('setSummary('), 'the page adjusts the totals itself');
});

check("a settlement still does not lose the operator's place", () => {
    const fn = page.match(/async function applySettlement[\s\S]*?\n {4}\}/);
    assert.ok(fn, 'applySettlement not found');

    // Everything the previous rule protected, protected still: the reload
    // re-reads rows and totals under the SAME filters and touches none of these.
    assert.ok(!fn[0].includes('setExportDays'), 'settling cleared the export selection');
    assert.ok(!fn[0].includes('setAmountBucket'), 'settling closed the amount drill-down');
    assert.ok(!fn[0].includes('setSelectedDate'), 'settling closed the day it just settled');
    assert.ok(!fn[0].includes('setMonth('), 'settling moved the operator to another month');
    assert.ok(fn[0].includes('setDay('), 'the day panel is not refreshed');
});

check('the settlement never reaches the Excel export', () => {
    // Selecting export days and settling a day are unrelated, and neither may
    // trigger the other.
    const fn = page.match(/async function applySettlement[\s\S]*?\n {4}\}/);
    assert.ok(fn !== null, 'applySettlement not found');
    assert.ok(!fn[0].includes('providerBillingExportUrl'), 'settling touched the export');
});

if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
}

console.log('providerBillingSettlementContract: ok');
