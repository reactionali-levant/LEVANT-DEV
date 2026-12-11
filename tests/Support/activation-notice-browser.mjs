// The shipped NewRequestPage and real API contract/client, with shell/auth UI
// replaced and every HTTP route intercepted. No Laravel or production database.
//
// Called by `ActivationNoticeBrowserTest`. Prints SKIPPED and exits 0 when
// Playwright, esbuild or a Chromium for Playwright is missing — like the
// other `_in_a_browser` harnesses — so the sealed default suite reports a
// skip there instead of a failure; any real failure still exits non-zero.
import { strict as assert } from 'node:assert';
import path from 'node:path';
import { readFileSync } from 'node:fs';
let build, chromium;
try {
  ({ build } = await import('esbuild'));
  ({ chromium } = await import('@playwright/test'));
} catch (e) {
  console.log('SKIPPED: esbuild or Playwright is not installed (' + String(e?.message ?? e).split('\n')[0] + ')');
  process.exit(0);
}
const root=path.resolve(process.argv[2]||'.');
const bundle=await build({stdin:{contents:`import React from 'react';import {createRoot} from 'react-dom/client';import {MemoryRouter} from 'react-router-dom';import {NewRequestPage} from './resources/js/pages/NewRequestPage';createRoot(document.getElementById('root')).render(<MemoryRouter><NewRequestPage/></MemoryRouter>);`,resolveDir:root,loader:'tsx'},bundle:true,write:false,format:'iife',jsx:'automatic',plugins:[{name:'shell-fixture',setup(b){b.onResolve({filter:/\/AppShell$/},()=>({path:'fixture-shell',namespace:'fixture'}));b.onLoad({filter:/.*/,namespace:'fixture'},()=>({contents:'export function AppShell({children}) { return <main className="app-main" dir="rtl">{children}</main>; }',loader:'jsx',resolveDir:root}));}}]});
const text='⚠️ تنبيه مهم\nبناءً على سياسات الشركة الأم Starlink، تقرر إيقاف التفعيلات الجديدة حالياً. قبل 01/12/2026، قد تستمر الخدمة حتى 60 يوماً إجمالاً عند التحويل من Roam Unlimited إلى Local Priority. اعتباراً من 01/12/2026 يصبح الحد الدولي للباقة المحلية 30 يوماً أيضاً. استمرار الخدمة وإعادة نقل الجهاز يخضعان لشروط Starlink وأهلية الجهاز.\nبمتابعة الطلب، أقرّ بإبلاغ صاحب الجهاز بهذه القيود وأتحمل مسؤولية تقديم الطلب.';
const notice={version:'2026-11-18-v1',text,accept_label:'أوافق وأتحمل مسؤولية الطلب',cancel_label:'إلغاء'};
let browser;
try {
  browser=await chromium.launch({headless:true});
} catch (e) {
  console.log('SKIPPED: no Chromium for Playwright (' + String(e?.message ?? e).split('\n')[0] + ')');
  process.exit(0);
}
let count=0;
async function fixture(missing=false,stale=false,width=1280){
 const page=await browser.newPage({viewport:{width,height:900},hasTouch:width<500});const requests=[];const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',async route=>{const req=route.request(),url=new URL(req.url());
  if(url.hostname!=='notice.test') throw Error('Unexpected external route: '+url.hostname);
  if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:'<html lang="ar" dir="rtl"><div id="root"></div></html>'});
  if(url.pathname==='/api/platform/intake/my-entities')return route.fulfill({json:{entities:[{id:1,name:'الفرع',is_active:true,classification:{id:1,name:'تصنيف',asks_book_number:false},places:[]}],classifications:[],capabilities:{can_submit_request:true},activation_notice:missing?null:notice}});
  if(url.pathname.startsWith('/api/platform/intake/commercial-plans/'))return route.fulfill({json:{enabled:false,offers:[],configurations:[]}});
  if(['/brand/fonts/manoto-regular.ttf','/brand/fonts/manoto-bold.ttf'].includes(url.pathname))return route.fulfill({contentType:'font/ttf',body:readFileSync(path.join(root,'public',url.pathname))});
  if(url.pathname==='/sanctum/csrf-cookie')return route.fulfill({status:204});
  if(url.pathname==='/api/platform/intake/my-requests'){requests.push(req.postDataJSON());await new Promise(r=>setTimeout(r,50));return route.fulfill(stale?{status:422,json:{code:'validation_error',message:'نسخة التنبيه قديمة'}}:{status:201,json:{request:{id:1,reference:'R1',type:'new_activation',status:'pending',approval_status:'pending'}}});}
  throw Error('Unexpected fixture route: '+url.pathname);
 });
 await page.goto('http://notice.test/');await page.addStyleTag({content:readFileSync(path.join(root,'resources/css/app.css'),'utf8')});await page.addScriptTag({content:bundle.outputFiles[0].text});await page.locator('#req-identifier').waitFor();
 return {page,requests,errors};
}
async function review(page){await page.locator('#req-identifier').fill('KIT12345678');await page.getByRole('button',{name:'متابعة',exact:true}).click();}
try {
 const f=await fixture();await review(f.page);assert.equal(await f.page.getByTestId('activation-notice').textContent(),text);assert.equal(f.requests.length,0);
 await f.page.getByRole('button',{name:'إلغاء',exact:true}).click();assert.equal(f.requests.length,0);assert.equal(await f.page.getByTestId('activation-notice').count(),0);count++;
 await review(f.page);await f.page.getByRole('button',{name:notice.accept_label,exact:true}).evaluate(b=>{b.click();b.click();});await f.page.waitForFunction(()=>document.body.textContent.includes('R1'));assert.equal(f.requests.length,1);assert.equal(f.requests[0].activation_notice_version,notice.version);count++;
 await review(f.page);assert.equal(await f.page.getByTestId('activation-notice').textContent(),text);assert.equal(f.requests.length,1);await f.page.getByRole('button',{name:'إلغاء',exact:true}).click();count++;
 assert.deepEqual(f.errors,[]);await f.page.close();
 const m=await fixture(true);await review(m.page);assert.equal(m.requests.length,0);assert.equal(await m.page.getByRole('button',{name:notice.accept_label}).count(),0);assert.ok((await m.page.textContent('body')).includes('تعذّر تحميل تنبيه التفعيل الحالي'));count++;await m.page.close();
 const s=await fixture(false,true);await review(s.page);await s.page.getByRole('button',{name:notice.accept_label}).click();await s.page.locator('#req-identifier').waitFor();assert.equal(s.requests.length,1);await review(s.page);assert.equal(await s.page.getByTestId('activation-notice').textContent(),text);assert.equal(s.requests.length,1);count++;await s.page.close();
 const other=await fixture(true);await other.page.locator('#req-type').click();await other.page.getByRole('option',{name:'تغيير كلمة المرور',exact:true}).click();await review(other.page);assert.equal(await other.page.getByTestId('activation-notice').count(),0);await other.page.getByRole('button',{name:'إرسال الطلب',exact:true}).click();await other.page.waitForFunction(()=>document.body.textContent.includes('R1'));assert.equal(other.requests.length,1);assert.equal(other.requests[0].type,'password_change');assert.equal(Object.hasOwn(other.requests[0],'activation_notice_version'),false);count++;await other.page.close();
 for(const width of [390,1440]) {
  const f=await fixture(false,false,width);await review(f.page);await f.page.evaluate(()=>document.fonts.ready);
  assert.equal(await f.page.getByTestId('activation-notice').textContent(),text);
  const dimensions=await f.page.evaluate(label=>{
    const note=document.querySelector('[data-testid="activation-notice"]');
    const button=[...document.querySelectorAll('button')].find(b=>b.textContent===label);
    const bounds=e=>{const r=e.getBoundingClientRect();return {left:r.left,right:r.right,width:r.width,height:r.height,scrollWidth:e.scrollWidth,clientWidth:e.clientWidth,scrollHeight:e.scrollHeight,clientHeight:e.clientHeight};};
    return {viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,note:bounds(note),button:bounds(button),direction:getComputedStyle(note).direction,whiteSpace:getComputedStyle(note).whiteSpace};
  },notice.accept_label);
  assert.equal(dimensions.direction,'rtl');assert.equal(dimensions.whiteSpace,'pre-wrap');
  assert.ok(dimensions.documentWidth<=width+1,JSON.stringify(dimensions));
  for(const box of [dimensions.note,dimensions.button]) {
    assert.ok(box.width>0 && box.height>0 && box.left>=-1 && box.right<=width+1,JSON.stringify(dimensions));
    assert.ok(box.scrollWidth<=box.clientWidth+1 && box.scrollHeight<=box.clientHeight+1,JSON.stringify(dimensions));
  }
  if(width===390)assert.ok(dimensions.button.height>=44,JSON.stringify(dimensions));
  assert.equal(f.requests.length,0);assert.deepEqual(f.errors,[]);
  console.log(`layout ${width}px: note ${Math.round(dimensions.note.width)}×${Math.round(dimensions.note.height)}, consent ${Math.round(dimensions.button.width)}×${Math.round(dimensions.button.height)}, no overflow`);
  count++;await f.page.close();
 }
 console.log(`all ${count} activation-notice Chromium cases passed`);
} finally {await browser.close();}
