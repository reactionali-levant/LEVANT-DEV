import { expect, test, type Page, type Route } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The add/edit account drawer under the failures staff actually hit.
 *
 * Each case was first reproduced against the unfixed drawer (2026-11-13). The
 * server's answers are intercepted where the case is a refusal, so the UI
 * fixture is not mutated by a check of how a refusal is shown.
 */
test.describe.configure({ mode: 'serial' });

let state: Awaited<ReturnType<import('@playwright/test').BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page);
    state = await context.storageState();
    await context.close();
});

async function accountsPage(browser: import('@playwright/test').Browser, size = { width: 1440, height: 900 }): Promise<Page> {
    const context = await browser.newContext({ storageState: state, viewport: size });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    return page;
}

async function openEdit(page: Page): Promise<import('@playwright/test').Locator> {
    await page.locator('.accounts-table tbody .row-menu__trigger').first().click();
    await page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true }).click();
    const drawer = page.getByRole('dialog', { name: 'تعديل الحساب', exact: true });
    await expect(drawer).toBeVisible();

    return drawer;
}

/** The open picker's options. Its list floats in the page's layer, not inside the drawer. */
const comboboxOptions = (page: Page) => page.locator('.combobox__list').getByRole('option');

async function openCreate(page: Page): Promise<import('@playwright/test').Locator> {
    await page.getByRole('button', { name: 'إضافة حساب', exact: true }).click();
    const drawer = page.getByRole('dialog', { name: 'إضافة حساب', exact: true });
    await expect(drawer).toBeVisible();

    return drawer;
}

const isAccountPatch = (route: Route) => route.request().method() === 'PATCH';

test('a lapsed 2FA window asks for the code in place and saves what was typed', async ({ browser }) => {
    const page = await accountsPage(browser);
    const bodies: string[] = [];
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, async (route) => {
        if (!isAccountPatch(route)) return route.continue();
        bodies.push(route.request().postData() ?? '');
        if (bodies.length === 1) {
            return route.fulfill({ status: 403, json: { code: '2fa_fresh_required', message: 'هذا إجراء حساس.' } });
        }
        // The retry is answered with the account as it stands, so the UI
        // fixture is never written by a check of how a refusal is handled.
        const current = await route.fetch({ method: 'GET' });

        return route.fulfill({ response: current });
    });
    let challenged = '';
    await page.route('**/api/platform/2fa/challenge', async (route) => {
        challenged = route.request().postData() ?? '';
        await route.fulfill({ status: 200, json: { ok: true } });
    });

    const drawer = await openEdit(page);
    const name = `اسم بعد التحقق ${Date.now() % 100000}`;
    await drawer.locator('#account_name').fill(name);
    await drawer.getByRole('button', { name: 'حفظ', exact: true }).click();

    const code = drawer.locator('#fresh-2fa-code');
    await expect(code).toBeVisible();
    // Nothing the operator typed is gone.
    await expect(drawer.locator('#account_name')).toHaveValue(name);

    await code.fill('123456');
    await drawer.getByRole('button', { name: 'تحقّق واحفظ', exact: true }).click();

    await expect(drawer).toBeHidden();
    expect(JSON.parse(challenged)).toEqual({ type: 'totp', code: '123456' });
    expect(bodies).toHaveLength(2);
    expect(JSON.parse(bodies[1])).toEqual(JSON.parse(bodies[0]));
    expect(JSON.parse(bodies[0])).toMatchObject({ account_name: name });
});

test('a refusal is scrolled into view on a short screen', async ({ browser }) => {
    const page = await accountsPage(browser, { width: 1093, height: 526 });
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, (route) => (isAccountPatch(route)
        ? route.fulfill({ status: 422, json: { code: 'account_identifier_conflict', message: 'أحد المعرّفات مسجّل على حساب آخر.' } })
        : route.continue()));

    const drawer = await openEdit(page);
    await drawer.locator('#acc_number').fill('ACC-TEST-1');
    const save = drawer.getByRole('button', { name: 'حفظ', exact: true });
    await save.scrollIntoViewIfNeeded();
    await save.click();

    const alert = drawer.locator('.alert-error').first();
    await expect(alert).toBeVisible();
    await expect(alert).toBeInViewport();
});

test('a refused create inside a picker says why', async ({ browser }) => {
    const page = await accountsPage(browser);
    await page.route('**/api/accounts/master-data/entities', (route) => (route.request().method() === 'POST'
        ? route.fulfill({ status: 422, json: { code: 'validation_error', message: 'يوجد جهة بهذا الاسم.' } })
        : route.continue()));

    const drawer = await openCreate(page);
    const classification = drawer.getByRole('combobox', { name: 'التصنيف', exact: true });
    await classification.click();
    await comboboxOptions(page).first().click();

    const entity = drawer.getByRole('combobox', { name: 'الجهة', exact: true });
    await entity.click();
    await entity.fill('جهة مكررة');
    await drawer.getByRole('button', { name: /إنشاء جهة/ }).click();

    await expect(drawer.getByText('يوجد جهة بهذا الاسم.')).toBeVisible();
});

test('a failed option load clears the previous list and offers a retry', async ({ browser }) => {
    const page = await accountsPage(browser);
    let failPlaces = false;
    await page.route('**/api/accounts/master-data/distribution-places/options**', (route) => (failPlaces
        ? route.fulfill({ status: 500, json: { code: 'internal_error', message: 'خطأ.' } })
        : route.continue()));

    const drawer = await openCreate(page);
    await drawer.getByRole('combobox', { name: 'التصنيف', exact: true }).click();
    await comboboxOptions(page).first().click();

    const entity = drawer.getByRole('combobox', { name: 'الجهة', exact: true });
    await entity.click();
    await comboboxOptions(page).first().click();
    const place = drawer.getByRole('combobox', { name: /الجهة الفرعية/ });
    await place.click();
    await expect(comboboxOptions(page).first()).toBeVisible();
    await place.press('Escape');

    // The second Entity's Places fail to load.
    failPlaces = true;
    await entity.click();
    await comboboxOptions(page).nth(1).click();
    await place.click();
    await expect(drawer.getByRole('alert').filter({ hasText: 'تعذّر تحميل الخيارات.' })).toBeVisible();
    await expect(comboboxOptions(page)).toHaveCount(0);
    // Enter must not commit an option the list is not showing.
    await place.press('Enter');
    await expect(place).toHaveValue('');

    failPlaces = false;
    await drawer.getByRole('button', { name: 'إعادة المحاولة', exact: true }).click();
    await expect(comboboxOptions(page).first()).toBeVisible();
});

test('the device type follows the account number', async ({ browser }) => {
    const page = await accountsPage(browser);
    const drawer = await openCreate(page);

    await drawer.locator('#account_number').fill('M4521');
    await expect(drawer.locator('#device_type')).toContainText('mini');
    await drawer.locator('#account_number').fill('٤٥٢١');
    await expect(drawer.locator('#device_type')).toContainText('standard');
});

test('a current value beyond the loaded options keeps its name on edit', async ({ browser }) => {
    const page = await accountsPage(browser);
    // The options read is capped: simulate the account's Entity being past it.
    await page.route('**/api/accounts/master-data/entities/options**', (route) => route.fulfill({ status: 200, json: { options: [] } }));

    const drawer = await openEdit(page);
    const entity = drawer.getByRole('combobox', { name: 'الجهة', exact: true });
    await expect(entity).not.toHaveValue('');
});

test('the status control is not offered on create to somebody who may not set it', async ({ browser }) => {
    const context = await browser.newContext({ storageState: state });
    const page = await context.newPage();
    await page.route('**/api/accounts/starlink-accounts/filters', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.capabilities.can_update_service_status = false;
        await route.fulfill({ response, json: body });
    });
    await page.goto('/tools/accounts');
    await settle(page);

    const drawer = await openCreate(page);
    await expect(drawer.locator('#service_status')).toBeDisabled();
});

test('Enter chooses nothing while the options are still loading', async ({ browser }) => {
    // The spinner is what is on screen; the options still in memory belong to
    // the previous Entity. Enter used to commit one of those.
    const page = await accountsPage(browser);
    let hold: Promise<void> | null = null;
    let release = () => {};
    await page.route('**/api/accounts/master-data/distribution-places/options**', async (route) => {
        if (hold) await hold;
        await route.continue();
    });

    const drawer = await openCreate(page);
    await drawer.getByRole('combobox', { name: 'التصنيف', exact: true }).click();
    await comboboxOptions(page).first().click();
    const entity = drawer.getByRole('combobox', { name: 'الجهة', exact: true });
    await entity.click();
    await comboboxOptions(page).first().click();
    const place = drawer.getByRole('combobox', { name: /الجهة الفرعية/ });
    await place.click();
    await expect(comboboxOptions(page).first()).toBeVisible();
    await place.press('Escape');

    hold = new Promise<void>((resolve) => { release = resolve; });
    await entity.click();
    await comboboxOptions(page).nth(1).click();
    await place.click();
    // The floating list is portaled to the page, not inside the drawer.
    await expect(page.locator('.combobox__list .combobox__msg', { hasText: 'جاري التحميل' })).toBeVisible();
    await place.press('Enter');
    await expect(place).toHaveValue('');

    release();
    await expect(comboboxOptions(page).first()).toBeVisible();
});
