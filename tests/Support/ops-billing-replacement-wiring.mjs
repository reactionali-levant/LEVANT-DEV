// What ops.js and the worker relay around the ONE billing flow: LEVANT's
// read-only allocation check, and the replacement audit event. The flow is
// executed by ops-billing-replacement.mjs, its adapters by
// ops-billing-integration.mjs.
import { strict as assert } from 'node:assert';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
const dir=process.argv[2];
const source=await readFile(path.join(dir,'ops/ops.js'),'utf8');
const between=(from,to)=>{const s=source.indexOf(from);assert.ok(s>=0,'missing '+from);const e=source.indexOf(to,s+from.length);assert.ok(e>s,'missing '+to);return source.slice(s,e);};
const extract=(name,next)=>between('  const '+name+' =',next).replace('const '+name+' =','globalThis.run =');
let passed=0;const test=async(name,fn)=>{await fn();passed++;console.log('ok '+name);};
const workerSource=await readFile(path.join(dir,'background.js'),'utf8');
function workerHarness(){
  const sent=[];let response={ok:true,data:{verified:true,outcome:'reserved',billing_email:'bg-1@shamstar.site',reservation_id:'r1',reservation_state:'active',financial:{secret:'must-not-relay'}}};
  const c={EXT_STRINGS:{},opsAliasEvidence:x=>x || null,opsIdentityBody:()=>({}),opsHasIdentity:()=>false,
    opsRequest:async(method,url,body)=>{sent.push({method,url,body});return response;}};
  vm.runInNewContext(workerSource.slice(workerSource.indexOf('async function handleOpsVerifyBillingAllocation'),workerSource.indexOf('function opsReservationPath'))+';globalThis.run=handleOpsVerifyBillingAllocation;',c);
  return {c,sent,setResponse:x=>{response=x;}};
}
await test('allocation relay validates binding and excludes unrelated response fields',async()=>{
  const {c,sent}=workerHarness();const result=await c.run({billingDay:1,aliasEvidence:[{email:'test@example.test'}],expectedBillingEmail:'bg-1@shamstar.site',expectedOutcome:'reserved',reservationId:'r1'});
  assert.equal(JSON.stringify(result),JSON.stringify({ok:true,verified:true,reservation_state:'active'}));assert.equal(sent[0].url,'/api/starlink/billing-account/verify');assert.equal(sent[0].body.expected_billing_email,'bg-1@shamstar.site');assert.equal(sent[0].body.billing_account,undefined);
});
await test('allocation relay rejects wrong mailbox, reservation, outcome and unverified response',async()=>{
  for(const patch of [{billing_email:'bg-2@shamstar.site'},{reservation_id:'other'},{outcome:'already_assigned'},{verified:false},{reservation_state:'expired'}]){
    const {c,setResponse}=workerHarness();setResponse({ok:true,data:{verified:true,outcome:'reserved',billing_email:'bg-1@shamstar.site',reservation_id:'r1',reservation_state:'active',...patch}});
    assert.equal((await c.run({billingDay:1,aliasEvidence:[{}],expectedBillingEmail:'bg-1@shamstar.site',expectedOutcome:'reserved',reservationId:'r1'})).ok,false);
  }
});
await test('already assigned verification has no reservation or allocation mutation',async()=>{
  const {c,sent,setResponse}=workerHarness();setResponse({ok:true,data:{verified:true,outcome:'already_assigned',billing_email:'bg-1@shamstar.site',reservation_id:null,reservation_state:null}});
  assert.equal((await c.run({billingDay:1,aliasEvidence:[{}],expectedBillingEmail:'bg-1@shamstar.site',expectedOutcome:'already_assigned',reservationId:null})).verified,true);
  assert.equal(sent.length,1);assert.equal(sent[0].body.reservation_id,null);
});

const opsEvents=await readFile(path.join(dir,'ops/operation-events.js'),'utf8');
const eventsContext={};vm.runInNewContext(opsEvents,eventsContext);
function reportHarness(){
  const events=[];
  const c={OPS_OPERATION_EVENTS:eventsContext.OPS_OPERATION_EVENTS,OPS_BILLING_CONTACT_ACCESS:{roleNames:r=>(r||[]).join('+')},
    reportOperation:async(e,ctx)=>{events.push([JSON.parse(JSON.stringify(e)),ctx]);return {ok:true};}};
  vm.runInNewContext(extract('reportBillingEvent','  /*\n   * The effects the billing flow runs on'),c);
  return {c,events};
}
await test('the replacement event is success only for this run\'s own accepted, read-back create and delete',async()=>{
  const {c,events}=reportHarness();const ctx={serviceLineId:'SL'};
  const base={kind:'replace',occurredAt:'2026-11-20T17:00:00.000Z',previous:'bg-17@shamstar.site',email:'bg-1-01@shamstar.site'};
  await c.run({...base,createAccepted:true,deleteAccepted:true,readbackVerified:true,recovered:false},ctx,'corr');
  await c.run({...base,createAccepted:false,deleteAccepted:true,readbackVerified:true,recovered:true},ctx,'corr');
  await c.run({...base,createAccepted:true,deleteAccepted:false,readbackVerified:false,recovered:false},ctx,'corr');
  assert.deepEqual(events.map(([e])=>e.result),['success','verification_unknown','verification_unknown']);
  const [first]=events[0];
  assert.equal(first.operation,'billing_contact_replace');assert.equal(first.correlationId,'corr');
  assert.equal(first.previousValue,'bg-17@shamstar.site');assert.equal(first.newValue,'bg-1-01@shamstar.site');
  assert.deepEqual(first.details,{replacement_create_accepted:true,replacement_delete_accepted:true,replacement_readback_verified:true,replacement_recovered:false});
  assert.equal(events[0][1],ctx);
});
await test('the create and roles events say success only when accepted AND read back',async()=>{
  const {c,events}=reportHarness();
  await c.run({kind:'create',occurredAt:'t',state:'accepted',verified:true,email:'bg-1-01@shamstar.site'},{},'c');
  await c.run({kind:'create',occurredAt:'t',state:'accepted',verified:false,email:'bg-1-01@shamstar.site'},{},'c');
  await c.run({kind:'create',occurredAt:'t',state:'refused',verified:false,reason:'mfa_required',email:'bg-1-01@shamstar.site'},{},'c');
  await c.run({kind:'roles',occurredAt:'t',state:'added',before:[1004],after:[1004,1002]},{},'c');
  await c.run({kind:'roles',occurredAt:'t',state:'present',before:[1004],after:[1004,1002],reason:'unknown'},{},'c');
  assert.deepEqual(events.map(([e])=>[e.operation,e.result,e.errorCode]),[
    ['billing_contact_create','success',null],
    ['billing_contact_create','verification_unknown','provider_outcome_unknown'],
    ['billing_contact_create','failure','mfa_required'],
    ['billing_contact_access','success',null],
    ['billing_contact_access','verification_unknown','unknown'],
  ]);
  assert.equal(events[3][0].previousValue,'1004');assert.equal(events[3][0].newValue,'1004+1002');
});
console.log(`all ${passed} billing replacement wiring, relay and audit cases passed`);
