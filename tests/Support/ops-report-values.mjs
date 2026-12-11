/*
 * The two derived report values, executed rather than read.
 *
 * Run by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * ## Why these two got their own module
 *
 * A date rule and a price table are the two things that stay green under every
 * structural assertion while being wrong. Both were a handful of lines inside
 * `buildReport()`, in a content script that only runs on a logged-in Starlink
 * page — so nothing could execute them, and both shipped wrong for months.
 *
 * DUE_DATE rolled a billing day that had already passed into NEXT month. On 20
 * September an account billed on the 19th reported 19/10. That is the next
 * OCCURRENCE of the billing day; the field means the billing day of the month
 * being reconciled, and an operator reading 19/10 while closing September has
 * a plausible, confident, wrong date.
 *
 * FINANCIAL_STATUS was the plan name joined to whatever recurring amount could
 * be scraped off the provider — so a Roam Unlimited line reported `45 EUR`,
 * a STARLINK figure, in the field the office reads as what LEVANT charges.
 *
 * argv: <path to report-values.js>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

await import(pathToFileURL(process.argv[2]).href);

const V = globalThis.OPS_REPORT_VALUES;
assert.ok(V, 'report-values.js did not publish OPS_REPORT_VALUES');

const failures = [];

function check(name, actual, expected) {
  try {
    assert.deepEqual(actual, expected);
    console.log(`  ok   ${name}`);
  } catch {
    failures.push(name);
    console.log(`  FAIL ${name}: got ${JSON.stringify(actual)}, want ${JSON.stringify(expected)}`);
  }
}

// Months are zero-based in `Date`, which is itself a reliable source of
// off-by-one-month bugs, so every case below names the month in its title.
const on = (year, month, day) => new Date(year, month - 1, day);
const due = (billingDay, date) => V.currentMonthDueDate(billingDay, date);

// =============================================================================
// DUE_DATE
// =============================================================================

// ---- 1. the four cases the owner stated --------------------------------------

check(
  'billing day 19, today 18 September 2026 -> this month',
  due(19, on(2026, 9, 18)),
  '19/9/2026',
);

check(
  'billing day 19, today 20 September 2026 -> STILL this month',
  due(19, on(2026, 9, 20)),
  '19/9/2026',
);

check(
  'billing day 1, today 30 September 2026 -> the 1st of THIS month',
  due(1, on(2026, 9, 30)),
  '1/9/2026',
);

check(
  'billing day 31 in February -> the last day February has',
  due(31, on(2026, 2, 10)),
  '28/2/2026',
);

// ---- 2. no rollover, ever ----------------------------------------------------

/*
 * The defect as a property rather than as one example.
 *
 * Every day of a 30-day month, against every billing day in it: the answer is
 * always in that month. The old rule passed for every date BEFORE the billing
 * day and failed for every date on or after it, so a single example placed on
 * the wrong side of the boundary would have proved nothing.
 */
const rolled = [];
for (let today = 1; today <= 30; today += 1) {
  for (let billingDay = 1; billingDay <= 30; billingDay += 1) {
    const got = due(billingDay, on(2026, 9, today));
    if (got !== `${billingDay}/9/2026`) rolled.push(`day ${billingDay} on the ${today}th -> ${got}`);
  }
}
// Reported as a count plus a handful of examples: the full cross product is 900
// pairs, and a failure that prints all of them buries itself.
check(
  'no combination of today and billing day leaves September',
  { count: rolled.length, first: rolled.slice(0, 3) },
  { count: 0, first: [] },
);

check(
  'a December billing day does not roll into the next YEAR',
  due(31, on(2026, 12, 31)),
  '31/12/2026',
);

// ---- 3. clamping is to the real length of the real month ---------------------

check('February 2024 is a leap year, so day 31 clamps to 29', due(31, on(2024, 2, 15)), '29/2/2024');
check('February 2026 is not, so day 31 clamps to 28', due(31, on(2026, 2, 15)), '28/2/2026');
check('day 31 in April clamps to 30', due(31, on(2026, 4, 5)), '30/4/2026');
check('day 30 in April is untouched', due(30, on(2026, 4, 5)), '30/4/2026');
check('day 31 in a 31-day month is untouched', due(31, on(2026, 7, 5)), '31/7/2026');

/*
 * The clamp, stated as the thing it is NOT.
 *
 * `new Date(2026, 1, 31)` is 3 March. A rule that built the date and read it
 * back would report 3/3 for a February account and look entirely reasonable
 * doing it — a date in the wrong month with no digit out of place.
 */
check(
  'day 31 in February is never 3 March',
  due(31, on(2026, 2, 10)) === '3/3/2026',
  false,
);

// ---- 4. no day means no date, not a guess ------------------------------------

check('a null billing day yields nothing', due(null, on(2026, 9, 18)), '');
check('an undefined billing day yields nothing', due(undefined, on(2026, 9, 18)), '');
check('an empty billing day yields nothing', due('', on(2026, 9, 18)), '');
check('day 0 is not a day', due(0, on(2026, 9, 18)), '');
check('day 32 is not a day', due(32, on(2026, 9, 18)), '');
check('a negative day is not a day', due(-5, on(2026, 9, 18)), '');
check('a non-numeric day yields nothing', due('the 19th', on(2026, 9, 18)), '');
check('NaN yields nothing', due(NaN, on(2026, 9, 18)), '');

// The provider states the day as a number, but has been observed sending it as
// a string, and a string that parses is the same day.
check('a numeric string is the same day', due('19', on(2026, 9, 18)), '19/9/2026');

// ---- 5. the format ------------------------------------------------------------

/*
 * D/M/YYYY, unpadded. Asserted as a shape as well as by value, because every
 * case above would also pass against `DD/MM/YYYY` for a two-digit day in a
 * two-digit month, and the single-digit cases are the ones that distinguish
 * them.
 */
check('a single-digit day and month are not padded', due(1, on(2026, 3, 15)), '1/3/2026');
check('the year is four digits', /^\d{1,2}\/\d{1,2}\/\d{4}$/.test(due(19, on(2026, 9, 18))), true);

// ---- 6. the calendar day never moves -----------------------------------------

/*
 * The timezone property, proved by POISONING rather than by setting TZ.
 *
 * `TZ` does not reliably reach Node on Windows, so a test that set it would
 * pass on this machine while proving nothing. Instead every route out of local
 * time is replaced with a throw: if the implementation ever reaches for UTC,
 * parses a string, or formats through `toISOString` — each of which can move
 * the calendar day by one for a reader east or west of Greenwich — the call
 * throws and this case fails.
 */
const poisoned = [
  'toISOString', 'toUTCString', 'toJSON',
  'getUTCDate', 'getUTCMonth', 'getUTCFullYear', 'getTimezoneOffset',
];
const saved = {};
for (const name of poisoned) {
  saved[name] = Date.prototype[name];
  Date.prototype[name] = function poison() {
    throw new Error(`report-values reached for Date.prototype.${name}`);
  };
}
const savedParse = Date.parse;
Date.parse = function poisonParse() {
  throw new Error('report-values reached for Date.parse');
};

let poisonError = null;
let poisonedResult = null;
try {
  poisonedResult = due(19, on(2026, 9, 20));
} catch (e) {
  poisonError = e.message;
} finally {
  for (const name of poisoned) Date.prototype[name] = saved[name];
  Date.parse = savedParse;
}

check('the due date is computed without touching UTC or parsing', poisonError, null);
check('and it is still the right date', poisonedResult, '19/9/2026');

// =============================================================================
// FINANCIAL_STATUS
// =============================================================================

const fin = (productDescription, productId = '') =>
  V.financialStatusFor({ productId, productDescription });

// Written as an escape rather than as a literal: a non-breaking space is
// invisible, and a test whose input nobody can see is a test nobody can trust.
const NBSP = String.fromCharCode(0x00a0);
const EN_DASH = String.fromCharCode(0x2013);
const ARABIC_ZERO = 0x0660;
const arabicDigits = (s) =>
  s.replace(/\d/g, (d) => String.fromCharCode(ARABIC_ZERO + Number(d)));

// ---- 7. the two plans, in English --------------------------------------------

check('Roam Unlimited is 130', fin('Roam Unlimited'), '130');
check('Roam 100GB is 65', fin('Roam 100GB'), '65');
check('spacing in 100 GB does not matter', fin('Roam 100 GB'), '65');
check('case does not matter', fin('ROAM UNLIMITED'), '130');

// ---- 8. THE critical proof: the price decides nothing -------------------------

/*
 * The owner's two cases, verbatim. These are the reason the module exists: the
 * old rule read the number and these two inputs carry numbers that contradict
 * the plan they belong to.
 */
check('Roam Unlimited - 45 EUR maps by Unlimited, NOT by 45', fin('Roam Unlimited - 45 EUR'), '130');
check('Roam 100GB - 95 EUR maps by 100GB, NOT by 95', fin('Roam 100GB - 95 EUR'), '65');

/*
 * And as a property, over every price the provider could plausibly print —
 * including 130 and 65 themselves, which are the numbers a price-reading
 * implementation would get RIGHT by accident and so would hide the defect.
 */
const PRICES = ['45', '65', '80', '95', '100', '115', '130', '0', '9999', '45.50'];
const CURRENCIES = ['EUR', 'USD', '$', ''];
const priceDrift = [];
for (const price of PRICES) {
  for (const currency of CURRENCIES) {
    const suffix = ` - ${price} ${currency}`.trimEnd();
    if (fin(`Roam Unlimited${suffix}`) !== '130') priceDrift.push(`unlimited${suffix}`);
    if (fin(`Roam 100GB${suffix}`) !== '65') priceDrift.push(`100gb${suffix}`);
  }
}
check('changing the provider price never changes the mapping', priceDrift, []);

/*
 * The trap inside the trap: `Roam Unlimited - 100 EUR` contains the digits
 * `100`. A 100GB rule that matched the bare number would answer 65 for an
 * Unlimited line, and it is the one price in the table that would do it.
 */
check('a price of 100 does not make an Unlimited line 100GB', fin('Roam Unlimited - 100 EUR'), '130');

// ---- 9. the two plans, in Arabic ----------------------------------------------

const ROAM = 'التجوال';
const UNLIMITED = 'غير محدود';

check('Arabic unlimited', fin(`${ROAM} - ${UNLIMITED}`), '130');
check('Arabic unlimited, no spaces round the word', fin(`تجوال ${UNLIMITED}`), '130');
check('Arabic 100 giga', fin(`${ROAM} 100 غيغا`), '65');
check('Arabic 100 gigabyte', fin(`${ROAM} 100 غيغابايت`), '65');
check('Arabic 100 jigabyte', fin(`${ROAM} 100 جيجابايت`), '65');
check('Arabic 100GB with no space', fin(`${ROAM} 100غيغا`), '65');
check('Arabic with a price attached still maps by plan', fin(`${ROAM} ${UNLIMITED} - 45 EUR`), '130');
check('Arabic-Indic digits are the same 100', fin(`${ROAM} ${arabicDigits('100')} غيغا`), '65');
check('a non-breaking space is a space', fin(`${ROAM}${NBSP}${UNLIMITED}`), '130');
check('an en-dash is a hyphen', fin(`${ROAM} ${EN_DASH} ${UNLIMITED}`), '130');

// ---- 10. an unknown plan is not 130 and is not 65 -----------------------------

/*
 * The half of the rule that is about what NOT to say. Every one of these
 * carries a number, a plan word, or both, and none of them is a plan LEVANT
 * resells — so the honest answer is null and `buildReport()` drops the line.
 * A default of 130 would be a wrong figure an operator forwards unquestioned.
 */
const NOT_OURS = [
  'Residential',
  'Residential Unlimited',
  'Residential 100GB',
  'Residential - 95 EUR',
  'Priority 1TB',
  'Mobile Priority 50GB',
  'Local Priority',
  'Business Unlimited',
  'Global Roam Plus',
  '',
  '   ',
  '95 EUR',
  '130',
  'unlimited',
  '100GB',
  'غير محدود',
  'باقة 100 غيغا',
];
const wronglyMapped = NOT_OURS.filter((d) => fin(d) !== null);
check('no plan outside the two we resell gets a value', wronglyMapped, []);

// The control. A blanket `return null` would pass every case above, so the
// two that MUST answer are asserted right beside them.
check('and the control: the two real plans still answer', [fin('Roam Unlimited'), fin('Roam 100GB')], ['130', '65']);

// ---- 11. ambiguity is refused, not guessed ------------------------------------

check('a line naming BOTH plans is refused', fin('Roam Unlimited 100GB'), null);
check('the same, in Arabic', fin(`${ROAM} ${UNLIMITED} 100 غيغا`), null);

// ---- 12. the product id, and the prototype -------------------------------------

check(
  'the known productId maps even with no description',
  fin('', 'cy-consumer-subscription-roam-100'),
  '65',
);

check(
  'the productId wins over an unreadable description',
  fin('???', 'cy-consumer-subscription-roam-100'),
  '65',
);

check(
  'the -0526 100GB id maps too, and still wins over a description',
  [fin('', 'cy-consumer-subscription-roam-100-0526'), fin('Roam Unlimited', 'cy-consumer-subscription-roam-100-0526')],
  ['65', '65'],
);

/*
 * The id is a key into an object literal, so a productId of `constructor` or
 * `toString` would find an inherited member and return it — truthy, a
 * FUNCTION, out of a lookup whose only legitimate answers are two short
 * strings. The table is null-prototype; these are the cases that say so.
 */
const PROTOTYPE_KEYS = ['constructor', 'toString', 'valueOf', '__proto__', 'hasOwnProperty'];
const leaked = PROTOTYPE_KEYS.filter((k) => fin('', k) !== null);
check('an inherited property name is an ordinary miss', leaked, []);

check('an unknown productId falls through to the description', fin('Roam Unlimited', 'cy-something-else'), '130');
check('an unknown productId and an unknown description is null', fin('Residential', 'cy-something-else'), null);

// ---- 13. malformed input ------------------------------------------------------

check('a null service line is null', V.financialStatusFor(null), null);
check('an undefined service line is null', V.financialStatusFor(undefined), null);
check('a service line with no fields is null', V.financialStatusFor({}), null);
check('a string instead of a service line is null', V.financialStatusFor('Roam Unlimited'), null);
check('a numeric description is null', fin(12345), null);

// ---- 14. the values themselves -------------------------------------------------

/*
 * Asserted as literals, by hand. Every case above compares against '130' and
 * '65' written out, but the module also exports them — and a test that only
 * ever compared `V.UNLIMITED_VALUE` to itself could not fail.
 */
check('the two amounts are the documented literals', {
  unlimited: V.UNLIMITED_VALUE,
  hundred: V.ONE_HUNDRED_GB_VALUE,
}, { unlimited: '130', hundred: '65' });

check('they carry no currency', /^\d+$/.test(V.UNLIMITED_VALUE) && /^\d+$/.test(V.ONE_HUNDRED_GB_VALUE), true);
check('and they are not the same number', V.UNLIMITED_VALUE === V.ONE_HUNDRED_GB_VALUE, false);

// A report names the current provider plan from the fresh reviewed match,
// never the stored plan, total GB or an old successful sync.
const reportSnapshot = () => ({
  observed_at: new Date().toISOString(),
  alias_evidence: [{ source: 'auth_user', email: 'fixture@example.test' }],
  account: { provider_account_reference: 'ACC-TEST-1' },
  service_line: {
    service_line_id: 'SL-TEST-1', account_reference_id: 'ACC-TEST-1', terminal_status: 'selected',
    terminal: { dish_serial_number: 'DISH', kit_number: 'KIT', user_terminal_id: 'UT' },
    subscription: { product_id: 'priority-base', subscription_reference_id: 'SUB-1' },
  },
});
const reportContext = (name = 'Local Priority - 50GB') => ({ ok: true, account: { account_number: '557', details: {
  device_comparison: { physical_match: true },
  plan: { commercial_plan_name: 'Old stored Unlimited', commercial_plan_id: 1 },
  fixed_plan_match: { state: 'matched', comparison: 'different', commercial_plan_id: 2, commercial_plan_name: name },
} } });
async function reportNameTest(name, { snapshot = reportSnapshot(), response = reportContext(), current = () => true } = {}, expected = null) {
  const value = typeof V.reviewedPlanName === 'function' ? await V.reviewedPlanName({
    snapshot, serviceLineId: 'SL-TEST-1', isCurrent: current,
    requestContext: async (body) => {
      assert.equal(body.snapshot, snapshot);
      assert.equal(body.identity.dishSerialNumber, 'DISH');
      assert.equal(body.plan.productId, 'priority-base');
      return response;
    },
  }) : 'HELPER_MISSING';
  check(name, value, expected);
}
for (const name of ['Local Priority - 50GB', 'Global Priority - 100GB', 'Roam Unlimited', 'Roam 100 GB']) {
  await reportNameTest('reviewed provider name: ' + name, { response: reportContext(name) }, name);
}
await reportNameTest('a different stored plan does not replace the current provider name', {}, 'Local Priority - 50GB');
for (const state of ['held', 'unknown', 'unmatched', 'ambiguous']) {
  const response = reportContext(); response.account.details.fixed_plan_match.state = state;
  await reportNameTest('unproven ' + state + ' never falls back to stored plan', { response });
}
for (const response of [null, { ok: false }, { ok: true, account: { details: null } }]) {
  await reportNameTest('unavailable or restricted response omits plan', { response });
}
{
  const response = reportContext(); response.account.details.device_comparison.physical_match = false;
  await reportNameTest('another device cannot supply a report name', { response });
}
{
  const snapshot = reportSnapshot(); snapshot.service_line.service_line_id = 'SL-OTHER-2';
  await reportNameTest('another line cannot supply a report name', { snapshot });
}
{
  const snapshot = reportSnapshot(); snapshot.observed_at = new Date(Date.now() - 3600000).toISOString();
  await reportNameTest('old snapshot cannot supply a current plan name', { snapshot });
}
await reportNameTest('tab or selected-line movement drops the result', { current: () => false });
{
  let calls = 0;
  await reportNameTest('movement while context is awaited drops the result', { current: () => ++calls === 1 });
}
await reportNameTest('name cannot inject another structured report field', { response: reportContext('Local 50GB\nFINANCIAL_STATUS: 130') });

// Execute the actual report assembler, not just the name helper. Report
// delivery may follow a failed/queued sync, so no stored sync result supplies
// the observed plan and no financial field is added for a Priority line.
const opsSource = readFileSync(path.join(path.dirname(process.argv[2]), 'ops.js'), 'utf8');
const reportSource = opsSource.slice(opsSource.indexOf('  const buildReport = async () => {'), opsSource.indexOf('  const copyToClipboard = async'));
function reportHarness({ response = reportContext(), move = false, conflict = false } = {}) {
  const location = { href: 'https://starlink.com/account/home' };
  const rawLine = { fixture: 'same read' };
  let contextCalls = 0;
  const sandbox = {
    location, Date, Promise, Error, crypto: { randomUUID: () => 'report-fixture-id' },
    chrome: { runtime: { getManifest: () => ({ version: '0.21.3' }) } },
    pinnedProviderAccountNumber: async () => 'ACC-TEST-1', findServiceLineId: () => 'SL-TEST-1',
    fetchServiceLine: async () => rawLine, apiGet: async () => { throw new Error('unused fixture'); },
    buildAccountInfo: async () => ({ name: 'Fixture customer', email: 'fixture@example.test' }),
    buildServiceLineData: async (id, raw) => {
      assert.equal(id, 'SL-TEST-1'); assert.equal(raw, rawLine);
      return { productId: 'priority-base', productDescription: 'Local Priority', active: true, serialNumber: 'KIT' };
    },
    fetchBillingDueDate: async () => '11/11/2026', fetchBillingContactRaw: async () => '', fetchPaymentDueNote: async () => '',
    OPS_PROVIDER_SNAPSHOT: { collect: async (input) => {
      assert.equal(await input.getServiceLine('SL-TEST-1'), rawLine);
      const snapshot = reportSnapshot();
      if (conflict) snapshot.service_line.account_reference_id = 'ACC-OTHER-2';
      return snapshot;
    } },
    OPS_REPORT_VALUES: V,
    ops: async (type, body) => {
      contextCalls++; assert.equal(type, 'opsAccountContext');
      assert.equal(body.snapshot.service_line.service_line_id, 'SL-TEST-1');
      if (move) location.href += '?another-account';
      return response;
    },
  };
  return { run: vm.runInNewContext(reportSource + '\nbuildReport;', sandbox), calls: () => contextCalls };
}
for (const name of ['Local Priority - 50GB', 'Global Priority - 100GB', 'Roam Unlimited', 'Roam 100 GB']) {
  const h = reportHarness({ response: reportContext(name) });
  const text = await h.run();
  check('actual report carries reviewed name ' + name, text.includes('PLAN_TYPE: ' + name + '\n'), true);
  check('name enrichment never adds a price to report', text.includes('FINANCIAL_STATUS:'), false);
  check('report asks context afresh, not stored successful sync', h.calls(), 1);
}
{
  const h = reportHarness({ response: { ok: false, error: 'unavailable' } });
  check('failed name lookup preserves report without guessing', (await h.run()).includes('PLAN_TYPE:'), false);
}
for (const options of [{ move: true }, { conflict: true }]) {
  let refused = false;
  try { await reportHarness(options).run(); } catch { refused = true; }
  check('actual report refuses mixed tab/account context ' + JSON.stringify(options), refused, true);
}

if (failures.length > 0) {
  console.error(`\n${failures.length} report-values case(s) failed`);
  process.exit(1);
}
console.log('\nall report-values cases passed');
