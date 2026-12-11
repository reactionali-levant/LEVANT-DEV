import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * A selection kept across searches, filters, sorting and pages.
 *
 * The owner gathers accounts one search at a time — fifteen account numbers,
 * fifteen searches — then applies one bulk edit to exactly those. The
 * selection used to be cleared by every new search, sort or page. Each test
 * here drives the real page and server; the list is read ten to a page (the
 * server's smallest page) so the fixture's twelve accounts span two pages.
 * What is applied for real is undone in the same test. Refusals are
 * intercepted. Counts are matched in either digit form.
 */
test.describe.configure({ mode: 'serial' });

const LAPTOP = { width: 1280, height: 800 };

let state: Awaited<ReturnType<BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page);
    state = await context.storageState();
    await context.close();
});

async function accountsPage(browser: Browser, options: { maxRows?: number } = {}): Promise<Page> {
    const context = await browser.newContext({ storageState: state, viewport: LAPTOP });
    const page = await context.newPage();
    // Ten to a page: two real pages out of the fixture's twelve accounts.
    // The test's own look-ups ask for a hundred and are left alone.
    await page.route(/\/api\/accounts\/starlink-accounts\?/, (route) => {
        const url = new URL(route.request().url());
        if (url.searchParams.get('per_page') !== '100') url.searchParams.set('per_page', '10');
        return route.continue({ url: url.toString() });
    });
    if (options.maxRows !== undefined) {
        await page.route('**/api/accounts/starlink-accounts/filters', async (route) => {
            const response = await route.fetch();
            return route.fulfill({ response, json: { ...(await response.json()), bulk_max_rows: options.maxRows } });
        });
    }
    await page.goto('/tools/accounts');
    await settle(page);

    return page;
}

async function search(page: Page, text: string): Promise<void> {
    await page.locator('#accounts-search').fill(text);
    await page.getByRole('button', { name: 'تطبيق', exact: true }).click();
    await settle(page);
}

const box = (page: Page, number: string) => page.getByRole('checkbox', { name: `تحديد الحساب ${number}`, exact: true });
const bar = (page: Page) => page.locator('.accounts-bulkbar');
/** A count as the page may print it: Western digits or Arabic-Indic. */
const digits = (n: number) => `(?:${String(n)}|${String(n).replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[Number(d)])})`;

async function choose(page: Page, number: string): Promise<void> {
    await search(page, number);
    await box(page, number).click();
    await expect(box(page, number)).toBeChecked();
}

/** The ids the page's own list endpoint gives these numbers. */
async function idsOf(page: Page, numbers: string[]): Promise<number[]> {
    return page.evaluate(async (wanted) => {
        const body = await (await fetch('/api/accounts/starlink-accounts?per_page=100', { headers: { Accept: 'application/json' } })).json() as { items: { id: number; account_number: string }[] };
        return wanted.map((number) => body.items.find((row) => row.account_number === number)?.id ?? -1);
    }, numbers);
}

/** To a page of the list, and only on once its rows are the ones shown. */
async function toPage(page: Page, which: 'التالي' | 'السابق', number: number): Promise<void> {
    await page.getByRole('button', { name: which, exact: true }).click();
    await expect(page.locator('.accounts-pagination .muted')).toHaveText(new RegExp(`${digits(number)} / ${digits(2)}$`));
    await settle(page);
}

async function openTray(page: Page): Promise<Locator> {
    await bar(page).getByRole('button', { name: /^عرض المحدد/ }).click();
    const list = bar(page).getByRole('list', { name: 'الحسابات المحددة' });
    await expect(list).toBeVisible();

    return list;
}

test('accounts found one search at a time stay chosen, through no match, sorting and the next page', async ({ browser }) => {
    const page = await accountsPage(browser);
    await choose(page, 'ST-7003');
    await choose(page, 'ST-7008');
    await choose(page, 'ST-7011');
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(3)} حساباً — ${digits(1)} منها في هذه الصفحة$`));

    // A search that finds nothing still shows the selection.
    await search(page, 'لا يوجد حساب بهذا الاسم');
    await expect(page.locator('.accounts-table')).toHaveCount(0);
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(3)} حساباً`));

    // The whole list, sorted the other way, then its second page.
    await search(page, '');
    await page.locator('.accounts-sort', { hasText: 'رقم الحساب' }).click();
    await settle(page);
    await page.locator('.accounts-sort', { hasText: 'رقم الحساب' }).click();
    await settle(page);
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(3)} حساباً`));
    await toPage(page, 'التالي', 2);
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(3)} حساباً`));

    // Inspect and remove one by hand.
    const list = await openTray(page);
    await expect(list.locator('li')).toHaveCount(3);
    await expect(list).toContainText('ST-7003');
    await expect(list).toContainText('ST-7008');
    await expect(list).toContainText('ST-7011');
    await list.getByRole('button', { name: 'إزالة ST-7008 من التحديد', exact: true }).click();
    await expect(list.locator('li')).toHaveCount(2);
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(2)} حساباً`));

    // Exactly those go to the preview; a cancel keeps them.
    const wanted = await idsOf(page, ['ST-7003', 'ST-7011']);
    const sent = page.waitForRequest('**/bulk/preview');
    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await dialog.locator('#bulk-ownership').fill('ملكية مؤقتة');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    expect(((await sent).postDataJSON() as { ids: number[] }).ids).toEqual(wanted);
    await expect(dialog.locator('.account-bulk__headline')).toHaveText(new RegExp(`^سيتم تغيير نوع الملكية لـ ${digits(2)} حساباً$`));
    await dialog.getByRole('button', { name: 'إلغاء', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(2)} حساباً`));

    // And «إلغاء تحديد الكل» is the deliberate way to clear it.
    await bar(page).getByRole('button', { name: /^إلغاء تحديد الكل/ }).click();
    await expect(bar(page)).toHaveCount(0);
});

test('the page box takes and releases the visible page only', async ({ browser }) => {
    const page = await accountsPage(browser);
    await toPage(page, 'التالي', 2);
    const elsewhere = (await page.locator('.accounts-table tbody .accounts-table__number bdi').first().innerText()).trim();
    await box(page, elsewhere).click();
    await toPage(page, 'السابق', 1);

    const pageBox = page.getByRole('checkbox', { name: 'تحديد كل الحسابات في هذه الصفحة', exact: true });
    await pageBox.click();
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(11)} حساباً — ${digits(10)} منها في هذه الصفحة$`));
    await pageBox.click();
    // The row chosen on the other page is still chosen.
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(1)} حساباً — ${digits(0)} منها في هذه الصفحة$`));
    await expect(await openTray(page)).toContainText(elsewhere);
});

test('the limit is kept and said, and nothing is added in part', async ({ browser }) => {
    const page = await accountsPage(browser, { maxRows: 3 });
    for (const number of ['ST-7001', 'ST-7002', 'ST-7003']) await box(page, number).click();
    await expect(bar(page)).toContainText(new RegExp(`بلغ التحديد حدّه \\(${digits(3)} حساب\\)`));
    await expect(box(page, 'ST-7004')).toBeDisabled();

    // The page box would pass the limit: refused whole, and said.
    await page.getByRole('checkbox', { name: 'تحديد كل الحسابات في هذه الصفحة', exact: true }).click();
    await expect(bar(page).locator('.accounts-bulkbar__notice')).toContainText(new RegExp(`لا يتّسع التحديد لأكثر من ${digits(3)} حساب`));
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(3)} حساباً`));

    // Taking one out makes room again.
    await (await openTray(page)).getByRole('button', { name: 'إزالة ST-7002 من التحديد', exact: true }).click();
    await expect(box(page, 'ST-7004')).toBeEnabled();
});

test('a refused edit keeps the chosen accounts; an applied one edits exactly them and clears', async ({ browser }) => {
    const page = await accountsPage(browser);
    await choose(page, 'ST-7006');
    await choose(page, 'ST-7009');
    const [first, second] = await idsOf(page, ['ST-7006', 'ST-7009']);

    await page.route('**/bulk/apply', (route) => route.fulfill({
        status: 422, json: { code: 'bulk_rows_refused', rows: [{ account_id: second, account_number: 'ST-7009', code: 'relocation_blocked_reserved' }] },
    }));
    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    let dialog = page.locator('.account-bulk');
    await dialog.locator('#bulk-ownership').fill('ملكية جماعية');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    await dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true }).click();
    await expect(dialog.locator('.account-bulk__blocked')).toContainText('ST-7009');
    await dialog.getByRole('button', { name: 'إلغاء', exact: true }).click();
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(2)} حساباً`));
    await page.unroute('**/bulk/apply');

    // For real: exactly those two, and the selection is done.
    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    dialog = page.locator('.account-bulk');
    await dialog.locator('#bulk-ownership').fill('ملكية جماعية');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    await dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(bar(page)).toHaveCount(0);
    const owned = await page.evaluate(async () => {
        const body = await (await fetch('/api/accounts/starlink-accounts?per_page=100', { headers: { Accept: 'application/json' } })).json() as { items: { id: number; ownership_type: string | null }[] };
        return body.items.filter((row) => row.ownership_type === 'ملكية جماعية').map((row) => row.id).sort((a, b) => a - b);
    });
    expect(owned).toEqual([first, second].sort((a, b) => a - b));

    // Undo, the same way.
    await choose(page, 'ST-7006');
    await choose(page, 'ST-7009');
    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    dialog = page.locator('.account-bulk');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    await dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true }).click();
    await expect(dialog).toHaveCount(0);
});

test('an account gone since it was chosen is named and removed by hand, never dropped', async ({ browser }) => {
    const page = await accountsPage(browser);
    await choose(page, 'ST-7004');
    await choose(page, 'ST-7005');
    const [kept, gone] = await idsOf(page, ['ST-7004', 'ST-7005']);

    // The server's answers for a row deleted meanwhile: the preview refuses
    // the whole selection without naming it, and the selection read names it.
    await page.route('**/bulk/preview', (route) => route.fulfill({ status: 404, json: { code: 'account_not_found' } }));
    await page.route('**/bulk/selection', (route) => route.fulfill({
        json: { accounts: [{ id: kept, account_number: 'ST-7004', account_name: null }], unavailable: [gone] },
    }));
    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await dialog.locator('#bulk-ownership').fill('ملكية');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();

    const named = dialog.locator('.account-bulk__unavailable');
    await expect(named).toContainText('ST-7005');
    await expect(dialog.getByRole('button', { name: 'معاينة التعديل', exact: true })).toBeDisabled();
    // Still chosen, and marked, until the employee takes it out.
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(2)} حساباً`));

    await page.unroute('**/bulk/preview');
    await named.getByRole('button', { name: /^إزالة غير المتاح/ }).click();
    await expect(named).toHaveCount(0);
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(1)} حساباً`));
    const sent = page.waitForRequest('**/bulk/preview');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    expect(((await sent).postDataJSON() as { ids: number[] }).ids).toEqual([kept]);
    await expect(dialog.locator('.account-bulk__headline')).toHaveText(new RegExp(`^سيتم تغيير نوع الملكية لـ ${digits(1)} حساباً$`));
    await dialog.getByRole('button', { name: 'إلغاء', exact: true }).click();
});

test('a permission withdrawn meanwhile is said, and the selection is kept', async ({ browser }) => {
    const page = await accountsPage(browser);
    await choose(page, 'ST-7007');
    await page.route('**/bulk/preview', (route) => route.fulfill({ status: 403, json: { code: 'permission_denied' } }));
    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await dialog.locator('#bulk-ownership').fill('ملكية');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    await expect(dialog.locator('.alert-error')).toBeVisible();
    await dialog.getByRole('button', { name: 'إلغاء', exact: true }).click();
    await expect(bar(page).locator('strong')).toHaveText(new RegExp(`^تم تحديد ${digits(1)} حساباً`));
});

/*
 * Two availability checks finishing out of order. The first asks about two
 * accounts and is held; a third account is chosen and the second check — about
 * all three — answers at once that the third is gone. When the first answer
 * finally arrives it speaks only for the two it asked about, as of when it
 * was sent: the newer mark on the third stays.
 */
test('a late availability answer never clears a newer mark it did not ask about', async ({ browser }) => {
    const page = await accountsPage(browser);
    await choose(page, 'ST-7002');
    await choose(page, 'ST-7003');
    const [a, b, c] = await idsOf(page, ['ST-7002', 'ST-7003', 'ST-7010']);
    const named = { [a]: 'ST-7002', [b]: 'ST-7003', [c]: 'ST-7010' } as Record<number, string>;
    let releaseFirst!: () => void;
    const firstHeld = new Promise<void>((resolve) => { releaseFirst = resolve; });
    let calls = 0;
    await page.route('**/bulk/selection', async (route) => {
        calls++;
        const asked = (route.request().postDataJSON() as { ids: number[] }).ids;
        const gone = calls === 1 ? [] : [c];
        if (calls === 1) await firstHeld;
        return route.fulfill({ json: {
            accounts: asked.filter((id) => !gone.includes(id)).map((id) => ({ id, account_number: named[id], account_name: null })),
            unavailable: gone,
        } });
    });

    await openTray(page); // the first check, held
    await bar(page).getByRole('button', { name: 'إخفاء القائمة', exact: true }).click();
    await choose(page, 'ST-7010');
    await openTray(page); // the second check, answered
    await expect(bar(page).locator('.accounts-bulkbar__gone')).toContainText(new RegExp(`^${digits(1)} من الحسابات المحددة`));

    releaseFirst();
    await expect.poll(() => calls).toBe(2);
    await page.evaluate(() => new Promise((done) => setTimeout(done, 300)));
    await expect(bar(page).locator('.accounts-bulkbar__gone')).toContainText(new RegExp(`^${digits(1)} من الحسابات المحددة`));
    await expect(bar(page).locator('li.is-unavailable')).toHaveCount(1);
    await expect(bar(page).locator('li.is-unavailable')).toContainText('ST-7010');
});

/*
 * An availability answer that lands after a preview. The employee previews
 * two accounts; the answer then says one is gone; they remove it in the
 * dialog. The preview read two rows, Confirm would now send one: the old
 * preview must not survive the change, so a new one is read for the new set.
 */
test('a preview belongs to the ids it read: removing a gone account takes it away', async ({ browser }) => {
    const page = await accountsPage(browser);
    await choose(page, 'ST-7004');
    await choose(page, 'ST-7005');
    const [kept, gone] = await idsOf(page, ['ST-7004', 'ST-7005']);
    let release!: () => void;
    const held = new Promise<void>((resolve) => { release = resolve; });
    await page.route('**/bulk/selection', async (route) => {
        await held;
        return route.fulfill({ json: { accounts: [{ id: kept, account_number: 'ST-7004', account_name: null }], unavailable: [gone] } });
    });
    await openTray(page);
    await bar(page).getByRole('button', { name: 'إخفاء القائمة', exact: true }).click();

    await bar(page).getByRole('button', { name: 'تغيير نوع الملكية', exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await dialog.locator('#bulk-ownership').fill('ملكية');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    await expect(dialog.locator('.account-bulk__headline')).toHaveText(new RegExp(`^سيتم تغيير نوع الملكية لـ ${digits(2)} حساباً$`));

    release();
    const named = dialog.locator('.account-bulk__unavailable');
    await expect(named).toContainText('ST-7005');
    await expect(dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true })).toBeDisabled();
    await named.getByRole('button', { name: /^إزالة غير المتاح/ }).click();

    // The two-row preview is gone with the set it read; nothing to confirm.
    await expect(dialog.locator('.account-bulk__headline')).toHaveCount(0);
    await expect(dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true })).toHaveCount(0);
    const sent = page.waitForRequest('**/bulk/preview');
    await dialog.getByRole('button', { name: 'معاينة التعديل', exact: true }).click();
    expect(((await sent).postDataJSON() as { ids: number[] }).ids).toEqual([kept]);
    await expect(dialog.locator('.account-bulk__headline')).toHaveText(new RegExp(`^سيتم تغيير نوع الملكية لـ ${digits(1)} حساباً$`));
    await dialog.getByRole('button', { name: 'إلغاء', exact: true }).click();
});
