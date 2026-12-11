import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * Selecting rows of the accounts table by the target a person aims at.
 *
 * The box stays compact; the label wrapping it is the target (ui-invariants: a
 * checkbox's label is what has to be big enough to press). These prove the
 * label really is the box: a click on its padding — well away from the box —
 * selects, Shift on that click still extends a range (the box's own onClick
 * reads it from the click the label forwards), and the page box keeps its
 * three states.
 *
 * One test and one sign-in on purpose: a two-factor code is single-use per
 * thirty-second step, and every extra sign-in here is another chance to hit it.
 */
test('a click on the label selects, Shift extends the range, and the page box takes all and none', async ({ page }) => {
    await signIn(page);
    await page.goto('/tools/accounts');
    await settle(page);

    const rows = page.locator('.accounts-table tbody tr');
    const targets = page.locator('.accounts-table tbody .accounts-select-target');
    await expect(targets.first()).toBeVisible();
    expect(await rows.count()).toBeGreaterThanOrEqual(5);

    /** The label's corner: inside the target, outside the 17px box. */
    async function clickCorner(index: number, modifiers: Array<'Shift'> = []): Promise<void> {
        const target = targets.nth(index);
        const box = await target.boundingBox();
        expect(box, 'the target has no box').not.toBeNull();
        expect(box!.height, 'the target is shorter than the 32px rule').toBeGreaterThanOrEqual(32);
        const input = await target.locator('input').boundingBox();
        const corner = { x: 2, y: 2 };
        expect(
            corner.x + box!.x < input!.x || corner.y + box!.y < input!.y,
            'the corner is on the box itself, so this would prove nothing about the label',
        ).toBe(true);
        await target.click({ position: corner, modifiers });
    }

    // A plain click on the label selects one row.
    await clickCorner(0);
    await expect(rows.nth(0)).toHaveAttribute('aria-selected', 'true');
    await expect(rows.nth(1)).toHaveAttribute('aria-selected', 'false');

    // Shift on the label extends the range from the anchor — the click the
    // label forwards carries Shift into the box's onClick.
    await clickCorner(3, ['Shift']);
    for (const index of [0, 1, 2, 3]) {
        await expect(rows.nth(index)).toHaveAttribute('aria-selected', 'true');
    }
    await expect(rows.nth(4)).toHaveAttribute('aria-selected', 'false');

    // The page box: partial is indeterminate; its label takes the page, then none.
    const pageBox = page.locator('.accounts-table thead .accounts-select');
    const pageTarget = page.locator('.accounts-table thead .accounts-select-target');
    expect(await pageBox.evaluate((el) => (el as HTMLInputElement).indeterminate)).toBe(true);
    expect((await pageTarget.boundingBox())!.height).toBeGreaterThanOrEqual(32);

    await pageTarget.click({ position: { x: 2, y: 2 } });
    await expect(pageBox).toBeChecked();
    expect(await pageBox.evaluate((el) => (el as HTMLInputElement).indeterminate)).toBe(false);
    await expect(page.locator('.accounts-table tbody tr[aria-selected="true"]')).toHaveCount(await rows.count());

    await pageTarget.click({ position: { x: 2, y: 2 } });
    await expect(pageBox).not.toBeChecked();
    await expect(page.locator('.accounts-table tbody tr[aria-selected="true"]')).toHaveCount(0);

    // A click on the box itself is decided once — by the box; the label
    // ignores the click that bubbles up to it — and Shift on the box still
    // extends a range.
    const boxOf = (index: number) => targets.nth(index).locator('input');
    await boxOf(5).click();
    await expect(rows.nth(5)).toHaveAttribute('aria-selected', 'true');
    await boxOf(5).click();
    await expect(rows.nth(5)).toHaveAttribute('aria-selected', 'false');
    await boxOf(5).click();
    await boxOf(7).click({ modifiers: ['Shift'] });
    for (const index of [5, 6, 7]) {
        await expect(rows.nth(index)).toHaveAttribute('aria-selected', 'true');
    }
    await expect(page.locator('.accounts-table tbody tr[aria-selected="true"]')).toHaveCount(3);

    // One name each, the box's own: the label adds no words of its own.
    await expect(pageBox).toHaveAccessibleName('تحديد كل الحسابات في هذه الصفحة');
    const firstNumber = (await rows.nth(0).locator('.accounts-table__number bdi.accounts-mono').innerText()).trim();
    await expect(targets.first().locator('input')).toHaveAccessibleName(`تحديد الحساب ${firstNumber}`);
    expect((await targets.first().innerText()).trim()).toBe('');

    // And the sort button beside the page box is not part of its target.
    const sort = page.locator('.accounts-table thead .accounts-table__identity-head button');
    if (await sort.count() > 0) {
        expect(await sort.first().evaluate((el) => el.closest('label') === null)).toBe(true);
    }
});
