/*
 * The workspace's provider reads, executed rather than read.
 *
 * Each parser turns one Starlink answer into the few fields the workspace
 * shows. What it must get right: a field the provider did not send is null,
 * never guessed; a document about another account says nothing; and personal
 * and payment data is narrowed HERE — a payment method is present or not, a
 * payment row carries no customer name, email, phone, card or processor id —
 * so no surface downstream can show what it was never handed.
 *
 * Fixtures are shaped like the live answers observed on starlink.com
 * (2026-10-02/03).
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
await import(pathToFileURL(path.join(dir, 'ops/provider-reads.js')).href);
const R = globalThis.OPS_PROVIDER_READS;
assert.ok(R, 'provider-reads.js did not publish OPS_PROVIDER_READS');

const failures = [];
let passed = 0;
async function check(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
}

const ACC = 'ACC-8550001-11111-12';

await check('one read asks each URL once, failures included; a new read asks again', async () => {
  const asked = [];
  const get = async (url) => { asked.push(url); if (url === '/bad') throw new Error('HTTP 500'); return { url }; };
  const read = R.createReader(get);
  await Promise.all([read('/a'), read('/a'), read('/b')]);
  await assert.rejects(read('/bad'));
  await assert.rejects(read('/bad'));
  assert.deepEqual(asked, ['/a', '/b', '/bad']);
  await R.createReader(get)('/a');
  assert.equal(asked.filter((u) => u === '/a').length, 2);
});

await check('every URL is a read Starlink\'s own pages make, and none names a write', async () => {
  const urls = [
    R.URLS.billingCycle, R.URLS.balances, R.URLS.paymentMethod, R.URLS.obligations, R.URLS.outages, R.URLS.contacts,
    R.URLS.currentUser, R.URLS.orders, R.URLS.suspensions(ACC), R.URLS.account(ACC), R.URLS.usage(ACC, 'SL-1-2'),
    R.URLS.payments(ACC), R.URLS.changeOptions('SL-1-2'),
  ];
  for (const url of urls) {
    assert.ok(url.startsWith('/api/'), url);
    assert.ok(!/update|resume|cancel|delete|purchase|confirm|submit|handle|telemetry\/external/i.test(url), `write-shaped: ${url}`);
  }
  // Identifiers are encoded, so a crafted one cannot reach another path.
  assert.equal(R.URLS.suspensions('ACC-1/../x'), '/api/accounts/v1/accounts/ACC-1%2F..%2Fx/active-suspension-categories');
});

await check('the billing cycle is the one Starlink publishes, for THIS account, and a broken one is nothing', () => {
  const doc = (c) => ({ content: c });
  assert.deepEqual(R.billingCycle(doc({ customerAccountId: ACC, previousDueDate: '2026-09-13T00:00:00', nextDueDate: '2026-10-13T00:00:00', billingDayOfMonth: 13 }), ACC),
    { start: '2026-09-13', end: '2026-10-12', paymentDue: '2026-09-13', billingDay: 13 });
  // The cycle crosses a month end the way the calendar does.
  assert.equal(R.billingCycle(doc({ previousDueDate: '2026-02-01', nextDueDate: '2026-03-01' })).end, '2026-02-28');
  // Arrays and result lists are the same document.
  assert.equal(R.billingCycle(doc([{ previousDueDate: '2026-09-13', nextDueDate: '2026-10-13' }])).start, '2026-09-13');
  assert.equal(R.billingCycle(doc({ results: [{ previousDueDate: '2026-09-13', nextDueDate: '2026-10-13' }] })).start, '2026-09-13');
  // Another account's cycle says nothing about this one.
  assert.equal(R.billingCycle(doc({ customerAccountId: 'ACC-9999999-99999-99', previousDueDate: '2026-09-13', nextDueDate: '2026-10-13' }), ACC), null);
  // No end, or an end not after the start: not a cycle.
  for (const bad of [{ previousDueDate: '2026-09-13', nextDueDate: null }, { previousDueDate: '2026-10-13', nextDueDate: '2026-09-13' }, { previousDueDate: 'soon', nextDueDate: '2026-10-13' }]) {
    const c = R.billingCycle(doc(bad));
    assert.deepEqual([c.start, c.end, c.paymentDue], [null, null, null], JSON.stringify(bad));
  }
  assert.equal(R.billingCycle(null), null);
  // A provider date is its day, never moved by a time zone.
  assert.equal(R.billingCycle(doc({ previousDueDate: '2026-09-13T23:30:00-05:00', nextDueDate: '2026-10-13T00:00:00' })).start, '2026-09-13');
});

await check('a balance is per currency, and only what Starlink states', () => {
  assert.deepEqual(R.balances({ content: { balances: [{ dueAmount: 95, customerLiability: 95, isoCurrencyCode: 'EUR' }, { dueAmount: 'x', isoCurrencyCode: 'USD' }, { dueAmount: 5, isoCurrencyCode: 'eur' }] } }),
    [{ amount: 95, currency: 'EUR' }]);
  assert.deepEqual(R.balances({ content: { balances: [] } }), []);
  assert.equal(R.balances({ content: {} }), null);
});

await check('a payment method is present or not — nothing about it leaves the parser', () => {
  const card = { content: { cardType: 'Visa', last4: '4242', cardholderName: 'HOLDER', expirationMonth: 1, paymentMethodId: 'pm_1' } };
  assert.equal(R.paymentMethodPresent(card), true);
  assert.equal(R.paymentMethodPresent({ content: null }), false);
  assert.equal(R.paymentMethodPresent({ content: {} }), false);
  assert.equal(R.paymentMethodPresent(null), null);
  assert.equal(R.paymentMethodPresent({}), null, 'an unreadable answer was read as "no method"');
  assert.equal(typeof R.paymentMethodPresent(card), 'boolean');
});

await check('suspension reasons are Starlink\'s list, as it states them', () => {
  assert.deepEqual(R.suspensions({ content: { activeSuspensionCategories: [] } }), []);
  // Described by Starlink itself: kept as its words.
  assert.deepEqual(R.suspensions({ content: { activeSuspensionCategories: ['PastDue', { description: 'Fraud review' }, { name: 'Legal' }, null] } }), [
    { kind: 'text', code: null, text: 'PastDue' },
    { kind: 'text', code: null, text: 'Fraud review' },
    { kind: 'text', code: null, text: 'Legal' },
  ]);
  assert.equal(R.suspensions({ content: {} }), null);
});

/*
 * Starlink's own enum (its client code, 2026-10-04): 0 default, 1 past-due
 * billing, 2 KYC, 3 manual, 4 unsigned letter of authorisation, -1 internal.
 * Its «disabled due to a billing issue» banner is includes(1). The numbers
 * used to be DROPPED here, so a billing suspension read as a bare «Suspended».
 */
await check('a billing suspension is Starlink\'s category 1, by number or by name, and nothing else', () => {
  const billing = R.suspensions({ content: { activeSuspensionCategories: [1] } });
  assert.deepEqual(billing, [{ kind: 'billing', code: 1, text: null }]);
  assert.equal(R.billingSuspended(billing), true);

  const others = R.suspensions({ content: { activeSuspensionCategories: [0, 2, 3, 4, -1, 9] } });
  assert.deepEqual(others.map((i) => i.kind), ['kyc', 'manual', 'loa', 'unknown', 'unknown'], 'Default is no suspension; an unnamed code is shown as one');
  assert.deepEqual(others.filter((i) => i.kind === 'unknown').map((i) => i.code), [-1, 9]);
  assert.equal(R.billingSuspended(others), false, 'another category read as billing');
  // Not a suspension, not a billing one: an empty list, a failed read, a word that merely mentions money.
  assert.equal(R.billingSuspended([]), false);
  assert.equal(R.billingSuspended(null), false);
  // A word is Starlink's text, never the field its banner reads — even the enum's own name.
  assert.equal(R.billingSuspended(R.suspensions({ content: { activeSuspensionCategories: ['Billing review', '1', 'PastDueBillingSuspension'] } })), false);
});

await check('data sharing reads Starlink\'s setting: 100 on, 200 off, anything else nothing', () => {
  assert.equal(R.dataSharing({ content: { dataSharingPreference: 100 } }), 'on');
  assert.equal(R.dataSharing({ content: { dataSharingPreference: 200 } }), 'off');
  assert.equal(R.dataSharing({ content: { results: [{ dataSharingPreference: '200' }] } }), 'off');
  assert.equal(R.dataSharing({ content: { dataSharingPreference: 150 } }), null);
  assert.equal(R.dataSharing({ content: {} }), null);
});

await check('a registration requirement is kept only while it needs attention, named only as Starlink names it', () => {
  // Shaped like the live answer (2026-10-03); Starlink's Settings printed this row as "Global · Travel · Required · 10/15/2026".
  const req = (state, extra = {}) => ({ accountNumber: ACC, configurationId: 7, verificationState: state, stateChangeReason: 'Extended Global Travel KYC deadline', verificationDeadlineDate: '2026-10-15T00:00:00+00:00', verificationExpiryDate: null, configuration: { regionCode: 'global', configurationType: 2, jsonSchema: '{"type":"object"}', uiSchema: '{}' }, isRestricted: false, ...extra });
  assert.deepEqual(R.obligations({ content: [req('Required')] }), [{ state: 'Required', type: 'travel', deadline: '2026-10-15', restricted: false }]);
  assert.deepEqual(R.obligations({ content: [req('Verified'), req('Approved'), req('Not Required')] }), []);
  // Restricted is attention whatever the state says.
  assert.equal(R.obligations({ content: [req('Verified', { isRestricted: true })] }).length, 1);
  // A type Starlink was never seen to name gets no guessed name.
  assert.equal(R.obligations({ content: [req('Required', { configuration: { configurationType: 9 } })] })[0].type, null);
  assert.equal(R.obligations({ content: {} }), null);
});

await check('allObligations keeps every row — Completed included — with its reason and type number (0.14.0)', () => {
  // M1951's live row (2026-10-28): Completed, global, type 2, not restricting.
  const row = (state, extra = {}) => ({ accountNumber: ACC, configurationId: -62, verificationState: state, stateChangeReason: null, verificationDeadlineDate: '2026-10-21T19:03:55.731473+00:00', verificationExpiryDate: null, configuration: { regionCode: 'global', configurationType: 2 }, isRestricted: false, ...extra });
  assert.deepEqual(R.allObligations({ content: [row('Completed')] }), [
    { state: 'Completed', state_change_reason: null, type: 2, region: 'global', deadline: '2026-10-21', expiry: null, restricted: false, done: true },
  ]);
  // A still-required one, and a restricting one, are kept and NOT marked done.
  const some = R.allObligations({ content: [row('Required', { stateChangeReason: 'Extended deadline' }), row('Verified', { isRestricted: true })] });
  assert.deepEqual(some.map((o) => [o.state, o.done, o.restricted, o.state_change_reason]), [['Required', false, false, 'Extended deadline'], ['Verified', true, true, null]]);
  assert.equal(R.allObligations({ content: {} }), null);
});

await check('roamRestriction keeps Starlink\'s enum whole — pending vs enforced, days, and the disablement flag (0.14.0)', () => {
  // 1358 (live, 2026-10-28): approaching, 20 of 30 days, not held.
  assert.deepEqual(R.roamRestriction({ content: { result: 'PendingRoamRestriction', notificationType: 'PendingTravelAllowance', currentRegionCode: 'SY', travelAllowanceDaysUsed: 20, internationalTravelAllowanceDays: 30, regulatoryRestrictionLimitDays: null, checkAgainInDays: 10, disablementReason: null } }),
    { result: 'PendingRoamRestriction', notification_type: 'PendingTravelAllowance', region: 'SY', days_used: 20, allowance_days: 30, days_remaining: 10, regulatory_limit_days: null, check_again_in_days: 10, disablement_reason: null });
  // 1359 (live): enforced, 54 of 30 days (an over-use), held (reason 1).
  const v = R.roamRestriction({ content: { result: 'ViolatingRoamRestriction', notificationType: null, currentRegionCode: 'sy', travelAllowanceDaysUsed: 54, internationalTravelAllowanceDays: 30, checkAgainInDays: null, disablementReason: 1 } });
  assert.deepEqual([v.result, v.region, v.days_remaining, v.disablement_reason], ['ViolatingRoamRestriction', 'SY', -24, 1]);
  // M1951 (live): content null means NO restriction — not a failure.
  assert.equal(R.roamRestriction({ content: null }), null);
  assert.equal(R.roamRestriction({}), null);
});

await check('usage is the CURRENT cycle\'s total — never the add-on line; priority only where the plan includes an allowance', () => {
  const now = Date.parse('2026-10-03T08:00:00Z');
  // An unlimited plan (live, 2026-10-03): the plan's data on a type 1 «Unlimited» line, Ocean Mode as the add-on.
  const unlimited = { content: {
    dataBuckets: [{ name: 'Roam Data' }, { name: 'Ocean Mode' }],
    overageProductSummaryLine: { isOptedIntoOverage: false, name: 'Ocean Mode', summaryLineType: 2, pricePerGB: 1.91, usageLimitGB: 0, consumedAmountGB: 0, isoCurrencyCode: 'EUR' },
    billingCyclesAnnotated: [
      { startDate: '2026-08-13T00:00:00+00:00', endDate: '2026-09-13T00:00:00+00:00', totalAmountGB: 500.5, dataUsageSummaryLines: [{ summaryLineType: 1, dataBucketIndex: 0, usageLimitGB: 0, consumedAmountGB: 500.5 }] },
      { startDate: '2026-09-13T00:00:00+00:00', endDate: '2026-10-13T00:00:00+00:00', totalAmountGB: 696.470360355, dataUsageSummaryLines: [{ summaryLineType: 1, dataBucketIndex: 0, usageLimitGB: 0, consumedAmountGB: 696.47 }] },
    ],
    servicePlan: { productId: 'roam-unl', usageLimitGB: 0 },
  } };
  assert.deepEqual(R.usage(unlimited, now), { usedGB: 696.470360355, priority: null, extra: { name: 'Ocean Mode', on: false, pricePerGB: 1.91, currency: 'EUR' } });
  // A Roam 100 GB line that ran out (live, 2026-10-03): Starlink printed «Roam Data 100 GB Included» and «Low Speed Data 10 GB Unlimited».
  const capped = { content: {
    dataBuckets: [{ name: 'Roam Data' }, { name: 'Ocean Mode Data' }, { name: 'Low Speed Data' }],
    overageProductSummaryLine: null,
    billingCyclesAnnotated: [{ startDate: '2026-09-15T00:00:00+00:00', endDate: '2026-10-15T00:00:00+00:00', totalAmountGB: 110.72308801500002, dataUsageSummaryLines: [
      { summaryLineType: 1, dataBucketIndex: 2, usageLimitGB: 0, consumedAmountGB: 10.26 },
      { summaryLineType: 6, dataBucketIndex: 0, usageLimitGB: 0, consumedAmountGB: 100 },
    ] }],
    servicePlan: { productId: 'cy-consumer-subscription-roam-100-0526', usageLimitGB: 100 },
  } };
  assert.deepEqual(R.usage(capped, now), { usedGB: 110.72308801500002, priority: { allowanceGB: 100, usedGB: 100 }, extra: null });
  // The same line after the change to Unlimited: the allowance is gone, so is the priority row.
  const after = JSON.parse(JSON.stringify(capped));
  after.content.servicePlan = { productId: 'cy-consumer-subscription-mini-mobile-regional-increased-0526', usageLimitGB: 0 };
  after.content.billingCyclesAnnotated[0].dataUsageSummaryLines.push({ summaryLineType: 1, dataBucketIndex: 0, usageLimitGB: 0, consumedAmountGB: 0.01 });
  assert.equal(R.usage(after, now).priority, null);
  // An allowance with no «Included» line read: the allowance stands, the used amount is not guessed.
  const noLine = JSON.parse(JSON.stringify(capped));
  noLine.content.billingCyclesAnnotated[0].dataUsageSummaryLines = [];
  assert.deepEqual(R.usage(noLine, now).priority, { allowanceGB: 100, usedGB: null });
  // No cycle holds today: nothing is read off another month.
  assert.equal(R.usage(unlimited, Date.parse('2027-01-01T00:00:00Z')).usedGB, null);
  assert.equal(R.usage({ content: {} }, now).usedGB, null);
  assert.equal(R.usage(null, now), null);
});

await check('devices are named as Starlink\'s telemetry knows them; the list\'s stale lastConnected is not read', () => {
  const entry = { userTerminals: [{ active: true, userTerminalId: '40208f0a-c900191c-18e76629', lastConnected: '2025-08-20T18:09:05Z', routers: [{ routerId: '0100000000000000010D2A00' }, { routerId: 'not an id' }] }] };
  assert.deepEqual(R.telemetryDevices(entry), { dish: 'ut40208f0a-c900191c-18e76629', routers: ['Router-0100000000000000010D2A00'] });
  assert.equal(R.telemetryDevices({ userTerminals: [{ active: true, userTerminalId: 'a' }, { active: true, userTerminalId: 'b' }] }), null);
  assert.equal(R.telemetryDevices({ userTerminals: [{ active: true, userTerminalId: '../x' }] }), null);
});

await check('telemetry is read column by name, and "last report" is a time, never "online"', () => {
  const devices = { dish: 'ut40208f0a-c900191c-18e76629', routers: ['Router-0100000000000000010D2A00'] };
  // The live answer's shape (2026-10-03), values abbreviated.
  const payload = {
    data: {
      values: [
        ['u', 1791014172000000000, 'ut40208f0a-c900191c-18e76629', 5.04, 0.3, 0, 35, 0.00966503187819288, 55232, 0.79, 1, -1, '2026.09.18.mr87170.1', 'SY', false, [54]],
        ['r', 1791014174000000000, 'Router-0100000000000000010D2A00', 55233, '2026.09.19.mr86588.1', 10, []],
        ['u', 1791014172000000000, 'ut-somebody-else', 1, 1, 0, 1, 1, 1, 1, 1, -1, 'x', 'SY', false, []],
      ],
      columnNamesByDeviceType: {
        u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'DownlinkThroughput', 'UplinkThroughput', 'PingDropRateAvg', 'PingLatencyMsAvg', 'ObstructionPercentTime', 'Uptime', 'SignalQuality', 'H3CellId', 'SecondsUntilSwupdateRebootPossible', 'RunningSoftwareVersion', 'CountryCode', 'InTerritorialWaters', 'ActiveAlerts'],
        r: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'WifiUptimeS', 'WifiSoftwareVersion', 'Clients', 'ActiveAlerts'],
      },
    },
    metadata: { enums: { AlertsByDeviceType: { u: { 54: 'mast_not_vertical' }, r: {} } } },
  };
  const t = R.telemetry(payload, devices);
  assert.deepEqual(t.dish, { reportedAt: '2026-10-03T07:56:12.000Z', uptimeS: 55232, obstructionPct: 0.00966503187819288, latencyMs: 35, dropRate: 0, software: '2026.09.18.mr87170.1', alerts: ['mast not vertical'], alertKeys: ['mast_not_vertical'], rateLimited: false });
  assert.deepEqual(t.routers, [{ reportedAt: '2026-10-03T07:56:14.000Z', uptimeS: 55233, clients: 10, software: '2026.09.19.mr86588.1', alerts: [] }]);
  assert.ok(!('online' in t.dish) && !('offline' in t.dish));
  // Another device's row is never this dish's.
  assert.equal(R.telemetry({ data: { values: [payload.data.values[2]], columnNamesByDeviceType: payload.data.columnNamesByDeviceType } }, devices).dish, null);
  assert.equal(R.telemetry({}, devices), null);
});

await check('rate-limited is Starlink\'s own alert on the dish, by its name — never inferred, never "unknown" read as "no"', () => {
  const devices = { dish: 'ut50200c88-05a1701c-19d1135b', routers: [] };
  const cols = { u: ['DeviceType', 'UtcTimestampNs', 'DeviceId', 'ActiveAlerts'] };
  const payload = (alerts, enums = { u: { 54: 'mast_not_vertical', 97: 'data_overage_rate_limited' } }) => ({
    data: { values: [['u', 1791014172000000000, devices.dish, alerts]], columnNamesByDeviceType: cols },
    metadata: { enums: { AlertsByDeviceType: enums } },
  });
  // The live answer behind "Starlink is rate limited as it is out of priority data." (2026-10-03).
  assert.equal(R.telemetry(payload([97]), devices).dish.rateLimited, true);
  assert.deepEqual(R.telemetry(payload([97]), devices).dish.alerts, ['data overage rate limited']);
  // Healthy, or another alert: not limited.
  assert.equal(R.telemetry(payload([]), devices).dish.rateLimited, false);
  assert.equal(R.telemetry(payload([54]), devices).dish.rateLimited, false);
  // Matched by the enum's NAME: a renumbered code still reads, an unnamed one never does.
  assert.equal(R.telemetry(payload([120], { u: { 120: 'data_overage_rate_limited' } }), devices).dish.rateLimited, true);
  assert.equal(R.telemetry(payload([97], { u: { 97: 'something_else' } }), devices).dish.rateLimited, false);
  // Nothing to read it by: unknown, not "no".
  assert.equal(R.telemetry(payload([97], {}), devices).dish.rateLimited, null);
  assert.equal(R.telemetry(payload(null), devices).dish.rateLimited, null);
  assert.equal(R.telemetry({ data: { values: [], columnNamesByDeviceType: cols }, metadata: {} }, devices).dish, null);
});

await check('a scheduled stop is an end date on a line still active; display only', () => {
  const now = Date.parse('2026-10-03T00:00:00Z');
  const s = R.schedule({ canPauseService: false, subscription: { active: true, endDate: '2026-10-20T00:00:00', canResumeService: true, canChangeService: false } }, now);
  assert.deepEqual(s, { endDate: '2026-10-20', stopScheduled: true, ended: false, canPause: false, canResume: true, canChangePlan: false });
  const ended = R.schedule({ subscription: { active: false, endDate: '2026-09-01' } }, now);
  assert.deepEqual([ended.stopScheduled, ended.ended], [false, true]);
  const none = R.schedule({ canPauseService: true, subscription: { active: true, endDate: null } }, now);
  assert.deepEqual([none.endDate, none.stopScheduled, none.canPause], [null, false, true]);
});

await check('a payment row carries when, how much and how it went — never who paid or with what', () => {
  const rows = R.payments({ content: { results: [{
    publicId: 'p1', customerFullName: 'CUSTOMER FULL NAME', customerEmail: 'c@example.com', customerPhone: '+963', paymentProcessorType: 1,
    amount: 95, isoCurrencyCode: 'EUR', processorChargeId: 'ch_secret', status: 'Captured', failed: false, description: 'Subscription',
    paymentDate: '2026-09-13T08:00:00', failureReason: null, paidDate: '2026-09-13T08:00:01', paymentMethod: 'Visa 4242',
  }] } });
  assert.deepEqual(rows, [{ date: '2026-09-13', amount: 95, currency: 'EUR', status: 'Captured', failed: false, failureReason: null, description: 'Subscription' }]);
  const text = JSON.stringify(rows);
  for (const secret of ['CUSTOMER FULL NAME', 'c@example.com', '+963', 'ch_secret', '4242', 'p1']) assert.ok(!text.includes(secret), secret);
});

await check('plans are what Starlink offers this line, never Standby, priced only as stated', () => {
  const rows = R.plans({ content: {
    currentProduct: { productId: 'roam-unl', isoCurrencyCode: 'USD' },
    changeOptions: [
      // The live shape: what the customer pays is customerFacingPrice, with its own currency.
      { productResponse: { productId: 'roam-unl', name: 'Roam Unlimited', price: 79.83, customerFacingPrice: 95, isoCurrencyCode: 'EUR', isStandby: false }, variants: [{ effectiveTimestamp: null, recurringAmount: 95 }] },
      // Only a tax-exclusive price: a different number, never shown as the price.
      { productResponse: { productId: 'roam-50', orderButton: '<b>Roam 50GB</b>', price: 37.82, isoCurrencyCode: 'EUR' }, variants: [{ effectiveTimestamp: null, recurringAmount: 45 }] },
      // Standby by Starlink's own flag, in any catalogue — never by its id.
      { productResponse: { productId: 'gr-standby-mode', name: 'Standby', isStandby: true } },
      { productResponse: { productId: 'other-standby', name: 'Standby too', isStandby: true } },
    ],
  } });
  assert.deepEqual(rows.map((r) => [r.productId, r.name, r.price, r.currency, r.current]), [['roam-unl', 'Roam Unlimited', 95, 'EUR', true], ['roam-50', 'Roam 50GB', null, 'EUR', false]]);
  assert.equal(R.plans({ content: {} }), null);
});

await check('the admin catalogue capture contains only bounded plan facts from the same read', () => {
  const facts = R.catalogProducts({ content: { changeOptions: [
    { productResponse: { productId: 'gr-consumer-subscription-roam-100-0526', name: 'Roam 100 GB', description: 'Roam data plan', isoCurrencyCode: 'EUR', customerFacingPrice: 45, isStandby: false } },
    { productResponse: { productId: 'gr-standby-mode', name: 'Standby', isStandby: true } },
  ] } });
  assert.deepEqual(facts, [{
    productId: 'gr-consumer-subscription-roam-100-0526', name: 'Roam 100 GB',
    description: 'Roam data plan', currency: 'EUR',
  }]);
  assert.equal(R.catalogProducts({ content: {} }), null);
});

await check('users are the account\'s contacts; a role is named only as Starlink named it', async () => {
  // The live shape: role NUMBERS; Starlink's Settings printed 1001 as Admin and 1004 as Billing.
  const read = async (url) => { assert.equal(url, R.URLS.contacts); return { content: { results: [{ subjectId: 's1', email: 'owner@example.com', roles: [1001] }, { subjectId: 's2', email: 'bg-13@shamstar.site', roles: [1004, 1002] }, { roles: [] }] } }; };
  assert.deepEqual(await R.users(read), [{ email: 'owner@example.com', roles: ['Admin'] }, { email: 'bg-13@shamstar.site', roles: ['Billing', '1002'] }]);
});

await check('the profile and the service address are read only when asked; no shipping address is read', async () => {
  const read = async (url) => {
    assert.equal(url, R.URLS.currentUser);
    return { content: { name: 'ahmad sham 271', email: 'c@example.com', phoneNumber: '+963', subjectId: 's1', permissions: ['x'] } };
  };
  const c = await R.contact(read, { serviceAddress: { formattedAddress: '8767, AGIOS ATHANASIOS, CY' } });
  assert.deepEqual(c, { name: 'ahmad sham 271', email: 'c@example.com', phone: '+963', serviceAddress: '8767, AGIOS ATHANASIOS, CY' });
});

await check('orders are counted, never described from guessed fields', () => {
  assert.deepEqual(R.orders({ content: { totalCount: 0, pageIndex: 0, limit: 10, isLastPage: true, results: [] } }), { count: 0 });
  assert.deepEqual(R.orders({ content: { totalCount: 3, results: [{}, {}] } }), { count: 3 });
  assert.equal(R.orders({ content: {} }), null);
});

await check('outages: none (the live answer) is an empty list; a notice in an unseen shape is still a notice', () => {
  assert.deepEqual(R.outages({ content: null }), []);
  const list = R.outages({ content: [{ message: '<b>Network</b> maintenance' }, { severity: 3 }] });
  assert.deepEqual(list.map((o) => o.text), ['Network maintenance', null]);
  assert.equal(R.outages({}), null, 'an unreadable answer was read as "no outage"');
});

// ---- Priority offers (0.16.0), shaped like M2049's change-options --------

const blockProducts = (family, prices) => ({
  subscriptionProductId: `cy-consumer-${family}-terminal-access-fee`, isMultiServiceLine: false, dataProductType: 'Land',
  overageTopUpProduct: { productId: `cy-consumer-${family}-50gb-data-topup`, price: prices[0], customerFacingPrice: 20, dataAmount: 50000000000 },
  recurringTopUpProducts: [
    { productId: `cy-consumer-${family}-50gb-data-block`, price: prices[0], customerFacingPrice: 20, dataAmount: 50000000000 },
    { productId: `cy-consumer-${family}-500gb-data-block`, price: prices[1], customerFacingPrice: 100, dataAmount: 500000000000 },
  ],
});
const priorityOptions = { content: {
  currentProduct: { productId: 'cy-consumer-local-priority-terminal-access-fee', dataBlockProducts: blockProducts('local-priority', [16.81, 84.03]) },
  changeOptions: [
    { productResponse: { productId: 'cy-consumer-local-priority-terminal-access-fee', name: 'Local Priority', customerFacingPrice: 25, isoCurrencyCode: 'EUR', dataBlockProducts: blockProducts('local-priority', [16.81, 84.03]) },
      variants: [{ effectiveTimestamp: null, unusedDataAmount: 411290000000 }] },
    { productResponse: { productId: 'cy-consumer-subscription-roam-100-0526', name: 'Roam 100', customerFacingPrice: 45, isoCurrencyCode: 'EUR' },
      variants: [{ effectiveTimestamp: '2026-11-21T00:00:00+00:00', unusedDataAmount: null }, { effectiveTimestamp: null, unusedDataAmount: 411290000000 }] },
    { productResponse: { productId: 'cy-standby-mode', name: 'Standby', isStandby: true }, variants: [{ effectiveTimestamp: '2026-11-21T00:00:00+00:00', unusedDataAmount: null }] },
  ],
} };

await check('a Priority offer names its block sizes, and an immediate option the balance Starlink says it leaves', () => {
  const rows = R.plans(priorityOptions);
  assert.deepEqual(rows.map((r) => [r.productId, r.blockSizesGB, r.unusedPriorityGB]), [
    ['cy-consumer-local-priority-terminal-access-fee', [50, 500], 411.29],
    ['cy-consumer-subscription-roam-100-0526', [], 411.29],
  ]);
  // A line with no priority data: nothing is said.
  const roamOnly = { content: { currentProduct: { productId: 'x' }, changeOptions: [{ productResponse: { productId: 'x' }, variants: [{ effectiveTimestamp: null, unusedDataAmount: null }] }] } };
  assert.equal(R.plans(roamOnly)[0].unusedPriorityGB, null);
});

await check('the catalogue capture adds each Priority block with its size and role, and no price', () => {
  const facts = R.catalogProducts(priorityOptions);
  const byId = Object.fromEntries(facts.map((f) => [f.productId, f]));
  assert.equal(byId['cy-consumer-local-priority-terminal-access-fee'].dataRole, 'base');
  assert.deepEqual([byId['cy-consumer-local-priority-500gb-data-block'].dataAmountBytes, byId['cy-consumer-local-priority-500gb-data-block'].dataRole], [500000000000, 'recurring_block']);
  assert.equal(byId['cy-consumer-local-priority-50gb-data-topup'].dataRole, 'top_up');
  assert.equal(byId['cy-consumer-subscription-roam-100-0526'].dataRole, undefined);
  assert.ok(!('cy-standby-mode' in byId));
  assert.ok(!JSON.stringify(facts).includes('84.03') && !JSON.stringify(facts).includes('16.81'), 'a provider price reached the capture');
  assert.equal(new Set(facts.map((f) => f.productId)).size, facts.length, 'one row per product');
});

if (failures.length > 0) {
  console.error(`\n${failures.length} provider-read case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
