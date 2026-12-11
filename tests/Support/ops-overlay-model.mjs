/*
 * The LEVANT workspace's model (`OPS_WORKSPACE_MODEL`), executed rather than
 * read. It was the panel's model inside overlay.js until the workspace split
 * the screen from what it shows; the rules below did not move with it.
 *
 * Pinned here: LEVANT's answer becomes one of a closed set of states, and only
 * a DEFINITE answer about the account (not found, two numbers, a device
 * registered elsewhere, a contradiction) blocks a write — an unreachable
 * LEVANT decides nothing; Starlink's own flags give Starlink's word for the
 * line; a provider date is shown as written; and nothing is fabricated — a
 * value nobody reported is «—», a read that failed says so, a field LEVANT
 * withheld says it was withheld.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['strings.js', 'ops/line-state.js', 'ops/provider-snapshot.js', 'ops/provider-reads.js', 'ops/usage-analysis.js', 'ops/workspace-model.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const O = globalThis.OPS_WORKSPACE_MODEL;
const S = globalThis.EXT_STRINGS;
assert.ok(O && S, 'workspace-model.js did not publish OPS_WORKSPACE_MODEL');

const failures = [];
let passed = 0;

function check(name, fn) {
  try {
    fn();
    passed++;
    console.log(`  ok   ${name}`);
  } catch (e) {
    failures.push(name);
    console.log(`  FAIL ${name}: ${e.message}`);
  }
}

const snapshot = (overrides = {}) => ({
  account: { provider_account_reference: 'ACC-8550001-11111-12', account_name: 'CUSTOMER NAME', account_name_source: 'provider_account' },
  alias_evidence: [{ source: 'auth_user', email: 'ahmadsyria271@shamstar.site' }],
  service_line: {
    service_line_id: 'SL-6230001-80',
    account_reference_id: 'ACC-8550001-11111-12',
    terminal_status: 'selected',
    terminal: { dish_serial_number: '4PBA068083778CT', kit_number: 'KIT406770602WWC', user_terminal_id: '2130880c-80616403-d992e656' },
    subscription: { product_id: 'p', product_description: 'Roam - Unlimited', active: true, is_suspended: false, is_paused: false, is_standby: false, is_standby_pending: false },
  },
  billing: { account_reference: 'ACC-8550001-11111-12', billing_day_of_month: 13, previous_due_date: '2026-09-13', next_due_date: '2026-10-13T00:00:00' },
  billing_contacts: { mailboxes: ['bg-13@shamstar.site'] },
  read_errors: [],
  ...overrides,
});

/**
 * LEVANT's verdict on whether the account is synchronized
 * (`details.convergence`, Provider Sync's own decision). The chip reads it and
 * nothing else (0.10.10); the plan and the device keep their own alerts.
 */
const verdict = (state, fields = {}) => ({ state, reason: null, fields });
const field = (state, provider = null, levant = null) => ({ state, reason: null, values_hidden: false, provider, levant });
/** LEVANT's answer; `live` is the plan LEVANT named from the selected line's product. */
const matched = (details, live) => O.resolution({ ok: true, account: { account_number: '271', details }, providerPlan: live === undefined ? null : { package: live } });
const fullDetails = {
  account_name: 'LEVANT NAME',
  service_status: 'فعال',
  // What LEVANT RECORDED, and from where (the synced financial value).
  plan: { package: 'unlimited', source: 'financial_value' },
  payment_due_date: '2026-10-13',
  last_synced_at: '2026-10-01T09:00:00+00:00',
  financial: null,
  open_plan_change: null,
  // The device as the server compared it: «متزامن» needs the plan AND this.
  device_comparison: {
    state: 'synced',
    physical_match: true,
    fields: {
      serial: { state: 'same', provider: '4PBA068083778CT', stored: '4PBA068083778CT' },
      kit: { state: 'same', provider: 'KIT406770602WWC', stored: 'KIT406770602WWC' },
      ut: { state: 'same', provider: '2130880c-80616403-d992e656', stored: 'ut2130880c-80616403-d992e656' },
    },
  },
  // No `convergence`: a LEVANT that gave no verdict (nothing here names a
  // live plan to judge). Never «متزامن» by default — the cases below say
  // which verdict LEVANT gave.
};
/** LEVANT's verdict for an account whose every provider-backed field agrees. */
const syncedVerdict = verdict('synced', { service_status: field('same', 'فعال', 'فعال'), plan: field('same', 'unlimited', 'unlimited') });

const single = { state: 'single', serviceLineId: 'SL-6230001-80', account: 'ACC-8550001-11111-12', lines: [{ service_line_id: 'SL-6230001-80', account_reference_id: 'ACC-8550001-11111-12' }] };
/** Every account and line read the main view makes, answered. */
const mainReads = (overrides = {}) => ({
  billingCycle: { start: '2026-09-13', end: '2026-10-12', paymentDue: '2026-09-13', billingDay: 13 },
  balances: [{ amount: 0, currency: 'EUR' }],
  paymentMethod: true,
  suspensions: [],
  obligations: [],
  dataSharing: 'off',
  usage: { usedGB: 12.34, priority: null, extra: { name: 'Ocean Mode', on: false, pricePerGB: 1.91, currency: 'EUR' } },
  outages: [],
  devices: {
    dish: { reportedAt: '2026-10-03T07:56:12.000Z', uptimeS: 55232, obstructionPct: 0.0097, latencyMs: 35, dropRate: 0, software: '2026.09.18', alerts: [], rateLimited: false },
    routers: [{ reportedAt: '2026-10-03T07:56:14.000Z', uptimeS: 90061, clients: 10, software: '2026.09.19', alerts: [] }],
  },
  schedule: { endDate: null, stopScheduled: false, ended: false, canPause: true, canResume: false, canChangePlan: true },
  ...overrides,
});
const money = (n, c) => `${n} ${c}`;
const model = (levant, snap = snapshot(), serviceLineId = 'SL-6230001-80', lineContext = single, main = mainReads()) =>
  O.viewModel({ snapshot: snap, levant, lineContext, serviceLineId, main, strings: S, formatInstant: (iso) => 'T:' + iso, formatMoney: money });

const value = (rows, labelKey) => {
  const row = rows.find((r) => r.label === S[labelKey]);
  assert.ok(row, `no row ${labelKey}`);
  return row.value;
};

check('LEVANT\'s answer is one of a closed set of states', () => {
  assert.equal(matched(fullDetails).state, O.STATE.MATCHED);
  const expect = {
    account_not_matched: O.STATE.UNMATCHED,
    alias_missing: O.STATE.UNMATCHED,
    alias_ambiguous: O.STATE.AMBIGUOUS,
    device_registered_elsewhere: O.STATE.AMBIGUOUS,
    identity_conflict: O.STATE.AMBIGUOUS,
    not_paired: O.STATE.NOT_PAIRED,
    reconnect_required: O.STATE.NOT_PAIRED,
    forbidden: O.STATE.FORBIDDEN,
    network: O.STATE.UNAVAILABLE,
    bridge_unavailable: O.STATE.UNAVAILABLE,
    internal_error: O.STATE.UNAVAILABLE,
    rate_limited: O.STATE.UNAVAILABLE,
    validation_error: O.STATE.UNAVAILABLE,
  };
  for (const [code, state] of Object.entries(expect)) {
    assert.equal(O.resolution({ ok: false, error: code }).state, state, code);
  }
  // No answer, or an "ok" that names no account, is not a match.
  for (const response of [null, undefined, {}, { ok: true }, { ok: true, account: {} }, { ok: true, account: { account_number: 271 } }]) {
    assert.equal(O.resolution(response).state, O.STATE.UNAVAILABLE, JSON.stringify(response));
  }
});

check('only a definite answer about the account blocks a write; LEVANT being down decides nothing', () => {
  for (const code of ['account_not_matched', 'alias_missing', 'alias_ambiguous', 'device_registered_elsewhere', 'identity_conflict']) {
    assert.equal(O.blocksWrites(O.resolution({ ok: false, error: code })), true, code);
  }
  for (const code of ['network', 'bridge_unavailable', 'internal_error', 'not_paired', 'forbidden']) {
    assert.equal(O.blocksWrites(O.resolution({ ok: false, error: code })), false, code);
  }
  assert.equal(O.blocksWrites(matched(fullDetails)), false);
  assert.equal(O.blocksWrites(null), false);
});

check('Starlink\'s word for the line comes from its own flags, and unread flags say nothing', () => {
  assert.equal(O.providerState({ active: true }), 'active');
  assert.equal(O.providerState({ active: false }), 'inactive');
  assert.equal(O.providerState({ active: true, is_paused: true }), 'paused');
  assert.equal(O.providerState({ active: true, is_suspended: true }), 'suspended');
  assert.equal(O.providerState({ active: true, is_standby: true }), 'standby');
  assert.equal(O.providerState({ active: true, is_standby_pending: true }), 'standby_pending');
  assert.equal(O.providerState({ active: null }), null);
  assert.equal(O.providerState(null), null);
  for (const key of ['active', 'inactive', 'paused', 'suspended', 'standby', 'standby_pending']) {
    assert.ok(S['overlay_provider_' + key], key);
  }
});

check('a provider date is the day it wrote, never moved by a time zone', () => {
  assert.equal(O.providerDay('2026-10-13T00:00:00'), '2026-10-13');
  assert.equal(O.providerDay('2026-10-13T23:30:00-05:00'), '2026-10-13');
  assert.equal(O.providerDay('13/10/2026'), null);
  assert.equal(O.providerDay(null), null);
});

check('the two sections are labelled apart, and Starlink\'s are Starlink\'s', () => {
  const m = model(matched(fullDetails));
  assert.equal(value(m.provider, 'overlay_field_acc').text, 'ACC-8550001-11111-12');
  assert.equal(value(m.provider, 'overlay_field_account_name').text, 'CUSTOMER NAME');
  assert.equal(value(m.provider, 'overlay_field_provider_status').text, S.overlay_provider_active);
  assert.equal(value(m.provider, 'overlay_field_plan').text, 'Roam - Unlimited');
  assert.equal(value(m.provider, 'overlay_field_cycle').text, '2026-09-13 → 2026-10-12');
  assert.equal(value(m.provider, 'overlay_field_payment_due').text, '2026-09-13');
  assert.equal(value(m.provider, 'overlay_field_balance').text, '0 EUR');
  assert.equal(value(m.provider, 'overlay_field_serial').text, '4PBA068083778CT');
  assert.equal(value(m.provider, 'overlay_field_kit').text, 'KIT406770602WWC');
  assert.equal(value(m.provider, 'overlay_field_ut').text, '2130880c-80616403-d992e656');
  assert.equal(value(m.provider, 'overlay_field_billing_contact').text, 'bg-13@shamstar.site');
  assert.equal(value(m.levant, 'overlay_field_account_number').text, '271');
  assert.equal(value(m.levant, 'overlay_field_account_name').text, 'LEVANT NAME');
  assert.equal(value(m.levant, 'overlay_field_stored_plan').text, S.overlay_package_unlimited);
  assert.equal(value(m.levant, 'overlay_field_last_sync').text, 'T:2026-10-01T09:00:00+00:00');
  assert.equal(m.state, O.STATE.MATCHED);
  // Was 'ok' for any match. A match is IDENTITY; with nothing compared
  // (no live plan named here) the chip is neutral, never «متزامن».
  assert.equal(m.tone, 'neutral');
  assert.equal(m.levantStatus, S.overlay_state_matched);
});

check('nothing is fabricated: unreported is «—», a failed read says so', () => {
  const blank = snapshot({
    account: { provider_account_reference: null, account_name: null, account_name_source: null },
    service_line: { service_line_id: 'SL-1-1', account_reference_id: null, terminal_status: 'none', terminal: null, subscription: null },
    billing: null,
    billing_contacts: { mailboxes: [] },
  });
  const nothing = { billingCycle: null, balances: [], paymentMethod: null, suspensions: null, obligations: null, dataSharing: null, usage: null, outages: null, devices: null, schedule: null };
  const m = model(matched({ ...fullDetails, account_name: null, plan: { package: null, source: 'none' }, payment_due_date: null, last_synced_at: null }), blank, 'SL-1-1', { state: 'single', serviceLineId: 'SL-1-1', account: null, lines: [] }, nothing);
  for (const key of ['overlay_field_acc', 'overlay_field_account_name', 'overlay_field_provider_status', 'overlay_field_plan', 'overlay_field_cycle', 'overlay_field_payment_due', 'overlay_field_balance', 'overlay_field_payment_method', 'overlay_field_usage', 'overlay_field_overage', 'overlay_field_schedule', 'overlay_field_next_steps', 'overlay_field_dish_report', 'overlay_field_router_report', 'overlay_field_serial', 'overlay_field_kit', 'overlay_field_ut', 'overlay_field_billing_contact']) {
    assert.deepEqual(value(m.provider, key), { kind: 'missing', text: S.overlay_value_missing }, key);
  }
  assert.equal(value(m.levant, 'overlay_field_account_name').kind, 'missing');
  assert.deepEqual(value(m.levant, 'overlay_field_stored_plan'), { kind: 'missing', text: S.overlay_value_plan_unknown });
  assert.deepEqual(value(m.levant, 'overlay_field_last_sync'), { kind: 'missing', text: S.overlay_value_never_synced });

  const failed = snapshot({ read_errors: [{ source: 'service_line', reason: 'http_500' }, { source: 'billing_contacts', reason: 'network' }, { source: 'billing', reason: 'network' }] });
  const broken = { failed: true };
  const f = model(matched(fullDetails), failed, 'SL-6230001-80', single, mainReads({ billingCycle: broken, balances: broken, paymentMethod: broken, usage: broken, devices: broken, schedule: broken }));
  for (const key of ['overlay_field_provider_status', 'overlay_field_plan', 'overlay_field_serial', 'overlay_field_kit', 'overlay_field_ut', 'overlay_field_billing_contact', 'overlay_field_cycle', 'overlay_field_payment_due', 'overlay_field_balance', 'overlay_field_payment_method', 'overlay_field_usage', 'overlay_field_schedule', 'overlay_field_dish_report']) {
    assert.deepEqual(value(f.provider, key), { kind: 'unreadable', text: S.overlay_value_unreadable }, key);
  }
});

check('two terminals on one line name no serial', () => {
  const m = model(matched(fullDetails), snapshot({
    service_line: { ...snapshot().service_line, terminal_status: 'ambiguous', terminal: null },
  }));
  for (const key of ['overlay_field_serial', 'overlay_field_kit', 'overlay_field_ut']) {
    assert.equal(value(m.provider, key).kind, 'unreadable', key);
    assert.equal(value(m.provider, key).text, S.ops_terminals_ambiguous);
  }
});

check('LEVANT\'s financial block is hidden unless LEVANT sent it, and shown as sent', () => {
  assert.deepEqual(value(model(matched(fullDetails)).levant, 'overlay_field_financial'), { kind: 'hidden', text: S.overlay_value_hidden });
  assert.deepEqual(value(model(matched(fullDetails)).levant, 'overlay_field_levant_value'), { kind: 'hidden', text: S.overlay_value_hidden });
  const shown = model(matched({ ...fullDetails, financial: { status: 'مدفوع', value_amount: '130.00', plan_sell_price: { amount: '65.00', currency: 'USD' }, mailbox: 'bg.13' } }));
  // Historical 130 is not the linked offer's65. The price projection is
  // independently permission-gated and never falls back to historical money.
  assert.equal(value(shown.levant, 'overlay_field_financial').text, 'مدفوع · bg.13');
  assert.equal(value(shown.levant, 'overlay_field_levant_value').text, '65.00 USD');
  const unknown = model(matched({ ...fullDetails, financial: { value_amount: '130.00', plan_sell_price: null } }));
  assert.equal(value(unknown.levant, 'overlay_field_levant_value').text, 'غير محدد');
  assert.ok(S.overlay_field_levant_value.includes('LEVANT'), 'the figure is not labelled as LEVANT\'s');
});

check('an account outside the reader\'s website scope is named and nothing else', () => {
  const m = model(matched(null));
  assert.equal(m.levant.length, 1);
  assert.equal(value(m.levant, 'overlay_field_account_number').text, '271');
  assert.equal(m.note, S.overlay_value_outside_scope);
});

check('an unmatched or ambiguous page shows no LEVANT values and says why', () => {
  for (const [code, stateKey] of [['account_not_matched', 'overlay_state_unmatched'], ['device_registered_elsewhere', 'overlay_state_ambiguous']]) {
    const m = model(O.resolution({ ok: false, error: code }));
    assert.deepEqual(m.levant, []);
    assert.ok(m.status.startsWith(S[stateKey]), code);
    assert.equal(m.levantStatus, m.status);
    assert.ok(m.status.includes(S['overlay_reason_' + code]), code);
    // A device registered on another account is a data-integrity conflict and
    // reads red (it was the same amber as "no such account"); not found stays amber.
    assert.equal(m.tone, code === 'device_registered_elsewhere' ? 'danger' : 'warn', code);
  }
  const down = model(O.resolution({ ok: false, error: 'network' }));
  assert.equal(down.status, S.overlay_state_unavailable);
  assert.equal(down.sections[0].note, S.overlay_state_unavailable, 'LEVANT\'s card does not say why it is empty');
  assert.equal(model(null).sections[0].note, null, 'a LEVANT read still running was described as a refusal');
  assert.deepEqual(down.levant, []);
  // Starlink's own values still show while LEVANT is down.
  assert.equal(value(down.provider, 'overlay_field_serial').text, '4PBA068083778CT');
});

check('an unknown recorded plan is unknown, never translated into a guess', () => {
  // Was: the raw `package` value shown as stored. The record is now LEVANT's
  // plan as one of its two packages or unknown — a stray value is unknown.
  const m = model(matched({ ...fullDetails, plan: { package: 'legacy-50gb', source: 'package_snapshot' } }, '100gb'));
  assert.deepEqual(value(m.levant, 'overlay_field_stored_plan'), { kind: 'missing', text: S.overlay_value_plan_unknown });
  assert.equal(m.planSync, 'unknown');
  assert.ok(!m.alerts.some((a) => a.title === S.overlay_alert_plan_mismatch), 'an unknown record produced a mismatch direction');
});

check('while Starlink is still being read, nothing says it failed', () => {
  const m = O.viewModel({ snapshot: null, levant: null, lineContext: null, serviceLineId: null, loading: true, strings: S });
  assert.equal(m.starlinkStatus, S.overlay_starlink_loading);
  assert.equal(m.levantStatus, S.overlay_levant_loading);
  for (const row of m.provider) {
    assert.equal(row.value.kind, 'loading', row.label);
    assert.notEqual(row.value.text, S.overlay_value_unreadable, row.label);
  }
  // The same rows after the reads FAILED do say so — the two are different facts.
  const failed = model(matched(fullDetails), snapshot({ read_errors: [{ source: 'service_line', reason: 'http_500' }] }));
  assert.equal(value(failed.provider, 'overlay_field_serial').kind, 'unreadable');
});

check('several lines and no pick: the lines are offered, and no line is assumed', () => {
  const two = {
    state: 'choose', serviceLineId: null, account: 'ACC-8550001-11111-12',
    lines: [
      { service_line_id: 'SL-1000001-11', account_reference_id: 'ACC-8550001-11111-12', product_description: 'Roam - Unlimited', subscription: { active: true }, dish_serial_number: 'M1HT00000001' },
      { service_line_id: 'SL-1000002-22', account_reference_id: 'ACC-8550001-11111-12', product_description: 'Roam - 100 GB', subscription: { active: false }, dish_serial_number: null },
    ],
  };
  const m = model(matched(fullDetails), snapshot({ service_line: null, read_errors: [{ source: 'service_line', reason: 'service_line_not_found' }] }), null, two);
  assert.deepEqual(m.lines.map((l) => [l.id, l.selected]), [['SL-1000001-11', false], ['SL-1000002-22', false]]);
  assert.equal(m.lines[0].label, 'Roam - Unlimited · ' + S.overlay_provider_active + ' · M1HT00000001');
  assert.equal(m.lines[1].label, 'Roam - 100 GB · ' + S.overlay_provider_inactive);
  assert.equal(m.starlinkStatus, S.overlay_starlink_choose);
  for (const key of ['overlay_field_service_line', 'overlay_field_serial', 'overlay_field_kit', 'overlay_field_ut', 'overlay_field_plan', 'overlay_field_provider_status']) {
    assert.deepEqual(value(m.provider, key), { kind: 'pending', text: S.overlay_value_choose_line }, key);
  }
  // Picked: the pick is marked and its values show.
  const picked = model(matched(fullDetails), snapshot(), 'SL-1000002-22', Object.assign({}, two, { state: 'chosen', serviceLineId: 'SL-1000002-22' }));
  assert.deepEqual(picked.lines.map((l) => l.selected), [false, true]);
  assert.equal(value(picked.provider, 'overlay_field_service_line').text, 'SL-1000002-22');
});

check('an account with no line, or an unreadable list, says which', () => {
  const none = model(matched(fullDetails), snapshot({ service_line: null }), null, { state: 'none', serviceLineId: null, account: null, lines: [] });
  assert.equal(none.starlinkStatus, S.overlay_starlink_no_lines);
  assert.equal(value(none.provider, 'overlay_field_serial').kind, 'missing');
  const unreadable = model(matched(fullDetails), snapshot({ service_line: null, read_errors: [{ source: 'service_line', reason: 'service_line_not_found' }] }), null, { state: 'unreadable', serviceLineId: null, account: null, lines: [] });
  assert.equal(unreadable.starlinkStatus, S.overlay_starlink_lines_unreadable);
  // LEVANT's own answer is not coloured by Starlink's: identity, neutral —
  // not the warning Starlink's chip carries (and, with no line, nothing compared).
  assert.equal(unreadable.tone, 'neutral', 'LEVANT\'s own answer is not coloured by Starlink\'s');
  assert.equal(unreadable.starlinkTone, 'warn');
});

check('the screen names the account: LEVANT\'s number when known, else Starlink\'s ACC, never a guess', () => {
  assert.equal(model(matched(fullDetails)).identity.title, '271');
  // Starlink's name for the account, as Starlink shows it (LEVANT's record
  // has its own row); was LEVANT's name first.
  assert.equal(model(matched(fullDetails)).identity.subtitle, 'CUSTOMER NAME');
  assert.equal(model(matched(fullDetails)).identity.acc, 'ACC-8550001-11111-12');
  const down = model(O.resolution({ ok: false, error: 'network' }));
  assert.equal(down.identity.title, 'ACC-8550001-11111-12');
  assert.equal(down.identity.subtitle, 'CUSTOMER NAME');
  const nothing = O.viewModel({ snapshot: null, levant: null, lineContext: null, serviceLineId: null, strings: S });
  assert.equal(nothing.identity.title, S.overlay_identity_unknown);
});

check('every section says where its values come from', () => {
  const m = model(matched(fullDetails));
  assert.deepEqual(m.sections.map((x) => [x.key, x.source]), [['account', 'levant'], ['billing', 'starlink'], ['service', 'starlink'], ['device', 'starlink']]);
  for (const key of ['overlay_source_levant', 'overlay_source_starlink', 'overlay_section_account', 'overlay_section_service', 'overlay_section_device', 'overlay_section_billing']) {
    assert.ok(S[key], key);
  }
});

check('no text the panel draws is a code, a placeholder or a hole', () => {
  const models = [
    model(matched(fullDetails)),
    model(matched(null)),
    model(O.resolution({ ok: false, error: 'alias_ambiguous' })),
    model(O.resolution({ ok: false, error: 'not_paired' })),
    model(null),
    model(matched(fullDetails), snapshot(), 'SL-6230001-80', single, mainReads({
      suspensions: [{ kind: 'text', code: null, text: 'Past due balance' }],
      obligations: [{ state: 'Required', type: 'travel', deadline: '2026-10-15', restricted: false }],
      outages: [{ text: 'Network maintenance', since: null, until: null }],
      schedule: { endDate: '2026-10-20', stopScheduled: true, ended: false, canPause: false, canResume: true, canChangePlan: false },
      dataSharing: 'on',
      usage: { usedGB: 110.7, priority: { allowanceGB: 100, usedGB: 100 }, extra: { name: 'Ocean Mode', on: true, pricePerGB: 1.5, currency: 'EUR' } },
      devices: { dish: { reportedAt: '2026-10-03T07:56:12.000Z', uptimeS: 1, alerts: ['data overage rate limited'], rateLimited: true }, routers: [] },
    })),
    O.viewModel({ snapshot: null, levant: null, lineContext: null, serviceLineId: null, loading: true, strings: S }),
  ];
  for (const m of models) {
    for (const text of [m.status, m.starlinkStatus, m.levantStatus, m.identity.title, m.note, m.dataSharing.text,
      ...m.alerts.flatMap((a) => [a.title, a.text]),
      ...m.levant.flatMap((r) => [r.label, r.value.text]), ...m.provider.flatMap((r) => [r.label, r.value.text])]) {
      if (text === null) continue;
      assert.ok(typeof text === 'string' && text !== '', 'empty text');
      assert.ok(!/undefined|\bnull\b|\{\w+\}|overlay_/.test(text), `drew: ${text}`);
    }
  }
});

const withMain = (overrides, lineContext = single, serviceLineId = 'SL-6230001-80') =>
  model(matched(fullDetails), snapshot(), serviceLineId, lineContext, mainReads(overrides));

check('what needs attention comes first, and only when Starlink says it', () => {
  assert.deepEqual(withMain({}).alerts, [], 'an alert with nothing to say');
  // A suspension REASON is Starlink's own list, never derived from a status.
  const suspendedStatus = model(matched(fullDetails), snapshot({ service_line: { ...snapshot().service_line, subscription: { ...snapshot().service_line.subscription, is_suspended: true } } }), 'SL-6230001-80', single, mainReads());
  assert.deepEqual(suspendedStatus.alerts, [], 'a suspension reason was derived from the line status');
  const susp = withMain({ suspensions: [{ kind: 'text', code: null, text: 'Past due balance' }, { kind: 'text', code: null, text: 'Fraud review' }] }).alerts;
  assert.deepEqual(susp, [{ tone: 'danger', title: S.overlay_alert_suspended, text: 'Past due balance، Fraud review' }]);
  const reg = withMain({ obligations: [{ state: 'Required', type: 'travel', deadline: '2026-10-15', restricted: false }] }).alerts;
  assert.equal(reg.length, 1);
  assert.equal(reg[0].tone, 'warn');
  assert.equal(reg[0].title, S.overlay_alert_registration);
  assert.ok(reg[0].text.includes(S.overlay_obligation_travel) && reg[0].text.includes('2026-10-15'));
  // A type Starlink never named is still a requirement, shown without a name.
  assert.ok(!withMain({ obligations: [{ state: 'Required', type: null, deadline: '2026-10-15', restricted: false }] }).alerts[0].text.includes('undefined'));
  const restricted = withMain({ obligations: [{ state: 'Required', type: null, deadline: null, restricted: true }] }).alerts;
  assert.equal(restricted[0].tone, 'danger');
  assert.ok(restricted[0].text.includes(S.overlay_alert_restricted));
  const outage = withMain({ outages: [{ text: 'Network maintenance' }, { text: null }] }).alerts;
  assert.deepEqual(outage, [{ tone: 'warn', title: S.overlay_alert_outage, text: 'Network maintenance' }, { tone: 'warn', title: S.overlay_alert_outage, text: S.overlay_alert_outage_text }]);
  // A read that failed or is still running raises nothing.
  assert.deepEqual(withMain({ suspensions: { failed: true }, obligations: undefined, outages: { failed: true } }).alerts, []);
});

// ---- «الخدمة موقوفة بسبب مشكلة في الفوترة» — Starlink's category 1 ---------------------

const BILLING = { kind: 'billing', code: 1, text: null };
const suspendedLine = (extra = {}) => snapshot({ service_line: { ...snapshot().service_line, subscription: { ...snapshot().service_line.subscription, active: false, is_suspended: true, ...extra } } });
const billingModel = (main, snap = suspendedLine(), res = matched(fullDetails)) => model(res, snap, 'SL-6230001-80', single, mainReads(main));
const billingAlert = (m) => m.alerts.find((a) => a.title === S.overlay_alert_billing_suspended);
const hasReason = (m) => m.provider.some((r) => r.label === S.overlay_field_suspension_reason);

check('a billing suspension is said first, in the employee\'s words, with Starlink\'s own balance', () => {
  const m = billingModel({ suspensions: [BILLING], balances: [{ amount: 18.89, currency: 'EUR' }] });
  const alert = billingAlert(m);
  assert.ok(alert, 'no billing alert');
  assert.equal(m.alerts[0], alert, 'the billing alert is not first');
  assert.equal(alert.tone, 'danger');
  assert.equal(alert.title, '🔴 الخدمة موقوفة بسبب مشكلة في الفوترة');
  assert.equal(alert.text, 'يوجد استحقاق مالي يمنع استمرار الخدمة. تأكد من سداد الفواتير المستحقة قبل محاولة إعادة التفعيل.');
  assert.equal(alert.rows.length, 1);
  assert.equal(alert.rows[0].label, 'الرصيد المستحق');
  assert.ok(alert.rows[0].value.includes('18.89') && alert.rows[0].value.includes('EUR'), alert.rows[0].value);
  // The service card says why, and the badge too.
  assert.equal(value(m.provider, 'overlay_field_suspension_reason').text, 'مشكلة في الفوترة');
  assert.equal(m.serviceState.text, 'موقوف — مشكلة دفع');
  assert.equal(m.serviceState.tone, 'danger');
  // Nothing else repeats it: category 1 is not also a generic «تعليق نشط».
  assert.equal(m.alerts.filter((a) => a.title === S.overlay_alert_suspended).length, 0);
});

check('the amount is Starlink\'s balance or nothing — never a figure of ours', () => {
  for (const balances of [[], { failed: true }, [{ amount: 0, currency: 'EUR' }], undefined]) {
    const alert = billingAlert(billingModel({ suspensions: [BILLING], balances }));
    assert.ok(alert, 'the reason was lost with the amount');
    assert.deepEqual(alert.rows, [], 'an amount was shown that Starlink did not state: ' + JSON.stringify(balances));
  }
});

check('Suspended alone, a positive balance or a due date is NOT a billing suspension', () => {
  // The line suspended, no category: Starlink's plain word, no reason invented.
  const plain = billingModel({ suspensions: [] });
  assert.equal(billingAlert(plain), undefined);
  assert.equal(hasReason(plain), false);
  assert.equal(plain.serviceState.text, S.overlay_provider_suspended);
  // A balance owed and a cycle due, the line suspended: still nothing said about billing.
  const owing = billingModel({ suspensions: [], balances: [{ amount: 95, currency: 'EUR' }], billingCycle: { start: '2026-09-15', end: '2026-10-14', paymentDue: '2026-09-15', billingDay: 15 } });
  assert.equal(billingAlert(owing), undefined);
  assert.equal(owing.serviceState.text, S.overlay_provider_suspended);
  // A read that failed is not a category.
  assert.equal(billingAlert(billingModel({ suspensions: { failed: true } })), undefined);
});

check('another category is named in words; a code Starlink does not name is shown as its code', () => {
  const m = billingModel({ suspensions: [{ kind: 'kyc', code: 2, text: null }, { kind: 'unknown', code: 9, text: null }] });
  assert.equal(billingAlert(m), undefined);
  const generic = m.alerts.find((a) => a.title === S.overlay_alert_suspended);
  assert.ok(generic.text.includes(S.overlay_suspension_kyc));
  assert.ok(generic.text.includes('9') && !generic.text.includes('{code}'), generic.text);
  // Billing beside another category: both said, billing first and only once.
  const both = billingModel({ suspensions: [BILLING, { kind: 'manual', code: 3, text: null }] });
  assert.equal(both.alerts[0], billingAlert(both));
  assert.ok(both.alerts.find((a) => a.title === S.overlay_alert_suspended).text.includes(S.overlay_suspension_manual));
});

check('the reason belongs to a line that is down: an active line of a held account gets the alert, not the badge', () => {
  // Starlink's read is the ACCOUNT's (by ACC): every line of it is held. The
  // selected line's own rows say so only when that line is down.
  const active = billingModel({ suspensions: [BILLING] }, snapshot());
  assert.ok(billingAlert(active), 'the account-level reason was hidden');
  assert.equal(hasReason(active), false);
  assert.equal(active.serviceState.text, S.overlay_provider_active);
  // No line picked yet: the account's alert, and nothing about a line.
  const twoLines = { ...single, state: 'choose', serviceLineId: null, lines: [...single.lines, { service_line_id: 'SL-1000002-22', account_reference_id: single.account }] };
  const unpicked = model(matched(fullDetails), suspendedLine(), null, twoLines, mainReads({ suspensions: [BILLING] }));
  assert.ok(billingAlert(unpicked), 'the account-level reason waited for a pick');
  assert.equal(hasReason(unpicked), false);
});

check('a line in Standby says what «إعادة التفعيل» will do — on the package LEVANT recorded, never a choice', () => {
  const inStandby = snapshot({ service_line: { ...snapshot().service_line, subscription: { ...snapshot().service_line.subscription, product_id: 'gr-standby-mode', is_standby: true } } });
  const standbyAlert = (m) => m.alerts.find((a) => a.title === S.overlay_alert_standby);
  const open = model(matched({ ...fullDetails, plan: { package: 'unlimited', source: 'financial_value' } }), inStandby);
  assert.equal(standbyAlert(open).text, 'أكمل «إعادة التفعيل» لإعادة الخدمة على الباقة المفتوحة.');
  const hundred = model(matched({ ...fullDetails, plan: { package: '100gb', source: 'financial_value' } }), inStandby);
  assert.equal(standbyAlert(hundred).text, 'أكمل «إعادة التفعيل» لإعادة الخدمة على باقة 100 GB.');
  // The alert never promises what the press would refuse: each refusal of
  // the reactivation's Standby rules is said as itself, in its order.
  const why = (res) => standbyAlert(model(res, inStandby)).text;
  assert.equal(why(O.resolution({ ok: false, error: 'account_not_matched' })), S.overlay_alert_standby_unmatched);
  assert.equal(why(matched(null)), S.overlay_alert_standby_hidden, 'outside the reader\'s scope');
  const { plan: _withheld, ...restricted } = fullDetails;
  assert.equal(why(matched(restricted)), S.overlay_alert_standby_hidden, 'the restricted projection');
  assert.equal(why(matched({ ...fullDetails, device_comparison: { ...fullDetails.device_comparison, physical_match: false } })), S.overlay_alert_standby_other_device);
  const { device_comparison: _absent, ...noComparison } = fullDetails;
  assert.equal(why(matched(noComparison)), S.overlay_alert_standby_other_device, 'an older server that compared nothing');
  assert.equal(why(matched({ ...fullDetails, plan: null })), S.overlay_alert_standby_unknown);
  assert.equal(why(matched({ ...fullDetails, plan: { package: null, source: 'none' } })), S.overlay_alert_standby_unknown);
  // LEVANT not answered yet, or unreachable: the press asks it again, so the
  // package is named by where it lives.
  assert.equal(why(O.resolution({ ok: false, error: 'no_response' })), 'أكمل «إعادة التفعيل» لإعادة الخدمة على الباقة المسجّلة في LEVANT.');
  for (const text of [S.ops_sync_warn_provider_standby_transitional, standbyAlert(open).text, S.overlay_alert_standby_unknown, S.overlay_alert_standby_hidden]) {
    assert.ok(!/اختيار|اختر|يختار/.test(text), `a picker is implied: ${text}`);
  }
  // The control: a running line has no such alert.
  assert.equal(standbyAlert(model(matched(fullDetails))), undefined);
});

check('a scheduled stop is shown beside the service state; resuming is offered only for one', () => {
  const stop = withMain({ schedule: { endDate: '2026-10-20', stopScheduled: true, ended: false, canPause: false, canResume: true, canChangePlan: false } });
  assert.equal(value(stop.provider, 'overlay_field_schedule').text, S.overlay_schedule_stop_on.replace('{date}', '\u20662026-10-20\u2069'));
  assert.equal(value(stop.provider, 'overlay_field_next_steps').text, `${S.overlay_can_pause_no} · ${S.overlay_can_resume_yes}`);
  assert.ok(stop.alerts.some((a) => a.title === S.overlay_alert_stop_scheduled));
  const none = withMain({});
  assert.equal(value(none.provider, 'overlay_field_schedule').text, S.overlay_schedule_none);
  assert.equal(value(none.provider, 'overlay_field_next_steps').text, S.overlay_can_pause_yes, 'resume was offered with no stop scheduled');
  const ended = withMain({ schedule: { endDate: '2026-09-01', stopScheduled: false, ended: true, canPause: false, canResume: false, canChangePlan: true } });
  assert.equal(value(ended.provider, 'overlay_field_schedule').text, S.overlay_schedule_ended_on.replace('{date}', '\u20662026-09-01\u2069'));
});

check('usage is what Starlink measured; the add-on under its own name; no priority rows on an unlimited plan', () => {
  const m = withMain({});
  assert.equal(value(m.provider, 'overlay_field_usage').text, '12.3 GB');
  assert.equal(value(m.provider, 'overlay_field_overage').text, `Ocean Mode: ${S.overlay_usage_overage_off}`);
  assert.ok(!m.provider.some((r) => r.label === S.overlay_field_priority_data || r.label === S.overlay_field_speed), 'an unlimited plan drew priority rows');
  const on = withMain({ usage: { usedGB: 80, priority: null, extra: { name: 'Ocean Mode', on: true, pricePerGB: 1.5, currency: 'EUR' } } });
  assert.equal(value(on.provider, 'overlay_field_overage').text, `Ocean Mode: 1.5 EUR ${S.overlay_usage_per_gb}`);
  const unknown = withMain({ usage: { usedGB: null, priority: null, extra: null } });
  assert.equal(value(unknown.provider, 'overlay_field_usage').kind, 'missing');
  assert.equal(value(unknown.provider, 'overlay_field_overage').kind, 'missing');
});

// The live account (2026-10-03): Roam 100 GB, 100 of 100 GB priority used, Starlink's dish alert on.
const outOfPriority = {
  usage: { usedGB: 110.72, priority: { allowanceGB: 100, usedGB: 100 }, extra: null },
  devices: { dish: { reportedAt: '2026-10-03T16:38:42.000Z', uptimeS: 59000, alerts: ['data overage rate limited'], rateLimited: true }, routers: [] },
};
const iso2 = (s) => '⁦' + s + '⁩';

check('out of priority data: the line stays ACTIVE, and the limit is said beside it, not instead of it', () => {
  const m = withMain(outOfPriority);
  assert.equal(value(m.provider, 'overlay_field_provider_status').text, S.overlay_provider_active);
  assert.deepEqual(m.serviceState, { text: S.overlay_provider_active, tone: 'ok' });
  assert.equal(value(m.provider, 'overlay_field_usage').text, '110.7 GB');
  assert.equal(value(m.provider, 'overlay_field_priority_data').text, S.overlay_priority_of.replace('{used}', iso2('100 GB')).replace('{allowance}', iso2('100 GB')));
  assert.deepEqual(value(m.provider, 'overlay_field_speed'), { kind: 'alert', text: S.overlay_speed_limited });
  const alert = m.alerts.find((a) => a.title === S.overlay_alert_priority_exhausted);
  assert.ok(alert, 'no warning for a rate-limited line');
  assert.equal(alert.tone, 'warn');
  assert.equal(alert.text, S.overlay_alert_priority_used.replace('{used}', iso2('100 GB')).replace('{allowance}', iso2('100 GB')));
  for (const word of ['منتهية', 'موقوف', 'إيقاف', 'expired']) assert.ok(!alert.text.includes(word) && !alert.title.includes(word), word);
  // Without a usable allowance reading, the warning still stands — in Starlink's words, no numbers.
  const noNumbers = withMain({ usage: { usedGB: 110.72, priority: null, extra: null }, devices: outOfPriority.devices });
  assert.equal(noNumbers.alerts.find((a) => a.title === S.overlay_alert_priority_exhausted).text, S.overlay_alert_priority_text);
  assert.deepEqual(value(noNumbers.provider, 'overlay_field_speed'), { kind: 'alert', text: S.overlay_speed_limited });
});

check('healthy priority data warns of nothing; an unknown reading never invents exhaustion', () => {
  const healthy = withMain({ usage: { usedGB: 40, priority: { allowanceGB: 100, usedGB: 40 }, extra: null } });
  assert.ok(!healthy.alerts.some((a) => a.title === S.overlay_alert_priority_exhausted));
  assert.equal(value(healthy.provider, 'overlay_field_speed').text, S.overlay_speed_normal);
  assert.equal(value(healthy.provider, 'overlay_field_priority_data').text, S.overlay_priority_of.replace('{used}', iso2('40 GB')).replace('{allowance}', iso2('100 GB')));
  // 100 of 100 used, but Starlink raised no alert: the numbers alone do not say "limited".
  const full = withMain({ usage: outOfPriority.usage });
  assert.ok(!full.alerts.some((a) => a.title === S.overlay_alert_priority_exhausted), 'exhaustion was inferred from the numbers');
  assert.equal(value(full.provider, 'overlay_field_speed').text, S.overlay_speed_normal);
  for (const devices of [{ failed: true }, { dish: null, routers: [] }, { dish: { reportedAt: null, alerts: [], rateLimited: null }, routers: [] }]) {
    const m = withMain({ usage: outOfPriority.usage, devices });
    assert.ok(!m.alerts.some((a) => a.title === S.overlay_alert_priority_exhausted), JSON.stringify(devices));
    assert.notEqual(value(m.provider, 'overlay_field_speed').text, S.overlay_speed_limited, JSON.stringify(devices));
  }
  // Still being read: loading, never a verdict.
  const loading = withMain({ usage: outOfPriority.usage, devices: undefined });
  assert.equal(value(loading.provider, 'overlay_field_speed').kind, 'loading');
});

check('the warning belongs to the line on screen: none before a pick, and it follows the fresh read', () => {
  const choose = { state: 'choose', serviceLineId: null, account: 'ACC-8550001-11111-12', lines: [{ service_line_id: 'SL-1-1' }, { service_line_id: 'SL-2-2' }] };
  const waiting = model(matched(fullDetails), snapshot({ service_line: null }), null, choose, mainReads(outOfPriority));
  assert.ok(!waiting.alerts.some((a) => a.title === S.overlay_alert_priority_exhausted), 'a warning was drawn for a line nobody picked');
  // A fresh read that no longer carries Starlink's alert clears it.
  const cleared = withMain({ usage: { usedGB: 110.8, priority: null, extra: null }, devices: { dish: { reportedAt: '2026-10-03T16:45:57.000Z', alerts: [], rateLimited: false }, routers: [] } });
  assert.ok(!cleared.alerts.some((a) => a.title === S.overlay_alert_priority_exhausted));
  assert.ok(!cleared.provider.some((r) => r.label === S.overlay_field_priority_data || r.label === S.overlay_field_speed));
});

check('the dish and the router report apart: a time and an uptime, never "online"', () => {
  const m = withMain({});
  const iso = (s) => '⁦' + s + '⁩';
  assert.equal(value(m.provider, 'overlay_field_dish_report').text, `${iso('T:2026-10-03T07:56:12.000Z')} · ${S.overlay_uptime.replace('{d}', S.overlay_duration_hm.replace('{h}', '15').replace('{m}', '20'))}`);
  assert.equal(value(m.provider, 'overlay_field_router_report').text, `${iso('T:2026-10-03T07:56:14.000Z')} · ${S.overlay_uptime.replace('{d}', S.overlay_duration_dh.replace('{d}', '1').replace('{h}', '1'))}`);
  for (const key of ['overlay_field_dish_report', 'overlay_field_router_report']) assert.ok(!/متصل|online/i.test(value(m.provider, key).text), key);
  const none = withMain({ devices: { dish: null, routers: [] } });
  assert.equal(value(none.provider, 'overlay_field_dish_report').kind, 'missing');
  assert.equal(value(none.provider, 'overlay_field_router_report').kind, 'missing');
  assert.equal(value(withMain({ devices: { failed: true } }).provider, 'overlay_field_dish_report').kind, 'unreadable');
});

check('the payment method is present or not — nothing about it', () => {
  assert.equal(value(withMain({ paymentMethod: true }).provider, 'overlay_field_payment_method').text, S.overlay_payment_method_present);
  assert.equal(value(withMain({ paymentMethod: false }).provider, 'overlay_field_payment_method').text, S.overlay_payment_method_absent);
  assert.equal(value(withMain({ paymentMethod: null }).provider, 'overlay_field_payment_method').kind, 'missing');
});

check('data sharing says where it stands, beside the action that changes it', () => {
  assert.deepEqual(withMain({ dataSharing: 'off' }).dataSharing, { kind: 'value', text: S.overlay_data_sharing_off, tone: 'ok' });
  assert.deepEqual(withMain({ dataSharing: 'on' }).dataSharing, { kind: 'value', text: S.overlay_data_sharing_on, tone: 'warn' });
  assert.equal(withMain({ dataSharing: null }).dataSharing.kind, 'missing');
  assert.equal(withMain({ dataSharing: { failed: true } }).dataSharing.kind, 'unreadable');
  assert.equal(withMain({ dataSharing: undefined }).dataSharing.kind, 'loading');
});

check('a read still running is loading, never a failure; the line waits for a pick', () => {
  const m = withMain({ billingCycle: undefined, usage: undefined, devices: undefined });
  for (const key of ['overlay_field_cycle', 'overlay_field_usage', 'overlay_field_dish_report']) assert.equal(value(m.provider, key).kind, 'loading', key);
  const choose = { state: 'choose', serviceLineId: null, account: 'ACC-8550001-11111-12', lines: [{ service_line_id: 'SL-1-1' }, { service_line_id: 'SL-2-2' }] };
  const waiting = model(matched(fullDetails), snapshot({ service_line: null }), null, choose, mainReads({ schedule: { endDate: '2026-10-20', stopScheduled: true, ended: false, canPause: true, canResume: true, canChangePlan: true } }));
  for (const key of ['overlay_field_usage', 'overlay_field_schedule', 'overlay_field_dish_report']) assert.equal(value(waiting.provider, key).kind, 'pending', key);
  assert.ok(!waiting.alerts.some((a) => a.title === S.overlay_alert_stop_scheduled), 'a stop was announced for a line nobody picked');
  // The account's own billing does not wait for a line.
  assert.equal(value(waiting.provider, 'overlay_field_cycle').kind, 'value');
});

check('details: each tab says what it holds, or why it holds nothing', () => {
  const d = (tab, data) => O.detailsModel(tab, data, { strings: S, formatMoney: money, formatInstant: (iso) => 'T:' + iso });
  assert.equal(d('payments', undefined).state, 'loading');
  assert.equal(d('payments', { failed: true }).text, S.overlay_details_failed);
  assert.equal(d('payments', []).text, S.overlay_details_no_payments);
  assert.equal(d('plans', { needsLine: true }).text, S.overlay_details_choose_line);
  const pay = d('payments', [{ date: '2026-09-13', amount: 95, currency: 'EUR', status: 'Captured', failed: false, failureReason: null, description: null },
    { date: '2026-08-13', amount: 95, currency: 'EUR', status: 'Failed', failed: true, failureReason: 'card_declined', description: null }]);
  assert.equal(pay.state, 'table');
  assert.deepEqual(pay.rows[0].cells, ['2026-09-13', '95 EUR', 'Captured', '']);
  assert.equal(pay.rows[1].tone, 'danger');
  assert.equal(pay.rows[1].cells[2], S.overlay_payment_failed);
  const plans = d('plans', [{ productId: 'a', name: 'Roam Unlimited', description: null, price: 95, currency: 'EUR', current: true }, { productId: 'b', name: 'Roam 50GB', description: 'x', price: null, currency: null, current: false }]);
  assert.equal(plans.note, S.overlay_plans_note);
  assert.equal(plans.rows[0].cells[0], `Roam Unlimited — ${S.overlay_plan_current}`);
  assert.equal(plans.rows[0].cells[1], '95 EUR');
  assert.equal(plans.rows[1].cells[1], '—', 'a price was invented');
  const contact = d('contact', { name: 'CUSTOMER', email: null, phone: null, serviceAddress: 'Somewhere 1' });
  assert.equal(contact.state, 'pairs');
  assert.equal(contact.note, S.overlay_contact_note);
  assert.deepEqual(contact.rows.map((r) => r.label), [S.overlay_field_contact_name, S.overlay_field_service_address]);
  assert.equal(d('contact', { name: null, email: null, phone: null, serviceAddress: null }).text, S.overlay_details_no_contact);
  assert.equal(d('orders', { count: 0 }).text, S.overlay_details_no_orders);
  assert.deepEqual(d('orders', { count: 2 }).rows, [{ label: S.overlay_orders_count, value: '2' }]);
  const device = d('device', mainReads().devices);
  assert.equal(device.state, 'pairs');
  assert.equal(device.note, S.overlay_device_note);
  const pairs = Object.fromEntries(device.rows.map((r) => [r.label, r.value]));
  assert.equal(pairs[S.overlay_dev_dish_report], 'T:2026-10-03T07:56:12.000Z');
  assert.equal(pairs[S.overlay_dev_obstruction], '0.01%');
  assert.equal(pairs[S.overlay_dev_latency], '35 ms');
  assert.equal(pairs[S.overlay_dev_alerts], S.overlay_dev_no_alerts);
  assert.equal(pairs[`${S.overlay_router} — ${S.overlay_dev_clients}`], '10');
  assert.equal(d('device', { dish: null, routers: [] }).text, S.overlay_details_no_device);
  assert.equal(d('device', { needsLine: true }).text, S.overlay_details_choose_line);
  assert.equal(d('users', [{ email: 'a@b', roles: ['Admin'] }]).rows[0].cells[1], 'Admin');
  for (const tab of O.DETAIL_TABS) assert.ok(S['overlay_tab_' + tab], tab);
});

check('details: «تحليل الاستهلاك» draws the verdict, the exact cycles and the figures', () => {
  const R = globalThis.OPS_PROVIDER_READS;
  const A = globalThis.OPS_USAGE_ANALYSIS;
  const d = (data) => O.detailsModel('usage', data, { strings: S });
  const at = (m, gb, day = 3) => ({
    startDate: `2026-${String(m).padStart(2, '0')}-${String(day).padStart(2, '0')}T00:00:00+00:00`,
    endDate: `2026-${String(m + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}T00:00:00+00:00`,
    totalAmountGB: gb,
    dataUsageSummaryLines: [{ summaryLineType: 1, activeFrom: m === 7 ? '2026-07-10T00:00:00+00:00' : null }],
  });
  const analysis = A.analyze(R.usageCycles({ content: { billingCyclesAnnotated: [at(6, 120), at(7, 'x'), at(8, 40), at(9, 30), at(10, 5)] } }), { now: Date.parse('2026-10-20T00:00:00Z') });
  const model = d(analysis);

  assert.equal(model.state, 'analysis');
  // Three readings (July has none): June's 120 GB is among the latest three.
  assert.deepEqual(model.verdict, { tone: 'danger', title: S.usage_verdict_red, reason: S.usage_reason_recent_high });
  assert.deepEqual(model.columns, [S.usage_col_cycle, S.usage_col_range, S.usage_col_usage]);
  assert.deepEqual(model.rows.map((r) => r.cells), [
    [S.usage_cycle_label('يونيو'), '2026-06-03 → 2026-07-03', '120.0 GB'],
    [`${S.usage_cycle_label('يوليو')} — ${S.usage_note_started_mid_cycle}`, '2026-07-03 → 2026-08-03', S.usage_value_missing],
    [S.usage_cycle_label('أغسطس'), '2026-08-03 → 2026-09-03', '40.0 GB'],
    [S.usage_cycle_label('سبتمبر'), '2026-09-03 → 2026-10-03', '30.0 GB'],
  ], 'a missing reading was drawn as a number, or the running cycle as a reading');
  assert.equal(model.rows[0].tone, 'danger', 'a cycle at or over 100 GB is not marked');
  const pairs = Object.fromEntries(model.pairs.map((p) => [p.label, p.value]));
  assert.equal(pairs[S.usage_metric_high_cycles], '1');
  assert.equal(pairs[S.usage_report_missing], 'يناير، فبراير، مارس، أبريل، مايو');
  assert.equal(pairs[S.usage_report_running], '2026-10-03 → 2026-11-03');
  assert.ok(model.note.includes(S.usage_details_note));

  // Each verdict wears the panel's own tone.
  const tone = (values) => d(A.analyze(R.usageCycles({ content: { billingCyclesAnnotated: values.map((gb, i) => at(i + 1, gb)) } }), { now: Date.parse('2026-10-20T00:00:00Z') })).verdict.tone;
  assert.equal(tone([10, 10, 10]), 'ok');
  assert.equal(tone([10, 10, 100]), 'danger');
  assert.equal(tone([90, 10, 10]), 'warn');
  // And nothing to draw is said, not an empty table.
  assert.equal(d({ failed: true }).text, S.overlay_details_failed);
  assert.equal(d({ needsLine: true }).text, S.overlay_details_choose_line);
  assert.equal(d(undefined).state, 'loading');
});

// ---- Starlink's live plan against LEVANT's record ---------------------------

const planAlert = (m) => m.alerts.find((a) => a.title === S.overlay_alert_plan_mismatch) || null;
const requestAlert = (m) => m.alerts.find((a) => a.title === S.overlay_alert_plan_request_changed) || null;
/** The verdict LEVANT gives when the plan is the only field in question. */
const planVerdict = (stored, live) => (!stored || !live ? verdict('unknown', { plan: field('unknown', null, stored) })
  : stored === live ? verdict('synced', { plan: field('same', live, stored) })
    : verdict('mismatch', { plan: field('different', live, stored) }));
const onPlan = (description, stored, live, extra = {}) => model(
  matched({ ...fullDetails, plan: stored === undefined ? fullDetails.plan : { package: stored, source: 'financial_value' }, convergence: planVerdict(stored === undefined ? 'unlimited' : stored, live), ...extra }, live),
  snapshot({ service_line: { ...snapshot().service_line, subscription: { ...snapshot().service_line.subscription, product_description: description } } }),
);

check('Starlink and LEVANT on the same plan: «متزامن», and no warning', () => {
  for (const [description, pkg] of [['Roam - 100 GB', '100gb'], ['Roam - Unlimited', 'unlimited']]) {
    const m = onPlan(description, pkg, pkg);
    assert.equal(m.planSync, 'synced', pkg);
    assert.equal(m.levantStatus, S.overlay_state_synced, pkg);
    assert.equal(m.tone, 'ok', pkg);
    assert.equal(planAlert(m), null, pkg);
    assert.equal(m.state, O.STATE.MATCHED);
  }
});

check('a different plan: the account is still matched, the chip says it needs a sync, and the warning comes first', () => {
  for (const [description, live, stored] of [['Roam - 100 GB', '100gb', 'unlimited'], ['Roam - Unlimited', 'unlimited', '100gb']]) {
    const m = onPlan(description, stored, live, { last_synced_at: '2026-09-15T08:00:00+00:00' });
    assert.equal(m.state, O.STATE.MATCHED, 'identity is still matched');
    assert.equal(m.planSync, 'mismatch');
    assert.equal(m.levantStatus, S.overlay_state_needs_sync);
    assert.notEqual(m.levantStatus, S.overlay_state_synced);
    assert.equal(m.tone, 'warn');
    const alert = planAlert(m);
    assert.ok(alert, 'no mismatch warning');
    assert.equal(m.alerts[0], alert, 'the warning is not first');
    assert.deepEqual(alert.rows.map((r) => [r.label, r.value]), [
      [S.overlay_plan_row_starlink, S['overlay_package_' + live]],
      [S.overlay_plan_row_levant, S['overlay_package_' + stored]],
      [S.overlay_plan_row_last_sync, 'T:2026-09-15T08:00:00+00:00'],
    ]);
    // Starlink's live plan leads the service card, in LEVANT's words, with
    // Starlink's own description kept beside it.
    assert.equal(value(m.provider, 'overlay_field_plan').text, S['overlay_package_' + live] + ' (\u2066' + description + '\u2069)');
    // LEVANT's record says what it holds, never Starlink's plan.
    assert.equal(value(m.levant, 'overlay_field_stored_plan').text, S['overlay_package_' + stored]);
  }
});

check('the plan warning leads even when Starlink has its own alerts to show', () => {
  const m = model(
    matched({ ...fullDetails, plan: { package: 'unlimited', source: 'financial_value' } }, '100gb'),
    snapshot(), 'SL-6230001-80', single,
    mainReads({
      suspensions: [{ kind: 'text', code: null, text: 'Past due balance' }],
      outages: [{ text: 'Network maintenance', since: null, until: null }],
      usage: { usedGB: 110.7, priority: { allowanceGB: 100, usedGB: 100 }, extra: null },
      devices: { dish: { reportedAt: '2026-10-03T07:56:12.000Z', uptimeS: 1, alerts: [], rateLimited: true }, routers: [] },
    }),
  );
  assert.ok(m.alerts.length >= 4, 'the fixture lost its other alerts');
  assert.equal(m.alerts[0], planAlert(m), 'the plan warning is not first');
});

check('the M501 case: Starlink on 100 GB, LEVANT still holding the open package and 130 — warned, never «متزامن»', () => {
  // The old screen drew LEVANT's stored package, no Starlink plan beside it,
  // and «مطابق في LEVANT» in green: the employee saw a matched account.
  const m = model(
    matched({ ...fullDetails, plan: { package: 'unlimited', source: 'financial_value' }, financial: { status: 'مدفوع', value_amount: '130.00', mailbox: 'bg.15' }, last_synced_at: null, convergence: planVerdict('unlimited', '100gb') }, '100gb'),
    snapshot({ service_line: { ...snapshot().service_line, subscription: { ...snapshot().service_line.subscription, product_id: 'cy-consumer-subscription-roam-100-0526', product_description: 'Roam - 100 GB' } } }),
  );
  const alert = planAlert(m);
  assert.ok(alert, 'the M501 mismatch was not shown');
  assert.equal(alert.rows[0].value, S.overlay_package_100gb);
  assert.equal(alert.rows[1].value, S.overlay_package_unlimited);
  assert.equal(alert.rows[2].value, S.overlay_value_never_synced);
  assert.equal(m.levantStatus, S.overlay_state_needs_sync);
  assert.equal(value(m.levant, 'overlay_field_levant_value').text, S.overlay_value_plan_price_unknown); // no linked price, not legacy money
  assert.ok(value(m.provider, 'overlay_field_plan').text.startsWith(S.overlay_package_100gb));
});

check('either side unknown: no direction is invented, and nothing is called synchronized', () => {
  // A product LEVANT does not sell (Standby, an unseen one): LEVANT names none.
  const liveUnknown = onPlan('Standby Mode', 'unlimited', null);
  assert.equal(liveUnknown.planSync, 'unknown');
  assert.equal(liveUnknown.levantStatus, S.overlay_state_matched);
  assert.equal(liveUnknown.tone, 'neutral');
  assert.equal(planAlert(liveUnknown), null);
  assert.equal(value(liveUnknown.provider, 'overlay_field_plan').text, 'Standby Mode', 'a plan was guessed for an unknown product');
  // Nothing recorded on LEVANT's side.
  const storedUnknown = onPlan('Roam - 100 GB', null, '100gb');
  assert.equal(storedUnknown.planSync, 'unknown');
  assert.equal(planAlert(storedUnknown), null);
  assert.deepEqual(value(storedUnknown.levant, 'overlay_field_stored_plan'), { kind: 'missing', text: S.overlay_value_plan_unknown });
  // LEVANT did not say (an older server, or no product read).
  assert.equal(model(matched(fullDetails)).planSync, 'unknown');
  // A reader LEVANT gives no record to compares nothing.
  const restricted = model(matched({ ...fullDetails, plan: null, last_synced_at: null }, '100gb'));
  assert.equal(restricted.planSync, 'unknown');
  assert.deepEqual(value(restricted.levant, 'overlay_field_stored_plan'), { kind: 'hidden', text: S.overlay_value_hidden });
  // Outside the website scope: no record, no comparison, no chip claim.
  assert.equal(model(matched(null, '100gb')).planSync, null);
  assert.equal(model(matched(null, '100gb')).levantStatus, S.overlay_state_matched);
});

// The live account (2026-10-04, against a server older than 0.10.3) read
// «لا تملك صلاحية عرضها» here: a key the server never sent was drawn as one it
// withheld. Absent is "not reported" (—); null is withheld.
check('a LEVANT that does not report the recorded plan shows nothing for it — never "withheld from you"', () => {
  const { plan, ...older } = { ...fullDetails, plan: { package: '100gb', source: 'financial_value' } };
  assert.ok(plan && !('plan' in older));
  const m = model(matched(older, '100gb'));
  assert.deepEqual(value(m.levant, 'overlay_field_stored_plan'), { kind: 'missing', text: S.overlay_value_missing });
  assert.equal(m.planSync, 'unknown');
  // Control: withheld is still said as withheld.
  assert.deepEqual(value(model(matched({ ...older, plan: null }, '100gb')).levant, 'overlay_field_stored_plan'), { kind: 'hidden', text: S.overlay_value_hidden });
});

check('a plan recorded only by the activation says so', () => {
  const m = model(matched({ ...fullDetails, plan: { package: '100gb', source: 'package_snapshot' } }, '100gb'));
  assert.equal(value(m.levant, 'overlay_field_stored_plan').text, S.overlay_package_100gb + ' — ' + S.overlay_plan_source_snapshot);
  assert.equal(m.planSync, 'synced');
});

check('the reviewed-signature plan match drives the panel detail: a different reviewed identity is a mismatch, missing match data stays unknown', () => {
  // The server's fixed_plan_match is the authoritative plan comparison. Once it
  // reaches the panel (background now passes it through), a reviewed identity
  // that differs is a mismatch — never shown as matched from a cruder fallback.
  const linked = { ...fullDetails, plan: { package: 'unlimited', source: 'financial_value', commercial_plan_id: 7, commercial_plan_name: 'الباقة المسجلة' } };
  const different = model(matched({ ...linked, fixed_plan_match: { state: 'matched', reason: 'exact_reviewed_signature', commercial_plan_id: 9, commercial_plan_name: 'باقة المزود', comparison: 'different', mode: 'live' } }, 'unlimited'));
  assert.equal(different.planSync, 'mismatch');
  // A matched, same identity is synced.
  const same = model(matched({ ...linked, fixed_plan_match: { state: 'matched', reason: 'exact_reviewed_signature', commercial_plan_id: 7, commercial_plan_name: 'الباقة المسجلة', comparison: 'same', mode: 'live' } }, 'unlimited'));
  assert.equal(same.planSync, 'synced');
  // Missing / unknown match data never reads as agreement.
  const unknown = model(matched({ ...linked, fixed_plan_match: { state: 'unknown', comparison: 'unknown', mode: 'off' } }, 'unlimited'));
  assert.equal(unknown.planSync, 'unknown');
  for (const id of [undefined, null, 0, -1, '7', 1.5]) {
    for (const comparison of ['same', 'different']) {
      const invalid = model(matched({ ...linked, fixed_plan_match: { state: 'matched', comparison, commercial_plan_id: id, mode: 'live' } }, 'unlimited'));
      assert.equal(invalid.planSync, 'unknown', 'status words without a valid identity are not agreement or difference');
    }
  }
});

check('no comparison while Starlink is read, before a line is picked, or before LEVANT answers', () => {
  const loading = O.viewModel({ snapshot: null, levant: matched(fullDetails, '100gb'), lineContext: null, serviceLineId: null, loading: true, strings: S });
  assert.equal(planAlert(loading), null);
  assert.equal(loading.planSync, null);
  const before = model(null);
  assert.equal(before.planSync, null);
  assert.equal(planAlert(before), null);
});

check('an open plan-change request built on a package Starlink no longer shows is flagged — and only then', () => {
  const open = { reference: 'PLN1234', current_package: '100gb', target_package: 'unlimited' };
  const changed = model(matched({ ...fullDetails, plan: { package: 'unlimited', source: 'financial_value' }, open_plan_change: open }, 'unlimited'));
  const alert = requestAlert(changed);
  assert.ok(alert, 'the stale request was not flagged');
  assert.deepEqual(alert.rows.map((r) => [r.label, r.value]), [
    [S.overlay_plan_request_filed.replace('{ref}', 'PLN1234'), S.overlay_plan_from_to.replace('{from}', S.overlay_package_100gb).replace('{to}', S.overlay_package_unlimited)],
    [S.overlay_plan_starlink_now, S.overlay_package_unlimited],
  ]);
  assert.equal(value(changed.levant, 'overlay_field_open_plan_change').text, 'PLN1234 — ' + alert.rows[0].value);
  // Starlink still on the package the request was built on: no warning.
  assert.equal(requestAlert(model(matched({ ...fullDetails, plan: { package: '100gb', source: 'financial_value' }, open_plan_change: open }, '100gb'))), null);
  // Starlink's plan unknown: nothing is claimed about the request.
  assert.equal(requestAlert(model(matched({ ...fullDetails, open_plan_change: open }, null))), null);
});

// ---- resolved is not synchronized: the device ---------------------------------

const deviceAlert = (m) => m.alerts.find((a) => a.title === S.overlay_alert_device_mismatch) || null;
const withDevice = (fields, live = 'unlimited', physicalMatch = true, convergence = syncedVerdict) => model(matched({
  ...fullDetails,
  device_comparison: { state: 'ignored-the-client-recomputes', physical_match: physicalMatch, fields: { ...fullDetails.device_comparison.fields, ...fields } },
  convergence,
}, live));

check('every compared field agrees — plan and device: «متزامن», and no device warning', () => {
  const m = withDevice({});
  assert.equal(m.deviceSync, 'synced');
  assert.equal(m.sync, 'synced');
  assert.equal(m.levantStatus, S.overlay_state_synced);
  assert.equal(deviceAlert(m), null);
});

check('the M1696 case: KIT stale in LEVANT — still the account, «يحتاج مزامنة», and only the KIT is listed', () => {
  const m = withDevice({ kit: { state: 'different', provider: 'KIT4M01422308KB5', stored: 'KIT-OLD-STALE' } }, 'unlimited', true,
    verdict('mismatch', { kit: field('different', 'KIT4M01422308KB5', 'KIT-OLD-STALE'), plan: field('same', 'unlimited', 'unlimited') }));
  assert.equal(m.state, O.STATE.MATCHED, 'identity is still matched');
  assert.equal(m.planSync, 'synced', 'the plan agrees…');
  assert.equal(m.sync, 'mismatch', '…and the chip still says it needs a sync');
  assert.equal(m.levantStatus, S.overlay_state_needs_sync);
  assert.equal(m.tone, 'warn');
  const alert = deviceAlert(m);
  assert.ok(alert, 'no device warning');
  assert.equal(alert.text, S.overlay_alert_device_mismatch_text);
  assert.equal(alert.footer, S.overlay_alert_device_mismatch_footer);
  assert.deepEqual(alert.rows.map((r) => r.label), [S.overlay_field_kit], 'a matching field cluttered the warning');
  assert.ok(alert.rows[0].value.includes('KIT4M01422308KB5') && alert.rows[0].value.includes('KIT-OLD-STALE'));
});

// 0.10.10 moved one boundary here. A KIT Starlink does not report used to keep
// the chip at «الحساب مطابق» forever; LEVANT now judges it, as a sync does: not
// reported is not compared (a sync would not touch LEVANT's), and the chip
// follows LEVANT's verdict. A field that could not be READ is still unknown.
check('missing in LEVANT is a difference; not reported by Starlink is not compared, never a mismatch', () => {
  const missing = withDevice({ ut: { state: 'different', provider: '2130880c-80616403-d992e656', stored: null } }, 'unlimited', true,
    verdict('mismatch', { ut: field('different', '2130880c-80616403-d992e656', null) }));
  assert.equal(missing.sync, 'mismatch');
  assert.ok(deviceAlert(missing).rows[0].value.includes(S.overlay_value_missing));
  const notRead = withDevice({ kit: { state: 'unknown', provider: null, stored: 'KIT406770602WWC' } }, 'unlimited', true,
    verdict('synced', { kit: field('not_reported', null, 'KIT406770602WWC'), plan: field('same', 'unlimited', 'unlimited') }));
  assert.equal(notRead.deviceSync, 'unknown');
  assert.equal(deviceAlert(notRead), null, 'a field Starlink did not report was called different');
  assert.equal(notRead.levantStatus, S.overlay_state_synced, 'the chip is LEVANT\'s verdict');
  const unreadable = withDevice({}, 'unlimited', true, verdict('unknown', { kit: field('unknown', null, 'KIT406770602WWC') }));
  assert.equal(unreadable.levantStatus, S.overlay_state_matched, 'unknown is identity only, never «متزامن»');
});

check('either the plan or the device differing is «يحتاج مزامنة» — on LEVANT\'s word', () => {
  const kitOnly = withDevice({ kit: { state: 'different', provider: 'K1', stored: 'K2' } }, 'unlimited', true, verdict('mismatch', { kit: field('different', 'K1', 'K2') }));
  assert.equal(kitOnly.levantStatus, S.overlay_state_needs_sync, 'plan synced, KIT different');
  const planOnly = withDevice({}, '100gb', true, planVerdict('unlimited', '100gb'));
  assert.equal(planOnly.planSync, 'mismatch');
  assert.equal(planOnly.deviceSync, 'synced');
  assert.equal(planOnly.levantStatus, S.overlay_state_needs_sync, 'KIT synced, plan different');
  assert.equal(withDevice({}, 'unlimited').levantStatus, S.overlay_state_synced, 'both synced');
});

check('another dish than the recorded one: «يحتاج مراجعة», and nobody is told to sync — a sync would refuse it', () => {
  const other = { state: 'different', provider: '4PBA09999999ZZZ', stored: '4PBA068083778CT' };
  const m = withDevice({ serial: other, kit: { state: 'different', provider: 'KIT999999', stored: 'KIT083778' }, ut: { state: 'unknown', provider: null, stored: null } }, 'unlimited', false,
    verdict('review', { serial: field('review', other.provider, other.stored), kit: field('review', 'KIT999999', 'KIT083778') }));
  assert.equal(m.deviceSync, 'different_device');
  assert.equal(m.sync, 'review');
  assert.equal(m.levantStatus, S.overlay_state_needs_review);
  assert.equal(m.tone, 'warn');
  assert.equal(deviceAlert(m), null, 'the repairable warning was drawn for another dish');
  const alert = m.alerts.find((a) => a.title === S.overlay_alert_device_other);
  assert.ok(alert, 'no different-device warning');
  assert.equal(alert.footer, S.overlay_alert_device_other_footer);
  assert.ok(!JSON.stringify(alert).includes('مزامنة LEVANT'), 'the employee was told to sync what a sync refuses');
  assert.deepEqual(alert.rows.map((r) => r.label), [S.overlay_field_serial, S.overlay_field_kit]);
  // The server's word decides: a different KIT on the SAME dish is repairable.
  assert.equal(withDevice({ kit: { state: 'different', provider: 'K1', stored: 'K2' } }, 'unlimited', true, verdict('mismatch', { kit: field('different', 'K1', 'K2') })).sync, 'mismatch');
  // A server that does not say is not proof of the same dish.
  const unsaid = model(matched({ ...fullDetails, device_comparison: { fields: { ...fullDetails.device_comparison.fields, kit: { state: 'different', provider: 'K1', stored: 'K2' } } } }, 'unlimited'));
  assert.equal(unsaid.deviceSync, 'different_device');
});

check('a reader the server compares nothing for gets identity only — no device values', () => {
  // The reader LEVANT withholds its record from gets no verdict either.
  const m = model(matched({ ...fullDetails, device_comparison: null, convergence: null }, 'unlimited'));
  assert.equal(m.deviceSync, null);
  assert.equal(m.levantStatus, S.overlay_state_matched, 'called synchronized without a device comparison');
  assert.equal(deviceAlert(m), null);
  // An older server that never sends either field: the same.
  const { device_comparison: _, convergence: __, ...older } = fullDetails;
  assert.equal(model(matched(older, 'unlimited')).levantStatus, S.overlay_state_matched);
});

check('the device names another account: a red conflict, never an ordinary «يحتاج مزامنة»', () => {
  for (const code of ['device_registered_elsewhere', 'identity_conflict']) {
    const m = model(O.resolution({ ok: false, error: code }));
    assert.equal(m.state, O.STATE.AMBIGUOUS, code);
    assert.ok(O.blocksWrites(O.resolution({ ok: false, error: code })), code + ': writes are not blocked');
    assert.equal(m.alerts[0].title, S.overlay_alert_identity_conflict, code);
    assert.equal(m.alerts[0].tone, 'danger');
    assert.equal(deviceAlert(m), null);
    assert.notEqual(m.levantStatus, S.overlay_state_needs_sync, code);
  }
  // The control: not found is not a conflict.
  assert.ok(!model(O.resolution({ ok: false, error: 'account_not_matched' })).alerts.some((a) => a.title === S.overlay_alert_identity_conflict));
});

check('another account or another line is read afresh: no earlier mismatch survives in the model', () => {
  // The model is a pure function of what it is handed: the next account's
  // answer carries its own comparison and nothing of the last one.
  const before = withDevice({ kit: { state: 'different', provider: 'K1', stored: 'K2' } }, 'unlimited', true, verdict('mismatch', { kit: field('different', 'K1', 'K2') }));
  assert.ok(deviceAlert(before));
  const after = model(matched({ ...fullDetails, convergence: syncedVerdict }, 'unlimited'));
  assert.equal(deviceAlert(after), null);
  assert.equal(after.levantStatus, S.overlay_state_synced);
});

// ---- «متزامن» is LEVANT's verdict, every provider-backed field (0.10.10) ----------

const fieldsAlert = (m, key) => m.alerts.find((a) => a.title === S['overlay_alert_fields_' + key]) || null;

check('the production case: Starlink Active, LEVANT stopped, plan and device agreeing — «يحتاج مزامنة», never «متزامن»', () => {
  // The old screen compared the plan and the device and called this
  // synchronized: they agreed, and the status was never asked about.
  const m = withDevice({}, 'unlimited', true, verdict('mismatch', {
    service_status: field('different', 'فعال', 'إيقاف مؤقت'),
    plan: field('same', 'unlimited', 'unlimited'),
    serial: field('same', '4PBA068083778CT', '4PBA068083778CT'),
  }));
  assert.equal(m.planSync, 'synced');
  assert.equal(m.deviceSync, 'synced');
  assert.equal(m.sync, 'mismatch');
  assert.equal(m.levantStatus, S.overlay_state_needs_sync);
  assert.equal(m.tone, 'warn');
  const alert = fieldsAlert(m, 'mismatch');
  assert.ok(alert, 'the differing status was not shown');
  assert.equal(alert.footer, S.overlay_alert_fields_mismatch_footer);
  assert.deepEqual(alert.rows, [{
    label: S.overlay_convergence_service_status,
    value: S.overlay_device_values.replace('{starlink}', '\u2066فعال\u2069').replace('{levant}', '\u2066إيقاف مؤقت\u2069'),
  }]);
  // The plan and the device keep their own alerts, and are not listed twice.
  assert.ok(!alert.rows.some((r) => r.label === S.overlay_field_serial));
});

check('each differing field is listed once, with both values; agreeing ones are not', () => {
  const m = withDevice({}, 'unlimited', true, verdict('mismatch', {
    account_name: field('different', 'NEW CUSTOMER NAME', 'OLD CUSTOMER NAME'),
    acc: field('different', 'ACC-1', 'ACC-2'),
    payment_due_date: field('different', '2026-10-13', '2026-09-13'),
    // Starlink's billing day, as Starlink states it (31 stays 31 in September).
    payment_date: field('different', '31', '30'),
    provider_alias: { state: 'different', reason: null, values_hidden: true, provider: null, levant: null },
    service_status: field('same', 'فعال', 'فعال'),
  }));
  const alert = fieldsAlert(m, 'mismatch');
  assert.deepEqual(alert.rows.map((r) => r.label), [
    S.overlay_convergence_account_name, S.overlay_convergence_acc, S.overlay_convergence_payment_due_date, S.overlay_convergence_payment_date,
    S.overlay_convergence_provider_alias,
  ]);
  assert.ok(alert.rows[0].value.includes('NEW CUSTOMER NAME') && alert.rows[0].value.includes('OLD CUSTOMER NAME'));
  assert.ok(alert.rows[3].value.includes('31') && alert.rows[3].value.includes('30'));
  // Withheld values are said as withheld, never as empty.
  assert.equal(alert.rows[4].value, S.overlay_convergence_values_hidden);
});

check('on a linked account the money field is explained in the generic table, and the commercial plan is never listed there as a raw id', () => {
  // Off mode still writes financial_value_amount, so a stale money field moves
  // the chip to «يحتاج مزامنة»; the generic table must say WHY. The commercial
  // plan has its own named alert — its convergence field carries internal plan
  // ids and must never surface here as a raw number.
  // The commercial comparison is in `review` (a raw-id difference) — exactly the
  // state that would reach the generic review table if it were not excluded.
  const linked = model(matched({
    ...fullDetails,
    plan: { package: 'unlimited', source: 'financial_value', commercial_plan_id: 7, commercial_plan_name: 'الباقة المفتوحة' },
    convergence: verdict('review', {
      plan: field('different', '100gb', 'unlimited'),
      commercial_plan: field('review', '9', '7'),
    }),
  }, '100gb'));
  const alert = fieldsAlert(linked, 'mismatch');
  assert.ok(alert, 'the money difference was not explained');
  const planRow = alert.rows.find((r) => r.label === S.overlay_convergence_plan);
  assert.ok(planRow, 'the money/plan field was not listed');
  // Shown by Arabic package name, never a raw token or a plan id.
  assert.ok(planRow.value.includes(S.overlay_package_100gb) && planRow.value.includes(S.overlay_package_unlimited));
  // The commercial plan's internal ids ('9'/'7') must not appear in ANY alert
  // row — it is named by the plan alert, never dumped raw here.
  assert.ok(!linked.alerts.some((a) => (a.rows || []).some((r) => /\b[79]\b/.test(String(r.value)))), 'a raw commercial plan id leaked into an alert');

  // Control: an UNLINKED account keeps 'plan' in its own alert, never listed in
  // the generic table twice.
  const unlinked = model(matched({
    ...fullDetails,
    plan: { package: 'unlimited', source: 'financial_value' },
    convergence: verdict('mismatch', { plan: field('different', '100gb', 'unlimited'), service_status: field('different', 'فعال', 'إيقاف مؤقت') }),
  }, '100gb'));
  assert.ok(!fieldsAlert(unlinked, 'mismatch').rows.some((r) => r.label === S.overlay_convergence_plan), 'the plan field must stay in its own alert when unlinked');
});

check('a difference a sync may not touch is «يحتاج مراجعة», and nobody is told to sync it', () => {
  const m = withDevice({}, 'unlimited', true, verdict('review', {
    billing_account: { state: 'review', reason: 'billing_mailbox_mismatch', values_hidden: true, provider: null, levant: null },
    device_type: field('review', 'mini', 'standard'),
    account_name: field('different', 'NEW', 'OLD'),
  }));
  assert.equal(m.sync, 'review');
  assert.equal(m.levantStatus, S.overlay_state_needs_review);
  const review = fieldsAlert(m, 'review');
  assert.deepEqual(review.rows.map((r) => r.label), [S.overlay_convergence_billing_account, S.overlay_convergence_device_type]);
  assert.equal(review.rows[0].value, S.overlay_convergence_values_hidden, 'a mailbox reached a reader not allowed it');
  assert.ok(review.rows[1].value.includes(S.overlay_device_type_mini) && review.rows[1].value.includes(S.overlay_device_type_standard));
  assert.ok(!JSON.stringify(review).includes('مزامنة LEVANT'), 'the employee was told to sync what a sync never writes');
  // The sync-able field beside it is still listed for the sync.
  assert.deepEqual(fieldsAlert(m, 'mismatch').rows.map((r) => r.label), [S.overlay_convergence_account_name]);
});

check('the plan and the device keep their own alerts, and are never listed a second time', () => {
  const m = withDevice({ kit: { state: 'different', provider: 'K1', stored: 'K2' } }, '100gb', true, verdict('mismatch', {
    plan: field('different', '100gb', 'unlimited'),
    kit: field('different', 'K1', 'K2'),
    serial: field('review', 'S1', 'S2'),
  }));
  assert.ok(planAlert(m), 'the plan lost its alert');
  assert.ok(deviceAlert(m), 'the device lost its alert');
  assert.equal(fieldsAlert(m, 'mismatch'), null, 'the plan or the KIT was listed twice');
  assert.equal(fieldsAlert(m, 'review'), null, 'the serial was listed outside the device alert');
});

check('every field LEVANT may list has an Arabic label — none is drawn as a key', () => {
  // The worker relays these keys (`OPS_CONVERGENCE_FIELDS`); the plan and the
  // device have alerts of their own.
  for (const key of ['account_number', 'account_name', 'acc', 'service_status', 'payment_due_date', 'payment_date', 'provider_alias', 'device_type', 'billing_account']) {
    assert.ok(typeof S['overlay_convergence_' + key] === 'string' && S['overlay_convergence_' + key] !== '', key);
  }
});

check('LEVANT unable to decide is identity only — never «متزامن», never a guessed difference', () => {
  for (const c of [
    verdict('unknown', { service_status: field('unknown', null, 'فعال') }),
    { state: 'not-a-state', reason: null, fields: {} },
  ]) {
    const m = withDevice({}, 'unlimited', true, c);
    assert.equal(m.sync, 'unknown');
    assert.equal(m.levantStatus, S.overlay_state_matched);
    assert.equal(m.tone, 'neutral');
    assert.equal(fieldsAlert(m, 'mismatch'), null);
  }
  // A verdict of «synced» is the only way to the green chip.
  assert.equal(withDevice({}, 'unlimited', true, syncedVerdict).levantStatus, S.overlay_state_synced);
});

// ---- a Priority line (0.16.0), shaped like M2049 (2026-10-31) ---------------

const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';
const B500 = 'cy-consumer-local-priority-500gb-data-block';
// Read on 11 November — inside both fixtures' cycles; a page read always
// carries its time, and the cycle is judged at it (cycleOf).
const prioritySnapshot = (pool) => snapshot({ data_pool: pool, observed_at: '2026-11-11T10:00:00.000Z' });
const readPool = {
  data_pool_id: POOL, base_product_id: 'cy-consumer-local-priority-terminal-access-fee', data_product_type: 'Land',
  usage_limit_bytes: 411290322581, automatic_top_up: false,
  recurring: [{ product_id: B500, units: 1, unit_bytes: 500000000000 }, { product_id: 'cy-consumer-local-priority-50gb-data-block', units: 0, unit_bytes: 50000000000 }],
  current_cycle: [{ product_id: B500, count: 1, bytes: 411290322581, type: 'RecurringPerBillingCycle', starts_at: '2026-10-26T12:15:48+00:00', expires_at: '2026-11-21T00:00:00+00:00' }],
};

check('a Priority line shows what renews, what this cycle holds and until when, and the top-up switch', () => {
  const m = model(matched(fullDetails), prioritySnapshot(readPool));
  assert.equal(value(m.provider, 'overlay_field_data_blocks').text, `1 × ${iso2('500 GB')}`, 'a zero-unit size is not a block');
  assert.equal(value(m.provider, 'overlay_field_data_blocks_cycle').text,
    S.overlay_data_blocks_until.replace('{amount}', iso2('411.3 GB')).replace('{date}', iso2('2026-11-21')));
  assert.equal(value(m.provider, 'overlay_field_top_up').text, S.overlay_top_up_off);
  // A line with no pool has none of these rows.
  assert.ok(!model(matched(fullDetails)).provider.some((r) => r.label === S.overlay_field_data_blocks));
  // A pool the page could not read is unreadable, never "no blocks".
  const unread = model(matched(fullDetails), prioritySnapshot({ data_pool_id: POOL, read_error: 'http_503' }));
  assert.equal(value(unread.provider, 'overlay_field_data_blocks').kind, 'unreadable');
});

check('the observed add-to-current-cycle shows current capacity, what renews, the one-off and the next configuration apart', () => {
  const B50 = 'cy-consumer-local-priority-50gb-data-block';
  const observed = { ...readPool, usage_limit_bytes: 100000000000,
    recurring: [{ product_id: B50, units: 2, unit_bytes: 50000000000 }, { product_id: B500, units: 0, unit_bytes: 500000000000 }],
    current_cycle: [
      { product_id: B50, count: 1, bytes: 50000000000, type: 'RecurringPerBillingCycle', starts_at: '2026-11-05T00:00:00+00:00', expires_at: '2026-12-05T00:00:00+00:00' },
      { product_id: B50, count: 1, bytes: 50000000000, type: 'OneTimePurchase', starts_at: '2026-11-11T09:00:00+00:00', expires_at: '2026-12-05T00:00:00+00:00' },
    ] };
  const m = model(matched(fullDetails), prioritySnapshot(observed));
  assert.equal(value(m.provider, 'overlay_field_data_blocks_cycle').text,
    S.overlay_data_blocks_until.replace('{amount}', iso2('100 GB')).replace('{date}', iso2('2026-12-05')), 'current capacity holds both blocks once');
  assert.equal(value(m.provider, 'overlay_field_data_blocks_recurring_now').text, iso2('50 GB'), 'what renews now is the one recurring block');
  assert.equal(value(m.provider, 'overlay_field_data_blocks_one_time').text, iso2('50 GB'));
  assert.equal(value(m.provider, 'overlay_field_data_blocks').text,
    S.overlay_data_blocks_from.replace('{blocks}', `2 × ${iso2('50 GB')}`).replace('{date}', iso2('2026-12-05')), 'the reserved 2 × 50 GB starts with the next cycle');
  // Steady state: no one-off row, and the monthly configuration has no start date.
  const steady = model(matched(fullDetails), prioritySnapshot(readPool));
  assert.ok(!steady.provider.some((r) => r.label === S.overlay_field_data_blocks_one_time));
  assert.equal(value(steady.provider, 'overlay_field_data_blocks').text, `1 × ${iso2('500 GB')}`);
  // A one-off whose size is not stated in bytes is still shown, by count.
  const unsized = model(matched(fullDetails), prioritySnapshot({ ...observed, current_cycle: [observed.current_cycle[0], { ...observed.current_cycle[1], bytes: null }] }));
  assert.equal(value(unsized.provider, 'overlay_field_data_blocks_one_time').text, S.overlay_data_blocks_units_size_unknown.replace('{count}', iso2('1')));
  // Blocks nobody dated: the cycle cannot be judged, so no pending change and
  // no start date are claimed — the reservation is shown as it is.
  const undated = model(matched(fullDetails), prioritySnapshot({ ...observed, current_cycle: observed.current_cycle.map(({ expires_at, ...b }) => b) }));
  assert.equal(value(undated.provider, 'overlay_field_data_blocks').text, `2 × ${iso2('50 GB')}`);
  // A pending change whose renewing blocks end on two different dates: «from
  // the next cycle», never one of them guessed and never an empty date.
  const split = model(matched(fullDetails), prioritySnapshot({ ...observed, current_cycle: [
    { ...observed.current_cycle[0] },
    { product_id: B500, count: 1, bytes: 500000000000, type: 'RecurringPerBillingCycle', starts_at: '2026-11-06T00:00:00+00:00', expires_at: '2026-12-06T00:00:00+00:00' },
  ] }));
  assert.equal(value(split.provider, 'overlay_field_data_blocks').text, S.overlay_data_blocks_next.replace('{blocks}', `2 × ${iso2('50 GB')}`));
  // The same pool read with no time: what renews now cannot be judged, so
  // neither it nor a start date is claimed.
  const untimed = model(matched(fullDetails), snapshot({ data_pool: observed, observed_at: null }));
  assert.equal(value(untimed.provider, 'overlay_field_data_blocks_recurring_now').text, '—');
  assert.equal(value(untimed.provider, 'overlay_field_data_blocks').text, `2 × ${iso2('50 GB')}`);
  // A block whose type Starlink did not report: what renews now is not claimed.
  const untyped = model(matched(fullDetails), prioritySnapshot({ ...readPool, current_cycle: [{ ...readPool.current_cycle[0], type: null }] }));
  assert.equal(value(untyped.provider, 'overlay_field_data_blocks_recurring_now').text, '—');
});

check('a Priority line mid-change says why its binding is held, a plain hold stays generic', () => {
  const held = (reason) => model(matched({ ...fullDetails,
    plan: { commercial_plan_id: 5, commercial_plan_name: 'Local Priority - 50GB', source: 'commercial_plan' },
    fixed_plan_match: { state: 'held', reason, commercial_plan_id: null, commercial_plan_name: null, comparison: 'unknown', mode: 'live' } }));
  const binding = (m) => value(m.levant, 'overlay_field_fixed_plan_binding').text;
  assert.ok(binding(held('current_cycle_change_unconfirmed')).includes(S.overlay_fixed_plan_reason_current_cycle_change_unconfirmed));
  assert.ok(binding(held('monthly_change_pending')).includes(S.overlay_fixed_plan_reason_monthly_change_pending));
  assert.ok(binding(held('mapping_not_active')).includes(S.overlay_fixed_plan_pending), 'an ordinary hold keeps the generic word');
  assert.ok(binding(held('current_cycle_change_unconfirmed')).includes(S.overlay_fixed_plan_mode_live));
  const review = held('current_cycle_change_unconfirmed');
  assert.equal(review.sync, 'review');
  assert.equal(review.status, S.overlay_state_needs_review);
  assert.equal(review.tone, 'warn');
  assert.equal(review.planSync, 'unknown', 'review must not invent provider identity');
  const alert = review.alerts.find((a) => a.title === S.overlay_alert_plan_review);
  assert.ok(alert, 'held plan must appear in the existing attention area');
  assert.equal(alert.rows[0].value, S.overlay_plan_current_unconfirmed);
  assert.equal(alert.rows[1].value, 'Local Priority - 50GB');
  const pending = held('monthly_change_pending');
  assert.ok(!pending.alerts.some((a) => a.title === S.overlay_alert_plan_review), 'normal next-cycle reservation is not a failed sync');
  const hidden = model(matched({ ...fullDetails, plan: null,
    fixed_plan_match: { state: 'held', reason: 'current_cycle_change_unconfirmed', mode: 'live' } }));
  assert.ok(!hidden.alerts.some((a) => a.title === S.overlay_alert_plan_review), 'hidden plan remains hidden');

});

check('LEVANT\'s data-block comparison: a difference is an alert with both sides, a match is none', () => {
  const blocksAlert = (m) => m.alerts.find((a) => a.title === S.overlay_alert_data_blocks_differ) || null;
  const differs = { state: 'differs', reason: 'levant_has_no_configuration', levant: null,
    provider: { data_pool_id: POOL, family: 'local_priority', recurring: [{ product_id: B500, size_gb: 500, units: 1 }], current_cycle: [] } };
  const alert = blocksAlert(model(matched({ ...fullDetails, data_blocks: differs }), prioritySnapshot(readPool)));
  assert.ok(alert, 'M2049 — Priority at Starlink, 100 GB in LEVANT — was not said');
  assert.equal(alert.text, S.overlay_data_blocks_reason_levant_has_no_configuration);
  assert.deepEqual(alert.rows.map((r) => r.value), [iso2(S.overlay_data_blocks_levant_none), iso2('1 × 500 GB')]);
  assert.equal(alert.footer, S.overlay_alert_data_blocks_footer);
  assert.equal(blocksAlert(model(matched({ ...fullDetails, data_blocks: { ...differs, state: 'matches', reason: null } }), prioritySnapshot(readPool))), null);
  assert.equal(blocksAlert(model(matched({ ...fullDetails, data_blocks: null }), prioritySnapshot(readPool))), null);
});

check('the plans tab says what an immediate change leaves behind, as Starlink states it, and each plan\'s blocks', () => {
  const d = (data) => O.detailsModel('plans', data, { strings: S, formatMoney: money });
  const plans = d([
    { productId: 'cy-consumer-local-priority-terminal-access-fee', name: 'Local Priority', description: 'اشتراك الأولوية المحلية', price: 25, currency: 'EUR', current: true, blockSizesGB: [50, 500], unusedPriorityGB: 411.29 },
    { productId: 'cy-consumer-subscription-roam-100-0526', name: 'Roam 100', description: null, price: 45, currency: 'EUR', current: false, blockSizesGB: [], unusedPriorityGB: 411.29 },
  ]);
  assert.equal(plans.note, `${S.overlay_plans_note} ${S.overlay_plans_unused_priority.replace('{amount}', '411.29 GB')}`);
  assert.equal(plans.rows[0].cells[2], `اشتراك الأولوية المحلية — ${S.overlay_plans_blocks.replace('{sizes}', '50 GB · 500 GB')}`);
  assert.equal(plans.rows[1].cells[2], '');
  // No balance stated: the note is the plain one.
  assert.equal(d([{ productId: 'a', name: 'Roam', description: null, price: 45, currency: 'EUR', current: true, blockSizesGB: [], unusedPriorityGB: null }]).note, S.overlay_plans_note);
});

check('an identity-only match is labelled explicitly, never presented as full sync', () => {
  const identityOnly = model(matched({ ...fullDetails, convergence: verdict('unknown') }));
  assert.equal(identityOnly.state, O.STATE.MATCHED);
  assert.equal(identityOnly.levantStatus, 'هوية الحساب مطابقة');
  assert.notEqual(identityOnly.levantStatus, S.overlay_state_synced);
  const synchronized = model(matched({ ...fullDetails, convergence: syncedVerdict }));
  assert.equal(synchronized.levantStatus, S.overlay_state_synced);
});

if (failures.length > 0) {
  console.error(`\n${failures.length} overlay-model case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
