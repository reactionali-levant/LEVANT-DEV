import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The interface defects that count as blockers, asserted rather than looked at.
 *
 * These are the reviewer's list, and the reason they come before any screenshot
 * is that a screenshot cannot tell you a page scrolls sideways or that a label
 * is a raw translation key — it records that the page looked like it did last
 * time, which is a different and much weaker claim.
 *
 * Every case runs at all four viewports. Most of what is checked here is only
 * broken at one of them, and which one is not guessable: a table that is fine on
 * a desktop is the thing that pushes a phone into horizontal scroll.
 */

/** The pages a signed-in administrator meets first. */
const PAGES = [
    { path: '/dashboard', name: 'dashboard' },
    { path: '/tools/accounts', name: 'accounts' },
    { path: '/requests', name: 'requests' },
    { path: '/hierarchy', name: 'hierarchy' },
    { path: '/profile/security', name: 'security' },
];

test.beforeEach(async ({ page }) => {
    await signIn(page);
});

for (const { path, name } of PAGES) {
    test(`${name}: the page itself does not scroll sideways`, async ({ page }) => {
        await page.goto(path);
        await settle(page);

        // The blocker, stated exactly. A table may scroll inside its own
        // container — that is the design — but the document must not, because a
        // page that slides under the thumb makes every fixed element unreachable
        // and there is no affordance saying it moved.
        const overflow = await page.evaluate(() => ({
            scrollWidth: document.documentElement.scrollWidth,
            clientWidth: document.documentElement.clientWidth,
        }));

        expect(
            overflow.scrollWidth,
            `the document is ${overflow.scrollWidth - overflow.clientWidth}px wider than the viewport`,
        ).toBeLessThanOrEqual(overflow.clientWidth + 1);
    });

    test(`${name}: no raw translation key reached the screen`, async ({ page }) => {
        await page.goto(path);
        await settle(page);

        // `nav_senders` shipped to the owner's screen once. The generalisation
        // is that any lower_snake_case token that looks like one of our keys is
        // a missing label, and the operator reads it as a defect in the product
        // rather than a missing string.
        const text = (await page.locator('body').innerText()) ?? '';
        const suspects = text.match(/\b(nav|smart_import|allocation|reason|intake)_[a-z0-9_]{3,}\b/g);

        expect(suspects ?? [], `raw keys on ${path}: ${(suspects ?? []).join(', ')}`).toEqual([]);
    });

    test(`${name}: interactive controls are big enough to hit`, async ({ page }) => {
        await page.goto(path);
        await settle(page);

        // 44px is the smallest target a finger hits reliably, and these pages
        // are used on a tablet in the field. Hidden and zero-size elements are
        // skipped — an element that is not on the screen is not a target.
        //
        // The floor is conditional now, on the supervising engineer's ruling.
        // A mouse does not need 44px, and demanding it everywhere is what put
        // three full-height buttons in one table cell and turned the row into
        // a toolbar. So: 44px wherever a finger is used, and a lower floor on
        // a precise pointer — low enough to allow a deliberate compact action,
        // high enough that nothing has quietly shrunk to unusable.
        //
        // The two small projects declare `hasTouch`, which is what makes this
        // branch real rather than theoretical.
        const undersized = await page.evaluate(() => {
            const bad: string[] = [];
            const floor = window.matchMedia('(pointer: coarse)').matches ? 44 : 32;

            for (const el of document.querySelectorAll('button, select, input:not([type=hidden]), a[href]')) {
                const rect = el.getBoundingClientRect();
                if (rect.width === 0 || rect.height === 0) continue;

                // Inline links inside a sentence are text, not targets, and
                // padding them to 44px would break the paragraph.
                const inParagraph = el.tagName === 'A' && el.closest('p, li, td') !== null;
                if (inParagraph) continue;

                // A checkbox is 13px by design and is not the target — its
                // label is, and the label is what a finger lands on. Demanding
                // 44px here would produce a checkbox the size of a button,
                // which is not what anybody wants. Checked separately below.
                const type = (el as HTMLInputElement).type;
                if (el.tagName === 'INPUT' && (type === 'checkbox' || type === 'radio')) continue;

                // A visually-hidden control is not a target either — its
                // visible label is, and the label is what a finger lands on.
                // The file input works exactly this way: hidden at 1px so the
                // browser's own unstyleable button never renders, still in the
                // tab order, and operated through the label beside it.
                if (el.closest('.sr-only') !== null || el.classList.contains('sr-only')) continue;

                if (rect.height < floor) {
                    bad.push(`${el.tagName.toLowerCase()}"${(el.textContent ?? '').trim().slice(0, 24)}" ${Math.round(rect.height)}px (floor ${floor}px)`);
                }
            }

            return bad;
        });

        expect(undersized, `undersized controls on ${path}:\n  ${undersized.join('\n  ')}`).toEqual([]);
    });
}

test('a checkbox has a label big enough to press', async ({ page }) => {
    // The other half of the size rule. The box itself stays small; what has to
    // be reachable is the label wrapping it, which is where people actually aim.
    await page.goto('/tools/accounts');
    await settle(page);

    const unreachable = await page.evaluate(() => {
        const bad: string[] = [];

        for (const el of document.querySelectorAll('input[type=checkbox], input[type=radio]')) {
            const box = el.getBoundingClientRect();
            if (box.width === 0) continue;

            const label = el.closest('label') ?? document.querySelector(`label[for="${el.id}"]`);
            const target = (label ?? el).getBoundingClientRect();

            if (target.height < 32) {
                bad.push(`"${(label?.textContent ?? '').trim().slice(0, 24)}" ${Math.round(target.height)}px`);
            }
        }

        return bad;
    });

    expect(unreachable, 'checkbox targets too small: ' + unreachable.join(', ')).toEqual([]);
});

test('a dropdown does not clip its Arabic option text', async ({ page }) => {
    // The complaint that started all of this. A native select rendered the
    // system arrow on the right; the interface is right-to-left, so the arrow
    // sat on the reading edge and long Arabic labels ran underneath it.
    //
    // The control is a listbox now rather than a `<select>`, and this test was
    // rewritten with it — pointed at `select`, it found nothing, skipped, and
    // reported a pass while measuring no part of the interface at all.
    //
    // Measured rather than eyeballed, on both halves: the chosen value inside
    // the closed trigger, and every row of the open list.
    await page.goto('/tools/accounts');
    await settle(page);

    const triggers = page.locator('.accounts-filters .sel__trigger');
    const count = await triggers.count();
    expect(count, 'no dropdown on the accounts page — the selector is stale').toBeGreaterThan(0);

    await triggers.first().click();
    await page.waitForSelector('.sel__list');

    const clipped = await page.evaluate(() => {
        const bad: string[] = [];

        const fits = (el: Element, what: string) => {
            const style = getComputedStyle(el);
            const padStart = parseFloat(style.paddingInlineStart) || 0;
            const padEnd = parseFloat(style.paddingInlineEnd) || 0;
            const content = el.getBoundingClientRect().width - padStart - padEnd;
            // scrollWidth exceeds clientWidth exactly when the text is being
            // cut off by the ellipsis, which is the state to catch.
            if (el.scrollWidth > Math.ceil(content) + 1) {
                bad.push(`${what}: "${(el.textContent ?? '').trim()}" needs ${el.scrollWidth}px, has ${Math.round(content)}px`);
            }
        };

        for (const el of document.querySelectorAll('.sel__value')) fits(el, 'closed value');
        for (const el of document.querySelectorAll('.sel__option-label')) fits(el, 'option');

        return bad;
    });

    expect(clipped, `clipped dropdown text:\n  ${clipped.join('\n  ')}`).toEqual([]);
});

test('a dropdown opens where it can actually be read', async ({ page }) => {
    // The list is `position: fixed` and rendered through a portal, because an
    // absolutely-positioned one is clipped by the nearest scrolling ancestor —
    // and one of these lives inside a table wrapper, where it would have
    // opened into a sliver. Asserted because that failure looks like the
    // dropdown "not working" rather than like a layout bug.
    await page.goto('/tools/accounts');
    await settle(page);

    await page.locator('.accounts-filters .sel__trigger').first().click();
    const list = page.locator('.sel__list');
    await list.waitFor();

    const box = await list.boundingBox();
    expect(box, 'the open list has no box').not.toBeNull();

    const viewport = page.viewportSize();
    expect(box!.height, 'the list opened with no usable height').toBeGreaterThan(60);
    expect(box!.x, 'the list opened off the start edge').toBeGreaterThanOrEqual(0);
    expect(box!.x + box!.width, 'the list opened past the end edge').toBeLessThanOrEqual(viewport!.width + 1);
});

test('a dropdown can be driven from the keyboard alone', async ({ page }) => {
    // The one real cost of replacing a native control: everything the browser
    // was doing for free has to be reimplemented, and none of it is visible
    // until somebody without a mouse tries to use it.
    await page.goto('/tools/accounts');
    await settle(page);

    const trigger = page.locator('.accounts-filters .sel__trigger').first();
    await trigger.focus();

    // Opens on ArrowDown, the way a native select does.
    await page.keyboard.press('ArrowDown');
    await expect(page.locator('.sel__list')).toBeVisible();
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');

    // Moves, and says which row it is on — this is the only thing a screen
    // reader has to go on.
    await page.keyboard.press('ArrowDown');
    const active = await trigger.getAttribute('aria-activedescendant');
    expect(active, 'nothing is marked active while the list is open').not.toBeNull();

    // Chooses, closes, and returns focus to the trigger. A control that drops
    // focus on the body sends the next Tab back to the top of the page.
    await page.keyboard.press('Enter');
    await expect(page.locator('.sel__list')).toHaveCount(0);
    await expect(trigger).toBeFocused();

    // Escape closes without choosing.
    const before = await trigger.textContent();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Escape');
    await expect(page.locator('.sel__list')).toHaveCount(0);
    expect(await trigger.textContent(), 'Escape changed the value').toBe(before);
});

test('every control on a page is the same shape', async ({ page }) => {
    // The owner asked for this directly, twice. It was a real split: height,
    // radius and border came from a `.field` wrapper, so a dropdown in a table
    // row got the chevron and nothing else — same arrow, square corners,
    // browser height. Invisible as a cause, obvious as a symptom.
    //
    // Widened from dropdowns to every text-entry control, because the second
    // complaint was that the fields did not line up with them either.
    for (const path of ['/tools/accounts', '/hierarchy', '/requests']) {
        await page.goto(path);
        await settle(page);

        const shapes = await page.evaluate(() => {
            const seen = new Map<string, string[]>();

            const record = (el: Element, kind: string) => {
                if (el.getBoundingClientRect().width === 0) return;
                const style = getComputedStyle(el);
                const key = [
                    style.borderRadius,
                    style.borderTopWidth,
                    style.minHeight,
                    style.paddingTop,
                    style.paddingBottom,
                ].join(' | ');
                seen.set(key, [...(seen.get(key) ?? []), kind]);
            };

            for (const el of document.querySelectorAll('.sel__trigger')) record(el, 'dropdown');
            for (const el of document.querySelectorAll('.field input[type="text"], .field input[type="search"], .field input:not([type])')) {
                record(el, 'field');
            }

            return [...seen.entries()].map(([shape, kinds]) => `${shape}  <- ${kinds.join(',')}`);
        });

        if (shapes.length === 0) continue;

        expect(
            shapes,
            `${path} has more than one control shape:\n  ${shapes.join('\n  ')}`,
        ).toHaveLength(1);
    }
});

test('keyboard focus is visible as it moves', async ({ page }) => {
    // The only cue a keyboard user gets. It was a border colour change,
    // invisible against a pale background, which is the same as not having one.
    await page.goto('/tools/accounts');
    await settle(page);

    for (let step = 0; step < 6; step++) {
        await page.keyboard.press('Tab');

        const visible = await page.evaluate(() => {
            const el = document.activeElement;
            if (el === null || el === document.body) return true;

            const style = getComputedStyle(el);
            const hasOutline = style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0;
            const hasRing = style.boxShadow !== 'none' && style.boxShadow !== '';

            return hasOutline || hasRing;
        });

        expect(visible, `focus is invisible after ${step + 1} tab(s)`).toBe(true);
    }
});

test('the small-screen menu opens, navigates, and gets out of the way', async ({ page }, testInfo) => {
    // Only meaningful where the layout is one column. Above 880px the sidebar
    // is a permanent panel and there is nothing to open.
    test.skip((page.viewportSize()?.width ?? 0) > 880, 'the menu is permanent at this width');

    await page.goto('/dashboard');
    await settle(page);

    const toggle = page.locator('.sidebar__toggle');
    const nav = page.locator('#sidebar-nav');

    // Collapsed to start: the whole point is that eighteen links do not sit
    // between the reader and the page on every navigation.
    await expect(nav).toBeHidden();
    await expect(toggle).toBeVisible();

    await toggle.click();
    await expect(nav).toBeVisible();

    // The menu scrolls inside itself rather than growing the page. A menu that
    // pushes the content down without limit is the defect wearing a toggle.
    const overflow = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
    }));
    expect(overflow.scrollWidth).toBeLessThanOrEqual(overflow.clientWidth + 1);

    // Choosing a destination closes it. Leaving it open would put the menu
    // straight back between the reader and the page they just asked for.
    await nav.getByRole('link').filter({ hasText: /\S/ }).nth(1).click();
    await page.waitForLoadState('networkidle');
    await expect(nav).toBeHidden();

    void testInfo;
});

test('the menu toggle says whether it is open', async ({ page }) => {
    // A button that silently changes what is on the page is worse than no
    // button — this is the only thing a screen reader has to go on.
    test.skip((page.viewportSize()?.width ?? 0) > 880, 'the menu is permanent at this width');

    await page.goto('/dashboard');
    await settle(page);

    const toggle = page.locator('.sidebar__toggle');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');

    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
});

test('the sidebar lists no destination twice', async ({ page }) => {
    // Cheap here, and it was a real defect: the menu grouped by consecutive run,
    // so a section appearing in two places rendered its header twice.
    await page.goto('/dashboard');
    await settle(page);

    // Scoped to the navigation list, not the whole sidebar. The brand at the
    // top also links home, so counting it made `/dashboard` look like a
    // duplicate of the الرئيسية item — a logo that goes home is not a defect,
    // and a test that calls it one gets muted rather than fixed.
    const hrefs = await page.evaluate(() => Array.from(
        document.querySelectorAll('.sidebar__nav a[href]'),
        (a) => a.getAttribute('href') ?? '',
    ));

    expect(hrefs.length, 'the sidebar is empty — the assertion below would pass vacuously').toBeGreaterThan(0);
    expect(new Set(hrefs).size, `duplicates in: ${hrefs.join(', ')}`).toBe(hrefs.length);
});
