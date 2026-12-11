// The ONE billing flow (extension/ops/billing-replacement.js), executed
// against a fake Starlink account and a fake LEVANT allocator. Every case
// asserts the writes that left, in order, and what the read decided.
import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const dir = process.argv[2] || 'extension';
// This realm, so arrays it returns compare structurally with the cases'.
vm.runInThisContext(readFileSync(dir + '/ops/billing-contact-access.js', 'utf8'));
vm.runInThisContext(readFileSync(dir + '/ops/billing-replacement.js', 'utf8'));
const FLOW = globalThis.OPS_BILLING_REPLACEMENT;
const ACCESS = globalThis.OPS_BILLING_CONTACT_ACCESS;

let passed = 0;
const test = async (name, fn) => { await fn(); passed++; console.log('ok ' + name); };

const ACCOUNT = 'ACC-DF-15727260-73992-56';
const T0 = Date.parse('2026-11-20T17:00:00Z');
const contact = (email, subjectId, roles = [1004], customRoles = []) => ({ email, subjectId, roles, customRoles });
const admin = () => contact('owner@example.test', 'admin-1', [1001], []);

/**
 * A fake account. `starlink` is what a read returns; each write mutates it
 * the way Starlink would, unless the case says the answer is lost, refused
 * or MFA-protected. Every effect is logged in `calls`.
 */
function world({ rows, day = 1, allocation, createMode = 'accept', putMode = 'accept', deleteMode = 'accept', commitOk = true, verifyOk = true } = {}) {
  const w = {
    starlink: structuredClone(rows),
    day,
    account: ACCOUNT,
    storage: {},
    calls: [],
    events: [],
    now: T0,
    held: true,
    nextId: 1,
    createMode, putMode, deleteMode, commitOk, verifyOk,
    allocation: allocation || { ok: true, outcome: 'already_assigned', email: 'bg-1-01@shamstar.site', reservationId: null },
    reads: 0,
  };
  const lease = () => { if (!w.held) throw new Error('lease lost'); };
  w.io = {
    access: ACCESS,
    held: lease,
    now: () => w.now,
    wait: async (ms) => { w.now += ms; },
    account: async () => { lease(); return { accountNumber: w.account, billingDay: w.day }; },
    beforeWrite: async () => { lease(); if (w.account !== ACCOUNT) throw Object.assign(new Error('changed'), { reason: 'account_changed' }); },
    contacts: async () => {
      lease();
      w.reads++;
      if (w.unreadable) throw Object.assign(new Error('x'), { reason: 'contacts_unreadable' });
      return structuredClone(w.starlink);
    },
    allocate: async (billingDay) => { w.calls.push(['allocate', billingDay]); return structuredClone(w.allocation); },
    verify: async (a) => { w.calls.push(['verify', a.email]); return w.verifyOk ? { ok: true, verified: true } : { ok: false, verified: false }; },
    commit: async (id) => { w.calls.push(['commit', id]); return { ok: w.commitOk }; },
    release: async (id, reason) => { w.calls.push(['release', id, reason]); },
    create: async (email) => {
      w.calls.push(['create', email]);
      // The guard is saved BEFORE the POST leaves.
      assert.ok(w.storage['guard:' + ACCOUNT], 'create sent without its guard');
      const add = () => w.starlink.push(contact(email, 'new-' + w.nextId++, [1004]));
      switch (w.createMode) {
        case 'accept': add(); return { state: 'accepted', reason: null };
        case 'mfa': return { state: 'refused', reason: 'mfa_required' };
        case 'refused': return { state: 'refused', reason: 'provider_refused' };
        case 'lost-created': add(); throw new Error('network');
        case 'lost-nothing': throw new Error('network');
        case 'accepted-late': w.late = email; return { state: 'accepted', reason: null };
        default: throw new Error('mode');
      }
    },
    putRoles: async (id, payload) => {
      w.calls.push(['put', id, payload.roles.slice()]);
      const c = w.starlink.find((x) => x.subjectId === id);
      switch (w.putMode) {
        case 'accept': c.roles = payload.roles.slice(); return { state: 'accepted' };
        case 'mfa': return { state: 'refused', reason: 'mfa_required' };
        case 'lost-applied': c.roles = payload.roles.slice(); throw new Error('network');
        case 'lost-nothing': throw new Error('network');
        default: throw new Error('mode');
      }
    },
    remove: async (id) => {
      w.calls.push(['delete', id]);
      // Never before the target holds both roles.
      const target = w.starlink.find((x) => x.email === w.allocation.email);
      assert.ok(target && target.roles.includes(1004) && target.roles.includes(1002), 'deleted before the target was ready');
      switch (w.deleteMode) {
        case 'accept': w.starlink = w.starlink.filter((x) => x.subjectId !== id); return { state: 'accepted' };
        case 'mfa': return { state: 'refused', reason: 'mfa_required' };
        case 'lost-applied': w.starlink = w.starlink.filter((x) => x.subjectId !== id); throw new Error('network');
        case 'lost-nothing': throw new Error('network');
        default: throw new Error('mode');
      }
    },
    guard: {
      read: async (account) => structuredClone(w.storage['guard:' + account] || null),
      write: async (account, record) => { w.storage['guard:' + account] = structuredClone(record); },
      clear: async (account) => { delete w.storage['guard:' + account]; },
    },
    legacy: { settle: async (account) => { w.calls.push(['legacy', account]); } },
    report: async (e) => { w.events.push(e); },
  };
  return w;
}
const run = (w, mode = 'sync', extra = {}) => FLOW.reconcile(w.io, { mode, ...extra });
const writes = (w) => w.calls.filter(([k]) => ['create', 'put', 'delete', 'commit'].includes(k)).map(([k, x]) => k + (k === 'commit' ? '' : ':' + x));
const emails = (w) => w.starlink.map((c) => c.email).sort();

// ---- M1864 as reported 2026-11-20 -----------------------------------------
await test('M1864: wrong-day bg-17 → create bg-1-01, both roles, delete bg-17 only', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17', [1004]), admin()] });
  const r = await run(w);
  assert.equal(r.state, 'complete', JSON.stringify(r));
  assert.deepEqual(writes(w), ['create:bg-1-01@shamstar.site', 'put:new-1', 'delete:old-17']);
  assert.deepEqual(emails(w), ['bg-1-01@shamstar.site', 'owner@example.test']);
  assert.deepEqual(w.starlink.find((c) => c.subjectId === 'admin-1'), admin(), 'an unrelated contact changed');
  assert.deepEqual(r.replaced, ['bg-17@shamstar.site']);
  assert.equal(w.storage['guard:' + ACCOUNT], undefined, 'the guard outlived a proven create');
  const replace = w.events.find((e) => e.kind === 'replace');
  assert.equal(replace.readbackVerified, true);
  assert.equal(replace.createAccepted, true);
  assert.equal(replace.deleteAccepted, true);
});

await test('M1864 again after success: already correct, no write, no LEVANT call in sync', async () => {
  const w = world({ rows: [contact('bg-1-01@shamstar.site', 'new-1', [1004, 1002]), admin()] });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), []);
  assert.equal(w.calls.filter(([k]) => k === 'allocate').length, 0);
});

// ---- the MFA that blocked the earlier attempt ------------------------------
await test('create refused by MFA: nothing left behind, slot released, says MFA', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'mfa',
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-1' } });
  const r = await run(w, 'billing');
  assert.equal(r.state, 'blocked');
  assert.equal(r.reason, 'mfa_required');
  assert.equal(r.step, 'create');
  assert.deepEqual(writes(w), ['create:bg-1-01@shamstar.site']);
  assert.deepEqual(emails(w), ['bg-17@shamstar.site'], 'the old contact must stay when the new one could not be made');
  assert.equal(w.storage['guard:' + ACCOUNT], undefined, 'a refused create kept its guard (the stuck M1864 journal)');
  assert.ok(w.calls.some(([k, id]) => k === 'release' && id === 'r-1'));
});

await test('after MFA the person adds the mailbox in Starlink: next press completes, no second POST', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'mfa' });
  await run(w);
  w.starlink.push(contact('bg-1-01@shamstar.site', 'manual-1', [1004]));
  w.calls.length = 0;
  const r = await run(w);
  assert.equal(r.state, 'complete', JSON.stringify(r));
  assert.deepEqual(writes(w), ['put:manual-1', 'delete:old-17']);
  assert.equal(r.created, false);
});

await test('MFA on the delete: target kept ready, old stays, named as MFA', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], deleteMode: 'mfa' });
  const r = await run(w);
  assert.equal(r.reason, 'mfa_required');
  assert.equal(r.step, 'delete');
  assert.deepEqual(r.remaining, ['bg-17@shamstar.site']);
  assert.deepEqual(emails(w), ['bg-1-01@shamstar.site', 'bg-17@shamstar.site']);
});

await test('MFA on the role write: nothing deleted', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), contact('bg-1-01@shamstar.site', 't-1', [1004])], putMode: 'mfa' });
  const r = await run(w);
  assert.equal(r.reason, 'mfa_required');
  assert.equal(r.step, 'roles');
  assert.ok(!writes(w).some((x) => x.startsWith('delete')));
});

// ---- writes whose answer was lost ------------------------------------------
await test('lost create answer, contact exists: continues, never a second POST', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'lost-created' });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 1);
});

await test('lost create answer, nothing visible: guard holds every press until the settle window, then one new POST', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'lost-nothing' });
  let r = await run(w);
  assert.equal(r.reason, 'create_unconfirmed');
  assert.ok(w.storage['guard:' + ACCOUNT]);
  for (let i = 0; i < 3; i++) {
    w.now += 60 * 1000;
    r = await run(w);
    assert.equal(r.reason, 'create_unconfirmed');
  }
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 1, 'a second POST inside the settle window');
  assert.ok(!writes(w).some((x) => x.startsWith('delete')));
  w.now += FLOW.SETTLE_MS;
  w.createMode = 'accept';
  r = await run(w);
  assert.equal(r.state, 'complete');
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 2);
});

await test('lost create answer, contact appears during the guard: next press completes without POST', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'lost-nothing' });
  await run(w);
  w.starlink.push(contact('bg-1-01@shamstar.site', 'late-1', [1004]));
  w.now += 30 * 1000;
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 1);
  assert.equal(w.storage['guard:' + ACCOUNT], undefined);
});

await test('accepted create the first read misses: one pause, then continues', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'accepted-late' });
  const contacts = w.io.contacts;
  w.io.contacts = async () => {
    if (w.late && w.reads >= 2) { w.starlink.push(contact(w.late, 'late-2', [1004])); w.late = null; }
    return contacts();
  };
  const r = await run(w);
  assert.equal(r.state, 'complete', JSON.stringify(r));
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 1);
});

await test('Starlink accepted the create but lists it only after ~10 s: the flow keeps reading and completes in one press', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'accepted-late' });
  const contacts = w.io.contacts;
  const acceptedAt = () => w.calls.findIndex(([k]) => k === 'create');
  let created = null;
  w.io.contacts = async () => {
    if (w.late && created === null && acceptedAt() >= 0) created = w.now;
    if (w.late && created !== null && w.now - created >= 9000) { w.starlink.push(contact(w.late, 'late-3', [1004])); w.late = null; }
    return contacts();
  };
  const r = await run(w);
  assert.equal(r.state, 'complete', JSON.stringify(r));
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 1);
});

await test('accepted but never listed within the reads: named as accepted (not "maybe sent"), guarded, no second POST', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], createMode: 'accepted-late' });
  let r = await run(w);
  assert.equal(r.reason, 'create_accepted_not_listed');
  assert.ok(w.storage['guard:' + ACCOUNT]);
  w.now += 60 * 1000;
  r = await run(w);
  assert.equal(r.reason, 'create_unconfirmed');
  assert.equal(writes(w).filter((x) => x.startsWith('create')).length, 1);
});

await test('lost role answer applied: settled by the read, roles never sent twice in a run', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), contact('bg-1-01@shamstar.site', 't-1', [1004])], putMode: 'lost-applied' });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.equal(writes(w).filter((x) => x.startsWith('put')).length, 1);
});

await test('lost role answer not applied: no delete; next press writes the same set once more', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), contact('bg-1-01@shamstar.site', 't-1', [1004])], putMode: 'lost-nothing' });
  let r = await run(w);
  assert.equal(r.reason, 'roles_not_settled');
  assert.ok(!writes(w).some((x) => x.startsWith('delete')));
  w.putMode = 'accept';
  r = await run(w);
  assert.equal(r.state, 'complete');
  const puts = w.calls.filter(([k]) => k === 'put');
  assert.deepEqual(puts.map((p) => p[2]), [[1004, 1002], [1004, 1002]]);
});

await test('lost delete answer applied: the read proves it, complete', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], deleteMode: 'lost-applied' });
  const r = await run(w);
  assert.equal(r.state, 'complete');
});

await test('lost delete answer not applied: unconfirmed; next press deletes the SAME subject only', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), admin()], deleteMode: 'lost-nothing' });
  let r = await run(w);
  assert.equal(r.reason, 'delete_unconfirmed');
  w.deleteMode = 'accept';
  r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(w.calls.filter(([k]) => k === 'delete').map((c) => c[1]), ['old-17', 'old-17']);
  assert.ok(w.starlink.some((c) => c.subjectId === 'admin-1'));
});

// ---- the shapes the brief named --------------------------------------------
await test('two bg contacts (right one present with Billing only, wrong-day beside it)', async () => {
  const w = world({ rows: [contact('bg-1-01@shamstar.site', 't-1', [1004]), contact('bg-17@shamstar.site', 'old-17', [1004, 1002])] });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), ['put:t-1', 'delete:old-17']);
});

await test('two wrong-day contacts: both removed, only after the target is ready', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), contact('bg-5-02@shamstar.site', 'old-5')] });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), ['create:bg-1-01@shamstar.site', 'put:new-1', 'delete:old-17', 'delete:old-5']);
});

await test('reserved slot: committed after both roles are read, before any delete', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')],
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-9' } });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), ['create:bg-1-01@shamstar.site', 'put:new-1', 'commit', 'delete:old-17']);
  assert.equal(r.committed, true);
});

await test('commit refused: the old contact is not deleted', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], commitOk: false,
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-9' } });
  const r = await run(w);
  assert.equal(r.reason, 'commit_failed');
  assert.ok(!writes(w).some((x) => x.startsWith('delete')));
});

await test('LEVANT does not verify the allocation: no write at all, slot released', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], verifyOk: false,
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-2' } });
  const r = await run(w);
  assert.equal(r.reason, 'allocation_not_verified');
  assert.deepEqual(writes(w), []);
  assert.ok(w.calls.some(([k]) => k === 'release'));
});

await test('an old contact with another role (Admin) is never deleted, and nothing else is written', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17', [1004, 1001])],
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-3' } });
  const r = await run(w);
  assert.equal(r.reason, 'old_contact_unsafe');
  assert.deepEqual(writes(w), []);
  assert.ok(w.calls.some(([k]) => k === 'release'));
});

await test('an old contact with custom roles is never deleted', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17', [1004], [{ id: 'x' }])] });
  const r = await run(w);
  assert.equal(r.reason, 'old_contact_unsafe');
  assert.deepEqual(writes(w), []);
});

await test('a target with custom roles: roles never written, nothing deleted', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), contact('bg-1-01@shamstar.site', 't-1', [1004], [{ id: 'x' }])] });
  const r = await run(w);
  assert.equal(r.reason, 'roles_not_settled');
  assert.equal(r.access.reason, 'custom_roles_unverified');
  assert.deepEqual(writes(w), []);
});

await test('same-day mailbox that is not LEVANT\'s: sync says so and writes nothing', async () => {
  const w = world({ rows: [contact('bg-1-02@shamstar.site', 's-2', [1004, 1002])], allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-4' } });
  const r = await run(w, 'billing');
  assert.equal(r.state, 'mismatch_same_day');
  assert.deepEqual(r.sameDay, ['bg-1-02@shamstar.site']);
  assert.equal(r.reservationId, 'r-4', 'Add Billing releases it with the person\'s reason');
  assert.deepEqual(writes(w), []);
});

await test('same-day mailbox with two on Starlink: sync never asks and gives the slot back', async () => {
  const w = world({ rows: [contact('bg-1-02@shamstar.site', 's-2'), contact('bg-1-03@shamstar.site', 's-3')],
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-5' } });
  const r = await run(w, 'sync');
  assert.equal(r.state, 'mismatch_same_day');
  assert.ok(w.calls.some(([k, id]) => k === 'release' && id === 'r-5'));
});

await test('a person chose «تغيير» for a same-day mailbox: it is replaced', async () => {
  const w = world({ rows: [contact('bg-1-02@shamstar.site', 's-2', [1004, 1002])] });
  const r = await run(w, 'billing', { replaceSameDay: ['bg-1-02@shamstar.site'] });
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), ['create:bg-1-01@shamstar.site', 'put:new-1', 'delete:s-2']);
});

await test('«تغيير» replaces only what the person saw: a same-day contact added since stops it, nothing written', async () => {
  const w = world({ rows: [contact('bg-1-02@shamstar.site', 's-2'), contact('bg-1-03@shamstar.site', 's-3')] });
  const r = await run(w, 'billing', { replaceSameDay: ['bg-1-02@shamstar.site'] });
  assert.equal(r.reason, 'same_day_changed');
  assert.deepEqual(writes(w), []);
});

await test('sync: Starlink\'s one right-day contact gets both roles, but is "correct" only if LEVANT records it', async () => {
  const w = world({ rows: [contact('bg-1-02@shamstar.site', 's-2', [1004])], verifyOk: false });
  const r = await run(w, 'sync');
  assert.equal(r.reason, 'levant_mailbox_differs');
  assert.deepEqual(writes(w), ['put:s-2']);
  assert.equal(r.sentAny, true);
  assert.equal(w.calls.filter(([k]) => k === 'allocate').length, 0, 'sync reserved a slot to check a mailbox');
  assert.deepEqual(w.calls.filter(([k]) => k === 'verify').map((c) => c[1]), ['bg-1-02@shamstar.site']);
});

await test('a create stopped before it left (lease lost): the guard goes, nothing is "sent", the slot is released', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')],
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-11' } });
  w.io.create = async () => { throw Object.assign(new Error('lease lost'), { notSent: true }); };
  const e = await run(w).catch((x) => x);
  assert.equal(e.message, 'lease lost');
  assert.equal(e.sentAny, false);
  assert.equal(w.storage['guard:' + ACCOUNT], undefined, 'a create that never left kept its guard');
  assert.ok(w.calls.some(([k, id]) => k === 'release' && id === 'r-11'));
});

await test('a live guard for ANOTHER mailbox still blocks a create on the account', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')] });
  w.storage['guard:' + ACCOUNT] = { email: 'bg-1-07@shamstar.site', at: T0 - 60 * 1000 };
  const r = await run(w);
  assert.equal(r.reason, 'create_unconfirmed');
  assert.deepEqual(writes(w), []);
});

await test('a delete loop stopped by a moved page still records the replacement event, and says writes left', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17'), contact('bg-5-02@shamstar.site', 'old-5')] });
  const remove = w.io.remove;
  w.io.remove = async (id) => { const r = await remove(id); w.account = 'ACC-OTHER'; return r; };
  const e = await run(w).catch((x) => x);
  assert.equal(e.reason, 'account_changed');
  assert.equal(e.sentAny, true);
  assert.deepEqual(w.calls.filter(([k]) => k === 'delete').map((c) => c[1]), ['old-17'], 'a delete went out on the other page');
  const replace = w.events.find((x) => x.kind === 'replace');
  assert.ok(replace, 'a DELETE left with no event');
  assert.equal(replace.deleteAccepted, false, 'a half-done replacement was reported as accepted');
  assert.equal(replace.readbackVerified, false);
});

await test('only mailboxes LEVANT can produce are company contacts: bg-05, bg-0, bg-1-00 are never touched', async () => {
  for (const odd of ['bg-05@shamstar.site', 'bg-0@shamstar.site', 'bg-1-00@shamstar.site', 'bg-32@shamstar.site']) {
    const w = world({ rows: [contact(odd, 'odd'), contact('bg-1-01@shamstar.site', 't-1', [1004, 1002])] });
    const r = await run(w);
    assert.equal(r.state, 'complete', odd);
    assert.deepEqual(writes(w), [], odd);
  }
});

await test('LEVANT\'s mailbox present plus another same-day one: target completed, the other untouched and named', async () => {
  const w = world({ rows: [contact('bg-1-01@shamstar.site', 't-1', [1004]), contact('bg-1-02@shamstar.site', 's-2'), contact('bg-17@shamstar.site', 'old-17')] });
  const r = await run(w);
  assert.equal(r.reason, 'extra_same_day');
  assert.deepEqual(writes(w), ['put:t-1', 'delete:old-17']);
  assert.ok(w.starlink.some((c) => c.subjectId === 's-2'));
});

await test('days 28–31 bill on bg-28: bg-29 is a wrong-day mailbox, bg-28 is right', async () => {
  assert.equal(FLOW.servesDay('bg-28@shamstar.site', 30), true);
  assert.equal(FLOW.servesDay('bg-28-03@shamstar.site', 31), true);
  assert.equal(FLOW.servesDay('bg-29@shamstar.site', 29), false);
  assert.equal(FLOW.servesDay('bg-1@shamstar.site', 1), true);
  assert.equal(FLOW.servesDay('bg-1@shamstar.site', 11), false);
  assert.equal(FLOW.servesDay('bg-17@other.site', 17), false);
  const w = world({ day: 30, rows: [contact('bg-29@shamstar.site', 'old-29')], allocation: { ok: true, outcome: 'already_assigned', email: 'bg-28@shamstar.site' } });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), ['create:bg-28@shamstar.site', 'put:new-1', 'delete:old-29']);
});

await test('LEVANT names a mailbox of another day: refused before any write', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')], allocation: { ok: true, outcome: 'reserved', email: 'bg-17@shamstar.site', reservationId: 'r-6' } });
  const r = await run(w);
  assert.equal(r.reason, 'allocation_wrong_day');
  assert.deepEqual(writes(w), []);
});

await test('two contacts already hold LEVANT\'s address: refused before any write', async () => {
  const w = world({ rows: [contact('bg-1-01@shamstar.site', 'a'), contact('bg-1-01@shamstar.site', 'b'), contact('bg-17@shamstar.site', 'old-17')] });
  const r = await run(w);
  assert.equal(r.reason, 'target_ambiguous');
  assert.deepEqual(writes(w), []);
});

await test('unreadable contacts: no LEVANT call, no write', async () => {
  const w = world({ rows: [] });
  w.unreadable = true;
  const r = await run(w, 'billing');
  assert.equal(r.reason, 'contacts_unreadable');
  assert.deepEqual(w.calls.filter(([k]) => k !== 'legacy'), []);
});

await test('sync with no company contact: says so, never creates', async () => {
  const w = world({ rows: [admin()] });
  const r = await run(w, 'sync');
  assert.equal(r.state, 'missing');
  assert.deepEqual(w.calls.filter(([k]) => k !== 'legacy'), []);
});

await test('Add Billing with no company contact: creates LEVANT\'s mailbox with both roles and commits', async () => {
  const w = world({ rows: [admin()], allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-7' } });
  const r = await run(w, 'billing');
  assert.equal(r.state, 'complete');
  assert.equal(r.created, true);
  assert.deepEqual(writes(w), ['create:bg-1-01@shamstar.site', 'put:new-1', 'commit']);
});

await test('sync with one right-day contact missing Technical: one PUT, nothing else', async () => {
  const w = world({ rows: [contact('bg-1-01@shamstar.site', 't-1', [1004]), admin()] });
  const r = await run(w, 'sync');
  assert.equal(r.state, 'complete');
  assert.deepEqual(writes(w), ['put:t-1']);
  assert.equal(r.access.state, 'added');
});

await test('the page moves to another account before a write: nothing is written', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')] });
  const allocate = w.io.allocate;
  w.io.allocate = async (d) => { const a = await allocate(d); w.account = 'ACC-OTHER'; return a; };
  await assert.rejects(run(w), /changed/);
  assert.deepEqual(writes(w), []);
});

await test('the lease is lost after the reservation: it is given back, nothing written', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')],
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-8' } });
  const verify = w.io.verify;
  w.io.verify = async (a) => { const v = await verify(a); w.held = false; return v; };
  await assert.rejects(run(w), /lease lost/);
  assert.deepEqual(writes(w), []);
  assert.ok(w.calls.some(([k, id]) => k === 'release' && id === 'r-8'));
});

await test('the target loses a role between the roles step and the delete: nothing deleted, nothing committed', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')],
    allocation: { ok: true, outcome: 'reserved', email: 'bg-1-01@shamstar.site', reservationId: 'r-10' } });
  const contacts = w.io.contacts;
  // Reads: 1 first, 2 after the create, 3 the roles' read-back, 4 before commit and delete.
  w.io.contacts = async () => {
    if (w.reads === 3) w.starlink.find((c) => c.email === 'bg-1-01@shamstar.site').roles = [1004];
    return contacts();
  };
  const r = await run(w);
  assert.equal(r.reason, 'target_not_verified');
  assert.ok(!w.calls.some(([k]) => k === 'delete' || k === 'commit'), JSON.stringify(w.calls));
});

await test('a contact read that fails before the commit is a named stop, never a thrown raw error', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')] });
  const contacts = w.io.contacts;
  w.io.contacts = async () => {
    if (w.reads === 3) { w.reads++; throw Object.assign(new Error('Unexpected contacts response'), { reason: 'contacts_incomplete' }); }
    return contacts();
  };
  const r = await run(w);
  assert.equal(r.state, 'blocked');
  assert.equal(r.reason, 'contacts_incomplete');
  assert.ok(!w.calls.some(([k]) => k === 'delete' || k === 'commit'));
});

await test('two runs on one account (two browsers): the second sees the first\'s contact and creates nothing', async () => {
  const w = world({ rows: [contact('bg-17@shamstar.site', 'old-17')] });
  const second = world({ rows: [] });
  second.starlink = w.starlink;
  const r1 = await run(w);
  second.starlink = w.starlink;
  const r2 = await run(second);
  assert.equal(r1.state, 'complete');
  assert.equal(r2.state, 'complete');
  assert.deepEqual(writes(second), []);
});

await test('the role write sends the contact\'s own roles plus the missing one', async () => {
  const w = world({ rows: [contact('bg-1-01@shamstar.site', 't-1', [1004, 1001])] });
  const r = await run(w);
  assert.equal(r.state, 'complete');
  assert.deepEqual(w.calls.find(([k]) => k === 'put')[2], [1004, 1001, 1002]);
});

await test('answer(): only a valid 2xx is accepted; MFA and 4xx are refusals; 5xx/timeouts unknown', async () => {
  assert.equal(FLOW.answer(200, { isValid: true }), 'accepted');
  assert.equal(FLOW.answer(200, null), 'unknown');
  assert.equal(FLOW.answer(412, { errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }] }), 'refused');
  assert.equal(FLOW.refusalReason(412, null), 'mfa_required');
  assert.equal(FLOW.refusalReason(400, { errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }] }), 'mfa_required');
  assert.equal(FLOW.refusalReason(403, { errors: [] }), 'provider_refused');
  assert.equal(FLOW.answer(409, null), 'unknown');
  assert.equal(FLOW.answer(503, null), 'unknown');
});

await test('deleteContact sends DELETE with no body to the exact subject, never retries', async () => {
  const sent = [];
  const fetcher = async (url, init) => { sent.push([url, init.method, init.body]); return { status: 200, json: async () => ({ isValid: true }) }; };
  assert.deepEqual(await FLOW.deleteContact(fetcher, 'abc_1-2'), { state: 'accepted', reason: null });
  assert.deepEqual(sent, [['/api/webagg/v3/accounts/contacts/abc_1-2', 'DELETE', undefined]]);
  await assert.rejects(FLOW.deleteContact(fetcher, '../x'), /invalid_subject_id/);
  const mfa = async () => ({ status: 412, json: async () => ({ errors: [{ errorCode: 'MFA_PROTECTED_ENDPOINT' }] }) });
  assert.deepEqual(await FLOW.deleteContact(mfa, 's'), { state: 'refused', reason: 'mfa_required' });
});

console.log(`${passed} cases passed`);
