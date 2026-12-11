/*
 * The one-click inventory report builder, executed rather than read.
 *
 * Every fixture here is SANITIZED: fake account/service-line/ticket ids and
 * invented names, carrying only the response STRUCTURE verified against the
 * real captures (109, 110/112/125, pending-roam, restricted-roam, ticket).
 * No cookie, header, token or customer datum from a HAR is reproduced.
 *
 * It is driven two ways on purpose:
 *   - UNIT: fake normalized list + raw per-line detail, to exercise the
 *     builder's own branches (obligations, roam, tickets, exceptions, bounds);
 *   - INTEGRATION: the REAL `OPS_PROVIDER_SNAPSHOT.listServiceLines` normalizer
 *     over paginated raw service-line pages, so the report consumes exactly
 *     what ships — the shape mismatch that dropped every line on real accounts
 *     cannot recur unseen.
 *
 * What it must get right:
 *   - the list gives normalized ids; the report reads the RAW detail per id,
 *     one read each, and never drops a line it could not read;
 *   - account binding fails CLOSED on any foreign owner (list, detail,
 *     obligation, ticket) and on an account that changed mid-collection;
 *   - a bound reached (lines, ticket pages, recent, obligations) is `truncated`
 *     + `unavailable`, never passed off as complete;
 *   - 109's TWO obligations preserved separately, no type label invented;
 *   - roam violation vs pending distinguished; null roam is `empty`;
 *   - new vs recent-comment tickets in a rolling 20 days; malformed ticket
 *     detail is `unavailable`, not a successful excerpt; read-state untouched;
 *   - all timestamps explicit UTC.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 * argv: <path to the extension directory>
 */
import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
// The integration half needs the real normalizer and its one dependency.
await import(pathToFileURL(path.join(dir, 'ops/device-identity.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/provider-snapshot.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/provider-reads.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/subscription-evidence.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/inventory-report.js')).href);
const R = globalThis.OPS_INVENTORY_REPORT;
const SNAP = globalThis.OPS_PROVIDER_SNAPSHOT;
assert.ok(R, 'inventory-report.js did not publish OPS_INVENTORY_REPORT');
assert.ok(SNAP && typeof SNAP.listServiceLines === 'function', 'provider-snapshot.js did not publish listServiceLines');

const failures = [];
let passed = 0;
async function check(name, fn) {
  try { await fn(); passed++; console.log(`  ok   ${name}`); }
  catch (e) { failures.push(name); console.log(`  FAIL ${name}: ${e.message}`); }
}

// ---- sanitized fixtures ----------------------------------------------------

const ACC = 'ACC-9000001-00000-01';
const OTHER_ACC = 'ACC-9999999-99999-99';
const SL1 = 'SL-9000001-11111-11';
const SL2 = 'SL-9000002-22222-22';
const NOW = Date.parse('2026-10-25T12:00:00Z');
const daysAgo = (n) => new Date(NOW - n * 86400000).toISOString();

// A RAW provider service-line entry (the `content` of a list element AND of
// the detail GET — Starlink returns the same shape in both).
const rawLine = (sl, over = {}) => ({
  serviceLineNumber: sl,
  displayName: 'Line ' + sl.slice(-2),
  accountReferenceId: ACC,
  status: 8,
  networkStatus: 0,
  serviceAddress: { region: 'Testland', regionCode: 'TL', formattedAddress: '1 Test St, Testville' },
  userTerminals: [{ userTerminalId: '0a0a0a0a-0b0b0b0b-0c0c0c0c', serialNumber: 'KIT-0001', dishSerialNumber: 'DISH-0001', active: true, isOffline: false }],
  subscription: { productId: 'prod-test-roam', productDescription: 'Test Roam 100GB', subscriptionClass: 'mobile', startDate: daysAgo(300), endDate: null, active: true, isPaused: false, isSuspended: false, isStandby: false, canChangeService: true },
  ...over,
});

// A NORMALIZED list row, as `listServiceLines` returns it to the report.
const normLine = (sl, acc = ACC) => ({ service_line_id: sl, account_reference_id: acc, product_description: 'Test Roam 100GB', subscription: { active: true }, dish_serial_number: 'DISH-0001' });
const list = (rows, over = {}) => ({ ok: true, complete: true, lines: rows, ...over });

const roamNone = () => ({ content: null });
const roamViolation = (used = 41, allowance = 30) => ({ content: { result: 'ViolatingRoamRestriction', currentRegionCode: 'TL', travelAllowanceDaysUsed: used, internationalTravelAllowanceDays: allowance, regulatoryRestrictionLimitDays: null, checkAgainInDays: null, notificationType: null } });
const roamPending = () => ({ content: { result: 'PendingRoamRestriction', currentRegionCode: 'TL', travelAllowanceDaysUsed: 9, internationalTravelAllowanceDays: 30, regulatoryRestrictionLimitDays: null, checkAgainInDays: 21, notificationType: 'PendingTravelAllowance' } });

const obligations109 = () => ({ content: [
  { accountNumber: ACC, verificationState: 'Completed', verificationDeadlineDate: daysAgo(20), verificationExpiryDate: null, stateChangeReason: null, configuration: { regionCode: 'global', configurationType: 2 }, isRestricted: false },
  { accountNumber: ACC, verificationState: 'Required', verificationDeadlineDate: daysAgo(3), verificationExpiryDate: null, stateChangeReason: null, configuration: { regionCode: 'BR', configurationType: 3 }, isRestricted: true },
] });
const obligationsEmpty = () => ({ content: [] });
const billing = () => ({ content: { customerAccountId: ACC, previousDueDate: daysAgo(10), nextDueDate: daysAgo(-20), billingDayOfMonth: 10 } });

const ticketRowRaw = (ref, created, lastComment, over = {}) => ({ referenceId: ref, accountNumber: ACC, subject: 'Subject ' + ref, type: 1, status: 4, priority: 3, createdDate: created, modifiedDate: lastComment, lastCommentDate: lastComment, closedDate: null, hasUnreadMessages: false, comments: [], ...over });
const ticketsPage = (results, over = {}) => ({ content: { totalCount: results.length, pageIndex: 0, limit: 25, isLastPage: true, results, ...over } });
const ticketDetail = (ref, commentWhen, bodyLen = 50, agent = true) => ({ content: { referenceId: ref, subject: 'Subject ' + ref, description: 'desc', status: 4, priority: 3, comments: [{ referenceId: ref + '-c1', text: 'x'.repeat(bodyLen), createdDate: commentWhen, createdByUser: { isAgent: agent } }], lastCommentDate: commentWhen } });

const makeIo = (over = {}) => ({
  now: NOW,
  extensionVersion: '0.13.0',
  accountNumberBefore: ACC,
  accountNumberAfter: async () => ACC,
  logins: ['someone@example.test'],
  listServiceLines: async () => list([normLine(SL1)]),
  getServiceLine: async (sl) => ({ content: rawLine(sl) }),
  getRoam: async () => roamNone(),
  getObligations: async () => obligationsEmpty(),
  getBilling: async () => billing(),
  queryTickets: async () => ticketsPage([]),
  getTicket: async (ref) => ticketDetail(ref, daysAgo(1)),
  ...over,
});

const isUtcIso = (s) => typeof s === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/.test(s);

// ---- INTEGRATION: the real normalizer feeds the report ---------------------

await check('INTEGRATION: real listServiceLines normalizer → nonempty lines, devices, plans, one detail read each', async () => {
  // A paginated raw service-lines response, exactly as Starlink returns it.
  const pages = {
    0: { content: { totalCount: 2, pageIndex: 0, limit: 10, isLastPage: false, results: [rawLine(SL1)] } },
    1: { content: { totalCount: 2, pageIndex: 1, limit: 10, isLastPage: true, results: [rawLine(SL2)] } },
  };
  const get = async (url) => {
    const m = /[?&]page=(\d+)/.exec(url);
    const page = m ? Number(m[1]) : 0;
    return pages[page] || { content: { results: [], isLastPage: true } };
  };
  let detailReads = 0;
  const report = await R.collect(makeIo({
    listServiceLines: () => SNAP.listServiceLines(get),      // the REAL normalizer
    getServiceLine: async (sl) => { detailReads++; return { content: rawLine(sl) }; },
    getRoam: async () => roamNone(),
  }));
  assert.equal(report.service_lines.length, 2, 'both lines survive the normalizer→builder boundary');
  assert.deepEqual(report.service_lines.map((l) => l.service_line_number).sort(), [SL1, SL2]);
  for (const line of report.service_lines) {
    assert.equal(line.read_status, 'ok');
    assert.ok(line.devices.length >= 1 && line.devices[0].dish_serial_number, 'devices present');
    assert.ok(line.subscription && line.subscription.product_id, 'plan present');
  }
  assert.equal(detailReads, 2, 'exactly one raw detail read per line');
  assert.equal(report.sources.service_lines, 'ok');
});

await check('INTEGRATION: a normalized list with a foreign-account row fails closed', async () => {
  // Starlink returns a line owned by another ACC — the session moved.
  const get = async () => ({ content: { totalCount: 1, isLastPage: true, results: [rawLine(SL1, { accountReferenceId: OTHER_ACC })] } });
  const report = await R.collect(makeIo({ listServiceLines: () => SNAP.listServiceLines(get) }));
  assert.equal(report.account.account_changed, true);
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
  assert.equal(report.service_lines.length, 0);
});

// ---- UNIT cases ------------------------------------------------------------

await check('account 109: both obligations preserved separately, no type label invented', async () => {
  const report = await R.collect(makeIo({ getObligations: obligations109, getRoam: async () => roamViolation() }));
  assert.equal(report.obligations.status, 'ok');
  assert.equal(report.obligations.items.length, 2);
  const global = report.obligations.items.find((o) => o.region_code === 'global');
  const br = report.obligations.items.find((o) => o.region_code === 'BR');
  assert.ok(global && global.configuration_type === 2 && global.state === 'Completed' && global.is_restricted === false);
  assert.ok(br && br.configuration_type === 3 && br.state === 'Required' && br.is_restricted === true);
  const oblExc = report.exceptions.filter((e) => e.kind === 'verification_obligation_incomplete');
  assert.equal(oblExc.length, 1);
  assert.equal(oblExc[0].region_code, 'BR');
});

await check('roam violation: days as reported, remaining derived (may be negative), flagged', async () => {
  const report = await R.collect(makeIo({ getRoam: async () => roamViolation(41, 30) }));
  const line = report.service_lines[0];
  assert.equal(line.roam.status, 'ok');
  assert.equal(line.roam.value.result, 'ViolatingRoamRestriction');
  assert.equal(line.roam.value.days_used, 41);
  assert.equal(line.roam.value.days_remaining, -11);
  assert.ok(report.exceptions.some((e) => e.kind === 'roam_restriction_violation' && e.service_line_number === SL1));
});

await check('pending roam: distinguished from violation, carries check_again_in_days', async () => {
  const report = await R.collect(makeIo({ getRoam: async () => roamPending() }));
  assert.equal(report.service_lines[0].roam.value.result, 'PendingRoamRestriction');
  assert.equal(report.service_lines[0].roam.value.check_again_in_days, 21);
  assert.ok(report.exceptions.some((e) => e.kind === 'roam_restriction_pending'));
  assert.ok(!report.exceptions.some((e) => e.kind === 'roam_restriction_violation'));
});

await check('normal account: null roam is empty, not a finding', async () => {
  const report = await R.collect(makeIo({ getRoam: async () => roamNone() }));
  assert.equal(report.service_lines[0].roam.status, 'empty');
  assert.equal(report.exceptions.filter((e) => e.kind.startsWith('roam')).length, 0);
});

await check('a line whose raw detail fails is kept as unavailable, never dropped', async () => {
  const report = await R.collect(makeIo({
    listServiceLines: async () => list([normLine(SL1), normLine(SL2)]),
    getServiceLine: async (sl) => { if (sl === SL2) throw new Error('HTTP 503'); return { content: rawLine(sl) }; },
  }));
  assert.equal(report.service_lines.length, 2, 'the unreadable line is still present');
  const bad = report.service_lines.find((l) => l.service_line_number === SL2);
  assert.equal(bad.read_status, 'error');
  assert.equal(report.sources.service_lines, 'unavailable', 'a per-line failure is not silent completeness');
});

await check('a service-line detail for a different line fails closed (identity mismatch)', async () => {
  const report = await R.collect(makeIo({
    listServiceLines: async () => list([normLine(SL1)]),
    getServiceLine: async () => ({ content: rawLine(SL2) }), // wrong line returned
  }));
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['line_identity_mismatch']);
  assert.equal(report.service_lines.length, 0);
});

await check('a service-line detail owned by another account fails closed', async () => {
  const report = await R.collect(makeIo({
    listServiceLines: async () => list([normLine(SL1)]),
    getServiceLine: async (sl) => ({ content: rawLine(sl, { accountReferenceId: OTHER_ACC }) }),
  }));
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
});

await check('an obligation owned by another account fails closed', async () => {
  const report = await R.collect(makeIo({ getObligations: async () => ({ content: [{ accountNumber: OTHER_ACC, verificationState: 'Required', configuration: { regionCode: 'BR', configurationType: 3 }, isRestricted: true }] }) }));
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
});

await check('a ticket owned by another account fails closed', async () => {
  const report = await R.collect(makeIo({ queryTickets: async () => ticketsPage([ticketRowRaw('TIK-X', daysAgo(2), daysAgo(2), { accountNumber: OTHER_ACC })]) }));
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
});

await check('tickets: new vs recent-comment vs old, within rolling 20 days; excerpt bounded', async () => {
  const report = await R.collect(makeIo({
    queryTickets: async (page) => page === 0 ? ticketsPage([
      ticketRowRaw('TIK-NEW', daysAgo(5), daysAgo(5)),
      ticketRowRaw('TIK-COMMENT', daysAgo(90), daysAgo(4)),
      ticketRowRaw('TIK-OLD', daysAgo(90), daysAgo(60)),
    ]) : ticketsPage([]),
    getTicket: async (ref) => ticketDetail(ref, daysAgo(2), 1000),
  }));
  assert.equal(report.tickets.status, 'ok');
  assert.equal(report.tickets.total_count, 3);
  const refs = report.tickets.recent.map((t) => t.reference_id).sort();
  assert.deepEqual(refs, ['TIK-COMMENT', 'TIK-NEW']);
  assert.equal(report.tickets.recent.find((t) => t.reference_id === 'TIK-NEW').kind, 'new');
  assert.equal(report.tickets.recent.find((t) => t.reference_id === 'TIK-COMMENT').kind, 'recent_comment');
  const neu = report.tickets.recent.find((t) => t.reference_id === 'TIK-NEW');
  assert.ok(neu.detail.last_comment_excerpt.length <= 280 && neu.detail.status === 'ok');
  assert.ok(isUtcIso(neu.created_date));
});

await check('malformed ticket detail is unavailable, not a successful excerpt', async () => {
  const report = await R.collect(makeIo({
    queryTickets: async () => ticketsPage([ticketRowRaw('TIK-NEW', daysAgo(2), daysAgo(2))]),
    getTicket: async () => ({ content: null }), // malformed detail
  }));
  assert.equal(report.tickets.recent[0].detail.status, 'unavailable');
});

// --- review round 2: billing ownership + withhold hygiene (defect 1) ---

await check('billing document owned by another account fails closed, zero findings, billing cleared', async () => {
  const report = await R.collect(makeIo({
    getObligations: obligations109,
    getBilling: async () => ({ content: { customerAccountId: OTHER_ACC, previousDueDate: daysAgo(10), nextDueDate: daysAgo(-20), billingDayOfMonth: 10 } }),
  }));
  assert.equal(report.account.account_changed, true);
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
  assert.equal(report.service_lines.length, 0);
  assert.equal(report.obligations.items.length, 0);
  assert.equal(report.account.billing_period, null, 'a mismatched billing read left a period behind');
});

await check('a mismatch found AFTER the billing read clears the billing period and identity evidence', async () => {
  // Billing (owner A) is read OK first; the ticket mismatch comes later.
  const report = await R.collect(makeIo({
    getBilling: async () => billing(),
    queryTickets: async () => ticketsPage([ticketRowRaw('TIK-X', daysAgo(2), daysAgo(2), { accountNumber: OTHER_ACC })]),
  }));
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
  assert.equal(report.account.billing_period, null, 'the earlier billing period survived into a withheld report');
  assert.deepEqual(report.account.signed_in_logins, [], 'identity evidence survived into a withheld report');
});

// --- review round 2: ticket detail is identity-bound (defect 2) ---

await check('ticket detail for the WRONG reference is inaccessible, never appended as this ticket\'s', async () => {
  const report = await R.collect(makeIo({
    queryTickets: async () => ticketsPage([ticketRowRaw('TIK-A', daysAgo(2), daysAgo(2))]),
    getTicket: async () => ({ content: { referenceId: 'TIK-B', comments: [{ text: 'another ticket\'s words', createdDate: daysAgo(1), createdByUser: { isAgent: true } }], lastCommentDate: daysAgo(1) } }),
  }));
  const t = report.tickets.recent.find((x) => x.reference_id === 'TIK-A');
  assert.equal(t.detail.status, 'error');
  assert.equal(t.detail.reason, 'reference_mismatch');
  assert.ok(t.detail.last_comment_excerpt === undefined, 'a wrong ticket\'s excerpt was appended');
});

await check('ticket detail owned by another account fails closed', async () => {
  const report = await R.collect(makeIo({
    queryTickets: async () => ticketsPage([ticketRowRaw('TIK-A', daysAgo(2), daysAgo(2))]),
    getTicket: async () => ({ content: { referenceId: 'TIK-A', accountNumber: OTHER_ACC, comments: [{ text: 'x', createdDate: daysAgo(1), createdByUser: { isAgent: true } }], lastCommentDate: daysAgo(1) } }),
  }));
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_mismatch']);
});

await check('ticket detail with a MISSING optional owner is tolerated, not treated as foreign', async () => {
  const report = await R.collect(makeIo({
    queryTickets: async () => ticketsPage([ticketRowRaw('TIK-A', daysAgo(2), daysAgo(2))]),
    getTicket: async () => ({ content: { referenceId: 'TIK-A', comments: [{ text: 'ok', createdDate: daysAgo(1), createdByUser: { isAgent: true } }], lastCommentDate: daysAgo(1) } }),
  }));
  assert.equal(report.tickets.recent[0].detail.status, 'ok');
  assert.ok(report.tickets.recent[0].detail.last_comment_excerpt);
});

await check('tickets empty vs 403 vs timeout: empty / error / unavailable, never conflated', async () => {
  const empty = await R.collect(makeIo({ queryTickets: async () => ticketsPage([]) }));
  assert.equal(empty.tickets.status, 'empty');
  const forbidden = await R.collect(makeIo({ queryTickets: async () => { throw new Error('HTTP 403'); } }));
  assert.equal(forbidden.tickets.status, 'error');
  const slow = await R.collect(makeIo({ getRoam: async () => { throw new Error('request timed out'); } }));
  assert.equal(slow.service_lines[0].roam.status, 'unavailable');
});

await check('obligations read failure is error, not empty, and flags nothing', async () => {
  const report = await R.collect(makeIo({ getObligations: async () => { throw new Error('HTTP 500'); } }));
  assert.equal(report.obligations.status, 'error');
  assert.equal(report.obligations.items.length, 0);
  assert.equal(report.exceptions.filter((e) => e.kind === 'verification_obligation_incomplete').length, 0);
});

await check('bounds: more service lines than the cap → truncated + unavailable, never complete', async () => {
  const many = Array.from({ length: 30 }, (_, i) => normLine('SL-9000' + String(100 + i) + '-11111-11'));
  const report = await R.collect(makeIo({ listServiceLines: async () => list(many), getServiceLine: async (sl) => ({ content: rawLine(sl) }) }));
  assert.equal(report.service_lines_truncated, true);
  assert.equal(report.service_lines.length, 25);
  assert.equal(report.sources.service_lines, 'unavailable');
});

await check('bounds: the ticket page ceiling without a last page → truncated + unavailable', async () => {
  // Every page says there is more (never isLastPage) — the ceiling must show.
  const report = await R.collect(makeIo({ queryTickets: async (page) => ({ content: { totalCount: 999, pageIndex: page, limit: 25, isLastPage: false, results: [ticketRowRaw('TIK-' + page, daysAgo(50), daysAgo(50))] } }) }));
  assert.equal(report.tickets.truncated, true);
  assert.equal(report.tickets.status, 'unavailable');
});

await check('bounds: more recent tickets than the recent cap → truncated + unavailable', async () => {
  const rows = Array.from({ length: 30 }, (_, i) => ticketRowRaw('TIK-R' + i, daysAgo(1), daysAgo(1)));
  const report = await R.collect(makeIo({ queryTickets: async (page) => page === 0 ? ticketsPage(rows) : ticketsPage([]), getTicket: async (ref) => ticketDetail(ref, daysAgo(1)) }));
  assert.equal(report.tickets.truncated, true);
  assert.equal(report.tickets.status, 'unavailable');
  assert.equal(report.tickets.recent.length, 25);
});

await check('bounds: more obligations than the cap → truncated + unavailable', async () => {
  const rows = Array.from({ length: 30 }, () => ({ accountNumber: ACC, verificationState: 'Completed', configuration: { regionCode: 'global', configurationType: 2 }, isRestricted: false }));
  const report = await R.collect(makeIo({ getObligations: async () => ({ content: rows }) }));
  assert.equal(report.obligations.truncated, true);
  assert.equal(report.obligations.status, 'unavailable');
  assert.equal(report.obligations.items.length, 25);
});

await check('wrong account after collection: findings withheld, never mixed', async () => {
  const report = await R.collect(makeIo({ getObligations: obligations109, getRoam: async () => roamViolation(), accountNumberAfter: async () => OTHER_ACC }));
  assert.equal(report.account.account_changed, true);
  assert.equal(report.service_lines.length, 0);
  assert.equal(report.obligations.items.length, 0);
  assert.equal(report.tickets.recent.length, 0);
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_changed']);
  assert.equal(report.account.account_number_after, OTHER_ACC);
});

await check('no signed-in account: nothing collected', async () => {
  const report = await R.collect(makeIo({ accountNumberBefore: null }));
  assert.ok(report.exceptions.some((e) => e.kind === 'account_unresolved'));
});

await check('multi-line account: every line enumerated with its own roam', async () => {
  const report = await R.collect(makeIo({
    listServiceLines: async () => list([normLine(SL1), normLine(SL2)]),
    getServiceLine: async (sl) => ({ content: rawLine(sl) }),
    getRoam: async (sl) => sl === SL1 ? roamViolation() : roamNone(),
  }));
  assert.equal(report.service_lines.length, 2);
  assert.equal(report.service_lines.find((l) => l.service_line_number === SL1).roam.status, 'ok');
  assert.equal(report.service_lines.find((l) => l.service_line_number === SL2).roam.status, 'empty');
  assert.equal(report.exceptions.filter((e) => e.kind === 'roam_restriction_violation').length, 1);
});

await check('incomplete service-line list is unavailable, not a definitive set', async () => {
  const report = await R.collect(makeIo({ listServiceLines: async () => list([normLine(SL1)], { complete: false }) }));
  assert.equal(report.sources.service_lines, 'unavailable');
});

await check('report is versioned, UTC-stamped, and routine states are not exceptions', async () => {
  const report = await R.collect(makeIo({
    getObligations: obligations109,
    getRoam: async () => roamNone(),
    getServiceLine: async (sl) => ({ content: rawLine(sl, { subscription: { productId: 'p', productDescription: 'x', active: true, isPaused: false, isSuspended: true, isStandby: false, endDate: daysAgo(-5), canChangeService: true } }) }),
  }));
  assert.equal(report.report_version, R.REPORT_VERSION);
  assert.ok(isUtcIso(report.generated_at));
  assert.equal(report.account.account_number, ACC);
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['verification_obligation_incomplete']);
});

// ---- INTEGRATION: subscription/data-block evidence through collect(io) -----
//
// The enrichment is additive: the report stays report_version 1 (the Hermes
// gate), the data pool is read only when a line names one, change-options is
// off by default, and a failed enrichment read never pulls the basic outcome.

const GB = 1_000_000_000;
// A Priority line that names a data pool (so the pool door is exercised).
const rawPriorityLine = (sl, poolId = 'DP-CY-0001') => rawLine(sl, {
  subscription: {
    productId: 'cy-lp-standard', productDescription: 'Local Priority 100GB', subscriptionClass: 'priority',
    subscriptionReferenceId: 'SUB-0001', dataPoolId: poolId, active: true, isPaused: false, isSuspended: false,
    isStandby: false, canChangeService: true, startDate: daysAgo(100), endDate: null,
  },
});
const poolPayloadFor = (poolId) => ({
  content: {
    dataPoolId: poolId, productId: 'cy-lp-standard', dataProductType: 'Priority', automaticTopUpEnabled: false,
    reservedDataBlocks: [{ topUpProductId: 'cy-block-50gb', reservedUnits: 2, dataPerTopUp: 50 * GB, dataUnitType: 'Bytes' }],
    dataBlocks: [{ topUpProductId: 'cy-block-50gb', topUpCount: 2, totalDataAmount: 100 * GB, dataUnitType: 'Bytes', dataBlockType: 'Recurring', startDate: '2026-10-01', expirationDate: '2026-11-01' }],
  },
});

await check('INTEGRATION: a pooled line derives nominal recurring, report stays version 1', async () => {
  let poolReads = 0;
  const report = await R.collect(makeIo({
    getServiceLine: async (sl) => ({ content: rawPriorityLine(sl) }),
    getDataPool: async (poolId) => { poolReads++; return poolPayloadFor(poolId); },
  }));
  assert.equal(report.report_version, 1, 'additive enrichment must NOT bump the report version (Hermes consumes v1)');
  const ev = report.service_lines[0].subscription_evidence;
  assert.ok(ev, 'the line carries subscription_evidence');
  assert.equal(ev.enrichment_status, 'collected');
  assert.equal(ev.data_pool.nominal_recurring_total_bytes, 100 * GB);
  assert.equal(ev.current.product_id, 'cy-lp-standard');
  assert.equal(poolReads, 1, 'exactly one pool read for one pooled line (bounded, no duplicate)');
});

await check('INTEGRATION: change-options is OFF by default — no extra per-line call', async () => {
  let changeOptionReads = 0;
  const report = await R.collect(makeIo({
    getServiceLine: async (sl) => ({ content: rawPriorityLine(sl) }),
    getDataPool: async (poolId) => poolPayloadFor(poolId),
    getChangeOptions: async () => { changeOptionReads++; return { content: { currentProduct: { productId: 'cy-lp-standard' }, changeOptions: [] } }; },
    // changeOptionsEnabled omitted → falsy → off
  }));
  assert.equal(changeOptionReads, 0, 'change-options must not be read unless explicitly enabled');
  assert.equal(report.service_lines[0].subscription_evidence.change_options.status, 'not_collected');
});

await check('INTEGRATION: a non-pooled line needs no pool read; evidence is not_applicable', async () => {
  let poolReads = 0;
  const report = await R.collect(makeIo({ getDataPool: async () => { poolReads++; return {}; } }));
  assert.equal(poolReads, 0, 'a line that names no pool triggers no pool read');
  assert.equal(report.service_lines[0].subscription_evidence.data_pool.status, 'not_applicable');
});

await check('INTEGRATION: a failed pool read never pulls the basic report to partial', async () => {
  const report = await R.collect(makeIo({
    getServiceLine: async (sl) => ({ content: rawPriorityLine(sl) }),
    getDataPool: async () => { throw new Error('HTTP 503'); },
  }));
  // the basic sources are all clean, so the outcome inputs stay complete...
  assert.equal(report.sources.service_lines, 'ok');
  assert.ok(!('data_pool' in report.sources), 'enrichment status is never raised into report.sources');
  // ...and the enrichment failure is recorded only inside the section (an HTTP
  // refusal maps to error; a timeout would map to unavailable — either way the
  // basic report is untouched).
  assert.equal(report.service_lines[0].subscription_evidence.data_pool.status, 'error');
  assert.equal(report.service_lines[0].subscription_evidence.data_pool.reason, 'http_503');
});

await check('INTEGRATION: two lines keep independent pools and allocations', async () => {
  const report = await R.collect(makeIo({
    listServiceLines: async () => list([normLine(SL1), normLine(SL2)]),
    getServiceLine: async (sl) => ({ content: rawPriorityLine(sl, sl === SL1 ? 'DP-A' : 'DP-B') }),
    getDataPool: async (poolId) => poolId === 'DP-A'
      ? poolPayloadFor('DP-A')
      : { content: { dataPoolId: 'DP-B', productId: 'cy-lp-standard', dataProductType: 'Priority', reservedDataBlocks: [{ topUpProductId: 'cy-block-500gb', reservedUnits: 1, dataPerTopUp: 500 * GB, dataUnitType: 'Bytes' }], dataBlocks: [] } },
  }));
  const byId = Object.fromEntries(report.service_lines.map((l) => [l.service_line_number, l.subscription_evidence]));
  assert.equal(byId[SL1].data_pool.nominal_recurring_total_bytes, 100 * GB);
  assert.equal(byId[SL2].data_pool.nominal_recurring_total_bytes, 500 * GB);
});

await check('INTEGRATION: an account change during async reads still withholds everything', async () => {
  const report = await R.collect(makeIo({
    getServiceLine: async (sl) => ({ content: rawPriorityLine(sl) }),
    getDataPool: async (poolId) => poolPayloadFor(poolId),
    accountNumberAfter: async () => OTHER_ACC, // switched under the run
  }));
  assert.equal(report.account.account_changed, true);
  assert.deepEqual(report.exceptions.map((e) => e.kind), ['account_changed']);
  assert.equal(report.service_lines.length, 0, 'no line evidence survives an account change');
});

// ---- device alerts and account suspensions (owner, 2026-11-20) -------------
//
// Additive, like the subscription evidence: report_version stays 1, the reads
// are the diagnostics report's own doors, and neither ever moves
// `report.sources` — a failed read cannot pull the basic report to partial.

const UT = '0a0a0a0a-0b0b0b0b-0c0c0c0c'; // rawLine's one terminal
const nsAgo = (ms) => (NOW - ms) * 1e6;
const telemetryOf = (alertCodes, reportedAtNs = nsAgo(60000)) => ({
  data: {
    values: [['u', reportedAtNs, 'ut' + UT, 0, 40, 0.5, 3600, '2026.10.17.cr89322.1', alertCodes]],
    columnNamesByDeviceType: { u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'PingDropRateAvg', 'PingLatencyMsAvg', 'ObstructionPercentTime', 'Uptime', 'RunningSoftwareVersion', 'ActiveAlerts'] },
  },
  metadata: { enums: { AlertsByDeviceType: { u: { 55: 'disabled_no_active_service_line', 61: 'disabled_roam_restricted', 97: 'data_overage_rate_limited', 12: 'thermal_throttle' }, r: {} } } },
});
const kinds = (report) => report.exceptions.map((e) => e.kind);

await check('device alerts: a disabled dish is read, named and dated; the report state is unchanged', async () => {
  const asked = [];
  const report = await R.collect(makeIo({ getTelemetry: async (ids) => { asked.push(ids); return telemetryOf([61, 12]); } }));
  assert.deepEqual(asked, [['ut' + UT]], 'the telemetry door was not asked for the line\'s one dish');
  const t = report.service_lines[0].device_telemetry;
  assert.equal(t.status, 'ok');
  assert.equal(t.device_id, 'ut' + UT);
  assert.deepEqual(t.alert_keys, ['disabled_roam_restricted', 'thermal_throttle']);
  assert.deepEqual(t.disabling_alerts, ['disabled_roam_restricted']);
  assert.equal(t.fresh, true);
  assert.ok(isUtcIso(t.reported_at));
  assert.equal(t.rate_limited, false);
  const e = report.exceptions.find((x) => x.kind === 'device_disabling_alert');
  assert.deepEqual(e.alerts, ['disabled_roam_restricted']);
  assert.equal(e.current, true);
  assert.equal(report.report_version, 1);
  assert.equal(report.sources.service_lines, 'ok');
  assert.ok(!Object.keys(report.sources).some((k) => /telemetry|suspension/.test(k)), 'an additive read reached report.sources');
});

await check('device alerts: rate limited and silent dishes are findings; a healthy dish is none (control)', async () => {
  const limited = await R.collect(makeIo({ getTelemetry: async () => telemetryOf([97]) }));
  assert.deepEqual(kinds(limited), ['device_rate_limited']);
  const silent = await R.collect(makeIo({ getTelemetry: async () => telemetryOf([55], nsAgo(72 * 3600000)) }));
  assert.deepEqual(kinds(silent), ['device_disabling_alert', 'device_telemetry_stale']);
  assert.equal(silent.exceptions[0].current, false, 'a 72-hour-old alert was presented as now');
  // An undated reading is no more "now" than an old one.
  const undated = await R.collect(makeIo({ getTelemetry: async () => telemetryOf([], 'not-a-number') }));
  assert.equal(undated.service_lines[0].device_telemetry.fresh, null);
  assert.deepEqual(kinds(undated), ['device_telemetry_stale']);
  const healthy = await R.collect(makeIo({ getTelemetry: async () => telemetryOf([]) }));
  assert.deepEqual(kinds(healthy), []);
  assert.deepEqual(healthy.service_lines[0].device_telemetry.alert_keys, []);
});

await check('device alerts: a failed or empty telemetry read is said in the section, never as "no alerts"', async () => {
  for (const [getTelemetry, status] of [
    [async () => { throw new Error('HTTP 503'); }, 'error'],
    [async () => { throw new Error('timeout'); }, 'unavailable'],
    [async () => ({ data: { values: [], columnNamesByDeviceType: { u: [] } } }), 'unavailable'],
  ]) {
    const report = await R.collect(makeIo({ getTelemetry }));
    const t = report.service_lines[0].device_telemetry;
    assert.equal(t.status, status, status);
    assert.equal(t.alert_keys, undefined, `${status}: alerts invented`);
    assert.equal(report.sources.service_lines, 'ok', `${status}: the basic report moved`);
    assert.deepEqual(kinds(report), [], `${status}: a finding from nothing read`);
  }
  // A line with two terminals names no single dish: nothing is asked.
  let called = false;
  const two = await R.collect(makeIo({
    getServiceLine: async (sl) => ({ content: rawLine(sl, { userTerminals: [{ userTerminalId: UT, active: true }, { userTerminalId: '1a1a1a1a-1b1b1b1b-1c1c1c1c', active: true }] }) }),
    getTelemetry: async () => { called = true; return telemetryOf([61]); },
  }));
  assert.equal(two.service_lines[0].device_telemetry.status, 'no_device');
  assert.equal(called, false);
  // Without the door (an older caller), the section is simply absent.
  assert.equal('device_telemetry' in (await R.collect(makeIo())).service_lines[0], false);
});

await check('account suspensions: each category is a finding; none, or an unreadable read, is not', async () => {
  const suspended = await R.collect(makeIo({ getSuspensions: async () => ({ content: { activeSuspensionCategories: [2, 'Payment overdue'] } }) }));
  assert.equal(suspended.account_suspensions.status, 'ok');
  assert.equal(suspended.account_suspensions.items.length, 2);
  assert.deepEqual(kinds(suspended), ['account_suspension', 'account_suspension']);
  assert.equal(suspended.exceptions[1].text, 'Payment overdue');
  const none = await R.collect(makeIo({ getSuspensions: async () => ({ content: { activeSuspensionCategories: [0] } }) }));
  assert.equal(none.account_suspensions.status, 'empty');
  assert.deepEqual(kinds(none), []);
  const failed = await R.collect(makeIo({ getSuspensions: async () => { throw new Error('HTTP 403'); } }));
  assert.equal(failed.account_suspensions.status, 'error');
  assert.deepEqual(kinds(failed), []);
  assert.equal(failed.sources.service_lines, 'ok');
  // A withheld report carries no suspension either.
  const moved = await R.collect(makeIo({ getSuspensions: async () => ({ content: { activeSuspensionCategories: [2] } }), accountNumberAfter: async () => OTHER_ACC }));
  assert.equal('account_suspensions' in moved, false, 'a withheld report kept the account\'s suspensions');
});

if (failures.length > 0) {
  console.log(`\n${failures.length} case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
