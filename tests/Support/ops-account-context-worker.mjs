/*
 * The worker's account-context relay, executed through the REAL background.js:
 * what it sends LEVANT and what it hands the page back.
 *
 * Every other harness fakes the worker and hands the page an answer already
 * reduced, so a defect in the reduction itself — a field dropped, a key
 * passed through whole, a product the page never asked about named anyway —
 * would pass them all. The device comparison was once dropped right here,
 * and the panel could never see it.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory> [--api-response]
 * --api-response reads a real PHP endpoint response and its request on stdin,
 * then returns the actual worker relay and workspace panel model as JSON.
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';
import { readFileSync } from 'node:fs';

const dir = process.argv[2];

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

const EXT = 'fhkdgaoppgkccolanmbiifjhfehneihb';
const tick = () => new Promise((r) => setImmediate(r));
const settle = async () => { for (let i = 0; i < 40; i++) await tick(); };

const store = { apiBaseUrl: 'https://levent.test', apiToken: 'levent-bearer-token-employee-a-0123456789', opsPairingEpoch: 'pairing-A' };
const area = {
  get: async (keys) => {
    const list = keys === null || keys === undefined ? Object.keys(store) : Array.isArray(keys) ? keys : [keys];
    const out = {};
    for (const key of list) if (key in store) out[key] = structuredClone(store[key]);
    return out;
  },
  set: async (items) => { Object.assign(store, structuredClone(items)); },
  remove: async (keys) => { for (const k of Array.isArray(keys) ? keys : [keys]) delete store[k]; },
};

let listener = null;
globalThis.chrome = {
  runtime: {
    id: EXT,
    getURL: (p) => `chrome-extension://${EXT}/${p}`,
    onConnect: { addListener: () => {} }, onMessage: { addListener: (fn) => { listener = fn; } },
    getManifest: () => ({ version: '0.10.8' }),
  },
  storage: { local: area, session: area, onChanged: { addListener: () => {} } },
  permissions: { contains: async () => true },
  tabs: { create: async () => ({}) },
};

/** LEVANT: records each account-context and claim body; answers as told. */
const levent = { bodies: [], syncs: [], claims: [], results: [], answer: { status: 200, json: {} }, claimAnswer: null };
globalThis.fetch = async (url, init) => {
  const route = new URL(url).pathname;
  if (route === '/api/starlink/operations/plan-change/executions') {
    levent.claims.push(JSON.parse(init.body));
    if (levent.claimAnswer) {
      const { status, json } = levent.claimAnswer;
      return { ok: status >= 200 && status < 300, status, json: async () => json, text: async () => JSON.stringify(json) };
    }
    return { ok: false, status: 409, json: async () => ({ code: 'plan_change_not_claimable' }), text: async () => '{}' };
  }
  if (route === '/api/starlink/operations/account-context') levent.bodies.push(JSON.parse(init.body));
  if (route === '/api/starlink/operations/provider-sync') levent.syncs.push(JSON.parse(init.body));
  if (route.endsWith('/result')) levent.results.push({ route, body: JSON.parse(init.body) });
  const { status, json } = route === '/api/starlink/operations/account-context' ? levent.answer : (route === '/api/starlink/operations/provider-sync' && levent.syncAnswer ? levent.syncAnswer : { status: 200, json: {} });
  return { ok: status >= 200 && status < 300, status, json: async () => json, text: async () => JSON.stringify(json) };
};

await import(`${pathToFileURL(path.join(dir, 'background.js')).href}?worker=1`);
await settle();

const STARLINK = { id: EXT, url: 'https://starlink.com/account/home', tab: { url: 'https://starlink.com/account/home' } };
const send = (message) => new Promise((resolve) => {
  const keep = listener(message, STARLINK, resolve);
  if (keep !== true) resolve(undefined);
});
const ask = (extra = {}) => send({
  type: 'opsAccountContext',
  aliasEvidence: [{ source: 'auth_user', email: 'ahmadsyria1696@shamstar.site' }],
  identity: { dishSerialNumber: '4PBA068083778CT', kitNumber: 'KIT406770602WWC', userTerminalId: '2130880c-80616403-d992e656' },
  ...extra,
});

if (process.argv[3] === '--api-response') {
  const fixture = JSON.parse(readFileSync(0, 'utf8'));
  const request = fixture.request;
  assert.equal(fixture.status, 200, 'the fixture must be a successful real account-context response');
  assert.ok(fixture.response.account?.details, 'the fixture must carry the full account projection');
  levent.answer = { status: fixture.status, json: fixture.response };
  const response = await ask({
    aliasEvidence: request.alias_evidence,
    identity: {
      dishSerialNumber: request.dish_serial_number,
      kitNumber: request.kit_number,
      userTerminalId: request.user_terminal_id,
    },
    snapshot: request.provider_snapshot,
    plan: { productId: request.provider_snapshot?.service_line?.subscription?.product_id },
  });
  assert.equal(response.ok, true, 'the actual background relay refused the response');
  assert.equal(levent.bodies.length, 1, 'the real worker must make the account-context request');
  assert.equal(response.account.account_number, fixture.response.account.account_number);
  for (const file of ['strings.js', 'ops/line-state.js', 'ops/provider-snapshot.js', 'ops/workspace-model.js']) {
    await import(pathToFileURL(path.join(dir, file)).href);
  }
  const model = globalThis.OPS_WORKSPACE_MODEL;
  const strings = globalThis.EXT_STRINGS;
  const resolution = model.resolution(response);
  const panel = model.viewModel({
    snapshot: request.provider_snapshot,
    levant: resolution,
    strings,
    loading: false,
    lineContext: { state: 'selected' },
    serviceLineId: request.provider_snapshot?.service_line?.service_line_id,
  });
  process.stdout.write(JSON.stringify({
    response, panel,
    planComparison: model.planComparison(resolution),
    syncSummary: model.syncSummary(resolution),
    copy: {
      missingConfiguration: strings.overlay_data_blocks_reason_levant_has_no_configuration,
      blocksDiffer: strings.overlay_alert_data_blocks_differ,
      planMismatch: strings.overlay_alert_plan_mismatch,
      fixedMismatch: strings.overlay_fixed_plan_mismatch_review,
      recurringRow: strings.overlay_field_data_blocks,
      currentCycleRow: strings.overlay_field_data_blocks_cycle,
    },
  }));
  process.exit(0);
}

const details = (more = {}) => ({
  account_name: 'LEVANT 1696', service_status: 'إيقاف مؤقت', payment_due_date: '2026-10-13', last_synced_at: null,
  plan: { package: 'unlimited', source: 'financial_value' }, financial: null, open_plan_change: null, ...more,
});

await check('only the sensitive server projection supplies displayed plan price, never raw historical money', async () => {
  for (const price of [{ amount: '65.00', currency: 'USD', extra: 'discard' }, null, { amount: 'bad', currency: 'USD' }]) {
    levent.answer = { status: 200, json: { account: { account_number: '557', details: details({ financial: { value_amount: '130.00', plan_sell_price: price } }) } } };
    const result = await ask();
    const shown = result.account.details.financial;
    assert.equal(shown.value_amount, '130.00');
    assert.deepEqual(shown.plan_sell_price, price && price.amount === '65.00' ? { amount: '65.00', currency: 'USD' } : null);
  }
  levent.answer = { status: 200, json: { account: { account_number: '557', details: details({ financial: null }) } } };
  assert.equal((await ask()).account.details.financial, null);
});

await check('the device comparison reaches the page, rebuilt from its three fields and the server\'s physical match', async () => {
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details({
    device_comparison: {
      state: 'different_device', physical_match: false, smuggled: 'x',
      fields: {
        serial: { state: 'different', provider: '4PBA068083778CT', stored: '4PBA099', extra: 'x' },
        kit: { state: 'nonsense', provider: 'KIT406770602WWC', stored: 'KIT-OTHER' },
        ut: { state: 'unknown', provider: null, stored: null },
        imei: { state: 'same' },
      },
    },
  }) }, provider_plan: null } };
  const res = await ask();
  assert.equal(res.ok, true);
  assert.deepEqual(res.account.details.device_comparison, {
    physical_match: false,
    fields: {
      serial: { state: 'different', provider: '4PBA068083778CT', stored: '4PBA099' },
      kit: { state: 'unknown', provider: 'KIT406770602WWC', stored: 'KIT-OTHER' },
      ut: { state: 'unknown', provider: null, stored: null },
    },
  });
  // Only `true` is a match: anything else the server says is not one.
  levent.answer.json.account.details.device_comparison.physical_match = 'yes';
  assert.equal((await ask()).account.details.device_comparison.physical_match, false);
  // An older server that never sent it: absent, not null.
  delete levent.answer.json.account.details.device_comparison;
  assert.equal('device_comparison' in (await ask()).account.details, false);
});

await check('the offered products go to LEVANT raw and bounded, a malformed id left out — never the whole question', async () => {
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details() }, provider_plan: null, offered_plans: [] } };
  levent.bodies = [];
  const res = await ask({ offered: [
    { productId: 'gr-consumer-subscription-roam-100-0526', productDescription: 'التجوال - 100 غيغابايت' },
    { productId: 'Not An Id!', productDescription: 'x' },
    { productId: 'gr-consumer-subscription-mini-mobile-regional-increased-0526' },
  ] });
  assert.equal(res.ok, true);
  assert.deepEqual(levent.bodies[0].offered_products, [
    { product_id: 'gr-consumer-subscription-roam-100-0526', product_description: 'التجوال - 100 غيغابايت' },
    { product_id: 'gr-consumer-subscription-mini-mobile-regional-increased-0526', product_description: null },
  ]);
  // Not asked: not sent.
  levent.bodies = [];
  await ask();
  assert.equal('offered_products' in levent.bodies[0], false);
  // More than a change-options read ever lists: refused, nothing sent.
  levent.bodies = [];
  const tooMany = await ask({ offered: Array.from({ length: 25 }, (_, i) => ({ productId: `gr-p-${i}` })) });
  assert.equal(tooMany.ok, false);
  assert.equal(levent.bodies.length, 0);
});

await check('LEVANT\'s naming comes back for the products asked about, as one of its two packages or nothing', async () => {
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details() }, provider_plan: null, offered_plans: [
    { product_id: 'gr-consumer-subscription-roam-100-0526', package: '100gb', source: 'known_product_id' },
    { product_id: 'gr-consumer-subscription-residential-100-mbps-0526', package: null, source: 'unknown' },
    { product_id: 'gr-consumer-subscription-mini-mobile-regional-increased-0526', package: 'gold', source: 'known_product_id' },
    { product_id: 'gr-never-asked', package: 'unlimited', source: 'known_product_id' },
  ] } };
  const res = await ask({ offered: [
    { productId: 'gr-consumer-subscription-roam-100-0526' },
    { productId: 'gr-consumer-subscription-residential-100-mbps-0526' },
    { productId: 'gr-consumer-subscription-mini-mobile-regional-increased-0526' },
  ] });
  assert.deepEqual(res.offeredPlans, {
    'gr-consumer-subscription-roam-100-0526': { package: '100gb', source: 'known_product_id' },
    'gr-consumer-subscription-residential-100-mbps-0526': { package: null, source: 'unknown' },
    'gr-consumer-subscription-mini-mobile-regional-increased-0526': { package: null, source: 'known_product_id' },
  });
  assert.equal(Object.prototype.hasOwnProperty.call(res.offeredPlans, 'gr-never-asked'), false, 'a product nobody asked about was named');
  // Not asked: no key at all.
  assert.equal('offeredPlans' in (await ask()), false);
});

await check('the live plan comes back with the product LEVANT says it named — the plan change binds to that echo', async () => {
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details() },
    provider_plan: { product_id: 'gr-consumer-subscription-roam-100-0526', package: '100gb', source: 'known_product_id', extra: 'x' }, offered_plans: [] } };
  const res = await ask({ plan: { productId: 'gr-consumer-subscription-roam-100-0526', productDescription: 'التجوال - 100 غيغابايت' }, offered: [] });
  assert.deepEqual(res.providerPlan, { productId: 'gr-consumer-subscription-roam-100-0526', package: '100gb', source: 'known_product_id' });
  // No echo (a description-only answer): no product — the rules then refuse.
  levent.answer.json.provider_plan = { product_id: null, package: '100gb', source: 'description' };
  assert.deepEqual((await ask({ offered: [] })).providerPlan, { productId: null, package: '100gb', source: 'description' });
  // A package LEVANT never sends is no package.
  levent.answer.json.provider_plan = { product_id: 'gr-x', package: 'gold', source: 'unknown' };
  assert.deepEqual((await ask({ offered: [] })).providerPlan, { productId: 'gr-x', package: null, source: 'unknown' });
});

await check('how LEVANT knows a product is relayed as one of its three words — anything else is unknown, never trusted', async () => {
  for (const [sent, kept] of [['known_product_id', 'known_product_id'], ['description', 'description'], ['unknown', 'unknown'],
    [undefined, 'unknown'], ['KNOWN_PRODUCT_ID', 'unknown'], ['trusted', 'unknown'], [true, 'unknown'], [{ source: 'known_product_id' }, 'unknown']]) {
    levent.answer = { status: 200, json: { account: { account_number: '1696', details: details() },
      provider_plan: { product_id: 'gr-a', package: 'unlimited', source: sent },
      offered_plans: [{ product_id: 'gr-b', package: 'unlimited', source: sent }] } };
    const res = await ask({ plan: { productId: 'gr-a' }, offered: [{ productId: 'gr-b' }] });
    assert.equal(res.providerPlan.source, kept, String(sent));
    assert.equal(res.offeredPlans['gr-b'].source, kept, String(sent));
  }
});

await check('the claim carries both product ids raw, and a malformed or repeated one sends nothing', async () => {
  const claim = (products) => send({
    type: 'opsPlanChangeClaim',
    aliasEvidence: [{ source: 'auth_user', email: 'ahmadsyria1696@shamstar.site' }],
    identity: { dishSerialNumber: '4PBA068083778CT' },
    serviceLineId: 'SL-1696-1',
    request: { reference: 'PLN0001', revision: 0, current_package: '100gb', target_package: 'unlimited' },
    products,
  });
  levent.claims = [];
  await claim({ currentProductId: 'gr-consumer-subscription-roam-100-0526', targetProductId: 'gr-consumer-subscription-mini-mobile-regional-increased-0526',
    currentDescription: 'التجوال - 100 غيغابايت', targetDescription: 'x'.repeat(256), subscriptionReferenceId: 'SUB-1696-1', source: 'known_product_id' });
  assert.equal(levent.claims.length, 1);
  assert.equal(levent.claims[0].current_product_id, 'gr-consumer-subscription-roam-100-0526');
  assert.equal(levent.claims[0].target_product_id, 'gr-consumer-subscription-mini-mobile-regional-increased-0526');
  assert.equal(levent.claims[0].service_line_id, 'SL-1696-1');
  assert.equal(levent.claims[0].subscription_reference_id, 'SUB-1696-1');
  // Starlink's words travel raw and bounded; past the bound, none.
  assert.equal(levent.claims[0].current_product_description, 'التجوال - 100 غيغابايت');
  assert.equal(levent.claims[0].target_product_description, null);
  assert.equal('source' in levent.claims[0], false, 'the client said how a product is known');
  for (const bad of [null, {}, { currentProductId: 'gr-a', targetProductId: 'gr-a' }, { currentProductId: 'Not An Id!', targetProductId: 'gr-b' }, { currentProductId: 'gr-a' }]) {
    levent.claims = [];
    const res = await claim(bad);
    assert.equal(res.ok, false);
    assert.equal(levent.claims.length, 0, `a claim was sent for ${JSON.stringify(bad)}`);
  }
});

/** The workspace's page read: what `OPS_PROVIDER_SNAPSHOT.collect` returns. */
const pageRead = () => ({
  snapshot_version: 1,
  client_operation_id: 'workspace',
  correlation_id: 'not-a-uuid',
  extension_version: '0.10.10',
  observed_at: '2026-10-20T09:00:00.000Z',
  account: { provider_account_reference: 'ACC-DF-1', account_name: 'CUSTOMER', account_name_source: 'provider_account', extra: 'dropped' },
  alias_evidence: [{ source: 'auth_user', email: 'ahmadsyria1696@shamstar.site' }],
  service_line: {
    service_line_id: 'SL-1', account_reference_id: 'ACC-DF-1', terminal_status: 'selected',
    terminal: { dish_serial_number: '4PBA068083778CT', kit_number: 'KIT406770602WWC', user_terminal_id: '2130880c-80616403-d992e656' },
    subscription: { product_id: 'cy-a', product_description: 'Roam', active: true, is_suspended: false, is_paused: false, is_standby: false, is_standby_pending: false, service_status: 'فعال' },
  },
  billing: { account_reference: 'ACC-DF-1', billing_day_of_month: 13, previous_due_date: null, next_due_date: null },
  billing_contacts: { mailboxes: ['bg-13@shamstar.site'] },
  read_errors: [{ source: 'account', reason: 'http_500' }, { source: 'nowhere', reason: 'x' }],
});

await check('the page read goes to LEVANT as evidence only — no operation id, nothing it did not read', async () => {
  levent.bodies = [];
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details() }, provider_plan: null } };
  await ask({ snapshot: pageRead() });
  const sent = levent.bodies.at(-1).provider_snapshot;
  assert.ok(sent, 'the snapshot was not sent');
  assert.equal('client_operation_id' in sent, false, 'a workspace read was sent as an operation');
  assert.equal('correlation_id' in sent, false);
  assert.equal(sent.snapshot_version, 1);
  assert.deepEqual(sent.account, { provider_account_reference: 'ACC-DF-1', account_name: 'CUSTOMER', account_name_source: 'provider_account' });
  // Rebuilt from the keys a sync sends: a status the page computed never travels.
  assert.equal('service_status' in sent.service_line.subscription, false, 'a derived key went to LEVANT');
  assert.equal(sent.service_line.subscription.active, true);
  assert.deepEqual(sent.billing_contacts, { mailboxes: ['bg-13@shamstar.site'] });
  assert.deepEqual(sent.read_errors, [{ source: 'account', reason: 'http_500' }]);
  // No page read, no snapshot — the body is what it was.
  await ask();
  assert.equal('provider_snapshot' in levent.bodies.at(-1), false);
});

await check('LEVANT\'s verdict reaches the page rebuilt from known fields and states — never a guessed «متزامن»', async () => {
  const verdict = {
    state: 'mismatch', reason: null,
    fields: {
      service_status: { state: 'different', reason: null, values_hidden: false, provider: 'فعال', levant: 'إيقاف مؤقت', extra: 'x' },
      payment_date: { state: 'different', reason: null, values_hidden: false, provider: '31', levant: '30' },
      billing_account: { state: 'review', reason: 'billing_mailbox_mismatch', values_hidden: true, provider: 'bg.14', levant: 'bg.13' },
      plan: { state: 'invented', reason: null, values_hidden: false, provider: 'a', levant: 'b' },
      not_a_field: { state: 'same', reason: null, values_hidden: false, provider: 'a', levant: 'a' },
    },
  };
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details({ convergence: verdict }) }, provider_plan: null } };
  const c = (await ask({ snapshot: pageRead() })).account.details.convergence;
  assert.equal(c.state, 'mismatch');
  assert.deepEqual(c.fields.service_status, { state: 'different', reason: null, values_hidden: false, provider: 'فعال', levant: 'إيقاف مؤقت' });
  assert.deepEqual(c.fields.payment_date, { state: 'different', reason: null, values_hidden: false, provider: '31', levant: '30' });
  // Values LEVANT marked withheld are dropped here too, whatever came with them.
  assert.deepEqual(c.fields.billing_account, { state: 'review', reason: 'billing_mailbox_mismatch', values_hidden: true, provider: null, levant: null });
  assert.equal('plan' in c.fields, false, 'an unknown state was relayed');
  assert.equal('not_a_field' in c.fields, false, 'an unknown field was relayed');

  // An account state this build does not know is unknown, never synced.
  levent.answer.json.account.details.convergence = { state: 'totally_synced', fields: {} };
  assert.equal((await ask({ snapshot: pageRead() })).account.details.convergence.state, 'unknown');
  // Withheld stays withheld; an older server that never sends it, absent.
  levent.answer.json.account.details.convergence = null;
  assert.equal((await ask({ snapshot: pageRead() })).account.details.convergence, null);
  levent.answer.json.account.details = details();
  assert.equal('convergence' in (await ask({ snapshot: pageRead() })).account.details, false);
});

await check('the reviewed-signature plan match reaches the page — missing data stays unknown, never matched', async () => {
  // The AUTHORITATIVE plan comparison. Dropping it here (as happened before) let
  // the panel fall back to a cruder guess that could read a different plan as
  // matched while the chip still said «يحتاج مراجعة».
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details({
    fixed_plan_match: { state: 'matched', reason: 'exact_reviewed_signature', commercial_plan_id: 9, commercial_plan_name: 'باقة المزود', comparison: 'different', mode: 'live', smuggled: 'x' },
  }) }, provider_plan: null } };
  const m = (await ask({ snapshot: pageRead() })).account.details.fixed_plan_match;
  assert.deepEqual(m, { state: 'matched', reason: 'exact_reviewed_signature', commercial_plan_id: 9, commercial_plan_name: 'باقة المزود', comparison: 'different', mode: 'live' });

  // A state/comparison/mode this build does not know stays unknown/off; a bad id
  // is null — never a fabricated agreement.
  levent.answer.json.account.details = details({ fixed_plan_match: { state: 'bogus', comparison: 'nope', mode: 'weird', commercial_plan_id: -1, commercial_plan_name: 42 } });
  assert.deepEqual((await ask({ snapshot: pageRead() })).account.details.fixed_plan_match,
    { state: 'unknown', reason: null, commercial_plan_id: null, commercial_plan_name: null, comparison: 'unknown', mode: 'off' });

  // Withheld (null) stays null — the panel reads that as unknown, not matched.
  levent.answer.json.account.details = details({ fixed_plan_match: null });
  assert.equal((await ask({ snapshot: pageRead() })).account.details.fixed_plan_match, null);

  // An older server that never sends the key: absent, not invented.
  levent.answer.json.account.details = details();
  assert.equal('fixed_plan_match' in (await ask({ snapshot: pageRead() })).account.details, false);
});

await check('a malformed matched identity stays unknown through the real worker and panel', async () => {
  await import(pathToFileURL(path.join(dir, 'ops/workspace-model.js')).href);
  const M = globalThis.OPS_WORKSPACE_MODEL;
  const answer = (match) => ({ status: 200, json: {
    account: { account_number: '1696', details: details({
      plan: { package: '100gb', source: 'financial_value', commercial_plan_id: 71, commercial_plan_name: 'Stored fixed offer' },
      fixed_plan_match: match, convergence: { state: 'synced', fields: {} },
    }) },
    provider_plan: { product_id: 'reviewed-current', package: null, source: 'commercial_mapping', commercial_plan_id: 71 },
  } });
  for (const id of [undefined, null, 0, -1, '71', 1.5, Number.MAX_SAFE_INTEGER + 1]) {
    levent.answer = answer({ state: 'matched', comparison: 'same', commercial_plan_id: id, commercial_plan_name: 'Unproven', mode: 'shadow' });
    const res = await ask({ plan: { productId: 'reviewed-current' } });
    assert.equal(res.account.details.fixed_plan_match.state, 'unknown', String(id));
    assert.equal(res.account.details.fixed_plan_match.comparison, 'unknown', String(id));
    assert.equal(M.planComparison(M.resolution(res)).state, 'unknown', String(id));
    assert.equal(M.syncSummary(M.resolution(res)).state, 'unknown', 'an old green verdict cannot rescue an invalid ID');
  }
  for (const [id, comparison] of [[72, 'same'], [71, 'different']]) {
    levent.answer = answer({ state: 'matched', comparison, commercial_plan_id: id, commercial_plan_name: 'Contradictory', mode: 'shadow' });
    const res = M.resolution(await ask({ plan: { productId: 'reviewed-current' } }));
    assert.equal(M.planComparison(res).state, 'unknown', 'comparison must agree with the two identities');
    assert.equal(M.syncSummary(res).state, 'unknown');
  }
  levent.answer = answer({ state: 'matched', comparison: 'same', commercial_plan_id: 71, commercial_plan_name: 'No stored identity', mode: 'shadow' });
  delete levent.answer.json.account.details.plan.commercial_plan_id;
  assert.equal(M.planComparison(M.resolution(await ask({ plan: { productId: 'reviewed-current' } }))).state, 'unknown');
  for (const [id, comparison, expected] of [[71, 'same', 'synced'], [72, 'different', 'mismatch']]) {
    levent.answer = answer({ state: 'matched', comparison, commercial_plan_id: id, commercial_plan_name: 'Reviewed offer', mode: 'shadow' });
    const res = M.resolution(await ask({ plan: { productId: 'reviewed-current' } }));
    assert.equal(M.planComparison(res).state, expected, 'valid identities still compare');
    assert.equal(M.syncSummary(res).state, comparison === 'same' ? 'synced' : 'review');
  }
});

await check('commercial identity survives context and claims without a legacy package or client SKU authority', async () => {
  const request = { reference: 'DYN200', revision: 2, current_plan_id: 10, target_plan_id: 20,
    current_plan_name: 'باقة 100', target_plan_name: 'باقة 200',
    commercial_selection: { plan_id: 20, plan_change_timing: 'immediate' }, execution: null };
  levent.answer = { status: 200, json: { account: { account_number: '1696', details: details({
    plan: { package: '100gb', source: 'financial_value', commercial_plan_id: 10, commercial_plan_name: 'باقة 100' },
    open_plan_change: request,
  }) }, provider_plan: { product_id: 'reviewed-current', package: null, source: 'commercial_mapping', commercial_plan_id: 10, commercial_plan_name: 'باقة 100' },
    offered_plans: [{ product_id: 'reviewed-200', package: null, source: 'commercial_mapping', commercial_plan_id: 20 }] } };
  const res = await ask({ plan: { productId: 'reviewed-current' }, offered: [{ productId: 'reviewed-200' }] });
  assert.equal(res.providerPlan.commercialPlanId, 10);
  assert.equal(res.account.details.plan.commercial_plan_id, 10);
  assert.equal(res.account.details.open_plan_change.target_plan_id, 20);
  assert.equal(res.offeredPlans['reviewed-200'].commercial_plan_id, 20);
  const eligibility = { observed_at: '2026-10-29T12:00:00Z', timing: 'immediate', effective_at: null,
    active: true, is_paused: false, is_suspended: false, pending_product_id: null, delayed_product_id: null };
  levent.claims = [];
  await send({ type: 'opsPlanChangeClaim', aliasEvidence: [{ source: 'auth_user', email: 'ahmadsyria1696@shamstar.site' }],
    identity: { dishSerialNumber: '4PBA068083778CT' }, serviceLineId: 'SL-1696-1', request,
    products: { currentProductId: 'reviewed-current', targetProductId: 'reviewed-200', subscriptionReferenceId: 'SUB-1696-1', eligibility: { ...eligibility, trusted: true } } });
  assert.equal(levent.claims.length, 1);
  assert.equal(levent.claims[0].current_plan_id, 10);
  assert.equal(levent.claims[0].target_plan_id, 20);
  assert.equal('target_package' in levent.claims[0], false);
  assert.deepEqual(levent.claims[0].eligibility, eligibility);
});

// ---- a Priority line's pool, both ways through the worker (0.16.0) ---------

const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
const prioritySnapshot = (pool) => ({
  snapshot_version: 1, extension_version: '0.16.0', observed_at: '2026-10-31T15:33:25.000Z',
  account: { provider_account_reference: 'ACC-DF-16961022-18110-34', account_name: 'M2049', account_name_source: 'provider_account' },
  alias_evidence: [{ source: 'auth_user', email: 'ahmadsham2049@shamstar.site' }],
  service_line: {
    service_line_id: 'SL-DF-17356958-50867-26', account_reference_id: 'ACC-DF-16961022-18110-34', terminal_status: 'selected',
    terminal: { dish_serial_number: 'M1HT045841845MT', kit_number: 'KIT4M04461891NRX', user_terminal_id: '11209b8a-41103803-d90639e4' },
    subscription: { product_id: 'cy-consumer-local-priority-terminal-access-fee', product_description: 'اشتراك الأولوية المحلية',
      active: true, is_suspended: false, is_paused: false, is_standby: false, is_standby_pending: false,
      data_pool_id: POOL, delayed_data_pool_id: null, consume_from_pool: true },
  },
  data_pool: pool,
  billing: null, billing_contacts: null, read_errors: [],
});
const readPool = () => ({
  data_pool_id: POOL, base_product_id: 'cy-consumer-local-priority-terminal-access-fee', data_product_type: 'Land',
  usage_limit_bytes: 411290322581, automatic_top_up: false,
  recurring: [{ product_id: B500, units: 1, unit_bytes: 500000000000 }],
  current_cycle: [{ product_id: B500, count: 1, bytes: 411290322581, type: 'RecurringPerBillingCycle', starts_at: '2026-10-26T12:15:48+00:00', expires_at: '2026-11-21T00:00:00+00:00' }],
});

await check('the page\'s pool reaches LEVANT rebuilt, field for field — never dropped, never forwarded whole', async () => {
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details() } } };
  const pool = { ...readPool(), smuggled: 'x', recurring: [{ ...readPool().recurring[0], price: 84.03 }] };
  await ask({ snapshot: prioritySnapshot(pool) });
  const sent = levent.bodies[levent.bodies.length - 1].provider_snapshot;
  assert.deepEqual(sent.data_pool, readPool(), 'the pool was not delivered as read');
  assert.equal(sent.service_line.subscription.data_pool_id, POOL);
  assert.equal(sent.service_line.subscription.consume_from_pool, true);
  assert.ok(!JSON.stringify(sent).includes('84.03') && !JSON.stringify(sent).includes('smuggled'));
});

await check('a malformed pool entry turns the pool into an unread one; a read error stays a code', async () => {
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details() } } };
  const broken = readPool();
  broken.recurring[0].units = -1;
  await ask({ snapshot: prioritySnapshot(broken) });
  assert.deepEqual(levent.bodies[levent.bodies.length - 1].provider_snapshot.data_pool, { data_pool_id: POOL, read_error: 'unreadable' });
  await ask({ snapshot: prioritySnapshot({ data_pool_id: POOL, read_error: 'Bearer abc https://x' }) });
  assert.deepEqual(levent.bodies[levent.bodies.length - 1].provider_snapshot.data_pool, { data_pool_id: POOL, read_error: 'unreadable' });
  // A line the page never asked about keeps its old shape: no pool keys at all.
  const roam = prioritySnapshot(readPool());
  delete roam.data_pool;
  for (const k of ['data_pool_id', 'delayed_data_pool_id', 'consume_from_pool']) delete roam.service_line.subscription[k];
  await ask({ snapshot: roam });
  const old = levent.bodies[levent.bodies.length - 1].provider_snapshot;
  assert.ok(!('data_pool' in old) && !('data_pool_id' in old.service_line.subscription));
});

await check('the account\'s suspension categories reach LEVANT rebuilt: numbers only, a failure a code, absence absent', async () => {
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details() } } };
  const sent = async (suspensions) => {
    const snapshot = prioritySnapshot(readPool());
    if (suspensions !== undefined) snapshot.suspensions = suspensions;
    await ask({ snapshot });
    return levent.bodies[levent.bodies.length - 1].provider_snapshot;
  };
  assert.deepEqual((await sent({ categories: [1], read_error: null, banner: 'x' })).suspensions, { categories: [1], read_error: null });
  // Anything that is not a whole number list is not the evidence: unread.
  assert.deepEqual((await sent({ categories: [1, 'past due'], read_error: null })).suspensions, { categories: null, read_error: 'unreadable' });
  assert.deepEqual((await sent({ categories: null, read_error: 'Bearer abc https://x' })).suspensions, { categories: null, read_error: 'unreadable' });
  assert.deepEqual((await sent({ categories: null, read_error: 'http_503' })).suspensions, { categories: null, read_error: 'http_503' });
  // An older page sends none: the key stays absent, never "no hold".
  assert.ok(!('suspensions' in (await sent(undefined))));
});

await check('LEVANT\'s data-block comparison comes back to the page rebuilt, and an unknown state is nothing', async () => {
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details({ data_blocks: {
    state: 'differs', reason: 'levant_has_no_configuration', levant: null, extra: 'x',
    provider: { data_pool_id: POOL, family: 'local_priority', base_product_id: 'x', recurring: [{ product_id: B500, size_gb: 500, units: 1, price: 84 }] },
  } }) } } };
  const res = await ask({ snapshot: prioritySnapshot(readPool()) });
  assert.deepEqual(res.account.details.data_blocks, {
    state: 'differs', reason: 'levant_has_no_configuration', levant: null,
    provider: { data_pool_id: POOL, family: 'local_priority', recurring: [{ product_id: B500, size_gb: 500, units: 1 }] },
  });
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details({ data_blocks: { state: 'fixed_it' } }) } } };
  assert.equal((await ask({ snapshot: prioritySnapshot(readPool()) })).account.details.data_blocks, null);
});

// ---- a Priority request and its grant, through the worker (0.17.0) --------

const BASE = 'cy-consumer-local-priority-terminal-access-fee';
const B50 = 'cy-consumer-local-priority-50gb-data-block';
const monthlyRequest = (more = {}) => ({
  reference: 'PRI0001', revision: 1, current_plan_id: 9, target_plan_id: 9,
  current_plan_name: 'أولوية محلية 500', target_plan_name: 'أولوية محلية 1000',
  current_configuration_id: 41, target_configuration_id: 42,
  commercial_selection: { plan_id: 9, plan_change_timing: 'next_cycle', configuration_id: 42 },
  data_blocks: { kind: 'recurring', target: [{ product_id: B50, count: 0 }, { product_id: B500, count: 2 }], current: [{ product_id: B500, count: 1 }] },
  execution: null, ...more,
});
const monthlyEligibility = { observed_at: '2026-10-31T15:33:25Z', timing: 'next_cycle', effective_at: null,
  active: true, is_paused: false, is_suspended: false, pending_product_id: null, delayed_product_id: null, data_pool_id: POOL };
const claimMonthly = (request, products = {}) => send({ type: 'opsPlanChangeClaim', aliasEvidence: [{ source: 'auth_user', email: 'ahmadsham2049@shamstar.site' }],
  identity: { dishSerialNumber: 'M1HT045841845MT' }, serviceLineId: 'SL-DF-17356958-50867-26', request,
  products: { currentProductId: BASE, targetProductId: BASE, subscriptionReferenceId: '1afaf4aa-d347-4c1c-9cfd-7f2ffdcbb337', eligibility: monthlyEligibility, ...products } });
const grantAnswer = (dataBlocks) => ({ status: 201, json: { execution: {
  id: 'e0e0e0e0-0000-4000-8000-0000000000db', correlation_id: 'C0FFEE00-0000-4000-8000-0000000000DB', state: 'claimed',
  ...(dataBlocks === undefined ? {} : { data_blocks: dataBlocks }),
} } });

await check('LEVANT\'s Priority request reaches the page rebuilt — its blocks and both configurations, nothing else', async () => {
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details({
    open_plan_change: { ...monthlyRequest(), data_blocks: { ...monthlyRequest().data_blocks, price: 100 }, smuggled: 'x' },
  }) } } };
  const open = (await ask({ snapshot: prioritySnapshot(readPool()) })).account.details.open_plan_change;
  assert.deepEqual(open.data_blocks, monthlyRequest().data_blocks);
  assert.equal(open.current_configuration_id, 41);
  assert.equal(open.target_configuration_id, 42);
  assert.equal(open.commercial_selection.configuration_id, 42);
  assert.ok(!JSON.stringify(open).includes('smuggled') && !JSON.stringify(open).includes('"price"'));
  // A same-plan request with no second configuration is no request to change anything.
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details({
    open_plan_change: monthlyRequest({ target_configuration_id: 41 }),
  }) } } };
  assert.equal((await ask({ snapshot: prioritySnapshot(readPool()) })).account.details.open_plan_change, null,
    'a same-plan, same-configuration request was relayed as a plan change');
  // ... and so is one whose blocks are not a configuration.
  levent.answer = { status: 200, json: { account: { account_number: 'M2049', details: details({
    open_plan_change: monthlyRequest({ data_blocks: { kind: 'recurring', target: [{ product_id: B500, count: 0 }], current: [{ product_id: B500, count: 1 }] } }),
  }) } } };
  assert.equal((await ask({ snapshot: prioritySnapshot(readPool()) })).account.details.open_plan_change, null);
});

await check('a monthly claim names the same product twice and its pool; an ordinary claim still may not', async () => {
  levent.claims = [];
  levent.claimAnswer = null;
  await claimMonthly(monthlyRequest());
  assert.equal(levent.claims.length, 1);
  assert.equal(levent.claims[0].current_product_id, BASE);
  assert.equal(levent.claims[0].target_product_id, BASE);
  assert.equal(levent.claims[0].eligibility.data_pool_id, POOL);
  // The same product without the data-block request: refused before LEVANT.
  levent.claims = [];
  const plain = monthlyRequest();
  delete plain.data_blocks;
  assert.equal((await claimMonthly(plain)).error, 'bad_request');
  // ... and a monthly request naming two products.
  assert.equal((await claimMonthly(monthlyRequest(), { targetProductId: 'cy-consumer-subscription-roam-100-0526' })).error, 'bad_request');
  // ... and one configuration named twice.
  assert.equal((await claimMonthly(monthlyRequest({ target_configuration_id: 41 }))).error, 'bad_request');
  assert.equal(levent.claims.length, 0, 'a malformed claim reached LEVANT');
});

await check('LEVANT\'s data-block grant is rebuilt; a missing or malformed one is no grant', async () => {
  levent.claimAnswer = grantAnswer({ kind: 'data_block_recurring', base_product_id: BASE, data_pool_id: POOL,
    blocks: [{ product_id: B50, count: 0 }, { product_id: B500, count: 2, price: 100 }], extra: 'x' });
  levent.results = [];
  const granted = await claimMonthly(monthlyRequest());
  assert.equal(granted.ok, true);
  assert.deepEqual(levent.results, [], 'a carried grant was handed back');
  assert.deepEqual(granted.execution.dataBlocks, { kind: 'recurring', baseProductId: BASE, dataPoolId: POOL,
    blocks: [{ product_id: B50, count: 0 }, { product_id: B500, count: 2 }] });
  assert.equal(granted.execution.correlationId, 'c0ffee00-0000-4000-8000-0000000000db');
  for (const bad of [
    undefined,
    { kind: 'data_block_switch', base_product_id: BASE, data_pool_id: null, blocks: [{ product_id: B500, count: 2 }] },
    { kind: 'data_block_recurring', base_product_id: 'CY BAD', data_pool_id: POOL, blocks: [{ product_id: B500, count: 2 }] },
    { kind: 'data_block_recurring', base_product_id: BASE, data_pool_id: POOL, blocks: [{ product_id: B500, count: 41 }] },
    { kind: 'data_block_recurring', base_product_id: BASE, data_pool_id: POOL, blocks: [{ product_id: B500, count: 0 }] },
  ]) {
    levent.claimAnswer = grantAnswer(bad);
    levent.results = [];
    const res = await claimMonthly(monthlyRequest());
    assert.equal(res.ok, false, JSON.stringify(bad));
    assert.equal(res.error, 'unexpected_response');
    // Handed back: nothing was sent, so LEVANT may release the request.
    assert.deepEqual(levent.results, [{ route: '/api/starlink/operations/plan-change/executions/e0e0e0e0-0000-4000-8000-0000000000db/result', body: { outcome: 'refused' } }], JSON.stringify(bad));
  }
  levent.claimAnswer = null;
});


// A no-pool Roam read must survive BOTH uses of opsSnapshotEvidence. Losing
// explicit null makes the server's dataPoolReported false (M2903), while
// inventing null for malformed/absent evidence would weaken the same gate.
await check('explicit no-pool evidence survives the real worker for context AND provider sync', async () => {
  const snapshot = {
    snapshot_version: 1, client_operation_id: 'c0ffee00-0000-4000-8000-00000000f001',
    service_line: { subscription: {
      product_id: 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
      data_pool_id: null, consume_from_pool: false,
    } },
    data_pool: null,
  };
  await ask({ snapshot });
  await send({ type: 'opsProviderSync', snapshot });
  for (const body of [levent.bodies.at(-1).provider_snapshot, levent.syncs.at(-1)]) {
    assert.ok(Object.hasOwn(body, 'data_pool'), 'explicit no-pool evidence was dropped');
    assert.equal(body.data_pool, null);
    assert.equal(body.service_line.subscription.data_pool_id, null);
    assert.equal(body.service_line.subscription.consume_from_pool, false);
  }
});

await check('scheduled end evidence survives context and sync without inventing absence', async () => {
  for (const [raw, expected] of [[undefined, undefined], ['bad', undefined], ['2026-02-30T00:00:00Z', undefined], [null, null], ['2026-12-18T03:00:00+03:00', '2026-12-18T00:00:00.000Z']]) {
    const subscription = { can_resume_service: false };
    if (raw !== undefined) subscription.end_date = raw;
    const snapshot = { snapshot_version: 1, client_operation_id: 'c0ffee00-0000-4000-8000-00000000f101', service_line: { subscription } };
    await ask({ snapshot });
    await send({ type: 'opsProviderSync', snapshot });
    for (const body of [levent.bodies.at(-1).provider_snapshot, levent.syncs.at(-1)]) {
      assert.equal(Object.hasOwn(body.service_line.subscription, 'end_date'), expected !== undefined);
      assert.equal(body.service_line.subscription.end_date, expected);
      assert.equal(body.service_line.subscription.can_resume_service, false);
    }
  }
});

await check('review offer travels through real worker only with bounded server display fields', async () => {
  const snapshot = { snapshot_version: 1, client_operation_id: 'c0ffee00-0000-4000-8000-00000000f006' };
  const review = { token: 'opaque-review', account_number: '1030', service_line_id: 'SL-123-456',
    from_plan: { name: '50GB', price_minor: 6500, currency: 'USD', private: 'discard' },
    to_plan: { name: '100GB', price_minor: 8500, currency: 'USD', private: 'discard' },
    expires_at: new Date(Date.now() + 300000).toISOString(), private: 'discard' };
  levent.syncAnswer = { status: 200, json: { fixed_plan_binding: { state: 'held', reason: 'current_cycle_change_unconfirmed', review_confirmation: review } } };
  const answer = await send({ type: 'opsProviderSync', snapshot });
  assert.equal(answer.result.fixed_plan_binding.review_confirmation.to_plan.name, '100GB');
  assert.ok(!JSON.stringify(answer).includes('discard'));
  levent.syncAnswer.json.fixed_plan_binding.review_confirmation = { ...review, to_plan: { name: '100GB', price_minor: null, currency: 'USD' } };
  const hidden = await send({ type: 'opsProviderSync', snapshot });
  assert.equal(hidden.result.fixed_plan_binding.review_confirmation, null);
  levent.syncAnswer = null;
});

await check('manual review token is narrowly passed and rejected on automatic or malformed requests', async () => {
  const snapshot = { snapshot_version: 1, client_operation_id: 'c0ffee00-0000-4000-8000-00000000f004',
    reviewed_upgrade_confirmation: 'injected-in-snapshot', plan_id: 999,
    service_line: { service_line_id: 'SL-123-456' } };
  await send({ type: 'opsProviderSync', snapshot });
  assert.ok(!('reviewed_upgrade_confirmation' in levent.syncs.at(-1)));
  await send({ type: 'opsProviderSync', snapshot, reviewedUpgradeConfirmation: 'opaque-review-token' });
  assert.equal(levent.syncs.at(-1).reviewed_upgrade_confirmation, 'opaque-review-token');
  assert.ok(!('plan_id' in levent.syncs.at(-1)));
  for (const review of ['', {}, '<bad>', 'x'.repeat(8193)]) {
    const before = levent.syncs.length;
    const res = await send({ type: 'opsProviderSync', snapshot, reviewedUpgradeConfirmation: review });
    assert.equal(res.ok, false);
    assert.equal(levent.syncs.length, before);
  }
  const before = levent.syncs.length;
  const auto = await send({ type: 'opsProviderSync', snapshot, reviewedUpgradeConfirmation: 'opaque-review-token',
    autoSync: { serviceLineId: 'SL-123-456', token: 'c0ffee00-0000-4000-8000-00000000f005' } });
  assert.equal(auto.ok, false);
  assert.equal(auto.error, 'bad_request', 'explicit review must be rejected before automatic lease processing');
  assert.equal(levent.syncs.length, before);
});

await check('missing or malformed pool evidence never becomes explicit no-pool evidence on either route', async () => {
  for (const extra of [{}, { data_pool: undefined }, { data_pool: 'bad' }, { data_pool: [] }, { data_pool: {} }, { data_pool: { data_pool_id: 'bad id' } }]) {
    const snapshot = {
      snapshot_version: 1, client_operation_id: 'c0ffee00-0000-4000-8000-00000000f002',
      service_line: { subscription: { data_pool_id: null, consume_from_pool: false } }, ...extra,
    };
    await ask({ snapshot });
    await send({ type: 'opsProviderSync', snapshot });
    for (const body of [levent.bodies.at(-1).provider_snapshot, levent.syncs.at(-1)]) {
      assert.ok(!Object.hasOwn(body, 'data_pool'), `invented no-pool evidence for ${JSON.stringify(extra)}`);
    }
  }
});

await check('real collector → worker → both HTTP bodies preserves no-pool and the raw consume flag', async () => {
  for (const file of ['ops/account-context.js', 'ops/device-identity.js', 'ops/provider-snapshot.js']) {
    await import(pathToFileURL(path.join(dir, file)).href);
  }
  for (const consume of [false, true, null, undefined]) {
    const subscription = {
      productId: 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
      productDescription: 'Roam - Unlimited', dataPoolId: null, delayedDataPoolId: null,
      delayedProductId: null, active: true, isSuspended: false, isPaused: false,
      isStandby: false, isStandbyPending: false, consumeFromPool: consume,
    };
    const snapshot = await OPS_PROVIDER_SNAPSHOT.collect({
      get: async () => { throw new Error('fixture: unrelated read unavailable'); },
      getServiceLine: async () => ({ content: { subscription, userTerminals: [] } }),
      href: 'https://starlink.com/account/home', serviceLineId: 'SL-DF-1234567-12345-12',
      operationId: 'c0ffee00-0000-4000-8000-00000000f003', extensionVersion: '0.21.0',
      observedAt: '2026-11-11T12:00:00.000Z',
    });
    assert.ok(Object.hasOwn(snapshot, 'data_pool'));
    assert.equal(snapshot.data_pool, null);
    await ask({ snapshot });
    await send({ type: 'opsProviderSync', snapshot });
    for (const body of [levent.bodies.at(-1).provider_snapshot, levent.syncs.at(-1)]) {
      assert.ok(Object.hasOwn(body, 'data_pool'));
      assert.equal(body.data_pool, null);
      assert.equal(body.service_line.subscription.consume_from_pool, typeof consume === 'boolean' ? consume : null,
        'the worker must not invent consume=false to force a binding');
    }
  }
});

await check('unpinned live account corroboration survives collector → worker → both routes; conflicts stay unproven', async () => {
  for (const rows of [[{ accountNumber: 'ACC-8550001-11111-12' }], [{ accountNumber: 'ACC-OTHER-1-1' }], [{ accountNumber: 'ACC-8550001-11111-12' }, { accountNumber: 'ACC-OTHER-1-1' }]]) {
    const snapshot = await OPS_PROVIDER_SNAPSHOT.collect({
      get: async (url) => {
        if (url === '/api/accounts/v3/accounts/contact') return { content: rows };
        throw new Error('fixture: unrelated read unavailable');
      },
      getServiceLine: async () => ({ content: { accountReferenceId: 'ACC-8550001-11111-12', userTerminals: [], subscription: {
        subscriptionReferenceId: 'SUB-TEST-1', productId: 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
        dataPoolId: null, delayedDataPoolId: null, delayedProductId: null, active: true,
        isSuspended: false, isPaused: false, isStandby: false, isStandbyPending: false, consumeFromPool: true,
      } } }),
      href: 'https://starlink.com/account/home', serviceLineId: 'SL-DF-1234567-12345-12',
      operationId: 'c0ffee00-0000-4000-8000-00000000f004', extensionVersion: '0.21.2', observedAt: '2026-11-11T12:00:00.000Z',
    });
    await ask({ snapshot });
    await send({ type: 'opsProviderSync', snapshot });
    for (const body of [levent.bodies.at(-1).provider_snapshot, levent.syncs.at(-1)]) {
      assert.equal(body.account.provider_account_reference, rows.length === 1 && rows[0].accountNumber === 'ACC-8550001-11111-12' ? 'ACC-8550001-11111-12' : null);
      assert.equal(body.service_line.account_reference_id, 'ACC-8550001-11111-12');
      assert.equal(body.service_line.subscription.subscription_reference_id, 'SUB-TEST-1');
      assert.equal(body.service_line.service_line_id, 'SL-DF-1234567-12345-12');
    }
  }
});

await check('account identity matched is not a claim that the plan is synchronized', async () => {
  const M = globalThis.OPS_WORKSPACE_MODEL;
  levent.answer = { status: 200, json: { account: { account_number: 'M2903', details: details({
    plan: { package: '100gb', commercial_plan_id: 71, commercial_plan_name: 'Roam 100 GB' },
    fixed_plan_match: { state: 'unknown', reason: 'incomplete_signature', comparison: 'unknown', mode: 'shadow' },
    convergence: { state: 'unknown', fields: {} },
  }) } } };
  const unknown = M.resolution(await ask());
  assert.equal(unknown.state, 'matched'); // account identity only
  assert.equal(M.planComparison(unknown).state, 'unknown');
  assert.equal(M.syncSummary(unknown).state, 'unknown');
  // A known different reviewed plan must not remain green either.
  levent.answer.json.account.details.fixed_plan_match = {
    state: 'matched', reason: 'exact_reviewed_signature', commercial_plan_id: 72,
    commercial_plan_name: 'Unlimited', comparison: 'different', mode: 'shadow',
  };
  const different = M.resolution(await ask());
  assert.equal(M.planComparison(different).state, 'mismatch');
  assert.notEqual(M.syncSummary(different).state, 'synced');
});

if (failures.length > 0) {
  console.error(`\n${failures.length} account-context worker case(s) failed`);
  process.exit(1);
}
console.log(`\n${passed} cases passed`);
