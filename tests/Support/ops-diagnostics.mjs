/*
 * «تشخيص الحساب» — the comprehensive diagnostics builder and classifier,
 * executed rather than read.
 *
 * Every fixture here is SANITIZED: fake account/service-line/device ids and
 * invented names, carrying only the response STRUCTURE verified against the
 * real captures of M1951, 1359 and 1358 (2026-10-28). No cookie, header, token
 * or customer datum from a session is reproduced.
 *
 * The three cases it must get right, and keep apart:
 *   - M1951: subscription active, every registration Completed, yet the dish
 *     alert is `disabled_account_disabled` — the contradiction must surface as
 *     its own finding, not be hidden by "Active".
 *   - 1359: a roam restriction ENFORCED (`ViolatingRoamRestriction`, 54/30 days,
 *     `disablementReason` 1), subscription still "active"; the dish telemetry
 *     72 hours stale, so the device-disabled reading is kept but marked not
 *     current.
 *   - 1358: a roam restriction only APPROACHING (`PendingRoamRestriction`,
 *     10 of 30 days left), the service working.
 *
 * It shares the Starlink field parsers with the LEVANT panel (provider-reads),
 * reads only through injected functions, and classifies purely.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 * argv: <path to the extension directory>
 */
import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
// The integration half needs the REAL list normalizer and its dependency, so
// the service-line contract mismatch that would drop every line cannot recur.
await import(pathToFileURL(path.join(dir, 'ops/device-identity.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/provider-snapshot.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/provider-reads.js')).href);
await import(pathToFileURL(path.join(dir, 'ops/diagnostics-report.js')).href);
const D = globalThis.OPS_DIAGNOSTICS;
const R = globalThis.OPS_PROVIDER_READS;
const SNAP = globalThis.OPS_PROVIDER_SNAPSHOT;
assert.ok(D && typeof D.collect === 'function' && typeof D.classify === 'function', 'diagnostics-report.js did not publish OPS_DIAGNOSTICS');
assert.ok(R && typeof R.roamRestriction === 'function', 'provider-reads.js did not publish the shared parsers');
assert.ok(SNAP && typeof SNAP.listServiceLines === 'function', 'provider-snapshot.js did not publish listServiceLines');

const failures = [];
let passed = 0;
async function check(name, fn) {
  try { await fn(); passed++; console.log(`  ok   ${name}`); }
  catch (e) { failures.push(name); console.log(`  FAIL ${name}: ${e.message}`); }
}

const NOW = Date.parse('2026-10-28T15:00:00Z');
const ago = (ms) => new Date(NOW - ms).toISOString();
const kindsWithEffect = (report) => report.conditions.map((c) => c.kind + '/' + c.effect + (c.confirmed === false ? '(uncertain)' : ''));
const has = (report, kind) => report.conditions.some((c) => c.kind === kind);

// Raw Starlink shapes, as the live captures carried them (sanitized ids). The
// device id must be the valid 8-8-8 hex a user-terminal id is, and the service
// line's terminal and the telemetry row must carry the SAME one.
const UT_D = '31c01082-41303801-19ba6155';
const rawLineDetail = (sl, sub, over = {}) => ({ content: { serviceLineNumber: sl, accountReferenceId: 'ACC-D', status: over.status ?? 0, networkStatus: 0, userTerminals: [{ userTerminalId: over.ut || UT_D, active: true }], subscription: sub } });
const rawRoam = (c) => ({ content: c });
const rawObligations = (rows) => ({ content: rows });
const rawSuspensions = (cats) => ({ content: { activeSuspensionCategories: cats } });
const telemetryPayload = (ut, alertCodes, reportedAtNs, enumU = { 55: 'disabled_no_active_service_line', 95: 'disabled_account_disabled', 97: 'data_overage_rate_limited' }) => ({
  data: {
    values: [['u', reportedAtNs, 'ut' + ut, 0.02, 0.02, 0, 40, 0, 84, 1, '2026.10.17.cr89322.1', 'SY', false, alertCodes]],
    columnNamesByDeviceType: { u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'DownlinkThroughput', 'UplinkThroughput', 'PingDropRateAvg', 'PingLatencyMsAvg', 'ObstructionPercentTime', 'Uptime', 'SignalQuality', 'RunningSoftwareVersion', 'CountryCode', 'InTerritorialWaters', 'ActiveAlerts'] },
  },
  metadata: { enums: { AlertsByDeviceType: { u: enumU, r: {} } } },
});
const nsAt = (ms) => (NOW - ms) * 1e6;

// One-line account with one device, built from concise per-case facts: the
// service line id, its subscription, its roam content (null = none), the one
// device's ut + alert codes + how long ago it reported, plus account-level
// obligations and suspensions. Any field can be overridden.
const DEFAULT_OBLIGATIONS = [{ verificationState: 'Completed', configuration: { regionCode: 'global', configurationType: 2 }, verificationDeadlineDate: '2026-10-21T19:03:55Z', isRestricted: false }];
const account = (lines, over = {}) => ({
  now: NOW,
  extensionVersion: '0.14.0',
  accountNumberBefore: 'ACC-D',
  accountNumberAfter: async () => 'ACC-D',
  logins: ['company-login@shamstar.site'],
  // The real normalized contract: {ok, lines:[{service_line_id, account_reference_id}], complete}.
  listServiceLines: async () => ({ ok: true, lines: lines.map((l) => ({ service_line_id: l.sl, account_reference_id: 'ACC-D' })), complete: true }),
  getServiceLine: async (sl) => { const l = lines.find((x) => x.sl === sl); return rawLineDetail(sl, l.sub, { status: l.status, ut: l.ut }); },
  getRoam: async (sl) => { const l = lines.find((x) => x.sl === sl); return { content: l.roam || null }; },
  getTelemetry: async (ids) => { const l = lines.find((x) => 'ut' + x.ut === ids[0]); return telemetryPayload(l.ut, l.alerts || [], nsAt((l.reportedMsAgo ?? 5 * 60 * 1000))); },
  getObligations: async () => rawObligations(over.obligations || DEFAULT_OBLIGATIONS),
  getSuspensions: async () => rawSuspensions(over.suspensions || []),
  ...over,
});
// One-line account, the common case.
const makeIo = (over = {}) => account([{ sl: 'SL-D', ut: UT_D, sub: { active: true }, roam: null, alerts: [] }], over);

// ---- the three observed cases ---------------------------------------------

const UT_M = 'aaaa1111-bbbb2222-cccc3333';
const UT_9 = 'dddd4444-eeee5555-ffff6666';
const UT_8 = '11112222-33334444-55556666';

await check('M1951: subscription active, registration Completed, dish alert disabled → the contradiction is its own finding', async () => {
  const report = await D.collect(account([{ sl: 'SL-M', ut: UT_M, sub: { active: true, disablementReason: null, endDate: null }, roam: null, alerts: [95], reportedMsAgo: 5 * 60 * 1000 }]));
  assert.equal(report.starlink_summary.account_effect, 'disabling_now');
  assert.equal(report.service_lines[0].service_effect, 'disabling_now');
  assert.ok(has(report, 'registration_complete'), 'the Completed registration must be kept');
  assert.ok(report.conditions.some((c) => c.kind === 'device_reports_disabled' && c.alert === 'disabled_account_disabled' && c.confirmed === true));
  assert.ok(has(report, 'disabled_despite_complete_registration'), 'the contradiction must be flagged for review');
  // "Active" never stands alone: the subscription is active AND a disabling condition exists.
  assert.equal(report.service_lines[0].subscription.active, true);
});

await check('1359: travel allowance exhausted, enforced, subscription active, stale telemetry marked', async () => {
  const report = await D.collect(account([{ sl: 'SL-9', ut: UT_9, status: 3,
    sub: { active: true, disablementReason: 1, endDate: '2026-11-25T00:00:00+00:00', canResumeService: true },
    roam: { result: 'ViolatingRoamRestriction', notificationType: null, currentRegionCode: 'SY', travelAllowanceDaysUsed: 54, internationalTravelAllowanceDays: 30, checkAgainInDays: null, disablementReason: 1 },
    alerts: [55], reportedMsAgo: 72 * 3600 * 1000 }]));
  assert.equal(report.starlink_summary.account_effect, 'disabling_now');
  assert.ok(report.conditions.some((c) => c.kind === 'travel_allowance_exhausted' && c.effect === 'restricting_now' && c.days_used === 54 && c.allowance_days === 30));
  assert.ok(has(report, 'subscription_disabled'));
  assert.ok(has(report, 'service_ending'));
  // The 72-hour-old dish alert is kept but NOT presented as current.
  assert.ok(report.conditions.some((c) => c.kind === 'device_reports_disabled' && c.confirmed === false));
  assert.ok(report.conditions.some((c) => c.kind === 'telemetry_stale' && c.hours === 72));
  // Active subscription does not mean unrestricted.
  assert.equal(report.service_lines[0].subscription.active, true);
});

await check('1358: an upcoming restriction only — the service is operating', async () => {
  const report = await D.collect(account([{ sl: 'SL-8', ut: UT_8, sub: { active: true, disablementReason: null, endDate: null },
    roam: { result: 'PendingRoamRestriction', notificationType: 'PendingTravelAllowance', currentRegionCode: 'SY', travelAllowanceDaysUsed: 20, internationalTravelAllowanceDays: 30, checkAgainInDays: 10, disablementReason: null },
    alerts: [], reportedMsAgo: 5 * 60 * 1000 }]));
  assert.equal(report.starlink_summary.account_effect, 'upcoming');
  assert.equal(report.service_lines[0].service_effect, 'upcoming');
  const up = report.conditions.find((c) => c.kind === 'travel_restriction_upcoming');
  assert.ok(up && up.days_remaining === 10 && up.allowance_days === 30);
  // No current restriction, no disabling condition established by the data.
  assert.equal(has(report, 'travel_allowance_exhausted'), false);
  assert.equal(has(report, 'subscription_disabled'), false);
  assert.equal(has(report, 'device_reports_disabled'), false);
});

// ---- account-level conditions, partial, stale, multi-line -----------------

await check('an account suspension disables every line, named by its category', async () => {
  const report = await D.collect(makeIo({ getSuspensions: async () => rawSuspensions([1]) }));
  assert.ok(report.conditions.some((c) => c.kind === 'account_suspension' && c.suspension_kind === 'billing' && c.effect === 'disabling_now'));
  assert.equal(report.starlink_summary.account_effect, 'disabling_now');
  assert.equal(report.service_lines[0].service_effect, 'disabling_now');
});

await check('a source that cannot be read leaves the effect unknown, never operational, and the report is partial', async () => {
  const report = await D.collect(makeIo({ getRoam: async () => { throw new Error('connection reset'); } }));
  assert.equal(report.sources['roam:SL-D'], 'unavailable');
  assert.ok(report.service_lines[0].unreadable_sources.includes('roam:SL-D'));
  // The line's effect is unknown because a source it needed could not be read.
  assert.equal(report.service_lines[0].service_effect, 'unknown');
});

await check('an HTTP refusal is error, a timeout is unavailable — both partial, never complete', async () => {
  const refused = await D.collect(makeIo({ getObligations: async () => { throw new Error('HTTP 403'); } }));
  assert.equal(refused.sources.obligations, 'error');
  const timedOut = await D.collect(makeIo({ getSuspensions: async () => { throw new Error('signal timed out'); } }));
  assert.equal(timedOut.sources.suspensions, 'unavailable');
});

await check('a device that reported recently is not stale, and a disabling alert from it is confirmed', async () => {
  const report = await D.collect(account([{ sl: 'SL-D', ut: UT_D, sub: { active: true }, roam: null, alerts: [95], reportedMsAgo: 10 * 60 * 1000 }]));
  assert.ok(report.conditions.some((c) => c.kind === 'device_reports_disabled' && c.confirmed === true));
  assert.equal(has(report, 'telemetry_stale'), false);
});

await check('two service lines are judged independently, each with its own effect', async () => {
  const report = await D.collect(account([
    { sl: 'SL-A', ut: 'a1a1a1a1-b2b2b2b2-c3c3c3c3', sub: { active: true }, roam: { result: 'ViolatingRoamRestriction', disablementReason: 1, travelAllowanceDaysUsed: 40, internationalTravelAllowanceDays: 30, currentRegionCode: 'SY' }, alerts: [] },
    { sl: 'SL-B', ut: 'd4d4d4d4-e5e5e5e5-f6f6f6f6', sub: { active: true }, roam: null, alerts: [] },
  ]));
  const a = report.service_lines.find((l) => l.service_line_number === 'SL-A');
  const b = report.service_lines.find((l) => l.service_line_number === 'SL-B');
  // SL-A's roam violation RESTRICTS the line; only a subscription/device
  // disablement or an account suspension DISABLES it — kept apart.
  assert.equal(a.service_effect, 'restricting_now');
  assert.equal(b.service_effect, 'operational');
});

await check('an account that changed under the run is withheld', async () => {
  const report = await D.collect(makeIo({ accountNumberAfter: async () => 'ACC-OTHER' }));
  assert.equal(report.account.account_changed, true);
});

await check('no signed-in account is an error, not an empty "all clear"', async () => {
  const report = await D.collect(makeIo({ accountNumberBefore: null }));
  assert.equal(report.account.account_changed, true);
  assert.equal(report.service_lines.length, 0);
});

await check('the report is kinded, versioned and account-bound, and names its sources', async () => {
  const report = await D.collect(makeIo());
  assert.equal(report.report_kind, 'levant_ops_diagnostics');
  assert.equal(report.report_version, D.REPORT_VERSION);
  assert.equal(report.account.account_number, 'ACC-D');
  assert.equal(report.sources.obligations, 'ok');
  assert.equal(report.sources['line:SL-D'], 'ok');
  assert.equal(report.sources['roam:SL-D'], 'empty');
});

// ---- the classifier, directly, on the shared-parser outputs ---------------

await check('classify keeps every finding; the strongest effect wins the summary, none is lowered', () => {
  const v = D.classify({
    account: { number: 'ACC-D' },
    obligations: [{ state: 'Completed', done: true, restricted: false, type: 2, region: 'global' }],
    suspensions: [],
    now: NOW,
    service_lines: [{
      service_line_number: 'SL-D',
      subscription: { active: true, disablement_reason: 1, end_date: '2026-11-25T00:00:00Z' },
      line_status_code: 3,
      roam: R.roamRestriction(rawRoam({ result: 'ViolatingRoamRestriction', disablementReason: 1, travelAllowanceDaysUsed: 54, internationalTravelAllowanceDays: 30, currentRegionCode: 'SY' })),
      devices: [{ device_id: 'utX', dish: { reportedAt: ago(72 * 3600 * 1000), alertKeys: ['disabled_no_active_service_line'] } }],
    }],
  });
  assert.equal(v.account_effect, 'disabling_now');
  assert.equal(v.line_effects['SL-D'], 'disabling_now');
  // Both the restricting and the disabling finding are present — not collapsed.
  const kinds = v.conditions.map((c) => c.kind);
  assert.ok(kinds.includes('travel_allowance_exhausted') && kinds.includes('subscription_disabled') && kinds.includes('telemetry_stale'));
});

await check('isDisablingAlertKey matches the disabled_* family and not the rate-limit alert', () => {
  assert.equal(D.isDisablingAlertKey('disabled_account_disabled'), true);
  assert.equal(D.isDisablingAlertKey('disabled_no_active_service_line'), true);
  assert.equal(D.isDisablingAlertKey('data_overage_rate_limited'), false);
  assert.equal(D.isDisablingAlertKey('mast_not_vertical'), false);
});

// ---- review corrections (PR #88) ------------------------------------------

// #1: the REAL production adapter, not an injected array. listServiceLines
// returns {ok, lines, complete} with service_line_id — a successful list must
// never be read as empty, and its lines must be diagnosed.
await check('the real listServiceLines normalizer is consumed — a returned line is diagnosed, not dropped', async () => {
  const SL = 'SL-9000001-11111-11';
  const raw = { serviceLineNumber: SL, accountReferenceId: 'ACC-D', userTerminals: [{ userTerminalId: UT_D, active: true }], subscription: { active: true } };
  // Paginated raw pages, exactly as provider-snapshot normalizes them.
  const get = async (url) => {
    if (url.includes('/service-lines')) return { content: { results: [raw], isLastPage: true } };
    if (url.includes('/service-line/')) return { content: raw };
    return { content: null };
  };
  const report = await D.collect(account([{ sl: SL, ut: UT_D, sub: { active: true }, roam: null, alerts: [] }], {
    listServiceLines: () => SNAP.listServiceLines(get),
    getServiceLine: () => get(`/service-line/${SL}`),
  }));
  assert.equal(report.sources.service_lines, 'ok');
  assert.equal(report.service_lines.length, 1, 'the returned line was dropped — the contract mismatch recurred');
  assert.equal(report.service_lines[0].service_line_number, SL);
});

// #1: a list owned by another account withholds; an incomplete read is partial,
// not a clean empty; a failed discovery is error, not operational.
await check('discovery that is foreign, incomplete or failed never reads as a clean empty account', async () => {
  const foreign = await D.collect(makeIo({ listServiceLines: async () => ({ ok: true, complete: true, lines: [{ service_line_id: 'SL-X', account_reference_id: 'ACC-OTHER' }] }) }));
  assert.equal(foreign.account.account_changed, true, 'a foreign-owned list was not withheld');
  const incomplete = await D.collect(makeIo({ listServiceLines: async () => ({ ok: true, complete: false, lines: [] }) }));
  assert.equal(incomplete.sources.service_lines, 'unavailable');
  assert.equal(incomplete.starlink_summary.account_effect, 'unknown', 'an unfinished list read as operational');
  const failed = await D.collect(makeIo({ listServiceLines: async () => ({ ok: false, reason: 'http_503' }) }));
  assert.equal(failed.sources.service_lines, 'error');
  assert.equal(failed.starlink_summary.account_effect, 'unknown');
});

// #2: a stale or undated disabling alert is kept as evidence but does NOT make
// the line disabled now.
await check('a stale or undated disabling alert is uncertain evidence, never a current disablement', async () => {
  const stale = await D.collect(account([{ sl: 'SL-D', ut: UT_D, sub: { active: true }, roam: null, alerts: [55], reportedMsAgo: 72 * 3600 * 1000 }]));
  const staleDisabled = stale.conditions.find((c) => c.kind === 'device_reports_disabled');
  assert.equal(staleDisabled.confirmed, false);
  assert.equal(staleDisabled.effect, 'unknown', 'a stale alert still claimed disabling_now');
  assert.notEqual(stale.service_lines[0].service_effect, 'disabling_now', 'a line was disabled now on a 72h-old alert alone');
  assert.ok(stale.conditions.some((c) => c.kind === 'telemetry_stale' && c.hours === 72));
  // Undated: no reportedAt at all → never fresh, never current.
  const undated = await D.collect(account([{ sl: 'SL-D', ut: UT_D, sub: { active: true }, roam: null, alerts: [95] }], {
    getTelemetry: async () => ({ data: { values: [['u', 'not-a-number', 'ut' + UT_D, 84, [95]]], columnNamesByDeviceType: { u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'Uptime', 'ActiveAlerts'] } }, metadata: { enums: { AlertsByDeviceType: { u: { 95: 'disabled_account_disabled' }, r: {} } } } }),
  }));
  const undatedDisabled = undated.conditions.find((c) => c.kind === 'device_reports_disabled');
  assert.equal(undatedDisabled.confirmed, false);
  assert.notEqual(undated.service_lines[0].service_effect, 'disabling_now');
  assert.ok(undated.conditions.some((c) => c.kind === 'telemetry_stale' && c.hours === null), 'undated telemetry was not flagged');
  // And the contradiction must NOT fire on an unconfirmed (undated) alert 95.
  assert.equal(has(undated, 'disabled_despite_complete_registration'), false, 'the contradiction fired on an unconfirmed alert');
});

// #4: the registration contradiction is specific to alert 95, not any disable.
await check('the registration contradiction fires only for disabled_account_disabled, not other disables', async () => {
  const other = await D.collect(account([{ sl: 'SL-D', ut: UT_D, sub: { active: true }, roam: null, alerts: [55], reportedMsAgo: 5 * 60 * 1000 }]));
  assert.ok(has(other, 'device_reports_disabled'));
  assert.equal(has(other, 'disabled_despite_complete_registration'), false, 'a no-service-line disable was labelled a registration contradiction');
  const acct = await D.collect(account([{ sl: 'SL-D', ut: UT_D, sub: { active: true }, roam: null, alerts: [95], reportedMsAgo: 5 * 60 * 1000 }]));
  assert.ok(has(acct, 'disabled_despite_complete_registration'), 'the real M1951 contradiction was not raised');
});

// #5: an unverifiable final identity withholds — never a silent substitution.
await check('a final account check that throws or returns null withholds, not a false "unchanged"', async () => {
  const threw = await D.collect(makeIo({ accountNumberAfter: async () => { throw new Error('HTTP 500'); } }));
  assert.equal(threw.account.account_changed, true, 'a thrown after-check was read as unchanged');
  assert.equal(threw.starlink_summary.account_effect, 'unknown');
  const nulled = await D.collect(makeIo({ accountNumberAfter: async () => null }));
  assert.equal(nulled.account.account_changed, true, 'a null after-check was read as unchanged');
});

// ---- review round 2 (PR #88): a 200 with an unreadable body is not "empty" --

// A malformed account source (200, shape the parser cannot read) is UNREADABLE,
// not a clean empty — and a genuinely empty response keeps its meaning.
await check('a malformed account source is unreadable, never a clean empty; a genuine empty stays operational', async () => {
  const badObl = await D.collect(makeIo({ getObligations: async () => ({ content: { notAList: true } }) }));
  assert.equal(badObl.sources.obligations, 'unreadable', 'a malformed obligations body passed as empty');
  assert.equal(badObl.starlink_summary.account_effect, 'unknown', 'a malformed obligations read as a healthy account');
  assert.deepEqual(badObl.account_conditions.registrations, [], 'an unreadable obligations invented registration rows');
  const badSusp = await D.collect(makeIo({ getSuspensions: async () => ({ content: { noCategories: 1 } }) }));
  assert.equal(badSusp.sources.suspensions, 'unreadable', 'a malformed suspensions body passed as empty');
  assert.equal(badSusp.starlink_summary.account_effect, 'unknown');
  // Control: a GENUINELY empty response is a real "all clear" — unchanged.
  const empty = await D.collect(makeIo({ getObligations: async () => ({ content: [] }), getSuspensions: async () => rawSuspensions([]) }));
  assert.equal(empty.sources.obligations, 'empty');
  assert.equal(empty.sources.suspensions, 'empty');
  assert.equal(empty.starlink_summary.account_effect, 'operational', 'a genuine empty was wrongly made unknown');
});

// A line KNOWN from the discovery list, whose detail comes back 200-without-content,
// is partial and unknown — not a clean operational line.
await check('a discovered line with unreadable detail is partial and unknown, never a clean operational line', async () => {
  const report = await D.collect(makeIo({ getServiceLine: async () => ({ content: null }) }));
  assert.equal(report.sources['line:SL-D'], 'unreadable', 'a 200 with no line content passed as empty');
  assert.ok(report.service_lines[0].unreadable_sources.includes('line:SL-D'));
  assert.equal(report.service_lines[0].subscription, null);
  assert.equal(report.service_lines[0].service_effect, 'unknown', 'an unread line classified operational');
  assert.equal(report.starlink_summary.account_effect, 'unknown');
});

// A device Starlink's own line document names, whose telemetry comes back
// 200-but-unreadable, is partial and unknown — not confirmed healthy.
await check('a known device with unreadable telemetry is partial and unknown, not confirmed healthy', async () => {
  const report = await D.collect(makeIo({ getTelemetry: async () => ({ data: null }) }));
  assert.equal(report.sources['telemetry:ut' + UT_D], 'unreadable', 'a 200 with no telemetry passed as empty');
  assert.ok(report.service_lines[0].unreadable_sources.includes('telemetry:ut' + UT_D));
  assert.equal(report.service_lines[0].devices.length, 0, 'a device entry was fabricated from an unreadable answer');
  assert.equal(report.service_lines[0].service_effect, 'unknown', 'a device we could not read was treated as healthy');
});

// An identity change withholds ALL account-scoped data — even disabling detail
// gathered before the mismatch — so a changed session cannot surface another
// account's diagnostic JSON.
await check('an identity change withholds ALL account-scoped data — lines, conditions, source map and logins', async () => {
  const report = await D.collect(account([{ sl: 'SL-9', ut: UT_9, sub: { active: true, disablementReason: 1 }, roam: null, alerts: [95], reportedMsAgo: 5 * 60 * 1000 }], { accountNumberAfter: async () => 'ACC-OTHER' }));
  assert.equal(report.account.account_changed, true);
  assert.equal(report.account.account_number_after, 'ACC-OTHER');
  assert.equal(report.starlink_summary.account_effect, 'unknown');
  assert.equal(report.service_lines.length, 0, 'withheld report still carried service-line detail');
  assert.deepEqual(report.account_conditions, { registrations: [], suspension_categories: [] });
  assert.deepEqual(report.conditions, []);
  assert.deepEqual(report.sources, {}, 'withheld report still carried the per-line/device source map');
  assert.deepEqual(report.account.signed_in_logins, []);
  assert.equal(report.account.account_number, 'ACC-D', 'the before-account number is the one identifier kept');
});

// ---- review round 3 (PR #88): a null parse is not always a confirmed absence -

// roam: a confirmed "no restriction" is Starlink answering {content: null}; a
// null parse for any OTHER reason is a shape we could not read.
await check('a malformed roam is unreadable, but a true {content:null} is a confirmed no-restriction', async () => {
  const bad = await D.collect(makeIo({ getRoam: async () => ({ notContent: 1 }) }));
  assert.equal(bad.sources['roam:SL-D'], 'unreadable', 'a malformed roam passed as no-restriction');
  assert.ok(bad.service_lines[0].unreadable_sources.includes('roam:SL-D'));
  assert.equal(bad.service_lines[0].service_effect, 'unknown', 'a line read operational on an unreadable roam');
  // Control: the legitimate "no restriction" shape stays empty / operational.
  const none = await D.collect(makeIo({ getRoam: async () => ({ content: null }) }));
  assert.equal(none.sources['roam:SL-D'], 'empty');
  assert.equal(none.service_lines[0].service_effect, 'operational');
});

// A line detail must carry meaningful, identity-matched data — not merely be a
// truthy object.
await check('a present-but-empty line detail is unreadable; a mismatched detail is discarded; an inactive line is kept', async () => {
  const emptyObj = await D.collect(makeIo({ getServiceLine: async () => ({ content: {} }) }));
  assert.equal(emptyObj.sources['line:SL-D'], 'unreadable', 'an empty {} line detail passed as a read');
  assert.ok(emptyObj.service_lines[0].unreadable_sources.includes('line:SL-D'));
  assert.equal(emptyObj.service_lines[0].service_effect, 'unknown');
  assert.equal(emptyObj.service_lines[0].subscription, null);
  // A detail for a DIFFERENT line is discarded, never read as this line's.
  const foreign = await D.collect(makeIo({ getServiceLine: async () => ({ content: { serviceLineNumber: 'SL-OTHER', subscription: { active: true } } }) }));
  assert.equal(foreign.sources['line:SL-D'], 'unreadable', 'a mismatched detail was read as this line');
  assert.equal(foreign.service_lines[0].subscription, null, "another line's detail leaked into this line");
  // Control: a legitimately INACTIVE line (active:false) is a real read, kept.
  const inactive = await D.collect(account([{ sl: 'SL-D', ut: UT_D, sub: { active: false }, roam: null, alerts: [] }]));
  assert.equal(inactive.sources['line:SL-D'], 'ok', 'an inactive line was wrongly marked unreadable');
  assert.equal(inactive.service_lines[0].subscription.active, false);
});

console.log(failures.length ? `\n${failures.length} diagnostics case(s) failed` : `\n${passed} cases passed`);
process.exit(failures.length ? 1 : 0);
