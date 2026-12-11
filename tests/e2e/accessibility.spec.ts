import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * An accessibility smoke pass, required by the supervising engineer after 43
 * native `<select>` elements were replaced with a custom listbox.
 *
 * His reasoning, and it is right: the keyboard tests prove the arrows move a
 * highlight. They prove nothing about whether a screen reader can tell what
 * the control is, what it currently holds, or that a list opened underneath
 * it. Those are ARIA facts, and the only cheap way to check them across a
 * whole page is a rules engine.
 *
 * Deliberately narrow. This is a smoke test, not a WCAG audit: it runs the
 * serious rule sets on the two shapes that changed — a long form full of the
 * new control, and a table with one inside a row — and fails on violations
 * that would make the control unusable rather than imperfect.
 *
 * A page is checked in BOTH states, closed and open. Almost every real defect
 * in a custom listbox lives in the open state, and a scan that only ever sees
 * it closed is measuring the trigger and calling it the component.
 */
const RULES = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

/** Rule ids reported as a single readable line, so a failure is actionable. */
function describe(violations: Array<{ id: string; help: string; nodes: unknown[] }>): string {
    return violations
        .map((v) => `${v.id} (${v.nodes.length}×): ${v.help}`)
        .join('\n  ');
}

test.beforeEach(async ({ page }) => {
    await signIn(page, 'admin');
});

test('the accounts page passes an accessibility scan, dropdown closed and open', async ({ page }) => {
    await page.goto('/tools/accounts');
    await settle(page);

    const closed = await new AxeBuilder({ page }).withTags(RULES).analyze();
    expect(closed.violations, `closed:\n  ${describe(closed.violations)}`).toEqual([]);

    // The state that matters. A listbox that announces nothing while open is
    // the failure mode the arrow-key tests cannot see.
    await page.locator('.accounts-filters .sel__trigger').first().click();
    await page.waitForSelector('.sel__list');

    const open = await new AxeBuilder({ page }).withTags(RULES).analyze();
    expect(open.violations, `open:\n  ${describe(open.violations)}`).toEqual([]);
});

test('a table containing the custom dropdown passes a scan', async ({ page }) => {
    // The harder placement: the control inside a row, where its popup is
    // portalled out of a scrolling ancestor and its labelling has to survive
    // being separated from the cell it belongs to.
    await page.goto('/senders');
    await settle(page);

    const results = await new AxeBuilder({ page }).withTags(RULES).analyze();

    expect(results.violations, describe(results.violations)).toEqual([]);

    /*
     * And the multi-select popover, open.
     *
     * Same reasoning as the listbox above: the state that matters is the open
     * one. This layer holds a search box and a set of checkboxes, portalled to
     * the body and therefore detached from the field that names it — so the
     * naming has to be carried explicitly, and nothing but a rules engine
     * checks that cheaply.
     */
    await page.locator('.sel__trigger:not([disabled]):visible').first().click();
    await page.locator('.sel__list .sel__option').nth(1).click();
    await settle(page);
    await page.locator('.msel__trigger:not([disabled])').first().click();
    await expect(page.locator('.msel__panel')).toBeVisible();

    const open = await new AxeBuilder({ page }).withTags(RULES).analyze();

    expect(open.violations, `picker open:\n  ${describe(open.violations)}`).toEqual([]);
});

test('the long form on the request page passes a scan', async ({ page }) => {
    await page.goto('/hierarchy/entities');
    await settle(page);

    const results = await new AxeBuilder({ page }).withTags(RULES).analyze();

    expect(results.violations, describe(results.violations)).toEqual([]);
});

test('the sign-in screen passes a scan', async ({ page, context }) => {
    // Rebuilt this week, and the one page every user meets before they have
    // any way to ask for help.
    await context.clearCookies();
    await page.goto('/login');
    await page.waitForLoadState('networkidle');

    const results = await new AxeBuilder({ page }).withTags(RULES).analyze();

    expect(results.violations, describe(results.violations)).toEqual([]);
});
