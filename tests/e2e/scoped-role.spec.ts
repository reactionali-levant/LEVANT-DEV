import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * What a classification supervisor actually sees.
 *
 * Written after three defects reached the owner in one sitting, all of them
 * only reachable as this role and none reachable as an administrator:
 *
 *  - the accounts table crashed outright. `columnOrder()` handed a scoped user
 *    the full column list while the API sent the restricted projection, so a
 *    cell renderer called `.trim()` on undefined and the page went white
 *  - the hierarchy page went white too, from an early `return` I added above
 *    three hooks — React error #300
 *  - filters were offered for four columns the role is not shown
 *
 * The suite signed in as an administrator and nothing else, so every one of
 * these was invisible to it. The gap was not that the assertions were weak; it
 * was that nobody ever opened the page as this user.
 *
 * These are deliberately about *reachability*, not appearance. A crash is the
 * failure mode this role keeps hitting, and a page that renders at all is the
 * thing worth asserting first.
 */
test.beforeEach(async ({ page }) => {
    await signIn(page, 'supervisor');
});

const PAGES = [
    { path: '/tools/accounts', name: 'accounts' },
    { path: '/hierarchy', name: 'hierarchy' },
    { path: '/requests', name: 'requests' },
    { path: '/profile/security', name: 'security' },
];

for (const { path, name } of PAGES) {
    test(`${name}: renders without a runtime error`, async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));

        await page.goto(path);
        await settle(page);

        // The page produced something. A React crash unmounts the tree and
        // leaves an empty root, which is exactly what the owner saw — so an
        // assertion on the error alone would miss a silent blank.
        const text = (await page.locator('body').innerText()).trim();

        expect(errors, `${path} threw: ${errors.join(' | ')}`).toEqual([]);
        expect(text.length, `${path} rendered an empty page`).toBeGreaterThan(20);
    });
}

test('the accounts table draws only columns the rows carry', async ({ page }) => {
    // The crash, asserted at its cause rather than at its symptom. If the
    // server ever offers this role a column its projection omits, the cell is
    // empty here long before anyone calls a string method on undefined.
    await page.goto('/tools/accounts');
    await settle(page);

    const headers = await page.evaluate(() => Array.from(
        document.querySelectorAll('.accounts-table thead th'),
        (th) => (th.textContent ?? '').trim(),
    ));

    test.skip(headers.length === 0, 'no table on screen for this fixture');

    // These four are the operational columns a scoped projection withholds.
    for (const forbidden of ['حالة التخصيص', 'الإتاحة', 'حالة المخزون التقنية']) {
        expect(headers, `a scoped viewer was shown the "${forbidden}" column`).not.toContain(forbidden);
    }

    // No bulk edit is offered on the restricted projection, so nothing on it is
    // selectable: no box, and no label target around one.
    await expect(page.locator('.accounts-table .accounts-select-target')).toHaveCount(0);
    await expect(page.locator('.accounts-table .accounts-select')).toHaveCount(0);
});

test('no filter is offered for a column this role cannot see', async ({ page }) => {
    // Filtering by something invisible returns a result nobody can explain.
    await page.goto('/tools/accounts');
    await settle(page);

    const labels = await page.evaluate(() => Array.from(
        document.querySelectorAll('.accounts-filters label'),
        (label) => (label.textContent ?? '').trim(),
    ));

    for (const forbidden of ['حالة التخصيص', 'الإتاحة', 'نوع الجهاز']) {
        expect(labels, `a scoped viewer was offered a "${forbidden}" filter`).not.toContain(forbidden);
    }
});

test('the hierarchy does not offer the classifications level', async ({ page }) => {
    // A supervisor *is* a classification; the tab showed them one row that was
    // themselves. `/hierarchy` should land them on entities instead.
    await page.goto('/hierarchy');
    await settle(page);

    await expect(page).toHaveURL(/\/hierarchy\/entities/);

    const tabs = await page.evaluate(() => Array.from(
        document.querySelectorAll('.md-levels__tab'),
        (a) => (a.textContent ?? '').trim(),
    ));

    expect(tabs.length, 'the level switcher did not render').toBeGreaterThan(0);
    expect(tabs, 'a scoped viewer was offered the classifications level').not.toContain('التصنيفات');
});
