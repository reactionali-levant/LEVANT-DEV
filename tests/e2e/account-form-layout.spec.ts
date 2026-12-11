import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The account drawer on the screens staff actually use.
 *
 * Measured against the old drawer first (2026-11-15): at 1280×800 and
 * 1366×768 «حفظ» sat ~950px down a 1,190px scrolling box — below the fold —
 * ACC and the payment day each sat alone on a row, and Tab walked out of the
 * dialog into the table behind it. Signed in as the fixture's plans manager,
 * the one person offered the plan change, so its section is on screen too.
 * Saves are intercepted: nothing here writes the fixture.
 */
test.describe.configure({ mode: 'serial' });

const ACCOUNT = 'ST-7001';
const LAPTOPS = [{ width: 1280, height: 800 }, { width: 1366, height: 768 }];
const SMALL = [{ width: 820, height: 1180 }, { width: 390, height: 844 }];

let state: Awaited<ReturnType<BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page, 'plans');
    state = await context.storageState();
    await context.close();
});

async function openEdit(browser: Browser, viewport = LAPTOPS[0]): Promise<{ page: Page; drawer: Locator }> {
    const context = await browser.newContext({ storageState: state, viewport });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-table tbody tr', { hasText: ACCOUNT }).locator('.row-menu__trigger').click();
    await page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true }).click();
    const drawer = page.getByRole('dialog', { name: 'تعديل الحساب', exact: true });
    await expect(drawer).toBeVisible();

    return { page, drawer };
}

/** Wholly inside the window, not merely in the DOM. */
async function expectOnScreen(page: Page, target: Locator, what: string): Promise<void> {
    const box = await target.boundingBox();
    const size = page.viewportSize();
    expect(box, `${what} has no box`).not.toBeNull();
    expect(box!.y, `${what} starts above the window`).toBeGreaterThanOrEqual(0);
    expect(box!.y + box!.height, `${what} ends below the window`).toBeLessThanOrEqual(size!.height);
}

const save = (drawer: Locator) => drawer.getByRole('button', { name: 'حفظ', exact: true });
const cancel = (drawer: Locator) => drawer.locator('.modal__foot').getByRole('button', { name: 'إلغاء', exact: true });
const body = (drawer: Locator) => drawer.locator('.modal__body');

for (const viewport of [...LAPTOPS, ...SMALL]) {
    test(`save and cancel stay on screen at ${viewport.width}×${viewport.height}, wherever the form is scrolled`, async ({ browser }) => {
        const { page, drawer } = await openEdit(browser, viewport);
        await expectOnScreen(page, save(drawer), 'Save');
        await expectOnScreen(page, cancel(drawer), 'Cancel');

        await body(drawer).evaluate((el) => { el.scrollTop = el.scrollHeight; });
        await expectOnScreen(page, save(drawer), 'Save after scrolling');
        await expectOnScreen(page, drawer.locator('.modal__head h3'), 'the title after scrolling');
        // Nothing sideways: the page and the sheet both fit the window.
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewport.width);
        expect(await body(drawer).evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(0);
    });
}

for (const viewport of LAPTOPS) {
    test(`related fields share a row at ${viewport.width}×${viewport.height}; none is left alone`, async ({ browser }) => {
        const { drawer } = await openEdit(browser, viewport);
        const rowOf = (ids: string[]) => Promise.all(ids.map(async (id) => Math.round((await drawer.locator(`#${id}`).boundingBox())!.y)));

        // The two that used to sit alone on a row, with their neighbours.
        expect(new Set(await rowOf(['serial_number', 'kit_number', 'ut_number', 'acc_number'])).size).toBe(1);
        expect(new Set(await rowOf(['ownership_type', 'payment_date', 'payment_due_date'])).size).toBe(1);
    });
}

test('a refusal is shown, focused and named from the bottom of the form, with Save still in view', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, (route) => (route.request().method() === 'PATCH'
        ? route.fulfill({ status: 422, json: { code: 'validation_error', message: 'البيانات غير صالحة.', errors: { acc_number: ['معرّف ACC غير صالح.'] } } })
        : route.continue()));

    await drawer.locator('#acc_number').fill('ACC-??');
    await body(drawer).evaluate((el) => { el.scrollTop = el.scrollHeight; });
    await save(drawer).click();

    const summary = drawer.locator('.form-error-summary');
    await expect(summary).toContainText('معرّف ACC غير صالح.');
    await expectOnScreen(page, summary, 'the error summary');
    await expect(drawer.locator('.account-form__alerts')).toBeFocused();
    await expectOnScreen(page, save(drawer), 'Save beside the refusal');
    await expect(drawer.locator('.modal__foot [role="status"]')).toContainText('تعذّر الحفظ.');

    // The message belongs to its control, for a screen reader too.
    const acc = drawer.locator('#acc_number');
    await expect(acc).toHaveAttribute('aria-invalid', 'true');
    const described = await acc.getAttribute('aria-describedby');
    await expect(drawer.locator(`[id="${described}"]`)).toHaveText('معرّف ACC غير صالح.');
    // What was typed survives the refusal.
    await expect(acc).toHaveValue('ACC-??');

    // «عرض الأسباب» brings the reasons back after the operator scrolled away.
    await body(drawer).evaluate((el) => { el.scrollTop = el.scrollHeight; });
    await drawer.getByRole('button', { name: 'عرض الأسباب', exact: true }).click();
    await expectOnScreen(page, summary, 'the summary after «عرض الأسباب»');
});

test('Enter in a field saves through the footer button, and only what changed is sent', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    const bodies: string[] = [];
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, async (route) => {
        if (route.request().method() !== 'PATCH') return route.continue();
        bodies.push(route.request().postData() ?? '');
        // Answered with the account as it stands: the fixture is not written.
        return route.fulfill({ response: await route.fetch({ method: 'GET' }) });
    });

    await drawer.locator('#kit_number').fill('KIT-LAYOUT');
    await drawer.locator('#kit_number').press('Enter');

    await expect(drawer).toBeHidden();
    expect(bodies).toHaveLength(1);
    expect(JSON.parse(bodies[0])).toEqual({ kit_number: 'KIT-LAYOUT' });
});

test('focus starts in the form and Tab never leaves the dialog', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    await expect(drawer.locator('#account_name')).toBeFocused();

    await save(drawer).focus();
    await page.keyboard.press('Tab');
    expect(await drawer.evaluate((el) => el.contains(document.activeElement))).toBe(true);
    await expect(drawer.locator('.modal__close')).toBeFocused();

    await page.keyboard.press('Shift+Tab');
    await expect(save(drawer)).toBeFocused();
});

test('Escape closes a form with nothing to lose, and only that', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    await page.keyboard.press('Escape');
    await expect(drawer).toBeHidden();
});

test('Escape on unsaved edits keeps them and says how to leave', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    await drawer.locator('#ownership_type').fill('ملكية لم تُحفظ');
    await page.keyboard.press('Escape');

    await expect(drawer).toBeVisible();
    await expect(drawer.locator('#ownership_type')).toHaveValue('ملكية لم تُحفظ');
    await expect(drawer.locator('.modal__foot [role="status"]')).toContainText('لديك تعديلات غير محفوظة');

    // «إلغاء» is still the deliberate way out.
    await cancel(drawer).click();
    await expect(drawer).toBeHidden();
});

test('Escape in an open list closes the list, not the drawer', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    await drawer.locator('#service_status').click();
    await expect(page.locator('.sel__list')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.sel__list')).toBeHidden();
    await expect(drawer).toBeVisible();

    // The hierarchy search boxes are lists too.
    const classification = drawer.locator('.combobox input').first();
    await classification.focus();
    await page.keyboard.press('ArrowDown');
    // The list floats in the page's layer (portaled), so it is found on the page.
    await expect(page.locator('.combobox__list').first()).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.combobox__list')).toHaveCount(0);
    await expect(drawer).toBeVisible();
});

test('the plan change keeps its own reviewed action, outside the form and its Save', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    const section = drawer.locator('.plan-change');
    await expect(section).toHaveCount(1);
    // Not inside the <form>: «حفظ» and Enter can never send it.
    expect(await section.evaluate((el) => el.closest('form') === null)).toBe(true);
    await section.scrollIntoViewIfNeeded();
    await expectOnScreen(page, section.getByRole('heading'), 'the plan change heading');

    let planWrites = 0;
    await page.route(/\/commercial-plan$/, (route) => {
        if (route.request().method() === 'PUT') planWrites++;
        return route.continue();
    });
    await section.locator('#plan_change_target').click();
    await page.getByRole('option', { name: /الباقة المفتوحة/ }).click();
    await section.getByRole('button', { name: 'مراجعة التغيير', exact: true }).click();
    const warning = section.locator('.plan-change__warning');
    await expect(warning).toBeVisible();
    await expect(warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true })).toBeVisible();

    // Its own cancel; nothing was sent, and the drawer is still open.
    await warning.getByRole('button', { name: 'إلغاء', exact: true }).click();
    await expect(warning).toBeHidden();
    expect(planWrites).toBe(0);
    await expect(drawer).toBeVisible();
});

/*
 * The drawer's close guard once knew only its own save. The plan change is a
 * separate action with its own requests, and while its confirmation was out
 * Escape (on a clean form), × and «إلغاء» all closed the drawer: the plan
 * changed and nobody was left to be told. Each state below is held at its
 * worst moment; the PUT is answered here, so the fixture's plan never moves.
 */
async function reviewPlan(page: Page, drawer: Locator): Promise<Locator> {
    const section = drawer.locator('.plan-change');
    await section.scrollIntoViewIfNeeded();
    await section.locator('#plan_change_target').click();
    await page.getByRole('option', { name: /الباقة المفتوحة/ }).click();
    await section.getByRole('button', { name: 'مراجعة التغيير', exact: true }).click();
    const warning = section.locator('.plan-change__warning');
    await expect(warning).toBeVisible();

    return warning;
}

const closeButton = (drawer: Locator) => drawer.locator('.modal__close');
const footStatus = (drawer: Locator) => drawer.locator('.modal__foot [role="status"]');

test('a reviewed plan change is not dropped by Escape; «إلغاء» still leaves without it', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    let planWrites = 0;
    await page.route(/\/commercial-plan$/, (route) => {
        if (route.request().method() === 'PUT') planWrites++;
        return route.continue();
    });
    await reviewPlan(page, drawer);

    await page.keyboard.press('Escape');
    await expect(drawer).toBeVisible();
    await expect(footStatus(drawer)).toContainText('تغيير الباقة لم يُؤكَّد بعد');

    await cancel(drawer).click();
    await expect(drawer).toBeHidden();
    expect(planWrites).toBe(0);
});

test('nothing closes the drawer while a plan change is on its way, and its answer is shown', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    let release!: () => void;
    const held = new Promise<void>((resolve) => { release = resolve; });
    let planWrites = 0;
    await page.route(/\/commercial-plan$/, async (route) => {
        if (route.request().method() !== 'PUT') return route.continue();
        planWrites++;
        await held;
        return route.fulfill({ status: 200, json: {} });
    });
    const warning = await reviewPlan(page, drawer);

    const sent = page.waitForRequest((request) => request.method() === 'PUT' && /\/commercial-plan$/.test(request.url()));
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();
    await sent;

    // The confirm button is disabled under the focus, so Escape is pressed with
    // focus on the page itself — the drawer still hears it, and keeps open.
    await page.keyboard.press('Escape');
    await expect(drawer).toBeVisible();
    await expect(closeButton(drawer)).toBeDisabled();
    await expect(cancel(drawer)).toBeDisabled();
    await expect(footStatus(drawer)).toContainText('جارٍ إرسال تغيير الباقة');

    release();
    await expect(drawer.locator('.plan-change [role="status"]')).toHaveText('تغيّرت الباقة.');
    expect(planWrites).toBe(1);
    await expect(cancel(drawer)).toBeEnabled();
    // Answered, and nothing left to lose: Escape closes again.
    await page.keyboard.press('Escape');
    await expect(drawer).toBeHidden();
});

test('a plan change waiting for the second factor is kept from Escape; × leaves, nothing written', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    let planWrites = 0;
    await page.route(/\/commercial-plan$/, (route) => {
        if (route.request().method() !== 'PUT') return route.continue();
        planWrites++;
        return route.fulfill({ status: 403, json: { code: '2fa_fresh_required', message: 'أعد التحقق.' } });
    });
    const warning = await reviewPlan(page, drawer);
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();
    const code = drawer.locator('.plan-change #fresh-2fa-code');
    await expect(code).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(drawer).toBeVisible();
    await expect(footStatus(drawer)).toContainText('تغيير الباقة لم يُؤكَّد بعد');
    await expect(closeButton(drawer)).toBeEnabled();

    await closeButton(drawer).click();
    await expect(drawer).toBeHidden();
    // The one PUT was refused for the second factor; nothing followed it.
    expect(planWrites).toBe(1);
});

test('nothing closes the drawer while its own save is on its way', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    let release!: () => void;
    const held = new Promise<void>((resolve) => { release = resolve; });
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, async (route) => {
        if (route.request().method() !== 'PATCH') return route.continue();
        const response = await route.fetch({ method: 'GET' });
        await held;
        // Answered with the account as it stands: the fixture is not written.
        return route.fulfill({ response });
    });

    await drawer.locator('#kit_number').fill('KIT-HELD');
    await save(drawer).click();
    // Renamed «جارٍ الحفظ…» while it waits, so it is found by its role in the form.
    await expect(drawer.locator('.modal__foot button[type="submit"]')).toBeDisabled();
    await page.keyboard.press('Escape');
    // Two frames: whatever Escape changed has rendered before the absence below is read.
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    await expect(drawer).toBeVisible();
    await expect(closeButton(drawer)).toBeDisabled();
    await expect(cancel(drawer)).toBeDisabled();
    // Ignored, not answered: a save on its way is not «unsaved edits».
    expect(await footStatus(drawer).count()).toBe(0);

    release();
    await expect(drawer).toBeHidden();
});

/*
 * The drawer has two writes — its own save (PATCH) and the plan change
 * (PUT) — and they ran side by side: with the plan PUT held, a save went out,
 * succeeded, and closed the drawer before the plan's answer arrived; with the
 * save held, a plan confirmation (or its second-factor retry) went out beside
 * it. They are taken one at a time now, by the handlers themselves, not just
 * by disabled buttons — so each test also drives the handler past the button:
 * a form submit no button stands in front of, and the retry the second factor
 * fires on its own.
 */
const accountWrites = (page: Page) => {
    const sent: string[] = [];
    page.on('request', (request) => {
        if (/\/api\/accounts\/starlink-accounts\/\d+(\/commercial-plan)?$/.test(request.url()) && ['PATCH', 'PUT'].includes(request.method())) {
            sent.push(request.method());
        }
    });
    return sent;
};
const submitForm = (drawer: Locator) => drawer.locator('form').evaluate((form) => (form as HTMLFormElement).requestSubmit());

test('a save waits for a plan change on its way, and says so', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    const sent = accountWrites(page);
    let release!: () => void;
    const held = new Promise<void>((resolve) => { release = resolve; });
    await page.route(/\/commercial-plan$/, async (route) => {
        if (route.request().method() !== 'PUT') return route.continue();
        await held;
        return route.fulfill({ status: 200, json: {} });
    });
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, async (route) => (route.request().method() === 'PATCH'
        ? route.fulfill({ response: await route.fetch({ method: 'GET' }) })
        : route.continue()));

    const warning = await reviewPlan(page, drawer);
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();
    await expect(footStatus(drawer)).toContainText('جارٍ إرسال تغيير الباقة');

    await drawer.locator('#kit_number').fill('KIT-AFTER-PLAN');
    await expect(drawer.locator('.modal__foot button[type="submit"]')).toBeDisabled();
    // Past the button: the form's own submit.
    await submitForm(drawer);
    await expect(drawer.locator('.account-form__alerts')).toContainText('انتظر نتيجة تغيير الباقة');
    expect(sent).toEqual(['PUT']);
    await expect(drawer).toBeVisible();

    release();
    await expect(drawer.locator('.plan-change [role="status"]')).toHaveText('تغيّرت الباقة.');
    // The plan's answer is in; now the save goes, and only now the drawer closes.
    await save(drawer).click();
    await expect(drawer).toBeHidden();
    expect(sent).toEqual(['PUT', 'PATCH']);
});

test('a plan confirmation, and its second-factor retry, wait for a save on its way', async ({ browser }) => {
    const { page, drawer } = await openEdit(browser);
    const sent = accountWrites(page);
    await page.route(/\/commercial-plan$/, (route) => (route.request().method() === 'PUT'
        ? route.fulfill({ status: 403, json: { code: '2fa_fresh_required', message: 'أعد التحقق.' } })
        : route.continue()));
    await page.route('**/api/platform/2fa/challenge', (route) => route.fulfill({ json: { ok: true } }));
    let release!: () => void;
    const held = new Promise<void>((resolve) => { release = resolve; });
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, async (route) => {
        if (route.request().method() !== 'PATCH') return route.continue();
        const response = await route.fetch({ method: 'GET' });
        await held;
        return route.fulfill({ response });
    });

    // The plan asks for the second factor; nothing is written yet.
    const warning = await reviewPlan(page, drawer);
    await warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true }).click();
    await expect(drawer.locator('.plan-change #fresh-2fa-code')).toBeVisible();

    // A save goes out and is held.
    await drawer.locator('#kit_number').fill('KIT-BEFORE-PLAN');
    await save(drawer).click();
    await expect(warning.getByRole('button', { name: 'تأكيد تغيير الباقة', exact: true })).toBeDisabled();

    // The second factor is answered: its retry of the plan PUT must wait.
    await drawer.locator('.plan-change #fresh-2fa-code').fill('123456');
    await drawer.locator('.plan-change #fresh-2fa-code').press('Enter');
    await expect(drawer.locator('.plan-change .alert-error')).toContainText('انتظر حتى ينتهي الحفظ');
    expect(sent).toEqual(['PUT', 'PATCH']);

    release();
    await expect(drawer).toBeHidden();
    // The refused PUT and the save; no plan write beside the save.
    expect(sent).toEqual(['PUT', 'PATCH']);
});
