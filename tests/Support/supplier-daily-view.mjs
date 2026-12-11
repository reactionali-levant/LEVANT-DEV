/*
 * The supplier panel's daily view, exercised for real.
 *
 * Every other assertion about this extension is static — read the shipped file,
 * check a guard is present. That is worth having and it is not enough for a
 * MONEY view, where the failure is a number that is subtly wrong while every
 * structural check stays green.
 *
 * So the view decision lives in a pure module with no `chrome` and no DOM, and
 * this runs it under Node against the file that actually ships. Called by
 * `SupplierExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to date-format.js> <path to daily-view.js>
 *
 * Both, and in that order, because `invoiceOptions` reads the date table off
 * `globalThis` exactly the way the manifest arranges it at run time.
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';

await import(pathToFileURL(process.argv[2]).href);
await import(pathToFileURL(process.argv[3]).href);

const V = globalThis.LSB_DAILY_VIEW;
assert.ok(V, 'daily-view.js did not publish LSB_DAILY_VIEW');

const D = globalThis.LSB_DATE_FORMAT;
assert.ok(D, 'date-format.js did not publish LSB_DATE_FORMAT');

const failures = [];

function check(name, fn) {
  try {
    fn();
  } catch (e) {
    failures.push(`${name}: ${e && e.message ? e.message : e}`);
  }
}

/* The server's shape, as the daily-summary endpoint returns it. */
const payload = {
  date: '2026-09-18',
  entry_count: 115,
  distinct_amount_count: 3,
  grand_total_usd: '13210.00',
  amounts: [
    { amount_usd: '115.00', count: 100, subtotal_usd: '11500.00', is_rare: false },
    { amount_usd: '120.00', count: 12, subtotal_usd: '1440.00', is_rare: false },
    { amount_usd: '77.00', count: 1, subtotal_usd: '77.00', is_rare: true },
  ],
  billing_accounts: [
    {
      billing_account: 'bg.18',
      entry_count: 70,
      subtotal_usd: '8050.00',
      amounts: [{ amount_usd: '115.00', count: 70, subtotal_usd: '8050.00' }],
    },
  ],
  evidence: { count: 4, uploadable: true },
};

// ---- the daily breakdown reaches the view unchanged -------------------------

check('totals pass through as the server sent them', () => {
  const view = V.build(payload);
  assert.equal(view.date, '2026-09-18');
  assert.equal(view.entryCount, 115);
  assert.equal(view.distinctAmountCount, 3);
  assert.equal(view.grandTotal, '13210.00');
});

check('amount rows keep order, counts and exact subtotals', () => {
  const rows = V.build(payload).amounts;
  assert.equal(rows.length, 3);
  assert.deepEqual(rows[0], { amount: '115.00', count: 100, subtotal: '11500.00', isRare: false });
  assert.deepEqual(rows[2], { amount: '77.00', count: 1, subtotal: '77.00', isRare: true });
});

check('the mailbox breakdown is carried through', () => {
  const groups = V.build(payload).mailboxes;
  assert.equal(groups.length, 1);
  assert.equal(groups[0].billingAccount, 'bg.18');
  assert.equal(groups[0].subtotal, '8050.00');
  assert.equal(groups[0].amounts[0].subtotal, '8050.00');
});

/*
 * The rule this harness exists for.
 *
 * A view that recomputed `115.00 * 100` in JavaScript would produce
 * 11500.000000000002 on the wrong input and disagree with the ledger by a
 * fraction of a cent. Feeding it a subtotal that is arithmetically WRONG proves
 * the view is not calculating: it must print what it was given.
 */
check('subtotals are never recomputed in the browser', () => {
  const lying = JSON.parse(JSON.stringify(payload));
  lying.amounts[0].subtotal_usd = '1.23';
  lying.grand_total_usd = '4.56';

  const view = V.build(lying);
  assert.equal(view.amounts[0].subtotal, '1.23', 'the view recomputed a subtotal');
  assert.equal(view.grandTotal, '4.56', 'the view recomputed the grand total');
});

check('money stays a string and never becomes a number', () => {
  const view = V.build(payload);
  assert.equal(typeof view.grandTotal, 'string');
  for (const row of view.amounts) {
    assert.equal(typeof row.amount, 'string');
    assert.equal(typeof row.subtotal, 'string');
  }
});

check('rarity is the server\'s decision, not the view\'s', () => {
  const flipped = JSON.parse(JSON.stringify(payload));
  // A count of 100 marked rare: nonsense the view must not "correct", because
  // deciding rarity here means the badge can disagree with the workspace's.
  flipped.amounts[0].is_rare = true;
  flipped.amounts[2].is_rare = false;

  const rows = V.build(flipped).amounts;
  assert.equal(rows[0].isRare, true);
  assert.equal(rows[2].isRare, false);
});

// ---- the day's evidence state ----------------------------------------------

check('evidence count is shown when images exist', () => {
  const ev = V.build(payload).evidence;
  assert.equal(ev.count, 4);
  assert.equal(ev.satisfied, true);
  assert.equal(ev.missing, false);
  assert.equal(ev.uploadable, true);
});

check('a day with money and no images is flagged missing', () => {
  const none = { ...payload, evidence: { count: 0, uploadable: true } };
  const ev = V.build(none).evidence;
  assert.equal(ev.missing, true);
  assert.equal(ev.satisfied, false);
});

/*
 * A day with no payments yet has nothing to warn about.
 *
 * Warning anyway is how a warning stops being read — which is the failure mode
 * the owner named when they asked for a persistent state rather than repeated
 * alerts.
 */
check('an empty day is not a missing-evidence warning', () => {
  const empty = {
    date: '2026-09-18',
    entry_count: 0,
    distinct_amount_count: 0,
    grand_total_usd: '0.00',
    amounts: [],
    billing_accounts: [],
    evidence: { count: 0, uploadable: true },
  };
  const ev = V.build(empty).evidence;
  assert.equal(ev.missing, false);
  assert.equal(ev.hasEntries, false);
});

check('a date outside the caller\'s billing family is not uploadable', () => {
  const other = { ...payload, evidence: { count: 0, uploadable: false } };
  assert.equal(V.build(other).evidence.uploadable, false);
});

// ---- hostile and malformed payloads -----------------------------------------

check('a malformed payload degrades instead of throwing', () => {
  for (const bad of [null, undefined, {}, { amounts: 'nope' }, { evidence: 7 }, []]) {
    const view = V.build(bad);
    assert.equal(view.grandTotal, '');
    assert.deepEqual(view.amounts, []);
    assert.deepEqual(view.mailboxes, []);
    assert.equal(view.evidence.count, 0);
    assert.equal(view.evidence.missing, false);
  }
});

check('a non-string amount is dropped rather than coerced', () => {
  const numeric = JSON.parse(JSON.stringify(payload));
  numeric.amounts[0].amount_usd = 115;
  numeric.amounts[0].subtotal_usd = 11500;

  const row = V.build(numeric).amounts[0];
  assert.equal(row.amount, '', 'a number must not be accepted as money');
  assert.equal(row.subtotal, '');
});

check('a non-integer count is dropped rather than coerced', () => {
  const odd = JSON.parse(JSON.stringify(payload));
  odd.amounts[0].count = '100';
  assert.equal(V.build(odd).amounts[0].count, 0);
});


/* ---- the invoice period choice, and why it is gone ---------------------- */

/*
 * This block asserted `invoiceOptions()` and `invoiceIsChoosable()`: the panel
 * offered «المستحقة القادمة» and «السابقة المتأخرة», each carrying its date,
 * and rendered a single candidate as context rather than as a one-entry
 * dropdown.
 *
 * Those were real improvements on the undated control before them, and the
 * question underneath was still wrong. Both labels describe a relationship to
 * TODAY rather than naming a bill; a future invoice cannot be paid, so there
 * was no workflow the "next" option served; and the answer silently decided
 * which month the money was filed in — a decision that is not the supplier's to
 * make one dropdown at a time.
 *
 * What replaced it: the billing cycle is read on the SERVER from the account's
 * payment ATTEMPT history (`BillingPeriodResolver`), and تاريخ الاستحقاق is
 * composed from that cycle and the account's own `billingDayOfMonth`. The panel
 * shows the provider's stated invoice date as a dated context line with no
 * verdict attached.
 *
 * The tests below keep the part that still matters — the date TABLE those
 * labels were formatted with, which the panel still uses.
 */

check('the option builder is gone from the module surface', () => {
  // Asserted rather than assumed: leaving it exported would let the panel grow
  // the control back without anything noticing, and a dead export is how a
  // removed workflow quietly returns.
  assert.equal(typeof V.invoiceOptions, 'undefined');
  assert.equal(typeof V.invoiceIsChoosable, 'undefined');
});

/* ---- the date table ------------------------------------------------------ */

check('a due date reads as a date a person recognises', () => {
  assert.equal(D.arabicDate('2026-09-13'), '13 سبتمبر 2026');
  assert.equal(D.arabicDate('2026-01-01'), '1 يناير 2026');
  assert.equal(D.arabicDate('2026-12-31'), '31 ديسمبر 2026');
});

check('digits stay Western', () => {
  // `Intl.DateTimeFormat('ar')` would render ١٣ here, and the ACC, the amounts
  // and the totals beside it are all Western. One panel says one thing.
  assert.ok(/^13 /.test(D.arabicDate('2026-09-13')));
  assert.equal(/[٠-٩]/.test(D.arabicDate('2026-09-13')), false);
});

check('the day is never shifted by a timezone', () => {
  /*
   * `new Date('2026-09-13')` is UTC midnight, which is the 12th anywhere west
   * of Greenwich — so a supplier in the Americas would be shown the wrong
   * invoice. The string must be split, never parsed.
   *
   * Asserting that by SETTING a timezone does not work: this harness runs on
   * whatever machine invokes it, `TZ` does not reliably reach Node on Windows,
   * and a test that silently formats in Istanbul proves nothing. So the
   * dependency itself is removed — `Date` is poisoned for the duration, and an
   * implementation that reaches for it fails here on every machine, in every
   * zone, including the one where the bug would not have shown up.
   */
  const RealDate = globalThis.Date;
  globalThis.Date = function PoisonedDate() {
    throw new Error('arabicDate must not construct a Date');
  };

  try {
    assert.equal(D.arabicDate('2026-09-01'), '1 سبتمبر 2026');
    assert.equal(D.arabicDate('2026-03-01'), '1 مارس 2026');
    assert.equal(D.arabicMonth('2026-03'), 'مارس 2026');
  } finally {
    globalThis.Date = RealDate;
  }
});

check('anything that is not a plain ISO date formats to nothing', () => {
  for (const bad of ['', '2026-09', '13/09/2026', '2026-13-01', '2026-00-10',
    null, undefined, 20260913, {}, '2026-09-13T00:00:00Z']) {
    assert.equal(D.arabicDate(bad), '', 'accepted: ' + String(bad));
  }
});

check('there are twelve months and the table is in order', () => {
  assert.equal(D.MONTHS.length, 12);
  assert.equal(D.MONTHS[0], 'يناير');
  assert.equal(D.MONTHS[11], 'ديسمبر');
});

check('a billing month reads as a month', () => {
  assert.equal(D.arabicMonth('2026-09'), 'سبتمبر 2026');
  assert.equal(D.arabicMonth('2026-9'), '');
  assert.equal(D.arabicMonth('2026-09-13'), '');
});

if (failures.length > 0) {
  console.error('supplier daily view: ' + failures.length + ' failure(s)');
  for (const f of failures) console.error('  - ' + f);
  process.exit(1);
}

console.log('supplier daily view: ok');
