import { expect, test, type Browser, type Locator, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The account drawer's plan change, against the real server.
 *
 * Needs the UI fixture with two fixed plans — «باقة 100 غيغا» ($65) and
 * «باقة غير محدودة» ($130) — the first account (ST-7001) on the $65 one, and
 * the fixture user holding `starlink-plans.manage`. Refusals are intercepted so
 * a check of how one is shown writes nothing; the last case changes the plan
 * for real and is ordered last.
 */
test.describe.configure({ mode: 'serial' });

const ACCOUNT = 'ST-7001';
const TARGET = 'باقة غير محدودة';

let state: Awaited<ReturnType<import('@playwright/test').BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page);
    state = await context.storageState();
    await context.close();
});

async function accountsPage(browser: Browser): Promise<Page> {
    const context = await browser.newContext({ storageState: state, viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    return page;
}

async function openEdit(page: Page): Promise<Locator> {
    await page.locator('.accounts-table tbody tr', { hasText: ACCOUNT }).locator('.row-menu__trigger').click();
    await page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true }).click();
    const drawer = page.getByRole('dialog', { name: 'تعديل الحساب', exact: true });
    await expect(drawer).toBeVisible();

    return drawer;
}

async function review(drawer: Locator): Promise<Locator> {
    const section = drawer.locator('.plan-change');
    await section.locator('#plan_change_target').click();
    await drawer.page().getByRole('option', { name: new RegExp(TARGET) }).click();
    await section.getByRole('button', { name: 'مراجعة التغيير', exact: true }).click();
    const warning = section.locator('.plan-change__warning');
    await expect(warning).toBeVisible();

    return warning;
}

const isPlanPut = (method: string) => method === 'PUT';

test('nobody without the permission is offered the change', async ({ browser }) => {
    const context = await browser.newContext({ storageState: state });
    const page = await context.newPage();
    await page.route('**/api/accounts/starlink-accounts/filters', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.capabilities.can_change_commercial_plan = false;
        await route.fulfill({ response, json: body });
    });
    await page.goto('/tools/accounts');
    await settle(page);

    const drawer = await openEdit(page);
    await expect(drawer.locator('.plan-change')).toHaveCount(0);
});

test('the warning names the account, both plans and prices, and what billing and sync do', async ({ browser }) => {
    const page = await accountsPage(browser);
    const drawer = await openEdit(page);
    await expect(drawer.locator('.plan-change')).toContainText('باقة 100 غيغا');

    const warning = await review(drawer);
    await expect(warning).toContainText(ACCOUNT);
    await expect(warning).toContainText('من «باقة 100 غيغا» (65.00 USD شهرياً) إلى «باقة غير محدودة» (130.00 USD شهرياً)');
    await expect(warning).toContainText('لا يُسجَّل بتاريخ سابق');
    await expect(warning).toContainText('هذا التغيير لا يمسّ ما صدر');
    await expect(warning).toContainText('إذا صُحّح مبلغ المورّد نفسه');
    await expect(warning).toContainText('النظام يصدر فواتير الشهر الحالي فقط');
    // It promises nothing about the plan of a month that has closed.
    await expect(warning).not.toContainText('الأشهر المنتهية');
    await expect(warning).toContainText('لا توجد قراءة Starlink محفوظة لهذا الخط');
    await expect(warning).toContainText('لا يُرسَل شيء إلى Starlink');
});

test('a plan that moved since the warning sends the operator back to review', async ({ browser }) => {
    const page = await accountsPage(browser);
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+\/commercial-plan$/, (route) => (isPlanPut(route.request().method())
        ? route.fulfill({ status: 409, json: { code: 'account_plan_change_stale', message: 'تغيّرت باقة الحساب أو سعر الباقة الجديدة منذ عرض التحذير. راجع التحذير من جديد؛ لم يتغيّر شيء.' } })
        : route.continue()));

    const drawer = await openEdit(page);
    const warning = await review(drawer);
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();

    await expect(drawer.locator('.plan-change [role="alert"]', { hasText: 'راجع التحذير من جديد' })).toBeVisible();
    await expect(warning).toBeHidden();
});

test('a lapsed second factor is asked for in place and the reviewed change is confirmed', async ({ browser }) => {
    const page = await accountsPage(browser);
    const bodies: string[] = [];
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+\/commercial-plan$/, async (route) => {
        if (!isPlanPut(route.request().method())) return route.continue();
        bodies.push(route.request().postData() ?? '');
        if (bodies.length === 1) return route.fulfill({ status: 403, json: { code: '2fa_fresh_required', message: 'هذا إجراء حساس.' } });

        return route.fulfill({ status: 200, json: { account: { id: 1 } } });
    });
    await page.route('**/api/platform/2fa/challenge', (route) => route.fulfill({ status: 200, json: { ok: true } }));

    const drawer = await openEdit(page);
    const warning = await review(drawer);
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();
    await drawer.locator('#fresh-2fa-code').fill('123456');
    await drawer.getByRole('button', { name: 'تحقّق واحفظ', exact: true }).click();

    await expect(drawer.locator('.plan-change [role="status"]')).toHaveText('تغيّرت الباقة.');
    expect(bodies).toHaveLength(2);
    expect(JSON.parse(bodies[1])).toEqual(JSON.parse(bodies[0]));
    // The moment it takes effect is never the client's to say.
    expect(Object.keys(JSON.parse(bodies[0])).sort()).toEqual([
        'commercial_plan_id', 'commercial_plan_price_id',
        'expected_commercial_plan_id', 'expected_commercial_plan_price_id', 'expected_commercial_price_quote_id',
    ]);
});

test('the change lands, the drawer stays open, and what was typed in the form is kept', async ({ browser }) => {
    const page = await accountsPage(browser);
    const drawer = await openEdit(page);
    const typed = `اسم لم يُحفظ ${Date.now() % 100000}`;
    await drawer.locator('#account_name').fill(typed);

    const warning = await review(drawer);
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();

    await expect(drawer.locator('.plan-change [role="status"]')).toHaveText('تغيّرت الباقة.');
    await expect(drawer).toBeVisible();
    await expect(drawer.locator('.plan-change')).toContainText(`الباقة الحالية: ${TARGET}`);
    await expect(drawer.locator('#account_name')).toHaveValue(typed);
    // The new plan is no longer offered as a change from itself.
    await drawer.locator('#plan_change_target').click();
    await expect(page.getByRole('option', { name: new RegExp(TARGET) })).toHaveCount(0);
});
