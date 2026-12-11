import { strict as assert } from 'node:assert';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
await import(pathToFileURL(path.join(process.argv[2], 'ops/billing-recovery.js')).href);
const R = globalThis.OPS_BILLING_RECOVERY;
const base = { operationId: 'op-1', providerAccountNumber: 'ACC-test', billingEmail: 'bg-test@example.test', reservationId: 'r1', expiresAt: '2099-01-01T00:00:00Z' };
const row = { email: base.billingEmail, subjectId: 'subject-1', roles: [1004], customRoles: [] };
function harness(over = {}) {
  const h = { record: null, review: undefined, rows: [row], calls: [], account: 'ACC-test' };
  const io = {
    now: () => Date.parse('2026-11-18'),
    read: async () => { h.calls.push('read'); return structuredClone(h.record); },
    write: async r => { h.calls.push('write:' + r.stage); h.record = structuredClone(r); },
    clear: async () => { h.calls.push('clear'); h.record = null; },
    readReview: async () => structuredClone(h.review),
    writeReview: async list => { h.calls.push('writeReview'); h.review = structuredClone(list); },
    account: async () => h.account,
    contacts: async () => { h.calls.push('contacts'); return h.rows; },
    post: async () => { h.calls.push('post'); return { state: 'accepted' }; },
    commit: async () => { h.calls.push('commit'); return { ok: true }; },
    release: async () => { h.calls.push('release'); return { ok: true }; },
    ...over,
  };
  return { h, io, c: R.controller(io) };
}
let passed = 0;
async function test(name, fn) { await fn(); passed++; console.log('ok ' + name); }
await test('accepted create saves intent, reads back, commits and clears in order', async () => {
  const { h, c } = harness(); const r = await c.create(base);
  assert.equal(r.state, 'created'); assert.equal(h.record, null);
  assert.ok(h.calls.indexOf('write:provider_pending') < h.calls.indexOf('post'));
  assert.ok(h.calls.indexOf('contacts') < h.calls.indexOf('commit'));
});
await test('timeout may have applied: readback recovers without false attribution', async () => {
  const { h, c } = harness({ post: async () => { throw Error('timeout'); } });
  const r = await c.create(base); assert.equal(r.state, 'recovered'); assert.equal(r.accepted, false);
  assert.ok(!h.calls.includes('release')); assert.equal(h.record, null);
});
await test('timeout with absent contact persists; recovery never POSTs or commits', async () => {
  const { h, c } = harness({ post: async () => { throw Error('timeout'); } }); h.rows = [];
  assert.equal((await c.create(base)).state, 'pending');
  assert.equal((await c.recover()).state, 'pending');
  assert.equal(h.record.stage, 'provider_unknown'); assert.ok(!h.calls.includes('commit')); assert.ok(!h.calls.includes('release'));
});
await test('MFA refused releases only; no commit', async () => {
  const { h, c } = harness({ post: async () => ({ state: 'refused', reason: 'mfa_required' }) });
  const r = await c.create(base); assert.equal(r.reason, 'mfa_required'); assert.ok(h.calls.includes('release')); assert.ok(!h.calls.includes('commit'));
});
await test('failed release retained and recovered by release only', async () => {
  const { h, c, io } = harness({ post: async () => ({ state: 'refused' }), release: async () => ({ ok: false }) });
  assert.equal((await c.create(base)).state, 'pending'); assert.equal(h.record.stage, 'provider_refused');
  let releases = 0; io.release = async () => { releases++; return { ok: true }; };
  assert.equal((await c.recover()).state, 'refused'); assert.equal(releases, 1); assert.ok(!h.calls.includes('commit'));
});
await test('accepted but missing/duplicate contacts stays pending', async () => {
  for (const rows of [[], [row, { ...row, subjectId: 'subject-2' }]]) {
    const { h, c } = harness(); h.rows = rows;
    assert.equal((await c.create(base)).state, 'pending'); assert.ok(!h.calls.includes('commit'));
  }
});
await test('storage read and write errors prevent POST', async () => {
  for (const key of ['read','write']) {
    let posts = 0; const { c } = harness({ [key]: async () => { throw Error('storage'); }, post: async () => { posts++; } });
    await assert.rejects(c.create(base)); assert.equal(posts, 0);
  }
});
await test('silently lost intent prevents POST', async () => {
  let posts = 0; const { c } = harness({ write: async () => {}, post: async () => { posts++; } });
  await assert.rejects(c.create(base), /billing_intent_not_saved/); assert.equal(posts,0);
});
await test('crash after intent before POST is not committed on absent readback', async () => {
  const { h,c }=harness(); h.record={...base,stage:'provider_pending'}; h.rows=[];
  assert.equal((await c.recover()).state,'pending'); assert.ok(!h.calls.includes('post')); assert.ok(!h.calls.includes('commit'));
});
await test('legacy record without provider identity cannot be guessed', async () => {
  const {h,c}=harness(); h.record={reservationId:'r1',stage:'starlink_pending'};
  await assert.rejects(c.recover(),/billing_account_changed/); assert.ok(!h.calls.includes('commit'));
});
// Was 'expired record remains blocked': `stale` before any read, in the one
// pending slot, so it blocked every account forever (review 2026-11-19, N2).
// The boundary now: an expired record is still READ, LEVANT's commit decides
// the lapsed hold (here it refuses, as `commit()` does for a lapsed
// reservation), and the unresolved record moves verbatim into review for ITS
// account. Never POST, never release, never a silent clear.
const expiredRecord = { ...base, expiresAt: '2000-01-01T00:00:00Z', stage: 'provider_unknown' };
const refusedLapsed = async () => ({ ok: false, error: 'reservation_expired' });
await test('expired record is read, LEVANT refuses the lapsed hold: held for review, evidence kept', async () => {
  const {h,c}=harness({ commit: async () => { h.calls.push('commit'); return refusedLapsed(); } });
  h.record=structuredClone(expiredRecord);
  const r=await c.recover();
  assert.equal(r.state,'review'); assert.equal(r.observed,'present');
  assert.equal(h.record,null,'the pending slot is freed for other accounts');
  assert.equal(h.review.length,1);
  // Verbatim, plus what the read proved: the stage and the exact contact id.
  assert.deepEqual(h.review[0].record,{...expiredRecord,stage:'provider_verified',contactId:'subject-1'});
  assert.equal(h.review[0].observed,'present');
  assert.ok(h.calls.indexOf('contacts')<h.calls.indexOf('commit'),'commit asked before the read proved the contact');
  assert.ok(!h.calls.includes('post')); assert.ok(!h.calls.includes('release'));
  // The review copy is saved BEFORE the slot is cleared: a crash between the
  // two leaves the record in both places, never in neither.
  assert.ok(h.calls.lastIndexOf('writeReview')<h.calls.lastIndexOf('clear'));
});
await test('expired record with the contact absent: held for review, LEVANT never asked to commit', async () => {
  const {h,c}=harness(); h.record=structuredClone(expiredRecord); h.rows=[];
  const r=await c.recover();
  assert.equal(r.state,'review'); assert.equal(r.observed,'absent');
  assert.deepEqual(h.review[0].record,expiredRecord);
  assert.ok(!h.calls.includes('commit')); assert.ok(!h.calls.includes('post')); assert.ok(!h.calls.includes('release'));
});
await test('expired record LEVANT already committed (lost commit reply) is recovered, not reviewed', async () => {
  // commit() answers an already-committed hold as done; it never commits a lapsed one.
  const {h,c}=harness(); h.record={...expiredRecord,stage:'provider_verified',contactId:'subject-1'};
  const r=await c.recover();
  assert.equal(r.state,'recovered'); assert.equal(h.record,null); assert.equal(h.review,undefined);
  assert.ok(!h.calls.includes('post'));
});
await test('a review blocks its own account: re-read only, and no create', async () => {
  let posts=0;
  const {h,c}=harness({ commit: refusedLapsed, post: async () => { posts++; return { state: 'accepted' }; } });
  h.record=structuredClone(expiredRecord); h.rows=[];
  assert.equal((await c.recover()).state,'review');
  const again=await c.recover();
  assert.equal(again.state,'review'); assert.equal(again.observed,'absent');
  await assert.rejects(c.create({...base,operationId:'op-2',reservationId:'r2'}),/billing_review_pending/);
  assert.equal(posts,0); assert.equal(h.review.length,1);
});
await test('a review entry resolves only when Starlink shows the contact AND LEVANT commits', async () => {
  const commits=[];
  const {h,c,io}=harness({ commit: async id => { commits.push(id); return refusedLapsed(); } });
  h.review=[{record:structuredClone(expiredRecord),observed:'absent',parkedAt:'2026-11-17T00:00:00.000Z'}];
  h.rows=[];
  assert.equal((await c.recover()).state,'review'); assert.equal(commits.length,0,'absent: nothing for LEVANT to commit');
  h.rows=[row];
  assert.equal((await c.recover()).state,'review'); assert.equal(commits.length,1); assert.equal(h.review.length,1);
  io.commit=async()=>({ok:true});
  const r=await c.recover();
  assert.equal(r.state,'recovered'); assert.equal(r.record.contactId,'subject-1'); assert.deepEqual(h.review,[]);
  assert.ok(!h.calls.includes('post'));
});
await test('another account\'s EXPIRED record moves to its review; this account is not blocked', async () => {
  let posts=0;
  const {h,c,io}=harness({ post: async () => { posts++; return { state: 'accepted' }; } });
  h.record=structuredClone(expiredRecord); h.account='ACC-other';
  assert.equal((await c.recover()).state,'none');
  assert.equal(h.record,null);
  assert.deepEqual(h.review[0].record,expiredRecord); assert.equal(h.review[0].observed,'not_read');
  assert.ok(!h.calls.includes('contacts'),'another account\'s contacts cannot be read from this page');
  assert.ok(!h.calls.includes('commit')); assert.ok(!h.calls.includes('release'));
  // This account bills normally.
  assert.equal((await c.create({...base,operationId:'op-2',reservationId:'r2',providerAccountNumber:'ACC-other'})).state,'created');
  assert.equal(posts,1);
  // ...and the parked account is still held for review when its own page asks
  // (LEVANT refuses the lapsed hold, as commit() does).
  h.account='ACC-test'; io.commit=refusedLapsed;
  assert.equal((await c.recover()).state,'review'); assert.equal(posts,1);
});
await test('different account during recovery causes no write', async () => {
  // A LIVE hold elsewhere may still be committed on its own page: it stays,
  // and the refusal names the account it belongs to (not a bare code).
  const {h,c}=harness(); h.record={...base,stage:'provider_unknown'};h.account='ACC-other';
  await assert.rejects(c.recover(),e=>e.reason==='billing_account_changed'&&e.pendingAccount==='ACC-test');
  assert.ok(!h.calls.includes('commit'));assert.ok(!h.calls.includes('post'));
  assert.ok(h.record); assert.equal(h.review,undefined,'a live hold was moved out of the pending slot');
});
await test('legacy unpinned or refused records are never moved, even when expired', async () => {
  for (const record of [{reservationId:'r1',stage:'starlink_pending',expiresAt:'2000-01-01'},
                        {...expiredRecord,stage:'provider_refused',reason:'provider_refused'}]) {
    const {h,c}=harness({release:async()=>({ok:false})}); h.record=structuredClone(record); h.account='ACC-other';
    await assert.rejects(c.recover(),e=>e.reason==='billing_account_changed'&&e.pendingAccount===(record.providerAccountNumber||null));
    assert.deepEqual(h.record,record); assert.equal(h.review,undefined);
  }
});
await test('review is bounded, one per account, and a failed move keeps the pending record', async () => {
  const other=i=>({record:{...expiredRecord,operationId:'op-x'+i,providerAccountNumber:'ACC-'+i},observed:'not_read',parkedAt:'2026-11-17T00:00:00.000Z'});
  // Full: the record stays exactly where it was.
  let {h,c}=harness(); h.review=Array.from({length:R.REVIEW_LIMIT},(_,i)=>other(i)); h.record=structuredClone(expiredRecord); h.rows=[];
  await assert.rejects(c.recover(),/billing_review_full/); assert.deepEqual(h.record,expiredRecord); assert.equal(h.review.length,R.REVIEW_LIMIT);
  // A second unresolved create for the same account is never merged into the first.
  ({h,c}=harness()); h.review=[{...other(0),record:{...expiredRecord,operationId:'op-older',reservationId:'r0'}}]; h.record=structuredClone(expiredRecord); h.rows=[];
  await assert.rejects(c.recover(),/billing_review_conflict/); assert.deepEqual(h.record,expiredRecord); assert.equal(h.review[0].record.operationId,'op-older');
  // A review write that silently did nothing is not a move.
  ({h,c}=harness({writeReview:async()=>{}})); h.record=structuredClone(expiredRecord); h.rows=[];
  await assert.rejects(c.recover(),/billing_review_not_saved/); assert.deepEqual(h.record,expiredRecord);
  // The pending record changed under the move: compare-and-delete refuses.
  const swapped={...expiredRecord,operationId:'op-newer'};
  ({h,c}=harness({writeReview:async list=>{h.review=structuredClone(list);h.record=structuredClone(swapped);}})); h.record=structuredClone(expiredRecord); h.rows=[];
  await assert.rejects(c.recover(),/billing_pending_changed/); assert.deepEqual(h.record,swapped,'somebody else\'s record was cleared');
  // A crash after the review copy but before the clear: the next run finishes the move, once.
  ({h,c}=harness()); h.review=[{record:structuredClone(expiredRecord),observed:'absent',parkedAt:'2026-11-17T00:00:00.000Z'}]; h.record=structuredClone(expiredRecord); h.rows=[];
  assert.equal((await c.recover()).state,'review'); assert.equal(h.record,null); assert.equal(h.review.length,1);
});
await test('an unreadable or missing review store blocks rather than allocates', async () => {
  for (const review of [{}, [null], [{record:{}}], 'x']) {
    let posts=0; const {h,c}=harness({post:async()=>{posts++;return {state:'accepted'};}}); h.review=review;
    await assert.rejects(c.recover(),/billing_review_unreadable/);
    await assert.rejects(c.create(base),/billing_review_unreadable/); assert.equal(posts,0);
  }
  let posts=0; const {c}=harness({readReview:undefined,post:async()=>{posts++;}});
  await assert.rejects(c.create(base),/billing_review_unavailable/); assert.equal(posts,0);
});
await test('account changes during contacts read: no commit', async () => {
  let account='ACC-test'; const {h,c}=harness({account:async()=>account,contacts:async()=>{account='ACC-other';return [row];}});
  await assert.rejects(c.create(base),/billing_account_changed/); assert.ok(!h.calls.includes('commit'));assert.ok(h.record);
});
await test('absent reservation still preserves unknown intent', async () => {
  const {h,c}=harness({post:async()=>({state:'unknown'})}); h.rows=[];
  assert.equal((await c.create({...base,reservationId:null})).state,'pending');assert.ok(h.record);
});
await test('changed subject after verified pending is not silently accepted',async()=>{
  const {h,c}=harness();h.record={...base,stage:'provider_verified',contactId:'old-id'};
  assert.equal((await c.recover()).state,'pending');assert.ok(!h.calls.includes('commit'));
});
await test('lost commit reply is retried, not POST',async()=>{
  const {h,c,io}=harness({commit:async()=>({ok:false})});assert.equal((await c.create(base)).state,'pending');
  io.commit=async()=>({ok:true});assert.equal((await c.recover()).state,'recovered');assert.equal(h.calls.filter(x=>x==='post').length,1);
});
await test('known HTTP outcomes, including malformed success',async()=>{
  assert.equal(R.answer(200,{isValid:true}),'accepted');assert.equal(R.answer(200,{isValid:false}),'refused');
  assert.equal(R.answer(200,null),'unknown');assert.equal(R.answer(412,{}),'refused');assert.equal(R.answer(500,{}),'unknown');
  assert.equal(R.answer(408,{}),'unknown');assert.equal(R.answer(409,{}),'unknown');
});
await test('cross-tab lock refuses concurrent work and releases after finish',async()=>{
  let locked=false; const locks={request:async(_,opts,fn)=>{if(locked)return fn(null);locked=true;try{return await fn({});}finally{locked=false;}}};
  let release;const waiting=new Promise(r=>release=r);const first=R.exclusive(locks,()=>waiting);
  await assert.rejects(R.exclusive(locks,async()=>{}),/billing_operation_busy/);release();await first;
  assert.equal(await R.exclusive(locks,async()=>42),42); await assert.rejects(R.exclusive(null,async()=>{}),/billing_lock_unavailable/);
});
await test('the shared review validator: absent is empty; malformed or over the limit is unreadable', async () => {
  // One validator for the controller AND the roles-only gate (follow-up review).
  const entry = a => ({ record: { providerAccountNumber: a } });
  assert.deepEqual(R.reviewEntries(undefined), []); assert.deepEqual(R.reviewEntries(null), []);
  const atLimit = Array.from({ length: R.REVIEW_LIMIT }, (_, i) => entry('ACC-' + i));
  assert.equal(R.reviewEntries(atLimit), atLimit);
  for (const bad of [{}, 'x', [null], [5], ['ACC-1'], [[]], [{}], [{ record: {} }], [{ record: [] }], [{ record: 'ACC-1' }],
    [entry(5)], [entry('')], [entry(null)], [...atLimit, entry('ACC-extra')],
    // An array carrying the field: only the not-an-array check refuses it.
    [{ record: Object.assign([], { providerAccountNumber: 'ACC-1' }) }], [Object.assign([], { record: { providerAccountNumber: 'ACC-1' } })]]) {
    assert.throws(() => R.reviewEntries(bad), e => e.reason === 'billing_review_unreadable', JSON.stringify(bad).slice(0, 60));
  }
});
console.log(`${passed}/${passed} billing recovery cases passed`);

// Exercise the shipped worker's actual onConnect handler, and the content
// adapter together. Two provider origins still contend on ONE worker lock.
const { readFile } = await import('node:fs/promises');
const vm = await import('node:vm');
const background = await readFile(path.join(process.argv[2], 'background.js'), 'utf8');
const start = background.indexOf('chrome.runtime.onConnect.addListener');
const end = background.indexOf('chrome.runtime.onMessage.addListener', start);
assert.ok(start >= 0 && end > start);
let serverListener, held = false;
const event = () => { const listeners=[]; return { addListener: fn=>listeners.push(fn), emit: arg=>listeners.forEach(fn=>fn(arg)) }; };
vm.runInNewContext(background.slice(start,end), {
  chrome: { runtime: { id:'ext-test', onConnect:{addListener:fn=>serverListener=fn} } },
  isStarlinkHost: url=>['https://starlink.com/account/home','https://www.starlink.com/account/home'].includes(url),
  navigator:{locks:{request:async(_,opts,fn)=>{
    await Promise.resolve(); if(held)return fn(null); held=true;
    try{return await fn({});}finally{held=false;}
  }}},
});
const pairs=[];
function runtimeFor(url) {
  return { connect: () => {
    const client={onMessage:event(),onDisconnect:event()};const server={name:'levant-billing-operation',sender:{id:'ext-test',tab:{url}},onMessage:event(),onDisconnect:event()};
    let closed=false;
    const close=()=>{if(closed)return;closed=true;queueMicrotask(()=>{client.onDisconnect.emit();server.onDisconnect.emit();});};
    client.disconnect=server.disconnect=close;
    client.postMessage=message=>{if(closed)throw Error('closed');queueMicrotask(()=>server.onMessage.emit(message));};
    server.postMessage=message=>{if(closed)throw Error('closed');queueMicrotask(()=>client.onMessage.emit(message));};
    pairs.push({client,server});serverListener(server);return client;
  }};
}
await test('real port adapter serializes www and bare hosts',async()=>{
  let finish;const gate=new Promise(r=>finish=r);let entered;
  const ready=new Promise(r=>entered=r);
  const first=R.exclusivePort(runtimeFor('https://starlink.com/account/home'),async assertHeld=>{assertHeld();entered();await gate;assertHeld();});
  await ready;
  await assert.rejects(R.exclusivePort(runtimeFor('https://www.starlink.com/account/home'),async()=>{}),/billing_operation_busy/);
  finish();await first;await new Promise(r=>setImmediate(r));
  assert.equal(await R.exclusivePort(runtimeFor('https://www.starlink.com/account/home'),async()=>12),12);
});
await test('worker disconnect invalidates next effect',async()=>{
  await new Promise(r=>setImmediate(r));
  await R.exclusivePort(runtimeFor('https://starlink.com/account/home'),async assertHeld=>{
    assertHeld();pairs.at(-1).server.disconnect();await new Promise(r=>setImmediate(r));
    assert.throws(assertHeld,/billing_lock_lost/);
  });
});
await test('worker refuses unknown sender origin',async()=>{
  await assert.rejects(R.exclusivePort(runtimeFor('https://attacker.example/account/home'),async()=>{}),/billing_lock_unavailable/);
});
console.log(`all ${passed} billing recovery cases passed`);
