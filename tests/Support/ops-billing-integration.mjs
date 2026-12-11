// Execute the shipped adapters around the ONE billing flow (2026-11-20), not
// a copy of their decision logic. The flow itself is executed by
// ops-billing-replacement.mjs; these cases pin what ops.js wires around it.
import { strict as assert } from 'node:assert';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { pathToFileURL } from 'node:url';
const dir = process.argv[2];
await import(pathToFileURL(path.join(dir,'ops/billing-contact-access.js')).href);
await import(pathToFileURL(path.join(dir,'ops/billing-replacement.js')).href);
const source = await readFile(path.join(dir,'ops/ops.js'),'utf8');
// A marker that moved would slice the wrong text and prove nothing: refuse.
const between=(from,to)=>{const s=source.indexOf(from);assert.ok(s>=0,'missing '+from);const e=source.indexOf(to,s+from.length);assert.ok(e>s,'missing '+to);return source.slice(s,e);};
const extract=(name,next)=>between('  const '+name+' =',next).replace('const '+name+' =','globalThis.run =');
// Values built inside a vm context have that realm's prototypes; compare data.
const same=(a,b,m)=>assert.deepEqual(JSON.parse(JSON.stringify(a)),JSON.parse(JSON.stringify(b)),m);
let passed=0;
const test=async(name,fn)=>{await fn();passed++;console.log('ok '+name);};
const realStrings=async()=>{const sc={console};vm.runInNewContext(await readFile(path.join(dir,'strings.js'),'utf8'),sc);
  vm.runInNewContext(await readFile(path.join(dir,'ops/sync-result.js'),'utf8'),sc);return sc;};
const ACCOUNT='ACC-DF-15727260-73992-56';
const memoryStorage=(h)=>({
  get:async key=>key===null?structuredClone(h.storage):({[key]:structuredClone(h.storage[key])}),
  set:async v=>{if(h.failSet)throw Error('storage');Object.assign(h.storage,structuredClone(v));},
  remove:async key=>{delete h.storage[key];},
});

// ---- the stuck M1864 journal and the other journals older builds kept ----
const guardSlice=between('  const BILLING_CREATE_GUARD_PREFIX','  /** The device, the logins and the account the billing flow is pinned to. */');
function legacyHarness(storage){
  const h={lease:true,storage:structuredClone(storage),warned:[]};
  const c={chrome:{storage:{local:memoryStorage(h)}},assertBillingLease:()=>{if(!h.lease)throw Error('lease lost');},
    normEmail:s=>String(s||'').trim().toLowerCase(),Date:{now:()=>Date.parse('2026-11-20T17:00:00Z')},console:{warn:(...a)=>h.warned.push(a)}};
  vm.runInNewContext(guardSlice+'\nglobalThis.guard=billingCreateGuard;globalThis.settle=settleLegacyBilling;',c);
  return {h,c};
}
const stuckM1864={operationId:'11111111-1111-4111-8111-111111111111',version:1,approved:true,account:ACCOUNT,
  old:{email:'bg-17@shamstar.site',subjectId:'old-17',roles:[1004],customRoles:[]},targetEmail:'bg-1-01@shamstar.site',
  allocationOutcome:'already_assigned',reservationId:null,expiresAt:null,stage:'create_refused',createAnswer:'refused'};
await test('the stuck M1864 journal (a create Starlink refused) is settled by its own account\'s read and leaves no guard',async()=>{
  const {h,c}=legacyHarness({opsPendingBillingReplacement:stuckM1864});
  await c.settle(ACCOUNT,[{email:'bg-17@shamstar.site'}]);
  assert.equal(h.storage.opsPendingBillingReplacement,undefined,'the journal that blocked every Sync is still there');
  assert.equal(h.storage['opsBillingCreateGuard:'+ACCOUNT],undefined,'a refused create left a guard');
});
await test('another account\'s old journal is never touched, and no longer fences this one',async()=>{
  const other={...stuckM1864,account:'ACC-OTHER',stage:'create_unknown'};
  const {h,c}=legacyHarness({opsPendingBillingReplacement:other,opsPendingBillingAccess:{providerAccountNumber:'ACC-OTHER',email:'bg-2@shamstar.site'}});
  await c.settle(ACCOUNT,[]);
  same(h.storage.opsPendingBillingReplacement,other);
  assert.equal(h.storage.opsPendingBillingAccess.providerAccountNumber,'ACC-OTHER');
  same(Object.keys(h.storage).filter(k=>k.startsWith('opsBillingCreateGuard:')),[]);
});
// Was: an old create-stage record became a five-minute guard. M1864's first
// Sync on 0.24.0 then waited for an attempt that had created nothing (owner,
// 2026-11-20). The old build is no longer running, so the fresh read decides
// at once: the record goes and no guard is written, whatever its stage.
await test('an old create-stage record is settled by the read at once — no wait, no guard',async()=>{
  for(const stage of ['create_pending','create_unknown','create_accepted','create_prepared']){
    const {h,c}=legacyHarness({opsPendingBillingReplacement:{...stuckM1864,stage},['opsBillingReplacementV2:pending:'+ACCOUNT]:{...stuckM1864,stage}});
    await c.settle(ACCOUNT,[{email:'bg-17@shamstar.site'}]);
    assert.equal(h.storage.opsPendingBillingReplacement,undefined,stage);
    assert.equal(h.storage['opsBillingReplacementV2:pending:'+ACCOUNT],undefined,stage);
    assert.equal(h.storage['opsBillingCreateGuard:'+ACCOUNT],undefined,stage+': a legacy record still makes the employee wait');
  }
});
await test('this account\'s role intent and review-build (V2) journals go; others stay',async()=>{
  const {h,c}=legacyHarness({
    opsPendingBillingAccess:{providerAccountNumber:ACCOUNT,email:'bg-1-01@shamstar.site',planned:{}},
    ['opsBillingReplacementV2:pending:'+ACCOUNT]:{...stuckM1864,stage:'roles_unknown'},
    ['opsBillingReplacementV2:refusal:'+ACCOUNT+':%5B1%5D']:{at:1},
    'opsPendingBillingAccessV2:ACC-OTHER':{x:1},
    opsAutoSyncQueue:{keep:true},
  });
  await c.settle(ACCOUNT,[]);
  same(Object.keys(h.storage).sort(),['opsAutoSyncQueue','opsPendingBillingAccessV2:ACC-OTHER']);
});
await test('legacy settling never runs without the billing lease',async()=>{
  const {h,c}=legacyHarness({opsPendingBillingReplacement:stuckM1864});h.lease=false;
  await assert.rejects(c.settle(ACCOUNT,[]),/lease lost/);
  same(h.storage.opsPendingBillingReplacement,stuckM1864);
});
await test('the create guard is per account, read back after saving, and refuses a write it could not save',async()=>{
  const {h,c}=legacyHarness({});
  await c.guard.write(ACCOUNT,{email:'bg-1-01@shamstar.site',at:5});
  same(await c.guard.read(ACCOUNT),{email:'bg-1-01@shamstar.site',at:5});
  assert.equal(await c.guard.read('ACC-OTHER'),null);
  h.storage['opsBillingCreateGuard:ACC-JUNK']='junk';assert.equal(await c.guard.read('ACC-JUNK'),null);
  h.failSet=true;await assert.rejects(c.guard.write(ACCOUNT,{email:'x',at:6}),/storage/);
  h.failSet=false;const set=c.chrome.storage.local.set;c.chrome.storage.local.set=async()=>{};
  await assert.rejects(c.guard.write('ACC-NEW',{email:'x',at:7}),/billing_guard_not_saved/);c.chrome.storage.local.set=set;
  await c.guard.clear(ACCOUNT);assert.equal(await c.guard.read(ACCOUNT),null);
});

// ---- the effects the flow runs on ----
function ioHarness(){
  const h={lease:true,account:ACCOUNT,ops:[],fetches:[]};
  const c={assertBillingLease:()=>{if(!h.lease)throw Error('lease lost');},
    fetchAccountContext:async()=>({accountNumber:h.account,billingDay:1}),fetchExistingContacts:async()=>[],
    ops:async(type,payload)=>{h.ops.push([type,payload]);return {ok:true,outcome:'already_assigned',billingEmail:'bg-1-01@shamstar.site',verified:true};},
    commitWithRetry:async()=>({ok:true}),postBillingContact:async()=>({state:'accepted'}),putBillingContactRoles:async()=>({state:'accepted'}),
    fetch:async(url,init)=>{h.fetches.push([url,init.method,Boolean(init.signal)]);return {status:200,json:async()=>({isValid:true})};},
OPS_BILLING_REPLACEMENT:globalThis.OPS_BILLING_REPLACEMENT,OPS_BILLING_CONTACT_ACCESS:globalThis.OPS_BILLING_CONTACT_ACCESS,
    billingCreateGuard:{},settleLegacyBilling:async()=>{},reportBillingEvent:async()=>{},EXT_STRINGS:{ops_billing_flow_account_changed:'changed'},
    setTimeout,Date};
  // The shipped pre-send lease check, so a lost lease is marked "not sent".
  vm.runInNewContext(between('  const assertBillingLeaseBeforeSend =','  const postBillingContact').replace('const assertBillingLeaseBeforeSend =','globalThis.assertBillingLeaseBeforeSend ='),c);
  vm.runInNewContext(extract('billingIo','  /** Billing + Technical on ONE named contact'),c);
  return {h,io:c.run({providerAccountNumber:ACCOUNT,device:{dishSerialNumber:'D'},aliasEvidence:[{email:'a'}],serviceLineId:'SL'},'corr')};
}
await test('every write first proves the page is still on the pinned account',async()=>{
  const {h,io}=ioHarness();
  await io.beforeWrite();
  h.account='ACC-OTHER';
  await assert.rejects(io.beforeWrite(),e=>e.reason==='account_changed');
  await assert.rejects(io.account(),e=>e.reason==='account_changed');
  await assert.rejects(io.verify({email:'bg-1-01@shamstar.site',outcome:'already_assigned',billingDay:1}),e=>e.reason==='account_changed');
  same(h.ops,[],'LEVANT was asked to verify for a page on another account');
});
await test('no effect without the lease',async()=>{
  const {h,io}=ioHarness();h.lease=false;
  for(const call of [()=>io.contacts(),()=>io.allocate(1),()=>io.release('r','x'),()=>io.remove('s-1'),()=>io.account()]) await assert.rejects(call(),/lease lost/);
  same(h.ops,[]);same(h.fetches,[]);
  // A write stopped before it left says so, so the flow never calls it "sent".
  await assert.rejects(io.remove('s-1'),e=>e.notSent===true);
  const {h:h2,io:io2}=ioHarness();await io2.remove('s-1');assert.equal(h2.fetches.length,1);
});
await test('LEVANT is asked about the exact device, logins, day and mailbox; a reservation id only when reserved',async()=>{
  const {h,io}=ioHarness();
  const a=await io.allocate(1);
  same(a,{ok:true,outcome:'already_assigned',email:'bg-1-01@shamstar.site',reservationId:null,expiresAt:null});
  await io.verify({email:'bg-1-01@shamstar.site',outcome:'already_assigned',billingDay:1,reservationId:'stale'});
  await io.verify({email:'bg-1-01@shamstar.site',outcome:'reserved',billingDay:1,reservationId:'r-1'});
  same(h.ops.map(([t,p])=>[t,p.billingDay,p.reservationId??null,p.expectedBillingEmail??null]),
    [['opsReserveBilling',1,null,null],['opsVerifyBillingAllocation',1,null,'bg-1-01@shamstar.site'],['opsVerifyBillingAllocation',1,'r-1','bg-1-01@shamstar.site']]);
  assert.equal(h.ops[0][1].identity.dishSerialNumber,'D');
});
await test('the delete goes to the exact subject, once, and is never abandoned',async()=>{
  const {h,io}=ioHarness();
  assert.equal((await io.remove('old-17')).state,'accepted');
  same(h.fetches,[['/api/webagg/v3/accounts/contacts/old-17','DELETE',false]]);
});

// ---- what the employee reads ----
await test('every reason the flow can stop for reads in Arabic, never «سبب غير معروف», and never «أُرسل» for nothing sent',async()=>{
  const sc=await realStrings();sc.console={warn:()=>{}};sc.OPS_BILLING_CONTACT_ACCESS=globalThis.OPS_BILLING_CONTACT_ACCESS;
  sc.OPS_BILLING_REPLACEMENT=globalThis.OPS_BILLING_REPLACEMENT;
  vm.runInNewContext(between('  const describeAccess =','  /** The billing flow\'s verdict').replace('const describeAccess =','globalThis.describeAccess =').replace('const accessSettled =','globalThis.accessSettled =').replace('const describeBilling =','globalThis.run ='),sc);
  const fallback=sc.EXT_STRINGS.ops_billing_access_reason_other;assert.ok(fallback);
  const flow=await readFile(path.join(dir,'ops/billing-replacement.js'),'utf8');
  // Every quoted code inside a fail(…) — conditionals included.
  const reasons=new Set();
  // (a literal compared against — `x === 'accepted'` — is a condition, not a reason)
  for(const m of flow.matchAll(/fail\(([^{)]*)/g)) for(const q of m[1].matchAll(/(?<!=== )'([a-z_]+)'/g)) reasons.add(q[1]);
  assert.ok(reasons.has('create_accepted_not_listed'),'the scan no longer sees conditional reasons');
  for(const must of ['mfa_required','create_unconfirmed','delete_unconfirmed','old_contact_unsafe','allocation_failed','commit_failed','extra_same_day','target_ambiguous'])
    assert.ok(reasons.has(must),'the scan no longer sees '+must);
  for(const extra of ['billing_pending','billing_review','roles_check_unavailable','account_changed','contacts_unreadable','contacts_incomplete','contacts_pagination_unreliable','starlink_login_unreadable']) reasons.add(extra);
  const base={account:ACCOUNT,billingDay:1,observed:['bg-17@shamstar.site'],target:'bg-1-01@shamstar.site',remaining:['bg-17@shamstar.site'],unsafe:['bg-17@shamstar.site'],sameDay:['bg-1-02@shamstar.site'],
    access:{state:'unknown',reason:'readback_failed',missing:[1002]}};
  for(const reason of reasons){
    for(const step of ['create','roles','delete']){
      const text=sc.run({...base,state:'blocked',reason,step});
      assert.ok(text&&!text.includes(fallback),reason+' has no Arabic wording: '+text);
      assert.ok(!/\{[a-z]+\}/.test(text),reason+' left a placeholder: '+text);
      assert.ok(/[؀-ۿ]/.test(text),reason);
    }
  }
  // Nothing the flow refuses BEFORE a write may say a request was sent.
  for(const reason of ['old_contact_unsafe','allocation_failed','target_ambiguous','billing_pending','contacts_unreadable','account_changed','allocation_not_verified']){
    const text=sc.run({...base,state:'blocked',reason});
    assert.ok(!text.includes('أُرسل'),reason+' says a request was sent: '+text);
  }
  assert.ok(sc.run({...base,state:'blocked',reason:'mfa_required',step:'create'}).includes('MFA'));
  assert.ok(sc.run({...base,state:'complete',email:'bg-1-01@shamstar.site',replaced:['bg-17@shamstar.site'],access:{state:'added'}}).includes('bg-17@shamstar.site'));
  // Control: the check can fail.
  assert.ok(sc.run({...base,state:'blocked',reason:'no_such_reason'}).includes(fallback));
});
await test('the verdict is the action\'s result only when complete; anything else is a named refusal',async()=>{
  const c={describeBilling:r=>'text:'+r.reason};
  vm.runInNewContext(extract('billingOutcome','  /*\n   * The pending-commit record.'),c);
  const ok=c.run({state:'complete',email:'bg-1-01@shamstar.site',replaced:['bg-17@shamstar.site'],created:true,access:{state:'added'}},{serviceLineId:'SL'},'corr');
  assert.equal(ok.replaced,true);assert.equal(ok.created,false);assert.equal(ok.serviceLineId,'SL');
  assert.throws(()=>c.run({state:'blocked',reason:'mfa_required'},{},'c'),e=>e.reason==='mfa_required'&&e.message==='text:mfa_required'&&!e.billingStateMismatch);
  assert.throws(()=>c.run({state:'mismatch_same_day',reason:'starlink_mailbox_differs'},{},'c'),e=>e.billingStateMismatch===true);
});

await test('a throw out of the flow reaches a toast in Arabic, saying whether a write had left',async()=>{
  const sc=await realStrings();sc.console={warn:()=>{}};sc.OPS_BILLING_CONTACT_ACCESS=globalThis.OPS_BILLING_CONTACT_ACCESS;sc.OPS_BILLING_REPLACEMENT=globalThis.OPS_BILLING_REPLACEMENT;
  vm.runInNewContext(between('  const describeAccess =','  /** The billing flow\'s verdict').replace('const describeAccess =','globalThis.describeAccess =').replace('const accessSettled =','globalThis.accessSettled =').replace('const describeBilling =','globalThis.describeBilling ='),sc);
  vm.runInNewContext(between('  const billingFlowFailure =','  const runBillingFlowLocked').replace('const billingFlowFailure =','globalThis.run ='),sc);
  const before=sc.run(Object.assign(new Error('billing_guard_not_saved'),{reason:'billing_guard_not_saved',sentAny:false}));
  assert.ok(/[؀-ۿ]/.test(before.message)&&!before.message.includes('billing_guard'),before.message);
  assert.ok(before.message.includes('لم يُرسل أي تعديل'));assert.equal(before.reason,'billing_guard_not_saved');
  const after=sc.run(Object.assign(new TypeError('Failed to fetch'),{sentAny:true}));
  assert.ok(!after.message.includes('Failed')&&!after.message.includes('لم يُرسل أي تعديل'),after.message);
  assert.ok(after.message.includes(sc.EXT_STRINGS.ops_billing_flow_interrupted.slice(0,20)),after.message);
  // An Arabic refusal passes through untouched, reason and all.
  const arabic=Object.assign(new Error('تغيّر حساب ستارلينك'),{reason:'account_changed'});assert.equal(sc.run(arabic),arabic);
});

// ---- the three surfaces ----
function flowContext(overrides){
  const calls=[];
  const c={resolvePending:async()=>({state:'none'}),crypto:{randomUUID:()=>'corr'},showToast:()=>{},EXT_STRINGS:{ops_billing_flow_reading:'r',ops_billing_flow_conflict_cancelled:'cancelled {levant} {starlink}'},
    OPS_SYNC_RESULT:{fill:(t,v)=>t.replace(/\{(\w+)\}/g,(_,k)=>v[k])},
    billingContextNow:async()=>({providerAccountNumber:ACCOUNT,serviceLineId:'SL'}),
    OPS_BILLING_DECISION:{REASON_DIFFERENT_MAILBOX:'starlink_mailbox_differs',REASON_LEVENT_MISSING:'levent_missing_assignment'},OPS_OPERATION_EVENTS:{OPERATIONS:{BILLING_CONTACT_KEEP:'keep'},RESULTS:{SUCCESS:'s'}},
    reportOperation:async(e)=>{calls.push(['report',e.operation]);},billingOutcome:(r)=>({outcome:r}),console,...overrides};
  return {c,calls};
}
await test('a wrong-day mailbox never reaches the dialog: Add Billing runs the same flow as Sync',async()=>{
  let asked=0;const modes=[];
  const {c}=flowContext({billingIo:()=>({}),askBillingMismatch:async()=>{asked++;},
    OPS_BILLING_REPLACEMENT:{reconcile:async(io,o)=>{modes.push(o);return {state:'complete',replaced:['bg-17@shamstar.site']};}}});
  vm.runInNewContext(extract('runBillingFlowLocked','  const runBillingAction'),c);
  const r=await c.run();
  assert.equal(asked,0);same(modes,[{mode:'billing'}]);assert.equal(r.outcome.state,'complete');
});
await test('disconnect during the same-day dialog makes keep, change and cancel side-effect free',async()=>{
  for(const choice of ['keep','change','cancel']){
    let held=true;const effects=[];
    const io={account:async()=>{if(!held)throw Error('lease lost');},release:async()=>{effects.push('release');}};
    let runs=0;
    const {c,calls}=flowContext({billingIo:()=>io,askBillingMismatch:async()=>{held=false;return choice;},
      ensureBillingContactAccess:async()=>{effects.push('roles');},
      OPS_BILLING_REPLACEMENT:{reconcile:async()=>{runs++;return {state:'mismatch_same_day',target:'bg-1-01@shamstar.site',sameDay:['bg-1-02@shamstar.site'],billingDay:1,reservationId:'r-1'};}}});
    vm.runInNewContext(extract('runBillingFlowLocked','  const runBillingAction'),c);
    await assert.rejects(c.run(),/lease lost/,choice);
    same(effects,[],choice);same(calls,[],choice);assert.equal(runs,1,choice);
  }
});
await test('same-day dialog: keep releases with its reason and reports; change reconciles again; cancel releases and refuses by name',async()=>{
  const mismatch={state:'mismatch_same_day',target:'bg-1-01@shamstar.site',sameDay:['bg-1-02@shamstar.site'],billingDay:1,reservationId:'r-1'};
  for(const [choice,expect] of [['keep',[['release','r-1','keep_starlink_mailbox'],['roles','bg-1-02@shamstar.site']]],['change',[]],['cancel',[['release','r-1',null]]]]){
    const effects=[];const modes=[];
    const io={account:async()=>{},release:async(id,why)=>{effects.push(['release',id,why]);}};
    const {c,calls}=flowContext({billingIo:()=>io,askBillingMismatch:async()=>choice,
      ensureBillingContactAccess:async(email)=>{effects.push(['roles',email]);return {state:'complete'};},
      OPS_BILLING_REPLACEMENT:{reconcile:async(_,o)=>{modes.push(o);return modes.length===1?mismatch:{state:'complete',replaced:['bg-1-02@shamstar.site']};}}});
    vm.runInNewContext(extract('runBillingFlowLocked','  const runBillingAction'),c);
    const r=await c.run().catch(e=>e);
    same(effects,expect,choice);
    if(choice==='keep'){assert.equal(r.kept,true);same(calls,[['report','keep']]);}
    if(choice==='change'){same(modes,[{mode:'billing'},{mode:'billing',replaceSameDay:['bg-1-02@shamstar.site']}]);assert.equal(r.outcome.state,'complete');}
    if(choice==='cancel'){assert.equal(r.billingStateMismatch,true);assert.equal(r.reason,'levent_missing_assignment');assert.ok(r.message.includes('bg-1-02@shamstar.site'));}
  }
});
await test('Sync: the billing section never holds the sync, and each outcome is its own section',async()=>{
  for(const [billing,expectOk] of [[async()=>{throw Error('contacts unavailable');},false],[async()=>({state:'complete'}),true],[async()=>({state:'blocked',reason:'mfa_required'}),false]]){
    let synced=0;const toasts=[];const statuses=[];
    const c={findServiceLineId:()=>'SL-test',location:{href:'https://starlink.com/account/home'},
      reconcileBillingForSync:billing,
      runProviderSync:async()=>{synced++;return {answered:true,view:{ok:true,text:'sync complete'}};},
      OPS_SYNC_RESULT:{reviewOffer:()=>null,fill:(t,v)=>t.replace(/\{(\w+)\}/g,(_,k)=>v[k])},postSync:{settle:async()=>{}},
      describeBilling:r=>'billing:'+(r.reason||r.state),showToast:(...args)=>toasts.push(args),
      EXT_STRINGS:{ops_sync_sections:'[{sync}] [{billing}]',ops_sync_done:'done',ops_sync_not_done:'not',ops_sync_done_billing_finding:'done-but-billing'},console};
    vm.runInNewContext(extract('runSyncAction','  /*\n   * «تنفيذ الكل»'),c);
    await c.run({status:(...a)=>statuses.push(a)});
    assert.equal(synced,1);
    assert.ok(toasts[0][0].startsWith('[sync complete] [billing:'),toasts[0][0]);
    assert.equal(toasts[0][1],expectOk);
    same(statuses.at(-1),['success',expectOk?'done':'done-but-billing']);
  }
});
await test('navigation during the billing step prevents a sync on the new page',async()=>{
  let synced=0;const c={findServiceLineId:()=>'SL-test',location:{href:'old'},
    reconcileBillingForSync:async()=>{c.location.href='new';throw Error('read failed');},
    runProviderSync:async()=>{synced++;},showToast:()=>{},EXT_STRINGS:{ops_sync_review_stale:'changed'},console,
  };
  vm.runInNewContext(extract('runSyncAction','  /*\n   * «تنفيذ الكل»'),c);
  await c.run({status:()=>{}});assert.equal(synced,0);
});

// ---- N2 (review 2026-11-19): the shipped ops.js adapters around the recovery protocol ----
await import(pathToFileURL(path.join(dir,'ops/billing-recovery.js')).href);
const pendingSlice=between('  const PENDING_KEY =','  /*\n   * Starlink and LEVANT name different billing mailboxes');
async function recoveryHarness(){
  const sc=await realStrings();
  const h={lease:true,storage:{},account:'ACC-test',rows:[],ops:[]};
  const c={EXT_STRINGS:sc.EXT_STRINGS,OPS_SYNC_RESULT:sc.OPS_SYNC_RESULT,OPS_BILLING_RECOVERY:globalThis.OPS_BILLING_RECOVERY,setTimeout,console,
    assertBillingLease:()=>{if(!h.lease)throw Error('lease lost');},
    chrome:{storage:{local:{get:async key=>({[key]:structuredClone(h.storage[key])}),set:async v=>{Object.assign(h.storage,structuredClone(v));},remove:async key=>{delete h.storage[key];}}}},
    fetchAccountContext:async()=>({accountNumber:h.account}),fetchExistingContacts:async()=>structuredClone(h.rows),
    postBillingContact:async()=>{h.ops.push('post');return {state:'unknown'};},
    ops:async(type,payload)=>{h.ops.push(type);return type==='opsCommitBilling'?{ok:false,error:'reservation_expired',retryable:false}:{ok:true};},
  };
  vm.runInNewContext(pendingSlice+'\nglobalThis.resolvePending=resolvePending;globalThis.readReview=readReview;globalThis.writeReview=writeReview;globalThis.billingRecoveryError=billingRecoveryError;globalThis.RECOVERY_MESSAGES=RECOVERY_MESSAGES;',c);
  return {h,c,sc};
}
const lapsedRecord={operationId:'op-1',reservationId:'r1',providerAccountNumber:'ACC-test',accountNumber:'ACC-test',billingAccount:'bg.10.03',
  billingEmail:'bg-10-03@shamstar.site',expiresAt:'2000-01-01T00:00:00Z',stage:'provider_unknown',answeredAt:'1999-12-31T23:59:00.000Z'};
await test('an expired create moves from the shared slot to its account\'s review; LEVANT and Starlink decide, nothing is written',async()=>{
  const {h,c}=await recoveryHarness();h.storage.opsPendingBillingCommit=structuredClone(lapsedRecord);
  // On another account: moved verbatim, this account is free.
  h.account='ACC-other';assert.equal((await c.resolvePending()).state,'none');
  assert.equal(h.storage.opsPendingBillingCommit,undefined);
  assert.deepEqual(h.storage.opsBillingCreateReview.map(e=>e.record),[lapsedRecord]);assert.deepEqual(h.ops,[]);
  // On its own account, contact absent: review, LEVANT not asked.
  h.account='ACC-test';const absent=await c.resolvePending();
  assert.equal(absent.state,'review');assert.equal(absent.observed,'absent');assert.deepEqual(h.ops,[]);
  // Contact present, LEVANT refuses the lapsed hold: still review, nothing posted or released.
  h.rows=[{email:'bg-10-03@shamstar.site',subjectId:'s-1',roles:[1004],customRoles:[]}];
  const present=await c.resolvePending();
  assert.equal(present.state,'review');assert.equal(present.observed,'present');assert.deepEqual(h.ops,['opsCommitBilling']);
  assert.equal(h.storage.opsBillingCreateReview.length,1);
});
await test('review storage is never touched without the billing lease',async()=>{
  const {h,c}=await recoveryHarness();h.storage.opsPendingBillingCommit=structuredClone(lapsedRecord);h.account='ACC-other';
  h.lease=false;
  await assert.rejects(c.readReview(),/lease lost/);await assert.rejects(c.writeReview([]),/lease lost/);
  await assert.rejects(c.resolvePending(),/lease lost/);
  assert.deepEqual(h.storage.opsPendingBillingCommit,lapsedRecord);assert.equal(h.storage.opsBillingCreateReview,undefined);
});
await test('recovery codes reach the employee in Arabic; the code stays on reason',async()=>{
  const {h,c,sc}=await recoveryHarness();
  // A live hold on another account names that account (was the bare English code).
  h.storage.opsPendingBillingCommit={...lapsedRecord,expiresAt:'2099-01-01T00:00:00Z'};h.account='ACC-other';
  const elsewhere=await c.resolvePending().catch(e=>e);
  assert.equal(elsewhere.reason,'billing_account_changed');assert.ok(elsewhere.message.includes('ACC-test'));
  assert.ok(!/billing_account_changed/.test(elsewhere.message));assert.ok(/[؀-ۿ]/.test(elsewhere.message));
  // A legacy unpinned record names nothing it does not know.
  h.storage.opsPendingBillingCommit={reservationId:'r1',accountNumber:'OTHERDISH9',billingAccount:'bg.20',stage:'starlink_pending',expiresAt:'2099-01-01T00:00:00Z'};
  const legacy=await c.resolvePending().catch(e=>e);
  assert.equal(legacy.reason,'billing_account_changed');assert.equal(legacy.message,sc.EXT_STRINGS.ops_billing_pending_unpinned);
  assert.deepEqual(h.ops,[]);
  // Every code the protocol throws (bar the lock's, thrown outside it) has its sentence.
  const protocol=await readFile(path.join(dir,'ops/billing-recovery.js'),'utf8');
  const codes=new Set([...protocol.matchAll(/failure\('([a-z_]+)'/g)].map(m=>m[1]).filter(x=>!['billing_lock_unavailable','billing_lock_lost','billing_operation_busy'].includes(x)));
  assert.ok(codes.size>=10,'the code scan found too little');
  for(const code of codes){
    const e=Object.assign(Error(code),{reason:code});const out=c.billingRecoveryError(e);
    assert.notEqual(out,e,code+' reaches the employee untranslated');assert.equal(out.reason,code);
    assert.ok(out.message&&!out.message.includes(code),code);
  }
  for(const key of Object.values(c.RECOVERY_MESSAGES)) assert.ok(sc.EXT_STRINGS[key],key+' has no string');
  // Control: an error the protocol does not own passes through untouched.
  const foreign=Error('x');assert.equal(c.billingRecoveryError(foreign),foreign);
});
await test('a review stops the billing flow before any reservation, in Arabic, with its code',async()=>{
  const sc=await realStrings();let reserves=0;
  const c={EXT_STRINGS:sc.EXT_STRINGS,OPS_SYNC_RESULT:sc.OPS_SYNC_RESULT,
    resolvePending:async()=>({state:'review',pending:structuredClone(lapsedRecord),observed:'present'}),ops:async()=>{reserves++;},billingContextNow:async()=>{reserves++;}};
  vm.runInNewContext(extract('runBillingFlowLocked','  const runBillingAction'),c);
  const e=await c.run().catch(x=>x);
  assert.equal(e.reason,'billing_review');assert.ok(e.message.includes('bg.10.03'));assert.ok(e.message.includes(sc.EXT_STRINGS.ops_billing_pending_review_present));
  assert.equal(reserves,0);
});
/*
 * Follow-up review (2026-11-19): the sync gate validated the review list more
 * loosely than the controller — `{record:{}}`, a non-string or empty account
 * and an over-limit list let a role PUT through on a list billing itself
 * refuses. One validator serves both; this pins that they agree, and that a
 * refusal comes before any read or write. Valid entries for OTHER accounts
 * still let this account through. (2026-11-20: the gate now fronts the whole
 * billing flow in its sync mode, not a roles-only repair.)
 */
await test('Sync\'s billing step refuses exactly the review lists the controller refuses, before any read or write',async()=>{
  const others=n=>Array.from({length:n},(_,i)=>({record:{providerAccountNumber:'ACC-'+i},observed:'not_read',parkedAt:'2026-11-17T00:00:00.000Z'}));
  const limit=globalThis.OPS_BILLING_RECOVERY.REVIEW_LIMIT;assert.equal(limit,20);
  const cases=[
    ['record:{}',[{record:{}}],'refused'],
    ['numeric account',[{record:{providerAccountNumber:5}}],'refused'],
    ['empty account',[{record:{providerAccountNumber:''}}],'refused'],
    ['record not an object',[{record:'ACC-other'}],'refused'],
    ['entry not an object',['ACC-other'],'refused'],
    ['array entry',[[]],'refused'],
    ['malformed beside a valid other',[...others(1),{record:{}}],'refused'],
    ['over limit, all valid others',others(limit+1),'refused'],
    ['not a list',{record:{providerAccountNumber:'ACC-other'}},'refused'],
    ['at limit, all valid others',others(limit),'open'],
    ['one valid other',others(1),'open'],
    ['valid list naming this account',[...others(2),{record:{providerAccountNumber:'ACC-test'}}],'held'],
    ['absent',undefined,'open'],
  ];
  for(const [name,review,expected] of cases){
    const calls=[];
    const c={withBillingLease:fn=>fn(),readPending:async()=>null,readReview:async()=>structuredClone(review),
      OPS_BILLING_RECOVERY:globalThis.OPS_BILLING_RECOVERY,fetchAccountContext:async()=>({accountNumber:'ACC-test'}),
      billingContextNow:async()=>{calls.push('context');return {providerAccountNumber:'ACC-test'};},billingIo:()=>({}),crypto:globalThis.crypto,
      OPS_BILLING_REPLACEMENT:{reconcile:async(io,o)=>{calls.push('flow:'+o.mode);return {state:'complete'};}}};
    vm.runInNewContext(extract('reconcileBillingForSync','  const runSyncAction'),c);
    const r=await c.run();
    if(expected==='open') assert.deepEqual(calls,['context','flow:sync'],name);
    else {
      assert.deepEqual(calls,[],name+': read or wrote before refusing');
      assert.equal(r.state,'blocked',name);assert.equal(r.reason,'billing_review',name);
    }
    const ctl=globalThis.OPS_BILLING_RECOVERY.controller({read:async()=>null,write:async()=>{},clear:async()=>{},now:()=>Date.parse('2026-11-18'),
      readReview:async()=>structuredClone(review),writeReview:async()=>{},account:async()=>'ACC-test',contacts:async()=>[],
      post:async()=>({state:'unknown'}),commit:async()=>({ok:false}),release:async()=>({ok:false})});
    const verdict=await ctl.recover().then(x=>x.state==='review'?'held':'open',e=>e.reason==='billing_review_unreadable'?'refused':'other:'+e.reason);
    assert.equal(verdict,expected,name+': the controller disagrees');
  }
});
await test('a pending create from an older build fences Sync\'s billing step before any read',async()=>{
  const calls=[];
  const c={withBillingLease:fn=>fn(),readPending:async()=>({stage:'provider_unknown'}),readReview:async()=>{calls.push('review');},
    fetchAccountContext:async()=>{calls.push('account');},billingContextNow:async()=>{calls.push('context');},
    OPS_BILLING_REPLACEMENT:{reconcile:async()=>{calls.push('flow');}}};
  vm.runInNewContext(extract('reconcileBillingForSync','  const runSyncAction'),c);
  const r=await c.run();
  assert.equal(r.state,'blocked');assert.equal(r.reason,'billing_pending');assert.deepEqual(calls,[]);
});
console.log(`all ${passed} billing integration cases passed`);
