import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The searchable hierarchy list, inside the dialogs that hold it.
 *
 * The list was `position: absolute` inside its field, so the nearest scrolling
 * box clipped it: in «نقل إلى جهة» on a laptop (`.modal--wide` scrolls at 88vh)
 * the classification list opened past the dialog's bottom edge and was cut
 * off there. It now floats in the same fixed, portaled layer the other
 * dropdowns use (`anchoredLayer`). Each test measures what a person sees —
 * hit-testing the options, not just their boxes — at the two 13-inch sizes.
 */
test.describe.configure({ mode: 'serial' });

const LAPTOPS = [{ width: 1280, height: 720 }, { width: 1366, height: 768 }];

let state: Awaited<ReturnType<BrowserContext['storageState']>>;

test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page);
    state = await context.storageState();
    await context.close();
});

/** «نقل إلى جهة» over two selected rows; the classification list answered with `count` names. */
async function moveDialog(browser: Browser, viewport: { width: number; height: number }, count = 60): Promise<{ page: Page; dialog: Locator }> {
    const context = await browser.newContext({ storageState: state, viewport });
    const page = await context.newPage();
    // A long list, so it must scroll and must fit the room it has.
    await page.route('**/classifications/options**', (route) => route.fulfill({
        json: { options: Array.from({ length: count }, (_, i) => ({ id: 9000 + i, name: `تصنيف تجريبي ${i + 1}` })) },
    }));
    await page.goto('/tools/accounts');
    await settle(page);
    const boxes = page.locator('.accounts-table tbody .accounts-select-target input');
    await boxes.nth(0).click();
    await boxes.nth(1).click();
    await page.getByRole('button', { name: 'نقل إلى جهة', exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await expect(dialog).toBeVisible();

    return { page, dialog };
}

/** The topmost thing at this point of the window is `target` (or inside it). */
async function topmostAt(target: Locator, point: { x: number; y: number }): Promise<boolean> {
    return target.evaluate((el, at) => {
        const hit = document.elementFromPoint(at.x, at.y);
        return hit !== null && (hit === el || el.contains(hit));
    }, point);
}

/*
 * Seen and reachable without moving the dialog. Only the list itself is
 * scrolled to the option: `scrollIntoViewIfNeeded` would scroll the dialog
 * too, and a list the dialog clips looks fine once the dialog has moved —
 * which is exactly how the clipped list passed a first draft of this test.
 */
async function hitTestable(page: Page, option: Locator): Promise<boolean> {
    await option.evaluate((el) => {
        const list = el.closest('[role="listbox"]') as HTMLElement;
        list.scrollTop = (el as HTMLElement).offsetTop - list.clientHeight / 2;
    });
    const box = await option.boundingBox();
    if (box === null) return false;
    const viewport = page.viewportSize()!;
    if (box.y < 0 || box.y + box.height > viewport.height) return false;

    return topmostAt(option, { x: box.x + box.width / 2, y: box.y + box.height / 2 });
}

for (const viewport of LAPTOPS) {
    test(`«نقل إلى جهة» at ${viewport.width}×${viewport.height}: every classification can be seen and chosen`, async ({ browser }) => {
        const { page, dialog } = await moveDialog(browser, viewport);
        const input = dialog.getByRole('combobox', { name: 'التصنيف', exact: true });
        await input.click();
        const list = page.locator('.combobox__list');
        await expect(list.locator('[role="option"]')).toHaveCount(60);
        const dialogScroll = await dialog.evaluate((el) => el.scrollTop);

        // Wholly on screen, under (or over) its field, the same width, and
        // aligned to its start edge — the right, in RTL.
        const listBox = (await list.boundingBox())!;
        // Inside the dialog, which is aria-modal: outside it a screen reader may not read it.
        expect(await list.evaluate((el) => el.closest('[role="dialog"]') !== null), 'the list left the dialog').toBe(true);
        // Its last visible strip is the list itself, not the dialog's edge cutting it off.
        expect(await topmostAt(list, { x: listBox.x + listBox.width / 2, y: listBox.y + listBox.height - 6 }), 'the bottom of the list is cut off').toBe(true);
        const inputBox = (await input.boundingBox())!;
        expect(listBox.y + listBox.height, 'the list ends below the window').toBeLessThanOrEqual(viewport.height);
        expect(listBox.y, 'the list starts above the window').toBeGreaterThanOrEqual(0);
        expect(Math.abs((listBox.x + listBox.width) - (inputBox.x + inputBox.width)), 'not aligned to the field').toBeLessThan(1.5);
        expect(listBox.height, 'no usable height').toBeGreaterThan(120);

        for (const index of [0, 29, 59]) {
            expect(await hitTestable(page, list.locator('[role="option"]').nth(index)), `option ${index + 1} is hidden`).toBe(true);
        }
        expect(await dialog.evaluate((el) => el.scrollTop), 'the dialog had to move to show the list').toBe(dialogScroll);

        await list.locator('[role="option"]').nth(59).click();
        await expect(list).toHaveCount(0);
        await expect(input).toHaveValue('تصنيف تجريبي 60');
        await expect(dialog).toBeVisible();
    });
}

test('the keyboard drives the floating list: arrows follow into view, Enter picks, Escape closes only it', async ({ browser }) => {
    const { page, dialog } = await moveDialog(browser, LAPTOPS[0]);
    const input = dialog.getByRole('combobox', { name: 'التصنيف', exact: true });
    // Focus opens the list on the first option. The options are waited for
    // first: a list that loads after an arrow press starts again at the top.
    await input.focus();
    const list = page.locator('.combobox__list');
    await expect(list.locator('[role="option"]')).toHaveCount(60);

    for (let i = 0; i < 41; i++) await page.keyboard.press('ArrowDown');
    // The input names the option being offered, and that option is in view.
    const activeId = await input.getAttribute('aria-activedescendant');
    expect(activeId).not.toBeNull();
    const active = page.locator(`[id="${activeId}"]`);
    await expect(active).toHaveText('تصنيف تجريبي 42');
    // In view because the list followed the arrows — nothing here scrolls it.
    const listBox = (await list.boundingBox())!;
    const activeBox = (await active.boundingBox())!;
    expect(activeBox.y, 'the offered option is above the list').toBeGreaterThanOrEqual(listBox.y - 1);
    expect(activeBox.y + activeBox.height, 'the offered option is below the list').toBeLessThanOrEqual(listBox.y + listBox.height + 1);
    await expect(input).toBeFocused();

    await page.keyboard.press('Enter');
    await expect(list).toHaveCount(0);
    await expect(input).toHaveValue('تصنيف تجريبي 42');

    await page.keyboard.press('ArrowDown');
    await expect(list).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(list).toHaveCount(0);
    await expect(dialog).toBeVisible();
});

/*
 * A short window: neither side of the field has the 15rem the list would
 * like, so it is capped to the room it has and scrolls inside itself rather
 * than running off the bottom of the screen.
 */
test('on a short window the list fits the room it has and scrolls inside', async ({ browser }) => {
    const { page, dialog } = await moveDialog(browser, { width: 1280, height: 420 });
    const input = dialog.getByRole('combobox', { name: 'التصنيف', exact: true });
    await input.scrollIntoViewIfNeeded();
    await input.click();
    const list = page.locator('.combobox__list');
    await expect(list.locator('[role="option"]')).toHaveCount(60);

    const box = (await list.boundingBox())!;
    expect(box.y, 'the list starts above the window').toBeGreaterThanOrEqual(0);
    expect(box.y + box.height, 'the list ends below the window').toBeLessThanOrEqual(420);
    expect(await list.evaluate((el) => el.scrollHeight > el.clientHeight), 'the list does not scroll').toBe(true);
    expect(await hitTestable(page, list.locator('[role="option"]').nth(59)), 'the last option cannot be reached').toBe(true);
});

/*
 * The page closes a bulk dialog on Escape. It did so for an Escape a list
 * inside the dialog had already used, so one key press shut the dropdown
 * AND the dialog, its preview with it. The control: an Escape nothing used
 * still closes the dialog.
 */
test('Escape in a dropdown of a bulk dialog shuts the dropdown, not the dialog', async ({ browser }) => {
    const context = await browser.newContext({ storageState: state, viewport: LAPTOPS[0] });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);
    const boxes = page.locator('.accounts-table tbody .accounts-select-target input');
    await boxes.nth(0).click();
    await page.getByRole('button', { name: 'تغيير حالة الخدمة', exact: true }).click();
    const dialog = page.locator('.account-bulk');
    await dialog.locator('.sel__trigger').first().click();
    await expect(page.locator('.sel__list')).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(page.locator('.sel__list')).toHaveCount(0);
    await expect(dialog).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
});

test('a press outside closes the list; a press on it is not outside', async ({ browser }) => {
    const { page, dialog } = await moveDialog(browser, LAPTOPS[0], 5);
    const input = dialog.getByRole('combobox', { name: 'التصنيف', exact: true });
    await input.click();
    const list = page.locator('.combobox__list');
    await expect(list).toBeVisible();
    // Scrolling the list itself keeps it open.
    await list.evaluate((el) => { el.scrollTop = 10; el.dispatchEvent(new Event('scroll')); });
    await expect(list).toBeVisible();

    // A real press on an option: the list lives outside the field now, and a
    // press there must not read as "outside" and shut it before the click.
    await list.locator('[role="option"]').nth(2).click();
    await expect(input).toHaveValue('تصنيف تجريبي 3');

    // Focus stayed in the field through the pick; the arrow opens it again.
    await input.press('ArrowDown');
    await expect(list).toBeVisible();
    await dialog.locator('h3').click();
    await expect(list).toHaveCount(0);
    await expect(dialog).toBeVisible();
    await expect(input).toHaveValue('تصنيف تجريبي 3');
});

test('Tab leaves the field and closes its list', async ({ browser }) => {
    const { page, dialog } = await moveDialog(browser, LAPTOPS[0], 5);
    const input = dialog.getByRole('combobox', { name: 'التصنيف', exact: true });
    await input.focus();
    await page.keyboard.press('ArrowDown');
    await expect(page.locator('.combobox__list')).toBeVisible();

    await page.keyboard.press('Tab');
    await expect(page.locator('.combobox__list')).toHaveCount(0);
    await expect(input).not.toBeFocused();
    expect(await dialog.evaluate((el) => el.contains(document.activeElement))).toBe(true);
});

/*
 * The account drawer scrolls its fields. A fixed list does not travel with
 * its field by itself; it is placed again on every scroll, as the other
 * dropdowns are, so it stays under the field it belongs to.
 */
test('in the account drawer the list follows its field when the form scrolls', async ({ browser }) => {
    const context = await browser.newContext({ storageState: state, viewport: LAPTOPS[0] });
    const page = await context.newPage();
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-table tbody tr').first().locator('.row-menu__trigger').click();
    await page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true }).click();
    const drawer = page.getByRole('dialog', { name: 'تعديل الحساب', exact: true });
    await expect(drawer).toBeVisible();

    const input = drawer.getByRole('combobox', { name: 'التصنيف', exact: true });
    await input.scrollIntoViewIfNeeded();
    await input.click();
    const list = page.locator('.combobox__list');
    await expect(list).toBeVisible();

    const gap = async () => ((await list.boundingBox())!.y) - (((await input.boundingBox())!.y) + ((await input.boundingBox())!.height));
    const before = await gap();
    await drawer.locator('.modal__body').evaluate((el) => { el.scrollTop += 40; });
    await expect.poll(gap).toBeCloseTo(before, 0);
    // Still the drawer's: one Escape closes the list and leaves the drawer.
    await page.keyboard.press('Escape');
    await expect(list).toHaveCount(0);
    await expect(drawer).toBeVisible();
});
