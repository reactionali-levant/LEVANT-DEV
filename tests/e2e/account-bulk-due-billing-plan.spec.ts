import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The due date, the billing account and the plan in bulk (owner, 2026-11-15),
 * through the real dialog at a 13-inch laptop's size.
 *
 * The due date and the billing account are applied for real on the fixture's
 * last two rows and put back exactly as they were, through the one-row edit.
 * The plan's apply is intercepted — the fixture's plans are what other specs
 * read — and asserted to carry the preview's token and exactly the chosen
 * ids; the server half is AccountBulkDueBillingPlanTest. Counts are matched in
 * either digit form.
 */
test.describe.configure({ mode: 'serial' });

const LAPTOP = { width: 1280, height: 800 };

let adminState: Awaited<ReturnType<BrowserContext['storageState']>>;
let plansState: Awaited<ReturnType<BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    for (const who of ['admin', 'plans'] as const) {
        const context = await browser.newContext();
        const page = await context.newPage();
        if (who === 'admin') await signIn(page); else await signIn(page, 'plans');
        if (who === 'admin') adminState = await context.storageState(); else plansState = await context.storageState();
        await context.close();
    }
});

const digits = (n: number) => `(?:${String(n)}|${String(n).replace(/\d/g, (d) => '٠١٢٣٤٥٦٧٨٩'[Number(d)])})`;

async function accountsPage(browser: Browser, state: typeof adminState): Promise<Page> {
    const context = await browser.newContext({ storageState: state, viewport: LAPTOP });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    return page;
}

/** The last two rows of the first page: their ids, and the fields this spec writes, as they are. */
async function chooseTwo(page: Page): Promise<{ id: number; payment_due_date: string | null; payment_date: string | null; billing_account: string | null }[]> {
    const boxes = page.locator('.accounts-table tbody .accounts-select-target input');
    const count = await boxes.count();
    await boxes.nth(count - 2).click();
    await boxes.nth(count - 1).click();
    const numbers = (await page.locator('.accounts-table tbody tr[aria-selected="true"]').allInnerTexts()).map((t) => t.match(/ST-\d+/)?.[0] ?? '');

    return page.evaluate(async (wanted) => {
        const body = await (await fetch('/api/accounts/starlink-accounts', { headers: { Accept: 'application/json' } })).json() as {
            items: { id: number; account_number: string; payment_due_date: string | null; payment_date: string | null; billing_account: string | null }[];
        };
        return wanted.map((number) => {
            const row = body.items.find((item) => item.account_number === number)!;
            return { id: row.id, payment_due_date: row.payment_due_date, payment_date: row.payment_date, billing_account: row.billing_account };
        });
    }, numbers);
}

/** The rows as stored now, by id. */
async function rowsNow(page: Page, ids: number[]) {
    return page.evaluate(async (wanted) => {
        const body = await (await fetch('/api/accounts/starlink-accounts', { headers: { Accept: 'application/json' } })).json() as {
            items: { id: number; payment_due_date: string | null; payment_date: string | null; billing_account: string | null }[];
        };
        return wanted.map((id) => body.items.find((item) => item.id === id)!);
    }, ids);
}

/** Put fields back through the one-row edit (fresh two-factor: the sign-in is minutes old). */
async function restore(page: Page, id: number, fields: Record<string, string | null>): Promise<void> {
    const status = await page.evaluate(async ({ id, fields }) => {
        const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
        const response = await fetch(`/api/accounts/starlink-accounts/${id}`, {
            method: 'PATCH',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify(fields),
        });
        return response.status;
    }, { id, fields });
    expect(status, `restoring account ${id}`).toBe(200);
}

async function openBulk(page: Page, label: string): Promise<Locator> {
    await page.locator('.accounts-bulkbar').getByRole('button', { name: label, exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await expect(dialog).toBeVisible();

    return dialog;
}

const preview = (dialog: Locator) => dialog.getByRole('button', { name: 'معاينة التعديل', exact: true });
const confirm = (dialog: Locator) => dialog.getByRole('button', { name: 'تأكيد التعديل', exact: true });

/** A date in next month, so the preview has the daily refresh to explain. */
function nextMonthOn(day: number): string {
    const now = new Date();
    const next = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + 1, day));
    return next.toISOString().slice(0, 10);
}

test('due date: the billing day follows it, the billing account stays and is flagged for review', async ({ browser }) => {
    const page = await accountsPage(browser, adminState);
    const before = await chooseTwo(page);
    const date = nextMonthOn(10);

    const dialog = await openBulk(page, 'تغيير تاريخ الاستحقاق');
    await dialog.locator('#bulk-due-date').fill(date);
    await preview(dialog).click();
    await expect(dialog.locator('.account-bulk__headline')).toHaveText(new RegExp(`^سيتم تغيير تاريخ الاستحقاق ويوم الدفع لـ ${digits(2)} حساباً$`));
    const effect = dialog.locator('.account-bulk__effect');
    await expect(effect).toContainText(new RegExp(`يصبح يوم الدفع ${digits(10)}`));
    await expect(effect).toContainText('التحديث اليومي يُبقي تاريخ الاستحقاق في الشهر الحالي');
    await expect(effect).toContainText('مزامنة Starlink التالية لكل حساب تعيد كتابة');
    await expect(effect).toContainText('راجِع حساب الفوترة لهذه الحسابات');
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();

    const after = await rowsNow(page, before.map((row) => row.id));
    for (const [index, row] of after.entries()) {
        expect(row.payment_due_date?.slice(0, 10)).toBe(date);
        expect(row.payment_date).toBe('10');
        expect(row.billing_account, 'the billing account moved with the due date').toBe(before[index].billing_account);
    }

    for (const row of before) {
        await restore(page, row.id, { payment_due_date: row.payment_due_date === null ? null : row.payment_due_date.slice(0, 10), payment_date: row.payment_date });
    }
});

test('billing account: past the 75 it says so with the count, and still applies', async ({ browser }) => {
    const page = await accountsPage(browser, adminState);
    const before = await chooseTwo(page);
    // The real preview, with the count the server would give a mailbox at 74.
    await page.route('**/bulk/preview', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.billing_account = { ...body.billing_account, count_visible: true, current: 74, resulting: 76, over_capacity: true };
        return route.fulfill({ response, json: body });
    });

    const dialog = await openBulk(page, 'تغيير حساب الفوترة');
    await dialog.locator('#bulk-billing-account').fill('BG-27-05');
    await preview(dialog).click();
    const effect = dialog.locator('.account-bulk__effect');
    await expect(effect).toContainText('حساب الفوترة bg.27.05');
    await expect(effect.locator('.account-bulk__over')).toContainText(new RegExp(`سيصبح ${digits(76)} — أكثر من الحد المعتاد ${digits(75)}`));
    await expect(effect).toContainText('لا يُرسَل شيء إلى Starlink');
    // Not a refusal: the confirmation stays open to the employee.
    await expect(confirm(dialog)).toBeEnabled();
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();

    const after = await rowsNow(page, before.map((row) => row.id));
    expect(after.map((row) => row.billing_account)).toEqual(['bg.27.05', 'bg.27.05']);
    for (const [index, row] of after.entries()) {
        expect(row.payment_date, 'the billing day moved with the mailbox').toBe(before[index].payment_date);
    }

    for (const row of before) await restore(page, row.id, { billing_account: row.billing_account });
});

test('a mailbox the grammar cannot read is refused in words, before anything is written', async ({ browser }) => {
    const page = await accountsPage(browser, adminState);
    await chooseTwo(page);
    const dialog = await openBulk(page, 'تغيير حساب الفوترة');
    await dialog.locator('#bulk-billing-account').fill('mailbox-7');
    await preview(dialog).click();
    await expect(dialog.locator('.alert-error')).toContainText('اكتب حساب الفوترة بصيغته');
    await expect(confirm(dialog)).toHaveCount(0);
});

test('plan: no reading and another reading are said, not refused, and the change carries its preview', async ({ browser }) => {
    const page = await accountsPage(browser, plansState);
    const before = await chooseTwo(page);
    // What Starlink last read, as the server would say it for these two lines.
    await page.route('**/bulk/preview', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        const [first, second] = body.plan.rows;
        body.plan.outcomes = { matches_target: 0, differs_from_target: 1, reading_unmatched: 0, no_reading: 1, provider_change_pending: 0 };
        body.plan.rows = [
            { ...first, outcome: 'differs_from_target', read_plan_name: 'باقة مقروءة من Starlink' },
            { ...second, outcome: 'no_reading', read_plan_name: null },
        ];
        return route.fulfill({ response, json: body });
    });
    let applied: { ids: number[]; preview_token?: string; value: number } | null = null;
    await page.route('**/bulk/apply', async (route) => {
        applied = route.request().postDataJSON();
        return route.fulfill({ json: { operation: 'plan', selected: 2, changed: 2, unchanged: 0 } });
    });

    const dialog = await openBulk(page, 'تغيير الباقة');
    await dialog.locator('#bulk-plan').click();
    await page.locator('.sel__list [role="option"]').nth(1).click();
    await preview(dialog).click();
    const effect = dialog.locator('.account-bulk__effect');
    await expect(effect).toContainText(new RegExp(`${digits(1)} حساباً يقرأ Starlink له باقة أخرى`));
    await expect(effect).toContainText(new RegExp(`${digits(1)} حساباً بلا قراءة من Starlink`));
    await expect(effect).toContainText('يقرأ Starlink: باقة مقروءة من Starlink');
    await expect(effect).toContainText('لا قراءة من Starlink');
    await expect(effect).toContainText('مزامنة لاحقة قد تعيد ربط الحساب');
    await expect(effect).toContainText('لا يعني هذا أن باقة Starlink تغيّرت');
    await expect(effect).toContainText('الفواتير الصادرة');
    await expect(confirm(dialog)).toBeEnabled();
    await confirm(dialog).click();
    await expect(dialog).toBeHidden();

    expect(applied).not.toBeNull();
    expect(applied!.ids).toEqual(before.map((row) => row.id));
    expect(typeof applied!.preview_token).toBe('string');
});

test('nobody without the plans key is offered the plan', async ({ browser }) => {
    const page = await accountsPage(browser, adminState);
    await chooseTwo(page);
    await expect(page.locator('.accounts-bulkbar').getByRole('button', { name: 'تغيير تاريخ الاستحقاق', exact: true })).toBeVisible();
    await expect(page.locator('.accounts-bulkbar').getByRole('button', { name: 'تغيير الباقة', exact: true })).toHaveCount(0);
});

for (const scenario of [
    { operation: 'due_date', label: 'تغيير تاريخ الاستحقاق', input: '#bulk-due-date', first: '2026-12-10', second: '2026-12-20' },
    { operation: 'billing_account', label: 'تغيير حساب الفوترة', input: '#bulk-billing-account', first: 'bg.15', second: 'bg.20' },
]) {
    test(`${scenario.operation}: an edited value invalidates an in-flight preview`, async ({ browser }) => {
        const page = await accountsPage(browser, adminState);
        await chooseTwo(page);
        let release!: () => void;
        const held = new Promise<void>((resolve) => { release = resolve; });
        let seen!: () => void;
        const requested = new Promise<void>((resolve) => { seen = resolve; });
        let first = true;
        await page.route('**/bulk/preview', async (route) => {
            const response = await route.fetch();
            if (first) {
                first = false;
                seen();
                await held;
            }
            await route.fulfill({ response });
        });
        let applied: { value: string } | null = null;
        await page.route('**/bulk/apply', async (route) => {
            applied = route.request().postDataJSON();
            await route.fulfill({ json: { operation: scenario.operation, selected: 2, changed: 2, unchanged: 0 } });
        });
        const dialog = await openBulk(page, scenario.label);
        await dialog.locator(scenario.input).fill(scenario.first);
        await preview(dialog).click();
        await requested;
        await dialog.locator(scenario.input).fill(scenario.second);
        const completed = page.waitForResponse('**/bulk/preview');
        release();
        await completed;
        await expect(preview(dialog)).toBeEnabled();
        await expect(confirm(dialog)).toHaveCount(0);
        await expect(dialog.locator(scenario.input)).toHaveValue(scenario.second);
        // A fresh preview is still usable; the safeguard must not disable editing.
        await preview(dialog).click();
        await expect(dialog.locator('.account-bulk__target')).toContainText(scenario.second);
        await confirm(dialog).click();
        await expect(dialog).toBeHidden();
        expect(applied!.value).toBe(scenario.second);
        await page.context().close();
    });
}
