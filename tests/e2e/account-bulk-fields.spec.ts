import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The three bulk edits added on the owner's request (2026-11-15) — account
 * type, financial status, notes — through the real dialog and server, at a
 * 13-inch laptop's size. Each change that is applied is undone by the next
 * one (a value, then its clear), so the fixture ends as it began. Refusals
 * are intercepted. Counts are matched in either digit form: the page formats
 * them with `toLocaleString('ar')`, which Chromium renders in Western digits.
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

async function accountsPage(browser: Browser): Promise<Page> {
    const context = await browser.newContext({ storageState: state, viewport: LAPTOP });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    return page;
}

/** Select the last two rows of the page (the fixture's least-used accounts). */
async function selectTwo(page: Page): Promise<void> {
    const boxes = page.locator('.accounts-table tbody .accounts-select-target input');
    const count = await boxes.count();
    await boxes.nth(count - 2).click();
    await boxes.nth(count - 1).click();
    await expect(page.locator('.accounts-table tbody tr[aria-selected="true"]')).toHaveCount(2);
}

async function openBulk(page: Page, label: string): Promise<Locator> {
    await page.getByRole('button', { name: label, exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await expect(dialog).toBeVisible();

    return dialog;
}

const preview = (dialog: Locator) => dialog.getByRole('button', { name: 'معاينة التعديل', exact: true });
const confirm = (dialog: Locator) => dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true });

test('notes: append a line, see what it does, then clear it — each applied for real', async ({ browser }) => {
    const page = await accountsPage(browser);
    await selectTwo(page);

    let dialog = await openBulk(page, 'تعديل الملاحظات');
    await expect(dialog.getByRole('radio', { name: 'إضافة سطر في آخر الملاحظات' })).toBeChecked();
    // No text yet: nothing to preview, and a blank one is not read as a clear.
    await expect(preview(dialog)).toBeDisabled();
    await dialog.locator('#bulk-notes-text').fill('   ');
    await expect(preview(dialog)).toBeDisabled();
    await dialog.locator('#bulk-notes-text').fill('سطر من التعديل الجماعي');
    await preview(dialog).click();

    await expect(dialog.locator('.account-bulk__headline')).toHaveText(/^سيتم تعديل ملاحظات [2٢] حساباً$/);
    await expect(dialog.locator('.account-bulk__note')).toHaveText('سطر من التعديل الجماعي');
    await expect(dialog.locator('.account-bulk__before')).toContainText(/بلا ملاحظات — [2٢]/);
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();

    // An applied bulk edit clears the selection by design; select again.
    await selectTwo(page);
    dialog = await openBulk(page, 'تعديل الملاحظات');
    await dialog.getByRole('radio', { name: 'مسح الملاحظات' }).check();
    await expect(dialog.locator('#bulk-notes-text')).toHaveCount(0);
    await preview(dialog).click();
    await expect(dialog.locator('.account-bulk__before')).toContainText(/فيها ملاحظات — [2٢]/);
    await expect(dialog.locator('.account-bulk__target')).toContainText('مسح الملاحظات');
    // The note itself is never quoted back.
    await expect(dialog).not.toContainText('سطر من التعديل الجماعي');
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();
});

test('financial status: «مجاني» says what billing will do before it is applied, and back again', async ({ browser }) => {
    const page = await accountsPage(browser);
    await selectTwo(page);

    let dialog = await openBulk(page, 'تغيير الحالة المالية');
    await dialog.getByRole('button', { name: 'مجاني', exact: true }).click();
    await preview(dialog).click();
    const billing = dialog.locator('.account-bulk__billing');
    await expect(billing).toContainText(/[2٢] حساباً سيصبح «مجاني»/);
    await expect(billing).toContainText('الفواتير التي صدرت لا تتغيّر');
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();

    // An applied bulk edit clears the selection by design; select again.
    await selectTwo(page);
    dialog = await openBulk(page, 'تغيير الحالة المالية');
    await preview(dialog).click(); // empty = clear
    await expect(dialog.locator('.account-bulk__billing')).toContainText(/[2٢] حساباً لن يبقى «مجاني»/);
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();
});

test('account type: the «النوع» column, set and cleared', async ({ browser }) => {
    const page = await accountsPage(browser);
    await selectTwo(page);

    let dialog = await openBulk(page, 'تغيير النوع');
    await expect(dialog).toContainText('وليس نوع الجهاز');
    await dialog.locator('#bulk-account-type').fill('نوع جماعي');
    await preview(dialog).click();
    await expect(dialog.locator('.account-bulk__headline')).toHaveText(/^سيتم تغيير «النوع» لـ [2٢] حساباً$/);
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();

    // An applied bulk edit clears the selection by design; select again.
    await selectTwo(page);
    dialog = await openBulk(page, 'تغيير النوع');
    await preview(dialog).click();
    await expect(dialog.locator('.account-bulk__before')).toContainText(/نوع جماعي — [2٢]/);
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();
});

test('a row the append would take past the ceiling is named, and the selection stays', async ({ browser }) => {
    const page = await accountsPage(browser);
    await selectTwo(page);
    await page.route('**/api/accounts/starlink-accounts/bulk/apply', (route) => route.fulfill({
        status: 422,
        json: { code: 'bulk_rows_refused', rows: [{ account_id: 1, account_number: 'ST-7012', code: 'notes_too_long' }] },
    }));

    const dialog = await openBulk(page, 'تعديل الملاحظات');
    await dialog.locator('#bulk-notes-text').fill('سطر');
    await preview(dialog).click();
    await confirm(dialog).click();

    await expect(dialog.locator('.account-bulk__blocked')).toContainText('ST-7012 — ستتجاوز ملاحظاته 5000 حرف');
    await expect(confirm(dialog)).toBeDisabled();
    await dialog.getByRole('button', { name: 'إلغاء', exact: true }).click();
    await expect(page.locator('.accounts-table tbody tr[aria-selected="true"]')).toHaveCount(2);
});

test('nobody without the sensitive key is offered the financial status', async ({ browser }) => {
    const context = await browser.newContext({ storageState: state, viewport: LAPTOP });
    const page = await context.newPage();
    await page.route('**/api/accounts/starlink-accounts/filters', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.bulk_operations = (body.bulk_operations as string[]).filter((operation) => operation !== 'financial_status');
        await route.fulfill({ response, json: body });
    });
    await page.goto('/tools/accounts');
    await settle(page);
    await selectTwo(page);

    await expect(page.getByRole('button', { name: 'تعديل الملاحظات', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'تغيير الحالة المالية', exact: true })).toHaveCount(0);
});

/*
 * The answer is lost after the server committed: the first apply reaches the
 * real server, and the page is told the connection dropped. The dialog keeps
 * its preview and says the edit may have landed; «تأكيد التعديل» again sends
 * the same preview's token, the server finds that operation already applied,
 * writes nothing and says so. The notes are read back to prove the
 * line is there once, then cleared, so the fixture ends as it began.
 */
test('notes: a retry after a lost answer is told it landed, and the line is there once', async ({ browser }) => {
    const page = await accountsPage(browser);
    await selectTwo(page);
    const numbers = (await page.locator('.accounts-table tbody tr[aria-selected="true"]').allInnerTexts())
        .map((text) => text.match(/ST-\d+/)?.[0] ?? '');
    expect(numbers.every((number) => number !== '')).toBe(true);

    let dialog = await openBulk(page, 'تعديل الملاحظات');
    await dialog.locator('#bulk-notes-text').fill('سطر وصل دون رد');
    await preview(dialog).click();

    let applies = 0;
    await page.route('**/api/accounts/starlink-accounts/bulk/apply', async (route) => {
        applies++;
        if (applies > 1) return route.continue();
        await route.fetch(); // committed on the server…
        return route.abort('connectionreset'); // …and the answer never arrives.
    });
    await confirm(dialog).click();
    await expect(dialog.locator('.alert-error')).toContainText('لم يصل رد الخادم، وقد يكون التعديل طُبّق');
    await expect(confirm(dialog)).toBeEnabled();

    await confirm(dialog).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.alert-success')).toContainText(/كان هذا التعديل قد طُبّق على [2٢] حساباً، ولم يُكتب شيء الآن/);
    expect(applies).toBe(2);

    const notes = await page.evaluate(async (wanted) => {
        // The page's own first page, as the table loaded it.
        const response = await fetch('/api/accounts/starlink-accounts', { headers: { Accept: 'application/json' } });
        const body = await response.json() as { items: { account_number: string; notes: string | null }[] };
        return wanted.map((number) => body.items.find((row) => row.account_number === number)?.notes ?? null);
    }, numbers);
    expect(notes).toEqual(['سطر وصل دون رد', 'سطر وصل دون رد']);

    // Undo, through the dialog: the fixture ends as it began.
    await page.unroute('**/api/accounts/starlink-accounts/bulk/apply');
    await selectTwo(page);
    dialog = await openBulk(page, 'تعديل الملاحظات');
    await dialog.getByRole('radio', { name: 'مسح الملاحظات' }).check();
    await preview(dialog).click();
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();
});
