import { expect, test, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * Dropdowns, as fingers and mice actually use them.
 *
 * Two separate defects lived here, and neither was visual — which is why a
 * suite that measured and photographed these controls had been passing over
 * both of them.
 *
 * The searchable list committed on `pointerdown`, so on a phone the first row
 * the finger touched was chosen and the list shut: the hierarchy filter could
 * not be scrolled at all, and it answered a scroll by picking a branch nobody
 * asked for. The plain list committed on `pointerup`, which unmounted it before
 * the browser had finished the tap — and a touch screen finishes one by
 * hit-testing the point again, so the click landed on whatever had been behind
 * the list and one tap both chose a value and opened an unrelated dropdown.
 *
 * A mouse shows neither. Its click is derived from its own mousedown and
 * mouseup targets and is not dispatched when they disagree, so the ghost click
 * has nowhere to land. That asymmetry is the reason these need real touch
 * input: a dispatched React event would exercise the handler and prove nothing
 * about the gesture, which is the entire bug.
 */

/** A finger press, drag and release, as trusted input. */
async function touchDrag(
    page: Page,
    from: { x: number; y: number },
    to: { x: number; y: number },
): Promise<void> {
    const cdp = await page.context().newCDPSession(page);
    const touch = (x: number, y: number) => [{ x, y, radiusX: 12, radiusY: 12, force: 1 }];

    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: touch(from.x, from.y) });
    // Several moves, because one long jump can be treated as a fling rather
    // than a drag, and a real finger never teleports.
    for (let step = 1; step <= 6; step += 1) {
        await cdp.send('Input.dispatchTouchEvent', {
            type: 'touchMove',
            touchPoints: touch(
                from.x + ((to.x - from.x) * step) / 6,
                from.y + ((to.y - from.y) * step) / 6,
            ),
        });
        await page.waitForTimeout(16);
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
}

const needsTouch = () => test.info().project.use.hasTouch !== true;

/** The Select with the most rows, opened. Visible only — the narrow layouts hide some. */
async function openLongestSelect(page: Page): Promise<number> {
    const triggers = page.locator('.sel__trigger:not([disabled]):visible');
    const count = await triggers.count();
    expect(count, 'no Select on the accounts page').toBeGreaterThan(0);

    let best = { index: 0, rows: 0 };
    for (let i = 0; i < count; i += 1) {
        await triggers.nth(i).click();
        const rows = await page.locator('.sel__list .sel__option').count();
        if (rows > best.rows) best = { index: i, rows };
        await page.keyboard.press('Escape');
    }

    expect(best.rows, 'no Select with more than one row in the fixture').toBeGreaterThan(1);
    await triggers.nth(best.index).click();
    await expect(page.locator('.sel__list')).toBeVisible();

    return best.index;
}

test.describe('the plain dropdown', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto('/tools/accounts');
        await settle(page);
    });

    test('a tap chooses the row and touches nothing behind it', async ({ page }) => {
        test.skip(needsTouch(), 'the tap-through only exists on a touch screen');

        const index = await openLongestSelect(page);
        const trigger = page.locator('.sel__trigger:not([disabled]):visible').nth(index);

        const option = page.locator('.sel__list .sel__option').nth(2);
        const wanted = (await option.innerText()).trim();
        const box = (await option.boundingBox())!;
        await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);

        await expect(trigger, 'the tap did not choose the row it landed on').toContainText(wanted);
        // The real damage: the list closed on pointerup, the browser then
        // hit-tested the same point and clicked whatever had been underneath —
        // which on this page is another dropdown's trigger.
        await expect(
            page.locator('[aria-expanded="true"]'),
            'the tap went through the list and opened something behind it',
        ).toHaveCount(0);
    });

    test('a mouse still chooses a row', async ({ page }) => {
        // The control. Without it, a list that had stopped committing entirely
        // would satisfy every assertion above.
        const index = await openLongestSelect(page);
        const trigger = page.locator('.sel__trigger:not([disabled]):visible').nth(index);

        const option = page.locator('.sel__list .sel__option').nth(2);
        const wanted = (await option.innerText()).trim();
        await option.click();

        await expect(trigger).toContainText(wanted);
        await expect(page.locator('.sel__list')).toHaveCount(0);
    });

    test('a wheel inside the list keeps it open', async ({ page }) => {
        await openLongestSelect(page);

        const list = page.locator('.sel__list');
        const box = (await list.boundingBox())!;
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await page.mouse.wheel(0, 200);

        await expect(list, 'the dropdown closed on a wheel scroll').toBeVisible();
    });

    test('a click outside closes it, and so does Escape', async ({ page }) => {
        await openLongestSelect(page);
        await page.locator('h1').first().click();
        await expect(page.locator('.sel__list')).toHaveCount(0);

        await openLongestSelect(page);
        await page.keyboard.press('Escape');
        await expect(page.locator('.sel__list')).toHaveCount(0);
    });

    test('the open list is bounded and scrolls inside itself', async ({ page }) => {
        await openLongestSelect(page);

        const metrics = await page.evaluate(() => {
            const list = document.querySelector('.sel__list');
            if (list === null) return null;
            const style = getComputedStyle(list);

            return {
                height: list.getBoundingClientRect().height,
                viewport: window.innerHeight,
                overflowY: style.overflowY,
                position: style.position,
            };
        });

        expect(metrics).not.toBeNull();
        expect(metrics!.overflowY, 'the list cannot scroll inside itself').toMatch(/auto|scroll/);
        expect(metrics!.position, 'the list is not floating above the page').toBe('fixed');
        expect(
            metrics!.height,
            'the open list is taller than the screen, so it cannot be used near the bottom',
        ).toBeLessThanOrEqual(metrics!.viewport);
    });
});

/**
 * The searchable list, which is the one in the Accounts hierarchy filters and
 * in the account drawer. Its options come from the fixture's branches, so there
 * are enough of them for the list to actually scroll.
 */
async function openEntityCombobox(page: Page): Promise<void> {
    const enabled = () => page.locator('.combobox input[role="combobox"]:not([disabled])');

    // Classification first: the entity list stays disabled until one is chosen.
    await enabled().first().click();
    await page.waitForSelector('.combobox__list');
    await page.locator('.combobox__option').first().click();
    await settle(page);

    await enabled().nth(1).click();
    await page.waitForSelector('.combobox__list');
    await page.locator('.combobox__list').scrollIntoViewIfNeeded();

    const rows = await page.locator('.combobox__option').count();
    expect(rows, 'not enough branches in the fixture for the list to scroll').toBeGreaterThan(8);
}

test.describe('the searchable dropdown', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto('/tools/accounts');
        await settle(page);
    });

    test('a finger drag scrolls the list instead of choosing a row', async ({ page }) => {
        test.skip(needsTouch(), 'a drag needs a touch screen');

        await openEntityCombobox(page);
        const input = page.locator('.combobox input[role="combobox"]').nth(1);
        const before = await input.inputValue();

        const list = page.locator('.combobox__list');
        const box = (await list.boundingBox())!;
        // Down on a row, up towards the top: the gesture for seeing further down.
        const start = (await page.locator('.combobox__option').nth(4).boundingBox())!;
        await touchDrag(
            page,
            { x: start.x + start.width / 2, y: start.y + start.height / 2 },
            { x: start.x + start.width / 2, y: box.y + 14 },
        );

        await expect(list, 'the list closed while it was being scrolled').toBeVisible();
        expect(await list.evaluate((el) => el.scrollTop), 'the list did not scroll').toBeGreaterThan(0);
        expect(await input.inputValue(), 'dragging to scroll chose a branch').toBe(before);
    });

    test('a tap still chooses a row', async ({ page }) => {
        test.skip(needsTouch(), 'a tap needs a touch screen');

        await openEntityCombobox(page);
        const input = page.locator('.combobox input[role="combobox"]').nth(1);

        const option = page.locator('.combobox__option').nth(1);
        const wanted = (await option.innerText()).trim();
        const box = (await option.boundingBox())!;
        await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);

        await expect(input).toHaveValue(wanted);
        await expect(page.locator('.combobox__list')).toHaveCount(0);
    });

    test('a mouse still chooses a row, and the caret stays in the search box', async ({ page }) => {
        await openEntityCombobox(page);
        const input = page.locator('.combobox input[role="combobox"]').nth(1);

        const option = page.locator('.combobox__option').nth(1);
        const wanted = (await option.innerText()).trim();
        await option.click();

        await expect(input).toHaveValue(wanted);
        await expect(page.locator('.combobox__list')).toHaveCount(0);
        await expect(input, 'picking with a mouse pulled focus out of the field').toBeFocused();
    });
});

/**
 * The senders entity picker: several branches, chosen from a popover.
 *
 * Multi-select, deliberately — a sender may cover more than one branch, and the
 * grant model says so. That is why this is not a `Select`: choosing here is
 * repeated, so the layer stays open across selections and shuts only on a real
 * outside pointer, on Escape, or on Done.
 */
const picker = () => '.msel';

const trigger = (page: Page) => page.locator('.msel__trigger:not([disabled])').first();

async function open(page: Page): Promise<void> {
    await trigger(page).click();
    await expect(page.locator('.msel__panel')).toBeVisible();
}

const pageHeight = (page: Page) => page.evaluate(() => document.documentElement.scrollHeight);

/** What the closed control says, which is how a choice shows without opening it. */
const summary = async (page: Page) => (await trigger(page).innerText()).trim();

const labelOf = async (page: Page, index: number) => (
    await page.locator('.msel__option-label').nth(index).innerText()
).trim();

test.describe('the senders entity picker', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'admin');
        await page.goto('/senders');
        await settle(page);

        // The branches only exist once a classification is chosen.
        await page.locator('.sel__trigger:not([disabled]):visible').first().click();
        await page.locator('.sel__list .sel__option').nth(1).click();
        await settle(page);
        await expect(page.locator(picker())).toBeVisible();
    });

    test('it is closed and compact, with no options on the page', async ({ page }) => {
        // The defect this replaced: every branch in the classification was
        // rendered inline and permanently, so the page carried the whole list
        // whether or not anybody was choosing. Bounding that list fixed its
        // height and left the same wrong control on the page.
        await expect(trigger(page)).toBeVisible();
        await expect(page.locator('.msel__panel')).toHaveCount(0);
        await expect(
            page.locator('.msel__option input[type="checkbox"]'),
            'the options are on the page before anybody opened the picker',
        ).toHaveCount(0);
    });

    test('opening it shows the branches, in a layer rather than in the page', async ({ page }) => {
        const before = await pageHeight(page);
        await open(page);

        const boxes = page.locator('.msel__option input[type="checkbox"]');
        expect(await boxes.count(), 'not enough branches to be worth a popover').toBeGreaterThan(8);

        const metrics = await page.evaluate(() => {
            const panel = document.querySelector('.msel__panel')!;
            const options = document.querySelector('.msel__options')!;

            return {
                position: getComputedStyle(panel).position,
                portalled: panel.parentElement === document.body,
                panelHeight: panel.getBoundingClientRect().height,
                viewport: window.innerHeight,
                overflowY: getComputedStyle(options).overflowY,
                clipped: options.scrollHeight > options.clientHeight,
            };
        });

        expect(metrics.position, 'the options are in normal flow, not a layer').toBe('fixed');
        expect(metrics.portalled, 'the layer is not portalled out of the form').toBe(true);
        expect(metrics.overflowY, 'the option list cannot scroll inside itself').toMatch(/auto|scroll/);
        expect(metrics.clipped, 'nothing is being clipped, so boundedness proves nothing').toBe(true);
        expect(metrics.panelHeight, 'the layer is taller than the screen').toBeLessThanOrEqual(metrics.viewport);

        // The whole point: the document is the same height with the picker open.
        expect(
            Math.abs((await pageHeight(page)) - before),
            'opening the picker grew the page',
        ).toBeLessThanOrEqual(2);
    });

    test('a finger drag scrolls the options instead of choosing one', async ({ page }) => {
        test.skip(needsTouch(), 'a drag needs a touch screen');

        await open(page);
        const before = await summary(page);

        const list = page.locator('.msel__options');
        const box = (await list.boundingBox())!;
        await touchDrag(
            page,
            { x: box.x + box.width / 2, y: box.y + box.height - 12 },
            { x: box.x + box.width / 2, y: box.y + 12 },
        );

        await expect(page.locator('.msel__panel'), 'the picker closed while being scrolled').toBeVisible();
        expect(await list.evaluate((el) => el.scrollTop), 'the options did not scroll').toBeGreaterThan(0);
        expect(await summary(page), 'dragging to scroll chose a branch').toBe(before);
    });

    test('two branches can be chosen, and both survive closing and reopening', async ({ page }) => {
        await open(page);
        const boxes = page.locator('.msel__option input[type="checkbox"]');

        const first = await labelOf(page, 0);
        const second = await labelOf(page, 1);
        await boxes.nth(0).check();
        // Still open: choosing several is the entire reason this control exists.
        await expect(page.locator('.msel__panel'), 'the picker closed after one choice').toBeVisible();
        await boxes.nth(1).check();

        await expect(boxes.nth(0), 'the second choice discarded the first').toBeChecked();
        await expect(boxes.nth(1)).toBeChecked();

        await page.keyboard.press('Escape');
        await expect(page.locator('.msel__panel')).toHaveCount(0);

        // Both are named on the page, outside the layer that chose them.
        await expect(page.locator('.token-list--chosen')).toContainText(first);
        await expect(page.locator('.token-list--chosen')).toContainText(second);

        await open(page);
        await expect(page.locator('.msel__option input[type="checkbox"]').nth(0)).toBeChecked();
        await expect(page.locator('.msel__option input[type="checkbox"]').nth(1)).toBeChecked();
    });

    test('the search inside the popover narrows the branches', async ({ page }) => {
        await open(page);
        const boxes = page.locator('.msel__option input[type="checkbox"]');
        const all = await boxes.count();
        const wanted = await labelOf(page, 2);

        await page.locator('.msel__search').fill(wanted);

        await expect(page.locator('.msel__panel'), 'typing closed the picker').toBeVisible();
        const narrowed = await boxes.count();
        expect(narrowed, 'the search did not narrow anything').toBeLessThan(all);
        expect(narrowed).toBeGreaterThan(0);
        await expect(page.locator('.msel__option-label').first()).toContainText(wanted);
    });

    test('a click outside closes it, and so does Escape', async ({ page }) => {
        await open(page);
        await page.locator('h1').first().click();
        await expect(page.locator('.msel__panel')).toHaveCount(0);

        await open(page);
        await page.keyboard.press('Escape');
        await expect(page.locator('.msel__panel')).toHaveCount(0);
        await expect(trigger(page), 'Escape dropped focus instead of returning it').toBeFocused();
    });
});
