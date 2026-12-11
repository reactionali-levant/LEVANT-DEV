/*
 * What an employee is told after «مزامنة LEVANT», executed rather than read.
 *
 * Three things are pinned here: every server outcome becomes Arabic that names
 * the account and says what did and did not change — never a machine code, an
 * HTTP status or a blank; an unanswered attempt is re-sent as itself only for
 * the same line and only briefly; and Execute All's final state never tells
 * somebody to repeat provider operations that already landed.
 *
 * Called by `UnifiedExtensionPackageTest`, which fails if this exits non-zero.
 *
 * argv: <path to the extension directory>
 */

import { strict as assert } from 'node:assert';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const dir = process.argv[2];
for (const file of ['strings.js', 'ops/sync-result.js']) {
  await import(pathToFileURL(path.join(dir, file)).href);
}

const R = globalThis.OPS_SYNC_RESULT;
assert.ok(R, 'sync-result.js did not publish OPS_SYNC_RESULT');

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

const base = (overrides = {}) => ({
  outcome: 'safe_provider_update',
  success: true,
  mode: 'live',
  applied: true,
  replayed: false,
  provider_account_number: 'M271',
  account: { account_number: 'M271' },
  changed_fields: [],
  changes: [],
  warnings: [],
  task: 'none',
  conflict: null,
  next_action: 'none',
  ...overrides,
});

// Nothing the operator reads may be a code, a status, a placeholder or a hole.
const JARGON = /\b(?:exact_match|safe_provider_update|number_mismatch|number_collision|identifier_conflict|device_identity_conflict|device_type_conflict|physical_device_mismatch|account_not_found|alias_ambiguous|alias_missing|provider_read_failed|terminal_ambiguous|activation_in_progress|concurrent_change|provider_sync_\w+|HTTP|409|422|500)\b|undefined|null|\{\w+\}/;

function readable(text) {
  assert.ok(typeof text === 'string' && text.trim() !== '', 'empty message');
  assert.ok(!JARGON.test(text), `machine text reached the operator: ${text}`);
}

check('a successful update names the account and every change, old and new', () => {
  const view = R.describe(base({
    changes: [
      { field: 'account_name', from: 'OLD NAME', to: 'NEW NAME' },
      { field: 'financial_value_amount', from: '65.00', to: '130.00' },
      { field: 'service_status', from: 'إيقاف مؤقت', to: 'فعال' },
    ],
  }));
  assert.equal(view.ok, true);
  readable(view.text);
  assert.ok(view.text.includes('الحساب: M271'));
  assert.ok(view.text.includes('تمت مزامنة LEVANT بنجاح'));
  assert.ok(view.text.includes('اسم الحساب: من OLD NAME إلى NEW NAME'));
  assert.ok(view.text.includes('قيمة الباقة: من 65.00 إلى 130.00'));
  assert.ok(view.text.includes('حالة الخدمة: من إيقاف مؤقت إلى فعال'));
});

check('a change whose values were withheld still says it changed', () => {
  const view = R.describe(base({ changes: [{ field: 'financial_value_amount' }] }));
  readable(view.text);
  assert.ok(view.text.includes('قيمة الباقة: تم التحديث'));
  assert.ok(!view.text.includes('130'));
});

check('an account outside the website scope shows the new value and never the old one', () => {
  const view = R.describe(base({ changes: [{ field: 'service_status', to: 'فعال' }] }));
  readable(view.text);
  assert.ok(view.text.includes('حالة الخدمة: فعال'));
  assert.ok(!view.text.includes(': من '), 'a withheld previous value was rendered as a placeholder');
});

check('a no-op says LEVANT is already up to date', () => {
  const view = R.describe(base({ outcome: 'exact_match', applied: false }));
  assert.equal(view.ok, true);
  readable(view.text);
  assert.ok(view.text.includes('LEVANT محدَّث بالفعل'));
});

check('shadow says nothing was written', () => {
  const view = R.describe(base({ mode: 'shadow', applied: false, task: 'would_complete', changes: [{ field: 'account_name', from: 'A', to: 'B' }] }));
  readable(view.text);
  assert.ok(view.text.startsWith('(وضع تجريبي — لم يُكتب شيء)'));
  assert.ok(view.text.includes('كانت المزامنة ستُحدّث'));
  assert.ok(view.text.includes('كانت المزامنة ستُغلق مهمة إدخال البيانات'));
});

check('the work item is reported', () => {
  assert.ok(R.describe(base({ task: 'completed' })).text.includes('أُغلقت مهمة إدخال البيانات'));
  assert.ok(R.describe(base({ outcome: 'number_collision', success: false, task: 'left_pending' })).text.includes('بقيت معلّقة'));
});

const findings = {
  number_mismatch: 'لم يتم تغيير رقم الحساب',
  number_collision: 'لم يتم تغيير أي بيانات',
  identifier_conflict: 'لم يتم تغيير أي بيانات',
  device_identity_conflict: 'لم يتم تغيير أي بيانات',
  device_type_conflict: 'لم يتم تغيير أي بيانات',
  physical_device_mismatch: 'لم يتم تغيير أي بيانات',
  account_not_found: 'لم يتم تغيير أي بيانات',
  alias_missing: 'لم يتم تغيير LEVANT',
  alias_ambiguous: 'لم يتم تغيير LEVANT',
  provider_read_failed: 'لم يتم تغيير LEVANT',
  terminal_ambiguous: 'لم يتم تغيير LEVANT',
  activation_in_progress: 'لم يتم تغيير LEVANT',
  concurrent_change: 'لم يتم تغيير شيء',
};

for (const [outcome, promise] of Object.entries(findings)) {
  check(`${outcome} is a refusal the operator can read`, () => {
    const view = R.describe(base({
      outcome,
      success: false,
      account: null,
      conflict: {
        accounts: [{ account_number: null }],
        detected_device_type: 'mini',
        stored_device_type: 'standard',
        candidate_numbers: ['271', 'M271'],
      },
    }));
    assert.equal(view.ok, false);
    readable(view.text);
    assert.ok(view.text.includes(promise), `does not say what was left alone: ${view.text}`);
  });
}

check('a finding names the account the login named', () => {
  const view = R.describe(base({ outcome: 'identifier_conflict', success: false, account: { account_number: 'M271' } }));
  assert.ok(view.text.includes('M271'));
});

check('the device type conflict speaks in device words', () => {
  const view = R.describe(base({
    outcome: 'device_type_conflict', success: false,
    conflict: { detected_device_type: 'mini', stored_device_type: 'standard' },
  }));
  assert.ok(view.text.includes('Mini') && view.text.includes('Standard'));
});

check('an ambiguous login lists the numbers it named', () => {
  const view = R.describe(base({ outcome: 'alias_ambiguous', success: false, conflict: { candidate_numbers: ['271', 'M271'] } }));
  assert.ok(view.text.includes('271') && view.text.includes('M271'));
});

check('another account is named only when the server named it', () => {
  const hidden = R.describe(base({ outcome: 'number_collision', success: false, conflict: { accounts: [{ account_number: null }] } }));
  const shown = R.describe(base({ outcome: 'number_collision', success: false, conflict: { accounts: [{ account_number: '1301' }] } }));
  assert.ok(!hidden.text.includes('الحساب الآخر'));
  assert.ok(shown.text.includes('الحساب الآخر: 1301'));
});

check('the billing day a sync wrote is named in words, never by its key', () => {
  const view = R.describe(base({ changes: [{ field: 'payment_date', from: '30', to: '31' }] }));
  readable(view.text);
  assert.ok(view.text.includes('يوم الفوترة: من 30 إلى 31'), view.text);
  assert.ok(!view.text.includes('payment_date'), 'the operator saw the machine key');
});

check('a billing read that wrote nothing says BOTH billing fields were left alone', () => {
  // One billing read decides the due date AND the billing day: a refusal of
  // it leaves both, and a message naming only the due date would mislead.
  for (const warning of ['billing_day_unreadable', 'billing_reference_mismatch']) {
    const view = R.describe(base({ warnings: [warning] }));
    readable(view.text);
    assert.ok(view.text.includes('لم يُعدَّل تاريخ الاستحقاق ولا يوم الفوترة'), `${warning}: ${view.text}`);
  }
});

check('warnings become sentences, and an unknown one is not printed as a code', () => {
  const view = R.describe(base({ warnings: ['plan_unknown', 'billing_mailbox_mismatch', 'something_new'] }));
  readable(view.text);
  assert.ok(view.text.includes('الباقة غير معروفة'));
  assert.ok(view.text.includes('بريد الفوترة في ستارلينك يختلف'));
  assert.ok(!view.text.includes('something_new'));
});

check('an unconfirmed suspension is said once, and the older extensions\' fallback stays for any other reason', () => {
  // LEVANT keeps its status and sends both codes: the unreadable one is all
  // an extension before 0.22.1 can word.
  const both = R.describe(base({ warnings: ['provider_suspension_unconfirmed', 'service_state_unreadable'] }));
  readable(both.text);
  assert.ok(both.text.includes('لسبب لم يتأكد منه LEVANT'), both.text);
  assert.ok(both.text.includes('ليس إيقافاً مؤقتاً مؤكداً ولا خدمة فعالة'), both.text);
  assert.ok(!both.text.includes('تعذّرت قراءة حالة الخدمة'), `the fallback was shown beside the real reason: ${both.text}`);
  // Control: without the suspension, the unreadable status is still said.
  const alone = R.describe(base({ warnings: ['service_state_unreadable'] }));
  assert.ok(alone.text.includes('تعذّرت قراءة حالة الخدمة'), alone.text);
  // And a billing hold is its own sentence, untouched.
  const billing = R.describe(base({ warnings: ['provider_billing_suspended'] }));
  assert.ok(billing.text.includes('بسبب مشكلة في الفوترة'), billing.text);
});

check('a sync that never ran says why, in words', () => {
  for (const code of ['provider_sync_disabled', 'provider_sync_in_progress', 'provider_sync_operation_reused', 'provider_sync_snapshot_unsupported']) {
    const view = R.describeFailure({ ok: false, error: code, message: 'x' });
    assert.equal(view.ok, false);
    readable(view.text);
  }
  const network = R.describeFailure({ ok: false, error: 'network', message: 'تعذّر الاتصال بالنظام.' });
  assert.equal(network.text, 'تعذّر الاتصال بالنظام.');
  readable(R.describeFailure(null).text);
});

check('only a failure that may have reached LEVANT keeps its operation id', () => {
  assert.equal(R.isUncertain({ ok: false, error: 'network', retryable: true }), true);
  assert.equal(R.isUncertain({ ok: false, error: 'provider_sync_in_progress', retryable: false }), true);
  assert.equal(R.isUncertain({ ok: false, error: 'internal_error', retryable: true }), true);
  assert.equal(R.isUncertain(null), true);
  assert.equal(R.isUncertain({ ok: false, error: 'provider_sync_operation_reused', retryable: false }), false);
  assert.equal(R.isUncertain({ ok: false, error: 'forbidden', retryable: false }), false);
  assert.equal(R.isUncertain({ ok: false, error: 'provider_sync_disabled', retryable: false }), false);
});

check('an unanswered attempt is re-sent only for the same line and only briefly', () => {
  const now = 1_000_000_000;
  const record = { key: 'SL-1-1', savedAt: now - 60_000, snapshot: { client_operation_id: 'x' } };
  assert.equal(R.pendingFor(record, 'SL-1-1', now), record);
  assert.equal(R.pendingFor(record, 'SL-2-2', now), null);
  assert.equal(R.pendingFor({ ...record, savedAt: now - R.PENDING_TTL_MS - 1 }, 'SL-1-1', now), null);
  assert.equal(R.pendingFor({ ...record, savedAt: now + 5_000 }, 'SL-1-1', now), null);
  assert.equal(R.pendingFor({ key: 'SL-1-1', savedAt: now }, 'SL-1-1', now), null);
  assert.equal(R.pendingFor(null, 'SL-1-1', now), null);
});

check('Execute All never asks for provider work that already landed', () => {
  const s = R.executeAllState;
  assert.equal(s({ opsDone: true, sync: 'ok', telegram: 'sent' }), 'success');
  assert.equal(s({ opsDone: true, sync: 'skipped', telegram: 'sent' }), 'success');
  assert.equal(s({ opsDone: true, sync: 'ok', telegram: 'disabled' }), 'success');
  // The operations landed and LEVANT did not answer: retry the SYNC alone.
  assert.equal(s({ opsDone: true, sync: 'failed', telegram: 'sent' }), 'sync_failed');
  assert.equal(s({ opsDone: true, sync: 'failed', telegram: 'failed' }), 'sync_failed');
  // LEVANT answered that it may not be written: nothing to retry.
  assert.equal(s({ opsDone: true, sync: 'finding', telegram: 'sent' }), 'sync_finding');
  // Not answered YET: kept and retried by itself (0.8.2) — nothing to press.
  assert.equal(s({ opsDone: true, sync: 'queued', telegram: 'sent' }), 'sync_queued');
  assert.equal(s({ opsDone: false, sync: 'queued', telegram: 'sent' }), 'partial');
  // Only delivery failed.
  assert.equal(s({ opsDone: true, sync: 'ok', telegram: 'failed' }), 'delivery_failed');
  assert.equal(s({ opsDone: false, sync: 'ok', telegram: 'skipped' }), 'partial');
});

// This message used to send the employee to «مزامنة LEVANT» whenever the
// sync did not land. Since 0.8.2 a sync that cannot run NOW is kept and
// retried by itself (sync_queued), so sync_failed is only a refusal LEVANT
// will repeat — and neither message asks for Execute All again.
check('Execute All never asks for work that landed, nor for a sync that retries by itself', () => {
  const failed = R.fill(globalThis.EXT_STRINGS.ops_all_sync_failed, { reason: 'x' });
  assert.ok(failed.includes('نُفّذت عمليات ستارلينك بنجاح'));
  assert.ok(failed.includes('لا تُعد «تنفيذ الكل»'));
  const queued = globalThis.EXT_STRINGS.ops_all_sync_queued;
  assert.ok(queued.includes('تلقائياً'));
  assert.ok(queued.includes('لا تُعد «تنفيذ الكل»'));
  assert.ok(!queued.includes('اضغط'), 'the queued message asks the employee to press something');
});

check('fixed binding findings cannot claim everything is up to date after an exact provider match', () => {
  const S = globalThis.EXT_STRINGS;
  for (const state of ['shadow', 'held', 'unknown', 'unmatched', 'ambiguous', 'disabled']) {
    const view = R.describe(base({ outcome: 'exact_match', fixed_plan_binding: { state, reason: 'private_reason', applied: false } }));
    assert.equal(view.ok, true, 'binding display must not change provider retry decisions');
    readable(view.text);
    assert.ok(!view.text.includes(S.ops_sync_up_to_date), state);
    assert.ok(view.text.includes(S['ops_sync_binding_' + state]), state);
    assert.ok(!view.text.includes('private_reason'));
  }
});

check('applied and unchanged binding results are distinct and preserve legacy exact-match behavior', () => {
  const S = globalThis.EXT_STRINGS;
  assert.ok(R.describe(base({ outcome: 'exact_match' })).text.includes(S.ops_sync_up_to_date));
  for (const state of ['applied', 'unchanged']) {
    const view = R.describe(base({ fixed_plan_binding: { state, reason: null, applied: state === 'applied' } }));
    assert.ok(view.text.includes(S['ops_sync_binding_' + state]));
    readable(view.text);
  }
  for (const binding of [null, {}, { state: 'future' }, { state: 'applied', applied: false }]) {
    const view = R.describe(base({ fixed_plan_binding: binding }));
    assert.ok(!view.text.includes(S.ops_sync_up_to_date));
    assert.ok(view.text.includes(S.ops_sync_binding_unknown));
  }
});

check('0.21.0: the binding says WHY in Arabic for the reasons an employee can act on — never a code, never "proven" unless applied', () => {
  const S = globalThis.EXT_STRINGS;
  const cases = [
    ['applied', 'current_cycle_upgrade_proven', true],
    ['held', 'monthly_change_pending', false],
    ['held', 'current_cycle_change_unconfirmed', false],
    ['unknown', 'current_cycle_block_type_unknown', false],
    ['held', 'plan_change_owned', false],
  ];
  for (const [state, reason, applied] of cases) {
    const view = R.describe(base({ outcome: 'exact_match', fixed_plan_binding: { state, reason, applied } }));
    readable(view.text);
    assert.ok(view.text.includes(S['ops_sync_binding_' + state]), reason);
    assert.ok(view.text.includes(S['ops_sync_binding_reason_' + reason]), reason);
    assert.ok(!view.text.includes(reason), `${reason}: a code reached the text`);
  }
  // The pending one says the plan does not move before the next cycle — and
  // that nothing moves it AT the next cycle by itself: a sync or the next
  // inventory does (no confirmed mechanism re-reads a line at its renewal).
  // A plan change Starlink scheduled says the same.
  for (const reason of ['monthly_change_pending', 'scheduled_change_or_unknown']) {
    const line = S['ops_sync_binding_reason_' + reason];
    assert.ok(line.includes('للدورة القادمة') && line.includes('ولن تتغيّر عندها تلقائياً') && line.includes('مزامنة LEVANT') && line.includes('الجرد'), reason);
    const view = R.describe(base({ outcome: 'exact_match', fixed_plan_binding: { state: 'held', reason, applied: false } }));
    assert.ok(view.text.includes(line), reason);
  }
  // Waiting for Starlink to show a change needs a Starlink tab open, and says so.
  for (const key of ['ops_autosync_data_blocks_awaiting', 'ops_autosync_plan_change_awaiting', 'ops_autosync_reactivation_awaiting']) {
    assert.ok(S[key].includes('ابقِ تبويب ستارلينك مفتوحاً') && S[key].includes('خلال ساعتين'), key);
  }
  // "Proven now" is never said of a binding that was not applied.
  const notApplied = R.describe(base({ fixed_plan_binding: { state: 'held', reason: 'current_cycle_upgrade_proven', applied: false } }));
  assert.ok(!notApplied.text.includes(S.ops_sync_binding_reason_current_cycle_upgrade_proven));
  // A reason with no line adds nothing, and its code never shows.
  const unknown = R.describe(base({ fixed_plan_binding: { state: 'held', reason: 'some_internal_reason', applied: false } }));
  assert.ok(!unknown.text.includes('some_internal_reason'));
  assert.equal(unknown.text.split('\n').filter((l) => l.startsWith(S.ops_sync_binding_held)).length, 1);
});

check('an off-mode fixed line is never read as a confirmed match (M2903)', () => {
  const S = globalThis.EXT_STRINGS;
  // Exactly what the server now sends for a linked fixed line while the
  // fixed-plan sync mode is off: a clean provider outcome, no field changes,
  // and a binding it did not evaluate. It must NOT read as "up to date".
  const view = R.describe(base({ outcome: 'exact_match', changes: [], changed_fields: [],
    fixed_plan_binding: { state: 'disabled', reason: 'fixed_plan_sync_disabled', applied: false } }));
  assert.equal(view.ok, true, 'a disabled binding is not a provider failure or a retry');
  assert.ok(!view.text.includes(S.ops_sync_up_to_date), 'must not claim everything is up to date');
  assert.ok(view.text.includes(S.ops_sync_binding_disabled), 'must say the fixed-plan binding is disabled');
});

check('commercial binding changes show Arabic labels without exposing identifiers or prices', () => {
  const S = globalThis.EXT_STRINGS;
  const fields = ['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id'];
  const view = R.describe(base({ changes: fields.map((field) => ({ field, from: 'PRIVATE_OLD', to: 'PRIVATE_NEW' })),
    fixed_plan_binding: { state: 'applied', applied: true } }));
  readable(view.text);
  for (const field of fields) {
    assert.ok(view.text.includes(S['ops_sync_field_' + field]));
    assert.ok(!view.text.includes(field));
  }
  assert.ok(!view.text.includes('PRIVATE_'));
  assert.ok(view.text.includes(S.ops_sync_binding_applied));
});

check('review offer is server bounded, fresh and exact; unknown plans never become human confirmation', () => {
  const now = Date.now();
  const offer = { token: 'opaque-review', account_number: '1030', service_line_id: 'SL-123-456',
    from_plan: { name: 'Local50', price_minor: 6500, currency: 'USD' },
    to_plan: { name: 'Local100', price_minor: 8500, currency: 'USD' }, expires_at: new Date(now + 300000).toISOString(), secret: 'discard' };
  const result = (r) => ({ fixed_plan_binding: { state: 'held', reason: 'current_cycle_change_unconfirmed', review_confirmation: r } });
  const good = R.reviewOffer(result(offer), now);
  assert.equal(good.to_plan.name, 'Local100');
  assert.ok(!('secret' in good));
  for (const patch of [{ token: '' }, { token: 'x'.repeat(8193) }, { token: '<unsafe>' },
    { expires_at: new Date(now - 1).toISOString() }, { expires_at: 'bad' },
    { service_line_id: 'other' }, { to_plan: { name: 'Local100', price_minor: null, currency: 'USD' } },
    { to_plan: { name: 'Local100', price_minor: 1.5, currency: 'USD' } }]) {
    assert.equal(R.reviewOffer(result({ ...offer, ...patch }), now), null);
  }
  assert.equal(R.reviewOffer({ fixed_plan_binding: { ...result(offer).fixed_plan_binding, reason: 'monthly_change_pending' } }, now), null);
  assert.equal(R.reviewOffer({ fixed_plan_binding: { ...result(offer).fixed_plan_binding, state: 'matched' } }, now), null);
});

const serviceEndSchedule = (patch = {}) => ({
  state: 'scheduled', kind: 'provider_service_end',
  effective_at: '2026-11-20T03:15:00+03:00', observed_at: '2026-11-18T20:00:00Z', ...patch,
});
check('scheduled service end is explicit UTC, not an immediate pause', () => {
  const text = R.describe(base({ service_end_schedule: serviceEndSchedule() })).text;
  assert.ok(text.includes('إيقاف مجدول للخدمة بتاريخ 2026-11-20 00:15:00 UTC'));
  assert.ok(text.includes('الخدمة لم تتوقف بعد'));
  readable(text);
});
check('due schedule awaits provider confirmation rather than claiming stopped', () => {
  const text = R.describe(base({ service_end_schedule: serviceEndSchedule({ state: 'due_unverified' }) })).text;
  assert.ok(text.includes('حان موعد الإيقاف المجدول؛ بانتظار تأكيد الحالة من Starlink'));
  assert.ok(!text.includes('تأكد انتهاء الخدمة'));
  assert.ok(!text.includes('الخدمة لم تتوقف بعد'));
});
check('schedule cancellation and actual provider fulfillment are distinct', () => {
  for (const [state, expected] of [['cancelled', 'أُلغيت جدولة'], ['fulfilled', 'تأكد انتهاء الخدمة']]) {
    const text = R.describe(base({ service_end_schedule: serviceEndSchedule({ state, effective_at: null }) })).text;
    assert.ok(text.includes(expected));
    readable(text);
  }
});
check('missing schedule preserves legacy result and shadow/failure never claims persistence', () => {
  const legacy = R.describe(base()).text;
  assert.ok(!legacy.includes('إيقاف'));
  for (const patch of [{ mode: 'shadow' }, { outcome: 'account_not_found' }]) {
    assert.equal(R.describe(base({ ...patch, service_end_schedule: serviceEndSchedule() })).text,
      R.describe(base(patch)).text);
  }
});
check('malformed schedules never display raw metadata or infer local timezone', () => {
  for (const schedule of [null, [], {}, serviceEndSchedule({ kind: 'pause' }),
    serviceEndSchedule({ state: 'unsafe-secret' }), serviceEndSchedule({ effective_at: 'unsafe-secret' }),
    serviceEndSchedule({ effective_at: '2026-11-20T03:15:00' }), serviceEndSchedule({ effective_at: null })]) {
    const text = R.describe(base({ service_end_schedule: schedule })).text;
    assert.ok(text.includes('تعذّر تأكيد بيانات موعد إيقاف الخدمة'));
    assert.ok(!text.includes('unsafe-secret'));
    readable(text);
  }
});

check('accepted pause only promises scheduling for a future instant, never actual stopped state', () => {
  const now = Date.parse('2026-11-18T20:00:00Z');
  assert.equal(R.pauseAccepted('2026-11-20T03:15:00+03:00', now),
    'تمت جدولة إيقاف الخدمة بتاريخ 2026-11-20 00:15:00 UTC.');
  for (const date of [null, undefined, 'bad', '2026-11-20T03:15:00', '2026-11-18T20:00:00Z', '2026-11-17T20:00:00Z']) {
    assert.equal(R.pauseAccepted(date, now), globalThis.EXT_STRINGS.ops_pause_request_accepted);
  }
});

if (failures.length > 0) {
  console.error(`\n${failures.length} sync-result case(s) failed`);
  process.exit(1);
}

console.log(`\n${passed} cases passed`);
