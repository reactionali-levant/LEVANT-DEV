import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * Four screenshots, and only four.
 *
 * The supervising engineer's instruction was explicit: do not build a large
 * baseline now, because the interface is still moving and a suite of forty
 * images that all need regenerating on the next change is a suite people learn
 * to update without looking.
 *
 * These four are the ones that protect the decisions taken in this batch:
 *
 *   accounts   the filter bar and a full table — control alignment and density
 *   senders    the two row shapes — one visible action beside the menu
 *   import     FileField holding a long filename
 *   extensions the rebuilt action row
 *
 * Desktop and tablet only. The tablet project declares `hasTouch`, so it is
 * also the image that proves the compact button goes back to a 44px target
 * where a finger is used.
 *
 * Run against `--update-snapshots` deliberately, never automatically: updating
 * a baseline is a decision somebody should make while looking at the picture.
 */
test.beforeEach(({ }, testInfo) => {
    test.skip(
        !['desktop', 'tablet'].includes(testInfo.project.name),
        'baselines are kept for desktop and tablet only',
    );
});

test.beforeEach(async ({ page }) => {
    await signIn(page, 'admin');
});

/** Everything that would make the same page render two different images. */
async function freeze(page: import('@playwright/test').Page): Promise<void> {
    await page.addStyleTag({
        content: `
            *, *::before, *::after {
                animation-duration: 0s !important;
                transition-duration: 0s !important;
            }
            /* A caret blinking in a focused field is a one-pixel diff that
               fails at random. */
            * { caret-color: transparent !important; }
        `,
    });
    // Manoto loads over the network in dev, and a shot taken mid-swap captures
    // the fallback face and diffs against every stored image.
    await page.evaluate(() => document.fonts.ready);
}

test('accounts: filters and table', async ({ page }) => {
    await page.goto('/tools/accounts');
    await settle(page);
    await freeze(page);

    await expect(page).toHaveScreenshot('accounts.png', { fullPage: false });
});

test('senders: both row shapes', async ({ page }) => {
    await page.goto('/senders');
    await settle(page);
    await freeze(page);

    await expect(page).toHaveScreenshot('senders.png', { fullPage: false });
});

test('import: a file field holding a long name', async ({ page }) => {
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-import__summary').click();
    await page.waitForSelector('.file-field');

    await page.setInputFiles('.file-field input[type="file"]', {
        name: 'حسابات-المخزون-الكامل-لشهر-آب-٢٠٢٦-النسخة-النهائية.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from('account_number\nST-1\n'),
    });
    await expect(page.locator('.file-field__name')).toBeVisible();
    await freeze(page);

    await expect(page.locator('.accounts-import')).toHaveScreenshot('import-panel.png');
});

test('extensions: the action row', async ({ page }) => {
    await page.goto('/extensions');
    await settle(page);
    await freeze(page);

    await expect(page).toHaveScreenshot('extensions.png', { fullPage: false });
});
