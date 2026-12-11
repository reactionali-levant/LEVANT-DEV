/*
 * «تحليل الاستهلاك», executed rather than read: the billing-cycle parser in
 * provider-reads.js, the pure policy in usage-analysis.js, and the report the
 * action copies.
 *
 * What must hold:
 *   - `totalAmountGB` is GB and is taken as it is — never converted, never
 *     rounded before the decision; a value that is not a number is MISSING,
 *     never zero; duplicate rows are one cycle (two different totals: missing);
 *   - a cycle is a BILLING cycle with exact bounds, selected for the review by
 *     its START month; the running cycle is never an input, and a cycle whose
 *     service began mid-way (Starlink's `activeFrom`) is not mistaken for it;
 *   - the thresholds behave exactly at 70 / 80 / 100, and fewer than three
 *     readings is "not enough data", whatever they say;
 *   - the trend is reported and decides nothing;
 *   - the report names the line, the exact ranges, every figure, the verdict
 *     and its reason, and nothing else.
 *
 * Fixtures are shaped like the live usage document (2026-10-14 capture:
 * `03 Apr 00:00 UTC → 03 May 00:00 UTC` cycles, summary lines with
 * `activeFrom`), with no real identifier in them.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['strings.js', 'ops/provider-reads.js', 'ops/usage-analysis.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}
const R = globalThis.OPS_PROVIDER_READS;
const A = globalThis.OPS_USAGE_ANALYSIS;
const S = globalThis.EXT_STRINGS;
assert.ok(R && A && S, 'the usage modules did not publish');

const failures = [];
let passed = 0;
async function check(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.stack || e.message}`);
  }
}

const iso = (y, m, d) => `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}T00:00:00+00:00`;
/** One provider row: the cycle that starts on day `day` of month `m`. */
const row = (y, m, gb, { day = 3, activeFrom = null } = {}) => ({
  startDate: iso(y, m, day),
  endDate: m === 12 ? iso(y + 1, 1, day) : iso(y, m + 1, day),
  totalAmountGB: gb,
  dailyData: [],
  dataUsageSummaryLines: [{ summaryLineType: 1, dataBucketIndex: 0, consumedAmountGB: gb, activeFrom: activeFrom || iso(y, m, day) }],
});
const doc = (rows) => ({ content: { billingCyclesAnnotated: rows, servicePlan: { usageLimitGB: 0 } }, isValid: true });
/** Analyse readings for Jan..Sep 2026, completed, with the clock in October. */
const NOW = Date.parse('2026-10-20T09:00:00Z');
const analyzeValues = (values) => A.analyze(
  R.usageCycles(doc(values.map((gb, i) => row(2026, i + 1, gb)))),
  { now: NOW },
);

// ---- the parser ---------------------------------------------------------------

await check('every cycle is read, in order, its GB as Starlink states it', async () => {
  const cycles = R.usageCycles(doc([row(2026, 5, 3112.32), row(2026, 4, 2913.8331455950006), row(2026, 6, 137.93, { activeFrom: iso(2026, 6, 10) })]));
  assert.deepEqual(cycles.map((c) => c.start.slice(0, 10)), ['2026-04-03', '2026-05-03', '2026-06-03']);
  assert.deepEqual(cycles.map((c) => c.end.slice(0, 10)), ['2026-05-03', '2026-06-03', '2026-07-03']);
  // GB in, GB out: not divided, multiplied or rounded on the way.
  assert.equal(cycles[0].totalGB, 2913.8331455950006);
  assert.equal(cycles[1].totalGB, 3112.32);
  assert.equal(cycles[0].serviceStartedMidCycle, false);
  assert.equal(cycles[2].serviceStartedMidCycle, true, 'activeFrom after the start is the mid-cycle start');
});

await check('a total that is not a number is missing, never zero', async () => {
  const cycles = R.usageCycles(doc([
    Object.assign(row(2026, 1, 0), { totalAmountGB: 'not-a-number' }),
    Object.assign(row(2026, 2, 0), { totalAmountGB: -5 }),
    Object.assign(row(2026, 3, 0), { totalAmountGB: null }),
    row(2026, 4, 0),
  ]));
  assert.deepEqual(cycles.map((c) => c.totalGB), [null, null, null, 0], 'only a stated zero is zero');
});

await check('a row with unreadable bounds is dropped; duplicates are one cycle', async () => {
  const twice = row(2026, 2, 40);
  const cycles = R.usageCycles(doc([
    Object.assign(row(2026, 1, 10), { startDate: 'soon' }),
    Object.assign(row(2026, 3, 10), { endDate: iso(2026, 2, 1) }),
    twice, Object.assign({}, twice),
    row(2026, 4, 50), Object.assign(row(2026, 4, 0), { totalAmountGB: 51 }),
  ]));
  assert.deepEqual(cycles.map((c) => [c.start.slice(0, 10), c.totalGB]), [['2026-02-03', 40], ['2026-04-03', null]]);
});

await check('a document that is not a usage document is unreadable, not empty', async () => {
  assert.equal(R.usageCycles(null), null);
  assert.equal(R.usageCycles({ content: {} }), null);
  assert.equal(R.usageCycles({ content: { billingCyclesAnnotated: 'x' } }), null);
  assert.deepEqual(R.usageCycles(doc([])), []);
});

// ---- choosing the review cycles -----------------------------------------------

await check('the review is the completed cycles that START in January–September', async () => {
  const rows = [row(2025, 12, 900), ...Array.from({ length: 10 }, (_, i) => row(2026, i + 1, 10 * (i + 1)))];
  const a = A.analyze(R.usageCycles(doc(rows)), { now: NOW });
  assert.deepEqual(a.window, { year: 2026, firstMonth: 1, lastMonth: 9 });
  assert.deepEqual(a.cycles.map((c) => c.month), [1, 2, 3, 4, 5, 6, 7, 8, 9], 'December 2025 or October 2026 entered the window');
  assert.equal(a.cycles[0].start.slice(0, 10), '2026-01-03');
  assert.equal(a.cycles[0].end.slice(0, 10), '2026-02-03');
  // October started on the 3rd and ends 3 November: running, not an input.
  assert.equal(a.running.start.slice(0, 10), '2026-10-03');
  assert.equal(a.metrics.readings, 9);
});

await check('the running cycle is never an input, however much it has used', async () => {
  // A late billing day: the cycle starting 25 September is still running on 20 October.
  const rows = [6, 7, 8].map((m) => row(2026, m, 20, { day: 25 })).concat([row(2026, 9, 500, { day: 25 })]);
  const a = A.analyze(R.usageCycles(doc(rows)), { now: NOW });
  assert.deepEqual(a.cycles.map((c) => c.month), [6, 7, 8]);
  assert.equal(a.running.totalGB, 500);
  assert.equal(a.metrics.windowMaxGB, 20);
  assert.equal(a.verdict, A.VERDICT.GREEN, 'the running cycle decided');
  assert.ok(!a.missingMonths.includes(9), 'a month whose cycle is running was called missing');
});

await check('a service that began mid-cycle is a completed cycle, not the current one', async () => {
  const rows = [row(2026, 6, 30, { activeFrom: iso(2026, 6, 10) }), row(2026, 7, 30), row(2026, 8, 30, { activeFrom: iso(2026, 8, 7) })];
  const a = A.analyze(R.usageCycles(doc(rows)), { now: NOW });
  assert.deepEqual(a.cycles.map((c) => [c.month, c.serviceStartedMidCycle]), [[6, true], [7, false], [8, true]]);
  assert.equal(a.metrics.readings, 3);
  assert.equal(a.running, null);
});

await check('a month Starlink did not return is missing, and never counted as zero', async () => {
  const rows = [4, 5, 6, 7, 8, 9].map((m) => row(2026, m, 40));
  const a = A.analyze(R.usageCycles(doc(rows)), { now: NOW });
  assert.deepEqual(a.missingMonths, [1, 2, 3]);
  assert.equal(a.metrics.readings, 6);
  assert.equal(a.metrics.windowAvgGB, 40, 'a missing month pulled the average down');
  // A cycle with no reading is shown, and is not a reading either.
  const holed = A.analyze(R.usageCycles(doc([row(2026, 6, 40), Object.assign(row(2026, 7, 0), { totalAmountGB: 'x' }), row(2026, 8, 40)])), { now: NOW });
  assert.deepEqual(holed.cycles.map((c) => c.totalGB), [40, null, 40]);
  assert.equal(holed.metrics.readings, 2);
  assert.equal(holed.verdict, A.VERDICT.AMBER);
  assert.equal(holed.reason, A.REASON.INSUFFICIENT);
});

await check('months that have not ended are neither missing nor read', async () => {
  const may = Date.parse('2026-05-20T00:00:00Z');
  const a = A.analyze(R.usageCycles(doc([row(2026, 1, 10), row(2026, 2, 10), row(2026, 3, 10)])), { now: may, year: 2026 });
  // April's cycle (3 April → 3 May) is over and was not returned; May is not over.
  assert.deepEqual(a.missingMonths, [4]);
});

// ---- the policy -----------------------------------------------------------------

await check('fewer than three completed readings is not enough data, whatever they say', async () => {
  for (const values of [[], [5], [5, 5], [500, 500]]) {
    assert.deepEqual(A.decide(values), { verdict: 'amber', reason: 'insufficient' }, JSON.stringify(values));
  }
  assert.equal(analyzeValues([5, 5]).reason, 'insufficient');
});

await check('GREEN at exactly 80 per cycle and exactly 70 on average', async () => {
  assert.deepEqual(A.decide([80, 80, 50]), { verdict: 'green', reason: 'low' });
  assert.equal(analyzeValues([80, 80, 50]).verdict, 'green');
});

await check('just over 80, or an average just over 70, is not GREEN', async () => {
  assert.deepEqual(A.decide([80.01, 60, 60]), { verdict: 'amber', reason: 'borderline' });
  assert.deepEqual(A.decide([80, 80, 50.01]), { verdict: 'amber', reason: 'borderline' });
  assert.deepEqual(A.decide([95, 99, 99.99]), { verdict: 'amber', reason: 'borderline' }, '95–99 GB is not moved onto a 100 GB plan');
});

await check('RED when any recent cycle reaches exactly 100', async () => {
  assert.deepEqual(A.decide([10, 10, 100]), { verdict: 'red', reason: 'recent_high' });
  assert.deepEqual(A.decide([10, 100, 10]), { verdict: 'red', reason: 'recent_high' });
  assert.deepEqual(A.decide([10, 10, 99.99]).verdict, 'amber');
});

await check('RED when two cycles in the window reached 100, however low recently', async () => {
  assert.deepEqual(A.decide([100, 150, 10, 10, 10]), { verdict: 'red', reason: 'history_high' });
  assert.equal(analyzeValues([2914, 3112, 138, 99, 34, 28]).verdict, 'red', 'the captured line');
});

await check('one high cycle in the window is still allowed GREEN', async () => {
  assert.deepEqual(A.decide([100, 10, 10, 10]), { verdict: 'green', reason: 'low' });
});

await check('recent decides first: low recent and long history', async () => {
  const a = analyzeValues([20, 30, 40, 50, 60, 70, 60, 50, 40]);
  assert.equal(a.verdict, 'green');
  assert.equal(a.metrics.recentAvgGB, 50);
  assert.equal(a.metrics.recentMaxGB, 60);
  assert.equal(a.metrics.windowMaxGB, 70);
  assert.equal(a.metrics.highCycles, 0);
  assert.deepEqual(a.cycles.filter((c) => c.recent).map((c) => c.month), [7, 8, 9]);
});

await check('the review year is the latest January–September that has ended', async () => {
  const rows = [row(2025, 6, 10), row(2025, 7, 10), row(2025, 8, 10), row(2026, 6, 90), row(2026, 7, 90), row(2026, 8, 90)];
  const cycles = R.usageCycles(doc(rows));
  // In October 2026 the 2026 window is over: it is the one reviewed.
  assert.equal(A.analyze(cycles, { now: Date.parse('2026-10-01T00:00:00Z') }).window.year, 2026);
  // Until then, last year's: a review in March of nine months that have not happened is empty.
  const march = A.analyze(cycles, { now: Date.parse('2026-03-15T00:00:00Z') });
  assert.equal(march.window.year, 2025);
  assert.deepEqual(march.cycles.map((c) => c.totalGB), [10, 10, 10]);
  // A year that is asked for is the year used.
  assert.equal(A.analyze(cycles, { now: Date.parse('2026-03-15T00:00:00Z'), year: 2026 }).window.year, 2026);
});

await check('the thresholds live in one frozen policy', async () => {
  assert.ok(Object.isFrozen(A.POLICY));
  assert.deepEqual(
    [A.POLICY.GREEN_RECENT_MAX_GB, A.POLICY.GREEN_RECENT_AVG_GB, A.POLICY.HIGH_GB, A.POLICY.RECENT_CYCLES, A.POLICY.MIN_CYCLES, A.POLICY.RED_MIN_HIGH_CYCLES, A.POLICY.GREEN_MAX_HIGH_CYCLES],
    [80, 70, 100, 3, 3, 2, 1],
  );
  assert.deepEqual([A.POLICY.REVIEW_FIRST_MONTH, A.POLICY.REVIEW_LAST_MONTH], [1, 9]);
});

// ---- the trend ----------------------------------------------------------------

await check('the trend is up, down or stable, and never decides', async () => {
  assert.equal(A.trend([10, 30, 50]), 'up');
  assert.equal(A.trend([50, 30, 10]), 'down');
  assert.equal(A.trend([40, 45, 48]), 'stable', 'a move of 8 GB is not a trend');
  // Relative: 15% of an average of 200 is 30, so 25 is stable and 35 is not.
  assert.equal(A.trend([190, 200, 215]), 'stable');
  assert.equal(A.trend([190, 200, 225]), 'up');
  assert.equal(A.trend([40]), null);
  // A rising line under the GREEN limits is still GREEN: the trend is shown, not ruled on.
  const rising = analyzeValues([5, 5, 5, 5, 5, 5, 10, 30, 60]);
  assert.equal(rising.metrics.trend, 'up');
  assert.equal(rising.verdict, 'green');
});

// ---- the report -----------------------------------------------------------------

await check('the copied report carries the line, the exact cycles, every figure and the verdict', async () => {
  const rows = [4, 5].map((m) => row(2026, m, 300)).concat([
    row(2026, 6, 137.93, { activeFrom: iso(2026, 6, 10) }),
    row(2026, 7, 98.94), row(2026, 8, 33.9), row(2026, 9, 27.81), row(2026, 10, 159.04),
  ]);
  const a = A.analyze(R.usageCycles(doc(rows)), { now: NOW });
  const text = A.report(a, { account: 'ACC-0000001-00000-01', serviceLine: 'SL-0000001-00000-01', levantNumber: '271', strings: S });
  const lines = text.split('\n');
  assert.equal(lines[0], S.usage_report_title);
  for (const expected of [
    `${S.usage_report_levant_number}: 271`,
    `${S.usage_report_account}: ACC-0000001-00000-01`,
    `${S.usage_report_service_line}: SL-0000001-00000-01`,
    S.usage_report_window(2026, 'يناير', 'سبتمبر'),
    `- ${S.usage_cycle_label('يونيو')} (2026-06-03 → 2026-07-03 UTC): 137.9 GB — ${S.usage_note_started_mid_cycle}`,
    `- ${S.usage_cycle_label('سبتمبر')} (2026-09-03 → 2026-10-03 UTC): 27.8 GB`,
    `${S.usage_report_missing}: يناير، فبراير، مارس`,
    `${S.usage_report_running} (2026-10-03 → 2026-11-03 UTC)`,
    `${S.usage_metric_recent_avg}: 53.6 GB`,
    `${S.usage_metric_recent_max}: 98.9 GB`,
    `${S.usage_metric_window_avg}: 149.8 GB`,
    `${S.usage_metric_window_max}: 300.0 GB`,
    `${S.usage_metric_high_cycles}: 3`,
    `${S.usage_metric_trend}: ${S.usage_trend_down}`,
    `${S.usage_report_verdict}: ${S.usage_verdict_red}`,
    `${S.usage_report_reason}: ${S.usage_reason_history_high}`,
  ]) {
    assert.ok(lines.includes(expected), `missing line: ${expected}\n${text}`);
  }
  // The running cycle's 159 GB is mentioned by its range only, never as a reading.
  assert.ok(!text.includes('159'), 'the running cycle was reported as a reading');
});

await check('the report says what it does not know, and nothing it was not handed', async () => {
  const a = A.analyze(R.usageCycles(doc([row(2026, 9, 12)])), { now: NOW });
  const text = A.report(a, { account: null, serviceLine: 'SL-1', strings: S });
  assert.ok(text.includes(`${S.usage_report_verdict}: ${S.usage_verdict_amber}`));
  assert.ok(text.includes(`${S.usage_report_reason}: ${S.usage_reason_insufficient}`));
  assert.ok(text.includes(`${S.usage_metric_trend}: —`));
  assert.ok(!text.includes(S.usage_report_account), 'an absent account was printed');
  for (const forbidden of ['@', 'token', 'Bearer', 'password', 'card', 'payment']) {
    assert.ok(!text.toLowerCase().includes(forbidden.toLowerCase()), `${forbidden} reached the report`);
  }
});

await check('a cycle with no reading is reported as such, never as 0', async () => {
  const a = A.analyze(R.usageCycles(doc([Object.assign(row(2026, 8, 0), { totalAmountGB: 'x' })])), { now: NOW });
  const text = A.report(a, { serviceLine: 'SL-1', strings: S });
  assert.ok(text.includes(`(2026-08-03 → 2026-09-03 UTC): ${S.usage_value_missing}`), text);
  assert.ok(!text.includes('0.0 GB'), text);
});

console.log(`\n${passed} cases passed, ${failures.length} failed`);
if (failures.length) process.exit(1);
