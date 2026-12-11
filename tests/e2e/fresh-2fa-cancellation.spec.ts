import { expect, test } from '@playwright/test';
import { build } from 'esbuild';
import path from 'node:path';

/** Mount the real drawer and plan components with network boundaries stubbed.
 * No live login, database, or financial write is involved. Delayed challenge
 * completion must never turn dismissal into a second write.
 */
let script: string;
test.beforeAll(async () => {
const entry = `import React from 'react'; import {createRoot} from 'react-dom/client'; import {AccountFormDrawer} from './resources/js/components/AccountFormDrawer'; import {AccountPlanChangeSection} from './resources/js/components/AccountPlanChangeSection';
const account={id:1,account_number:'M1',account_name:'Test',commercial_plan:{id:1,name_ar:'Old'},classification_id:null,entity_id:null,distribution_place_id:null};
window.api={writes:[],release:null};
const root=createRoot(document.getElementById('root')); window.close=()=>root.render(null);
window.start=(kind)=>root.render(kind==='form'?<AccountFormDrawer account={account} capabilities={{can_update:true,can_view_sensitive:true,can_update_location:false,can_update_service_status:false,can_change_commercial_plan:false}} onClose={window.close} onSaved={()=>{}}/>:<AccountPlanChangeSection account={account}/>);`;
const api=`export const listClassificationOptions=async()=>[];export const listEntityOptions=async()=>[];export const listDistributionPlaceOptions=async()=>[];export const createClassification=async()=>{};export const createEntity=async()=>{};export const createDistributionPlace=async()=>{};
export const listCommercialPlanOptions=async()=>[{plan_id:2,plan_name:'New',price_id:2,sell_price:'100',currency:'USD',supplier_baseline_set:true},{plan_id:3,plan_name:'Third',price_id:3,sell_price:'150',currency:'USD',supplier_baseline_set:true}];
export const previewCommercialPlanChange=async(id,target)=>({account:{id:1,account_number:'M1'},current:{plan_id:1,plan_name:'Old',sell_price:'50',currency:'USD'},target:{plan_id:target,plan_name:target===2?'New':'Third',price_id:target,sell_price:'100',currency:'USD',supplier_baseline_set:true},expected:{},effective_from:'2026-11-14T00:00:00Z',billing:{business_month:'2026-11',ledger_visible:false},sync:{mode:'live',outcome:'no_reading',observed_at:null,read_plan_name:null}});
const write=async(x)=>{window.api.writes.push(x);if(window.api.writes.length===1)throw {response:{status:403,data:{code:'2fa_fresh_required'}}};return {};};
export const changeCommercialPlan=write;export const updateAccount=async(id,payload)=>write(payload);export const createAccount=write;`;
const bundle = await build({stdin:{contents:entry,resolveDir:path.resolve(import.meta.dirname, '../..'),loader:'tsx'},bundle:true,write:false,format:'iife',plugins:[{name:'mock',setup(b){b.onResolve({filter:/\/api\/(accounts|auth)$/},a=>({path:a.path.endsWith('auth')?'auth':'accounts',namespace:'mock'}));b.onLoad({filter:/.*/,namespace:'mock'},a=>({contents:a.path==='auth'?`export const challenge2FA=()=>new Promise(r=>window.api.release=()=>r({ok:true}));`:api,loader:'js'}));}}]});

script = bundle.outputFiles[0].text;
});

for (const scenario of ['form-cancel', 'form-reopen', 'plan-cancel', 'plan-close', 'plan-choice', 'form-control', 'plan-control']) {
    test(`late verification: ${scenario}`, async ({ page }) => {
        await page.setContent('<div id="root"></div>');
        await page.addScriptTag({ content: script });
        const kind = scenario.startsWith('form') ? 'form' : 'plan';
        await page.evaluate((value) => (window as any).start(value), kind);
        if (kind === 'form') {
            await page.locator('#account_name').fill('Changed');
            await page.getByRole('button', { name: 'حفظ', exact: true }).click();
        } else {
            await page.locator('#plan_change_target').click();
            await page.getByRole('option').filter({ hasText: 'New' }).click();
            await page.getByRole('button', { name: 'مراجعة التغيير', exact: true }).click();
            await page.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();
        }
        await page.locator('#fresh-2fa-code').fill('123456');
        await page.getByRole('button', { name: 'تحقّق واحفظ', exact: true }).click();
        await page.waitForFunction(() => typeof (window as any).api.release === 'function');
        if (scenario.startsWith('form-') && !scenario.endsWith('control')) {
            // The drawer's own Cancel. It sat inside <form> until the sheet
            // layout (2026-11-15) moved the actions to a footer that stays in
            // view; the 2FA prompt's cancel is a different button.
            await page.locator('.modal__foot').getByRole('button', { name: 'إلغاء', exact: true }).click();
            await expect(page.locator('#account_name')).toHaveCount(0);
            if (scenario === 'form-reopen') {
                await page.evaluate(() => (window as any).start('form'));
                await page.locator('#account_name').fill('New edit, not saved');
            }
        } else if (scenario === 'plan-cancel') {
            await page.locator('.plan-change__warning').getByRole('button', { name: 'إلغاء', exact: true }).click();
            await expect(page.locator('.plan-change__warning')).toHaveCount(0);
        } else if (scenario === 'plan-close') {
            await page.evaluate(() => (window as any).close());
            await expect(page.locator('.plan-change')).toHaveCount(0);
        } else if (scenario === 'plan-choice') {
            await page.locator('#plan_change_target').click();
            await page.getByRole('option').filter({ hasText: 'Third' }).click();
            await expect(page.locator('.plan-change__warning')).toHaveCount(0);
        }
        await page.evaluate(async () => {
            (window as any).api.release();
            // Drain the challenge's continuation and React's queued work.
            await new Promise((resolve) => setTimeout(resolve, 50));
        });
        const writes = await page.evaluate(() => (window as any).api.writes);
        expect(writes).toHaveLength(scenario.endsWith('control') ? 2 : 1);
        if (scenario.endsWith('control')) expect(writes[1]).toEqual(writes[0]);
        if (scenario === 'form-reopen') await expect(page.locator('#account_name')).toHaveValue('New edit, not saved');
    });
}
