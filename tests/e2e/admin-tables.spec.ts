import { expect, test, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The admin tables, and the one visual language they are supposed to share.
 *
 * Three pages — Requests, Senders and Supervisors — wrote `<table class="table">`
 * against a class defined nowhere in the sheet. They rendered as raw browser
 * tables: no header band, no separators, no cell padding, no surface and no
 * scroll container, while ~30 other pages used `.admin-table` inside
 * `.admin-table-wrap` and looked like the product. Nothing was broken in any
 * functional sense, which is why it survived: every test asserted behaviour and
 * none asserted that the table was a table.
 *
 * So these assert the structure, and they assert it where it can regress:
 * against the rendered page rather than against the markup, and by comparing
 * each table's header count with its own rows.
 */

/** Every column header lines up with a cell in every row — the definition of a table. */
async function headersMatchCells(page: Page, label: string): Promise<void> {
    const shape = await page.evaluate(() => {
        const table = document.querySelector('.admin-table');
        if (table === null) return null;

        return {
            headers: table.querySelectorAll('thead th').length,
            rows: Array.from(table.querySelectorAll('tbody tr')).map((row) => row.querySelectorAll('td').length),
        };
    });

    expect(shape, `${label}: no .admin-table on the page`).not.toBeNull();
    expect(shape!.headers, `${label}: a table with no header row`).toBeGreaterThan(1);
    expect(shape!.rows.length, `${label}: no rows to check the header against`).toBeGreaterThan(0);
    for (const cells of shape!.rows) {
        expect(cells, `${label}: a row has ${cells} cells for ${shape!.headers} columns`).toBe(shape!.headers);
    }
}

/** The chrome that makes a table readable, and the container that keeps it on the page. */
async function looksLikeAnAdminTable(page: Page, label: string): Promise<void> {
    const style = await page.evaluate(() => {
        const table = document.querySelector('.admin-table');
        const wrap = table?.closest('.admin-table-wrap') ?? null;
        if (table === null || wrap === null) return null;
        const header = table.querySelector('thead th')!;
        // Not the last row: `.admin-table tr:last-child td` deliberately drops
        // its border so the table does not end in a line, so measuring the last
        // row would report "no separators" for a table that has them.
        const rows = table.querySelectorAll('tbody tr');
        const cell = (rows.length > 1 ? rows[0] : rows[0]).querySelector('td')!;
        const separated = rows.length > 1;

        return {
            overflowX: getComputedStyle(wrap).overflowX,
            headerBackground: getComputedStyle(header).backgroundColor,
            headerBorder: getComputedStyle(header).borderBottomWidth,
            cellBorder: getComputedStyle(cell).borderBottomWidth,
            cellPadding: parseFloat(getComputedStyle(cell).paddingInlineStart),
            textAlign: getComputedStyle(cell).textAlign,
            direction: getComputedStyle(table).direction,
            separated,
        };
    });

    expect(style, `${label}: the table is not inside an .admin-table-wrap`).not.toBeNull();
    expect(style!.overflowX, `${label}: a wide table cannot scroll inside its own container`).toMatch(/auto|scroll/);
    // A header band that is not painted is the "no visible column structure"
    // the owner reported: the browser default is transparent.
    expect(style!.headerBackground, `${label}: the header row is not a header band`).not.toBe('rgba(0, 0, 0, 0)');
    expect(parseFloat(style!.headerBorder), `${label}: nothing separates the header from the rows`).toBeGreaterThan(0);
    if (style!.separated) {
        expect(parseFloat(style!.cellBorder), `${label}: rows have no separator`).toBeGreaterThan(0);
    }
    expect(style!.cellPadding, `${label}: cells have no padding`).toBeGreaterThanOrEqual(8);
    // RTL: cells read from the start edge, which in this interface is the right.
    expect(style!.textAlign, `${label}: cells are not start-aligned`).toMatch(/start|right/);
    expect(style!.direction).toBe('rtl');
}

/** The page itself must not be made wider by its table. */
async function pageDoesNotOverflow(page: Page, label: string): Promise<void> {
    const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    );
    expect(overflow, `${label}: the table widened the page instead of scrolling inside itself`).toBeLessThanOrEqual(1);
}

test.describe('the requests page', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto('/requests');
        await settle(page);
    });

    /**
     * One page, not two.
     *
     * Every workspace's navigation already pointed at this same route and this
     * same component — but the heading was the active view's own title, so
     * moving from «الطلبات المسندة إليّ» to «مركز الطلبات» replaced the page
     * title and read as arriving somewhere else. The title is now the page's,
     * and the view names itself in the switcher and the subtitle.
     */
    test('both modes live in one shell under one title', async ({ page }) => {
        const tabs = page.locator('.segmented__item');
        expect(await tabs.count(), 'the fixture actor does not hold two views').toBeGreaterThan(1);

        const before = (await page.locator('h1').first().innerText()).trim();
        const firstSub = (await page.locator('.page-header .sub').innerText()).trim();
        const url = page.url();

        await tabs.nth(1).click();
        await expect(tabs.nth(1)).toHaveClass(/is-active/);
        await settle(page);

        expect((await page.locator('h1').first().innerText()).trim(), 'the page title changed with the view').toBe(before);
        expect(page.url(), 'switching the view navigated away').toBe(url);
        // The view still names itself — it moved, it did not disappear.
        expect((await page.locator('.page-header .sub').innerText()).trim()).not.toBe(firstSub);
        await expect(tabs.nth(1)).toHaveClass(/is-active/);
        await expect(tabs.nth(1)).toHaveAttribute('aria-selected', 'true');
    });

    /**
     * The two modes are not the same list, and must not become the same list.
     *
     * "Assigned to me" is scoped to the operator's own rows and can act on
     * them; the admin overview sees every row and is read-only by design —
     * processing belongs to whoever holds the operational identity. Consolidating
     * the presentation must not consolidate that.
     */
    test('the modes keep their own data and their own actions', async ({ page }) => {
        const tabs = page.locator('.segmented__item');
        const rowsFor = async (index: number) => {
            await tabs.nth(index).click();
            // The active class only lands once the reload for that view has
            // resolved; measuring before it does compares a view with itself.
            await expect(tabs.nth(index)).toHaveClass(/is-active/);
            await settle(page);

            return {
                rows: await page.locator('.admin-table tbody tr').count(),
                actions: await page.locator('.admin-table tbody .row-actions .btn, .admin-table tbody .row-actions .sel').count(),
            };
        };

        const assigned = await rowsFor(0);
        const overview = await rowsFor(1);

        expect(overview.rows, 'the overview does not see more than the operator does').toBeGreaterThan(assigned.rows);
        expect(assigned.actions, 'the operator cannot act on their own rows').toBeGreaterThan(0);
        expect(overview.actions, 'the read-only overview is offering actions').toBe(0);
    });

    test('the table has its columns, and every row fills them', async ({ page }) => {
        const headers = await page.locator('.admin-table thead th').allInnerTexts();
        expect(headers.map((header) => header.trim())).toEqual([
            'المرجع', 'نوع الطلب', 'التفاصيل', 'الحالة', 'تاريخ الطلب', 'إجراءات',
        ]);

        await headersMatchCells(page, 'requests');
        await looksLikeAnAdminTable(page, 'requests');
        await pageDoesNotOverflow(page, 'requests');
    });

    test('a status reads as a badge rather than a bare word', async ({ page }) => {
        const badges = page.locator('.admin-table tbody .badge');
        expect(await badges.count(), 'no status badge in any row').toBeGreaterThan(0);
    });
});

test.describe('the senders page', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto('/senders');
        await settle(page);
    });

    test('the table has its columns, and every row fills them', async ({ page }) => {
        await headersMatchCells(page, 'senders');
        await looksLikeAnAdminTable(page, 'senders');
        await pageDoesNotOverflow(page, 'senders');
    });

    test('every row keeps its actions', async ({ page }) => {
        const rows = page.locator('.admin-table tbody tr');
        const count = await rows.count();
        expect(count).toBeGreaterThan(0);

        for (let i = 0; i < count; i += 1) {
            const controls = rows.nth(i).locator('.row-actions .btn, .row-menu__trigger, [aria-haspopup="menu"]');
            expect(await controls.count(), `row ${i} has no action controls`).toBeGreaterThan(0);
        }
    });

    /**
     * The entity field, disabled and explaining itself.
     *
     * The requirement used to be a `.footer-note` under the control — centred
     * page-footer text with a .8rem top margin, which under a start-aligned RTL
     * field read as a stray sentence rather than as that field's help. It is
     * the disabled control's own placeholder now, which is where somebody
     * looking at the control already is.
     */
    test('the disabled entity picker states its requirement inside the control', async ({ page }) => {
        const trigger = page.locator('.msel__trigger').first();
        await expect(trigger).toBeDisabled();
        await expect(trigger, 'the disabled control does not say what is missing').toContainText('اختر التصنيف أولاً');

        expect(
            await page.locator('.card .footer-note').count(),
            'the invite form still floats a page-footer note under a field',
        ).toBe(0);
    });

    /**
     * The classification and entity controls sit on one line.
     *
     * `align-items: flex-end` bottom-aligned the row, so the taller entity
     * column — control plus chips plus help — pushed its own dropdown up out of
     * line with the classification dropdown beside it.
     */
    test('the classification and entity controls share a baseline', async ({ page }) => {
        /*
         * With the entity column empty this proves nothing: both columns are
         * the same height, so bottom-aligning and top-aligning look identical.
         * The defect only appears once that column carries its chips and its
         * help, so the test puts them there first — which is also the state the
         * owner was looking at.
         */
        await page.locator('.form-row .sel__trigger').first().click();
        await page.locator('.sel__list .sel__option').nth(1).click();
        await settle(page);
        await page.locator('.msel__trigger').first().click();
        await page.locator('.msel__option input[type="checkbox"]').first().check();
        await page.keyboard.press('Escape');
        await expect(page.locator('.token-list--chosen .token')).toHaveCount(1);

        const geometry = await page.evaluate(() => {
            const select = document.querySelector('.form-row .sel__trigger') as HTMLElement | null;
            const multi = document.querySelector('.form-row .msel__trigger') as HTMLElement | null;
            if (select === null || multi === null) return null;

            return {
                select: select.getBoundingClientRect().top,
                selectBottom: select.getBoundingClientRect().bottom,
                multi: multi.getBoundingClientRect().top,
            };
        });

        expect(geometry, 'the invite form is not laid out as a form row').not.toBeNull();

        /*
         * Two correct outcomes, and the test has to know which it is looking at.
         * Wide enough and the columns share a line, so they must share a
         * baseline. Narrow enough and the row wraps, which is the right
         * responsive answer — there the entity must sit wholly below the
         * classification rather than half-overlapping it.
         */
        if (Math.abs(geometry!.select - geometry!.multi) <= 2) return;

        expect(geometry!.multi, 'the wrapped fields are out of order').toBeGreaterThan(geometry!.select);
        expect(geometry!.multi, 'the wrapped fields overlap').toBeGreaterThanOrEqual(geometry!.selectBottom);
    });

    test('choosing a classification still allows several entities', async ({ page }) => {
        // The dropdown work is covered in its own file; this is the caller-side
        // proof that consolidating the table did not disturb it.
        await page.locator('.form-row .sel__trigger').first().click();
        await page.locator('.sel__list .sel__option').nth(1).click();
        await settle(page);

        const trigger = page.locator('.msel__trigger').first();
        await expect(trigger).toBeEnabled();
        await trigger.click();

        const boxes = page.locator('.msel__option input[type="checkbox"]');
        expect(await boxes.count()).toBeGreaterThan(1);
        await boxes.nth(0).check();
        await boxes.nth(1).check();
        await expect(boxes.nth(0)).toBeChecked();
        await expect(boxes.nth(1)).toBeChecked();

        await page.keyboard.press('Escape');
        await expect(page.locator('.token-list--chosen .token')).toHaveCount(2);
    });
});

test.describe('the supervisors page', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto('/admin/intake/supervisor-identities');
        await settle(page);
    });

    test('the table has its columns, and every row fills them', async ({ page }) => {
        await headersMatchCells(page, 'supervisors');
        await looksLikeAnAdminTable(page, 'supervisors');
        await pageDoesNotOverflow(page, 'supervisors');
    });

    test('the row keeps one visible action and a menu holding the rest', async ({ page }) => {
        const row = page.locator('.admin-table tbody tr').first();
        await expect(row.locator('.row-actions .btn')).toHaveCount(1);
        await expect(row.locator('[aria-haspopup="menu"]'), 'the row menu is gone').toHaveCount(1);

        await row.locator('[aria-haspopup="menu"]').click();
        const items = page.locator('[role="menuitem"]');
        const labels = (await items.allInnerTexts()).map((label) => label.trim());
        // Every action that used to sit loose in the cell is still reachable.
        expect(labels).toContain('عرض التفاصيل');
        expect(labels).toContain('حذف نهائي');
    });

    test('status and telegram read as badges, like the senders table', async ({ page }) => {
        const row = page.locator('.admin-table tbody tr').first();
        expect(await row.locator('.badge').count()).toBeGreaterThanOrEqual(2);
    });
});

test('no page still uses the table class that was never defined', async ({ page }) => {
    // The defect itself, stated once. `.table` has no rule anywhere in the
    // sheet, so any table wearing it renders as raw HTML.
    await signIn(page, 'admin');

    for (const url of ['/requests', '/senders', '/admin/intake/supervisor-identities']) {
        await page.goto(url);
        await settle(page);
        expect(await page.locator('table.table').count(), `${url} still uses .table`).toBe(0);
        expect(await page.locator('table.admin-table').count(), `${url} has no admin table`).toBeGreaterThan(0);
    }
});

/**
 * Row actions are reachable on a phone.
 *
 * They were not. The menu is portalled and positioned `fixed`, and it used to
 * close on any scroll — but focusing its trigger inside a horizontally
 * scrolling table makes the browser scroll that container on the next frame,
 * after the menu has opened, so the menu shut itself the instant it appeared.
 * It followed the trigger on a desktop, where nothing scrolled, and was
 * unusable on every touch screen. It re-places on scroll now, the way `Select`
 * already did.
 */
for (const target of [
    { name: 'senders', url: '/senders' },
    { name: 'supervisors', url: '/admin/intake/supervisor-identities' },
]) {
    test(`the ${target.name} row menu opens and stays open`, async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto(target.url);
        await settle(page);

        const trigger = page.locator('.admin-table tbody [aria-haspopup="menu"]').first();
        await trigger.click();

        await expect(trigger).toHaveAttribute('aria-expanded', 'true');
        expect(
            await page.locator('[role="menuitem"]').count(),
            'the menu opened and closed itself before anything could be chosen',
        ).toBeGreaterThan(0);
    });
}
