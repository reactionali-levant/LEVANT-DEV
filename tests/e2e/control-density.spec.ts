import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The density rules, checked rather than eyeballed.
 *
 * The owner's complaint was that the button sizes did not match their content,
 * and the cause was that every action in the product was 44px — a row action
 * and a page's primary action were the same object. The supervising engineer's
 * ruling: compact inside desktop tables, 44px everywhere a finger goes, and no
 * more than one visible action per row.
 *
 * These exist because that is a rule about *relationships between* elements,
 * and no single element looks wrong when it is broken. It only shows up as a
 * table row that is taller than the data in it — which is what a screenshot
 * baseline catches too late and too vaguely to act on.
 */
test.beforeEach(async ({ page }) => {
    await signIn(page, 'admin');
});

test('a table row is not taller than the data in it', async ({ page }) => {
    // The failure this names: three 44px buttons side by side in one cell,
    // which turned the senders row into a toolbar. A row is allowed to be
    // comfortable; it is not allowed to be twice the height of its text.
    await page.goto('/senders');
    await settle(page);

    const rows = page.locator('.admin-table tbody tr');
    const count = await rows.count();
    test.skip(count === 0, 'no senders in this fixture');

    const tall = await page.evaluate(() => {
        const bad: string[] = [];

        for (const row of document.querySelectorAll('.admin-table tbody tr')) {
            const height = row.getBoundingClientRect().height;
            // Two comfortable lines plus padding. Past this and something in
            // the cell is stacking rather than sitting on one line.
            if (height > 96) {
                bad.push(`${Math.round(height)}px: ${(row.textContent ?? '').trim().slice(0, 50)}`);
            }
        }

        return bad;
    });

    expect(tall, `rows taller than their content:\n  ${tall.join('\n  ')}`).toEqual([]);
});

test('a row shows at most one action beside its menu', async ({ page }) => {
    // The engineer's rule, stated as a measurement. Anything beyond the one
    // frequent action belongs in RowOperationsMenu — which is also where
    // destructive actions go, so they cannot be hit while aiming at something
    // else.
    await page.goto('/senders');
    await settle(page);

    const crowded = await page.evaluate(() => {
        const bad: string[] = [];

        for (const cell of document.querySelectorAll('.row-actions')) {
            const buttons = cell.querySelectorAll('.btn').length;
            if (buttons > 1) bad.push(`${buttons} visible buttons in one actions cell`);
        }

        return bad;
    });

    expect(crowded, crowded.join('; ')).toEqual([]);
});

test('a compact button is compact on a mouse and still hittable on a finger', async ({ page }) => {
    // Both halves, because each on its own was already tried and was wrong:
    // 44px everywhere made the tables into toolbars, and 34px everywhere
    // failed the phone viewport inside a minute.
    await page.goto('/senders');
    await settle(page);

    const sizes = await page.evaluate(() => {
        const fine = window.matchMedia('(pointer: fine)').matches;
        const heights: number[] = [];

        for (const button of document.querySelectorAll('.btn-sm')) {
            const box = button.getBoundingClientRect();
            if (box.height > 0) heights.push(box.height);
        }

        return { fine, heights };
    });

    test.skip(sizes.heights.length === 0, 'no compact buttons on screen');

    if (sizes.fine) {
        expect(
            Math.max(...sizes.heights),
            'a compact button is not compact on a precise pointer',
        ).toBeLessThan(44);
    } else {
        expect(
            Math.min(...sizes.heights),
            'a compact button dropped under the 44px touch target',
        ).toBeGreaterThanOrEqual(44);
    }
});

test('the native file input never appears', async ({ page }) => {
    // It cannot be styled — it is drawn by the browser — so the only correct
    // state is hidden, and the only correct *way* to hide it is one that keeps
    // it focusable. `display: none` would take it off the keyboard entirely.
    await page.goto('/tools/accounts');
    await settle(page);

    await page.locator('.accounts-import__summary').click();
    await page.waitForSelector('.file-field');

    const visible = await page.evaluate(() => {
        const bad: string[] = [];

        for (const el of document.querySelectorAll('input[type="file"]')) {
            const box = el.getBoundingClientRect();
            const style = getComputedStyle(el);
            if (box.width > 2 && box.height > 2 && style.visibility !== 'hidden') {
                bad.push(`a file input is ${Math.round(box.width)}×${Math.round(box.height)}px on screen`);
            }
            if (style.display === 'none') {
                bad.push('a file input is display:none, so it cannot be reached by keyboard');
            }
        }

        return bad;
    });

    expect(visible, visible.join('; ')).toEqual([]);
});

test('a long filename does not widen the page', async ({ page }) => {
    // Arbitrary-length data arriving from outside a fixed layout. Asserted at
    // the page, not the element: a cell that grows pushes its neighbours off
    // screen, and the symptom is a horizontal scrollbar rather than a wide box.
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-import__summary').click();
    await page.waitForSelector('.file-field');

    const before = await page.evaluate(() => document.documentElement.scrollWidth);

    await page.setInputFiles('.file-field input[type="file"]', {
        name: 'حسابات-المخزون-الكامل-لشهر-آب-٢٠٢٦-النسخة-النهائية-المعتمدة-من-الإدارة.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from('account_number\nST-1\n'),
    });
    await expect(page.locator('.file-field__name')).toBeVisible();

    const after = await page.evaluate(() => ({
        scroll: document.documentElement.scrollWidth,
        client: document.documentElement.clientWidth,
    }));

    expect(after.scroll, 'a long filename widened the page').toBeLessThanOrEqual(Math.max(before, after.client) + 1);
});

test('a disabled button is disabled, not just styled that way', async ({ page }) => {
    // The looks-broken bug had a twin worth catching: a control that reads as
    // unavailable and still fires. Every one of these must carry the real
    // attribute, or the appearance is a lie.
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-import__summary').click();
    await page.waitForSelector('.file-field');

    const lying = await page.evaluate(() => {
        const bad: string[] = [];

        for (const el of document.querySelectorAll('.btn')) {
            const style = getComputedStyle(el);
            const looksOff = style.cursor === 'not-allowed';
            const reallyOff = el.hasAttribute('disabled') || el.getAttribute('aria-disabled') === 'true';
            if (looksOff && !reallyOff) {
                bad.push(`"${(el.textContent ?? '').trim()}" looks disabled but is not`);
            }
        }

        return bad;
    });

    expect(lying, lying.join('; ')).toEqual([]);
});

test('keyboard focus into the file field is visible on the button', async ({ page }) => {
    // The input is hidden and stays in the tab order, because it is the real
    // control — take it out and a keyboard user cannot open the dialog at all.
    // The cost of that choice is that focus lands on a 1px element, so the
    // ring has to be shown on the button instead. Requested by the supervising
    // engineer before merge, and it is the kind of thing that is only ever
    // found by tabbing.
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-import__summary').click();
    await page.waitForSelector('.file-field');

    // Tabbed to, not focused programmatically. `:focus-visible` is a
    // keyboard heuristic and `.focus()` does not satisfy it — so a test that
    // called it would have measured a state no real user ever reaches, and
    // reported a missing ring that is actually there.
    await page.locator('.accounts-import__summary').focus();
    for (let i = 0; i < 12; i += 1) {
        await page.keyboard.press('Tab');
        const onInput = await page.evaluate(() => {
            const el = document.activeElement as HTMLInputElement | null;

            return el?.tagName === 'INPUT' && el.type === 'file';
        });
        if (onInput) break;
    }

    await expect(page.locator('.file-field input[type="file"]')).toBeFocused();

    const ring = await page.evaluate(() => {
        const pick = document.querySelector('.file-field__pick');
        const box = document.querySelector('.file-field__box');
        if (pick === null || box === null) return null;

        return {
            outline: getComputedStyle(pick).outlineStyle,
            width: parseFloat(getComputedStyle(pick).outlineWidth),
            boxShadow: getComputedStyle(box).boxShadow,
        };
    });

    expect(ring, 'no file field on screen').not.toBeNull();
    expect(ring!.outline, 'focus on the file input is invisible').not.toBe('none');
    expect(ring!.width, 'the focus ring is too thin to see').toBeGreaterThanOrEqual(2);
    expect(ring!.boxShadow, 'the field itself gives no focus cue').not.toBe('none');
});

test('the row operations menu works from the keyboard and closes on Escape', async ({ page }) => {
    await page.goto('/senders');
    await settle(page);

    const trigger = page.locator('.row-menu__trigger, [aria-haspopup="menu"]').first();
    const count = await trigger.count();
    test.skip(count === 0, 'no row menu in this fixture');

    await expect(trigger).toHaveAttribute('aria-expanded', 'false');

    await trigger.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[role="menu"]')).toBeVisible();
    // The state a screen reader reads to know the menu opened at all.
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');

    await page.keyboard.press('Escape');
    await expect(page.locator('[role="menu"]')).toHaveCount(0);
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    // Focus returns to where it came from. Without this the next Tab starts
    // again from the top of the document, which on a long table means finding
    // your place by counting.
    await expect(trigger).toBeFocused();

    // And a click outside closes it too — the other half of the same
    // expectation, and the one people actually use.
    await trigger.click();
    await expect(page.locator('[role="menu"]')).toBeVisible();
    await page.locator('h1').click();
    await expect(page.locator('[role="menu"]')).toHaveCount(0);
});

test('an empty state never shows while the page is still loading', async ({ page }) => {
    // "Nothing here" and "not yet" are different answers, and showing the
    // first while the second is true is how somebody concludes their data is
    // gone. The request is stalled so the loading state is the only state.
    await page.route('**/api/platform/requests*', async () => { /* never resolves */ });

    await page.goto('/requests');
    await page.waitForTimeout(800);

    await expect(page.locator('.empty-state')).toHaveCount(0);
});
