import { expect, test, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * Every row action stays on screen, on the laptops staff actually use.
 *
 * Reported 2026-11-13 from a 13-inch laptop: the `⋮` menu on the accounts
 * table lost part of its actions off the edge of the screen. The cause was
 * horizontal, not vertical: the actions column is the LAST column, which in an
 * RTL table is the far left, and the menu hung leftwards from the trigger's
 * right edge with no clamp — 54 to 84px of every item sat past the viewport's
 * left edge at every size measured (1440×789 down to 960×500). The menu also
 * placed itself from an estimated height and had no scroll of its own, so a
 * taller menu than the room on either side would have run off the bottom.
 *
 * The sizes are real laptop viewports: a 13" MacBook at 100% and at 125%
 * zoom, a 1366×768 panel at 125%, and a short 150% window. Browser zoom is a
 * smaller CSS viewport, which is what these are.
 */
const VIEWPORTS: Array<[number, number]> = [[1440, 789], [1152, 631], [1093, 526], [960, 500]];

test.describe.configure({ mode: 'serial' });

let state: Awaited<ReturnType<import('@playwright/test').BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    // One sign-in for the whole file: the fixture's TOTP step is single-use.
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page);
    state = await context.storageState();
    await context.close();
});

async function openMenu(page: Page, index: number, block: ScrollLogicalPosition): Promise<void> {
    const trigger = page.locator('.accounts-table tbody .row-menu__trigger').nth(index);
    await trigger.evaluate((el, b) => el.scrollIntoView({ block: b, inline: 'nearest' }), block);
    await trigger.click();
    await expect(page.getByRole('menu')).toBeVisible();
}

/**
 * Every item lies inside the viewport and is the element a pointer there would
 * hit, and the menu does not cover the trigger that opened it. The menu's own
 * scroll is put back to the top afterwards so a later check starts from what
 * the person first sees.
 */
async function everyItemReachable(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const menu = document.querySelector('.row-menu') as HTMLElement;
        const trigger = document.querySelector('.row-menu__trigger[aria-expanded=true]') as HTMLElement;
        const m = menu.getBoundingClientRect();
        const t = trigger.getBoundingClientRect();
        const covers = m.left < t.right && m.right > t.left && m.top < t.bottom && m.bottom > t.top;
        const problems = covers ? [`menu covers its trigger: menu ${Math.round(m.top)}..${Math.round(m.bottom)}, trigger ${Math.round(t.top)}..${Math.round(t.bottom)}`] : [];
        const items = [...menu.querySelectorAll('[role=menuitem]')].flatMap((item) => {
            const box = item.getBoundingClientRect();
            // An item scrolled out of the menu's own viewport counts as reachable
            // when the menu can scroll to it; the menu itself must be on screen.
            const frame = menu.getBoundingClientRect();
            const inScreen = (r: DOMRect) => r.left >= 0 && r.top >= 0 && r.right <= innerWidth && r.bottom <= innerHeight;
            if (!inScreen(frame)) return [`menu ${Math.round(frame.left)},${Math.round(frame.top)}..${Math.round(frame.right)},${Math.round(frame.bottom)}`];
            item.scrollIntoView({ block: 'nearest' });
            const again = item.getBoundingClientRect();
            const hit = document.elementFromPoint(again.left + again.width / 2, again.top + again.height / 2);
            return inScreen(again) && (hit === item || item.contains(hit)) ? [] : [`${item.textContent?.trim()} ${Math.round(box.left)},${Math.round(box.top)}`];
        });
        menu.scrollTop = 0;

        return [...problems, ...items];
    });
}

for (const [width, height] of VIEWPORTS) {
    test(`every row action is on screen at ${width}×${height}`, async ({ browser }) => {
        const context = await browser.newContext({ storageState: state, viewport: { width, height } });
        const page = await context.newPage();
        await page.goto('/tools/accounts');
        await settle(page);

        const rows = await page.locator('.accounts-table tbody .row-menu__trigger').count();
        expect(rows).toBeGreaterThan(2);

        for (const [index, block] of [[0, 'start'], [Math.floor(rows / 2), 'center'], [rows - 1, 'end']] as Array<[number, ScrollLogicalPosition]>) {
            await openMenu(page, index, block);
            expect(await page.getByRole('menuitem').count()).toBeGreaterThan(3);
            expect(await everyItemReachable(page), `row ${index} (${block})`).toEqual([]);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('menu')).toBeHidden();
        }
        await context.close();
    });
}

test('a menu taller than the room on either side scrolls instead of running off screen', async ({ browser }) => {
    // 360px tall: less room above or below any row than the seven actions need.
    const context = await browser.newContext({ storageState: state, viewport: { width: 1093, height: 360 } });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    const rows = await page.locator('.accounts-table tbody .row-menu__trigger').count();
    await openMenu(page, Math.floor(rows / 2), 'center');
    expect(await everyItemReachable(page)).toEqual([]);

    // The menu is capped and scrolls: its last action starts out of sight…
    const last0 = page.getByRole('menuitem').last();
    expect(await page.locator('.row-menu').evaluate((el) => el.scrollHeight > el.clientHeight), 'the menu is not capped; this case no longer tests scrolling').toBe(true);
    await expect(last0).not.toBeInViewport();
    // …and the keyboard reaches it and scrolls it into view.
    await page.keyboard.press('End');
    const last = page.getByRole('menuitem').last();
    await expect(last).toHaveClass(/is-active/);
    await expect(last).toBeInViewport();
    await context.close();
});

test('the mouse still runs an action from a clamped menu', async ({ browser }) => {
    const context = await browser.newContext({ storageState: state, viewport: { width: 1093, height: 526 } });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    await openMenu(page, 0, 'start');
    await page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true }).click();
    await expect(page.getByRole('dialog', { name: 'تعديل الحساب', exact: true })).toBeVisible();
    await context.close();
});

test('the keyboard opens the menu, moves through it and runs an action', async ({ browser }) => {
    // Focus used to stay on the trigger: the menu was focused before it was
    // in the DOM, so the arrow keys it handles never reached it.
    const context = await browser.newContext({ storageState: state, viewport: { width: 1093, height: 526 } });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);

    const trigger = page.locator('.accounts-table tbody .row-menu__trigger').first();
    await trigger.focus();
    await page.keyboard.press('Enter');
    const menu = page.getByRole('menu');
    await expect(menu).toBeVisible();
    await expect(menu).toBeFocused();

    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true })).toHaveClass(/is-active/);
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog', { name: 'تعديل الحساب', exact: true })).toBeVisible();
    await context.close();
});
