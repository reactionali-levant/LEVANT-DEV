import AxeBuilder from '@axe-core/playwright';
import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * The plans catalog (/admin/plans), redesigned 2026-11-01 after the owner
 * rejected it: dropdowns over each other, labels cramped, the page scrolling
 * sideways on a tablet. Every case runs at all four viewports, with every
 * plan open on every tab — the old page was only broken once a plan was open.
 *
 * Nothing here writes. Lifecycle buttons are pressed to see their question
 * and then backed out of; a request that is not a GET fails the case. What
 * each write sends is plans-admin-writes.spec.ts.
 */

let cookies: Awaited<ReturnType<BrowserContext['cookies']>> = [];

// One sign-in per project, its cookie reused: the server spends a TOTP step
// on each sign-in, and a dozen sign-ins would wait out a dozen steps.
test.beforeAll(async ({ browser }, testInfo) => {
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
    await signIn(await context.newPage(), 'plans');
    cookies = await context.cookies();
    await context.close();
});

let writes: string[] = [];

test.beforeEach(async ({ context, page }) => {
    writes = [];
    await context.addCookies(cookies);
    // Collected and asserted after the case: an exception thrown inside an
    // event listener is not reliably a failure of the test that caused it.
    page.on('request', (request) => {
        if (request.url().includes('/api/accounts/') && request.method() !== 'GET') writes.push(`${request.method()} ${request.url()}`);
    });
    await page.goto('/admin/plans');
    await settle(page);
});

test.afterEach(() => {
    expect(writes, 'the plans spec sent a write').toEqual([]);
});

/** Everything the redesign promised, measured in one pass over what is on screen now. */
async function defects(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const bad: string[] = [];
        const doc = document.documentElement;
        if (doc.scrollWidth > doc.clientWidth + 1) bad.push(`the page scrolls sideways by ${doc.scrollWidth - doc.clientWidth}px`);

        const visible = (el: Element) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };
        const scope = '.plan-list, .plan-create, .plan-products';
        const controls = [...document.querySelectorAll(
            ['input:not([type=hidden])', 'textarea', '.sel__trigger', 'button', '.badge', '.plan-code'].map((s) => `:is(${scope}) ${s}`).join(', '),
        )].filter((el) => visible(el) && el.closest('.admin-table-wrap') === null);

        // A control inside its own box: a field, a row, a card.
        for (const el of controls) {
            const box = el.closest('.plan-field, .plan-row, .plan-config, .plan-product, .plan-subform, .plan-confirm, .plan-card, .card');
            if (box === null) continue;
            const r = el.getBoundingClientRect();
            const b = box.getBoundingClientRect();
            if (r.left < b.left - 1 || r.right > b.right + 1) {
                bad.push(`"${(el.textContent || (el as HTMLInputElement).value || el.className).trim().slice(0, 30)}" leaves its ${box.className.split(' ')[0]}`);
            }
        }

        // No two controls on top of each other.
        const solid = controls.filter((el) => !el.matches('.badge, .plan-code, input[type=checkbox], input[type=radio]'));
        for (let i = 0; i < solid.length; i++) {
            for (let j = i + 1; j < solid.length; j++) {
                const a = solid[i].getBoundingClientRect();
                const c = solid[j].getBoundingClientRect();
                const x = Math.min(a.right, c.right) - Math.max(a.left, c.left);
                const y = Math.min(a.bottom, c.bottom) - Math.max(a.top, c.top);
                if (x > 2 && y > 2) bad.push(`"${(solid[i].textContent ?? '').trim().slice(0, 20)}" overlaps "${(solid[j].textContent ?? '').trim().slice(0, 20)}"`);
            }
        }

        // A dropdown value or row cut off at its ellipsis.
        for (const el of document.querySelectorAll('.sel__value, .sel__option-label')) {
            if (visible(el) && el.scrollWidth > el.clientWidth + 1) bad.push(`dropdown text cut off: "${(el.textContent ?? '').trim()}"`);
        }

        // A label that is a translation key.
        const keys = document.body.innerText.match(/\bplan_[a-z0-9_]{3,}\b/g);
        if (keys !== null) bad.push(`raw keys: ${keys.join(', ')}`);

        // Big enough to hit: 44px on a finger, 32px on a mouse; a checkbox's label carries its target.
        const floor = window.matchMedia('(pointer: coarse)').matches ? 44 : 32;
        for (const el of controls) {
            if (!el.matches('button, input, textarea, .sel__trigger')) continue;
            const type = (el as HTMLInputElement).type;
            const target = (type === 'checkbox' || type === 'radio') ? (el.closest('label') ?? el) : el;
            const need = (type === 'checkbox' || type === 'radio') ? 32 : floor;
            const height = target.getBoundingClientRect().height;
            if (height < need) bad.push(`"${(target.textContent ?? '').trim().slice(0, 24)}" is ${Math.round(height)}px (floor ${need}px)`);
        }

        return bad;
    });
}

/** Opens every plan, then walks every plan through every tab, checking each state. */
async function everyState(page: Page, check: (state: string) => Promise<void>): Promise<void> {
    await check('collapsed');
    const toggles = page.locator('[data-plan-toggle][aria-expanded="false"]');
    while (await toggles.count() > 0) await toggles.first().click();
    for (const tab of ['نظرة عامة', 'أسعار البيع', 'ربط Starlink', 'الحزم والتهيئات']) {
        for (const button of await page.getByRole('tab', { name: tab, exact: true }).all()) await button.click();
        await settle(page);
        await check(`every plan on «${tab}»`);
    }
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.getByRole('button', { name: 'إضافة باقة', exact: true }).click();
    await check('create form, fixed plan');
    await page.locator('.plan-create').getByText('باقة أساسية مع حزم بيانات', { exact: true }).click();
    await check('create form, data-block plan');
    await page.locator('[data-catalog-toggle]').click();
    await page.locator('.plan-product').filter({ has: page.getByRole('button', { name: 'تصنيف المنتج' }) }).first()
        .getByRole('button', { name: 'تصنيف المنتج' }).click();
    await check('products, one being classified');
}

test('nothing overflows, overlaps, is cut off or too small, in any state', async ({ page }) => {
    const found: string[] = [];
    await everyState(page, async (state) => {
        for (const defect of await defects(page)) found.push(`${state}: ${defect}`);
    });

    expect(found, found.join('\n')).toEqual([]);
});

test('a long-id product picker opens under its trigger, on screen, every id whole', async ({ page }) => {
    const card = page.locator('.plan-card').first();
    await card.locator('[data-plan-toggle]').click();
    await card.getByRole('tab', { name: 'ربط Starlink', exact: true }).click();
    const trigger = card.locator('.sel--wrap .sel__trigger');
    await trigger.click();
    const list = page.locator('.sel__list');
    await expect(list).toBeVisible();

    const t = (await trigger.boundingBox())!;
    const l = (await list.boundingBox())!;
    const viewport = page.viewportSize()!;
    expect(l.x, 'the list opened off the start edge').toBeGreaterThanOrEqual(0);
    expect(l.x + l.width, 'the list opened past the end edge').toBeLessThanOrEqual(viewport.width + 1);
    expect(Math.abs(l.x - t.x) + Math.abs(l.width - t.width), 'the list is not aligned with its trigger').toBeLessThanOrEqual(2);
    expect(l.y >= t.y + t.height - 1 || l.y + l.height <= t.y + 1, 'the list covers its own trigger').toBe(true);
    expect(await list.locator('.sel__option', { hasText: 'cy-consumer-subscription-mini-mobile-regional-increased-0526' }).count()).toBe(1);
    expect(await defects(page)).toEqual([]);
});

test('activating says it does not turn on dynamic plans, and asks first', async ({ page }) => {
    await expect(page.locator('.plan-flag-note')).toContainText('لا يشغّل الباقات الديناميكية');

    const draft = page.locator('.plan-card').filter({ has: page.locator('.badge', { hasText: 'مسودة' }) }).first();
    await draft.locator('[data-plan-toggle]').click();
    await draft.getByRole('button', { name: 'تفعيل في الكتالوج', exact: true }).click();
    const question = draft.locator('.plan-confirm');
    await expect(question).toContainText('لا يشغّل ميزة الباقات الديناميكية');
    await expect(question.getByRole('button', { name: /^تأكيد/ })).toBeFocused();
    await question.getByRole('button', { name: 'تراجع' }).click();
    await expect(question).toHaveCount(0);
});

test('archiving asks first, names the plan, and says it cannot be undone', async ({ page }) => {
    const card = page.locator('.plan-card').first();
    const name = (await card.locator('.plan-card__name').textContent())!.trim();
    await card.locator('[data-plan-toggle]').click();
    await card.getByRole('button', { name: 'أرشفة الباقة', exact: true }).click();
    const question = card.locator('.plan-confirm');
    await expect(question).toContainText(`«${name}»`);
    await expect(question).toContainText('لا رجعة');
    await page.keyboard.press('Escape');
    await expect(question).toHaveCount(0);
});

test('an archived plan is read-only on every tab', async ({ page }) => {
    // Owner review of PR #103: archived plans used to keep a live price form
    // and live mapping add/remove, while every other tab was read-only.
    const archived = page.locator('.plan-card').filter({ has: page.locator('.plan-card__badges .badge', { hasText: 'مؤرشفة' }) });
    const count = await archived.count();
    expect(count, 'the fixture has fewer than two archived plans').toBeGreaterThanOrEqual(2);

    let shown = 0;
    let configurations = 0;
    for (let i = 0; i < count; i++) {
        const plan = archived.nth(i);
        await plan.locator('[data-plan-toggle]').click();
        for (const tab of await plan.getByRole('tab').all()) {
            await tab.click();
            const name = `${(await plan.locator('.plan-card__name').textContent())?.trim()} › ${(await tab.textContent())?.trim()}`;
            const panel = plan.locator('.plan-card__panel');
            await expect(panel.locator('.alert-warn', { hasText: 'للقراءة فقط' }).first(), `${name}: no read-only notice`).toBeVisible();
            // Settings may be SHOWN in disabled fields; nothing may be enabled, and nothing submits.
            const enabled = await panel.locator('input:not([type=hidden]):enabled, textarea:enabled, .sel__trigger:enabled, button:enabled')
                .evaluateAll((els) => els.map((el) => `${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') ?? el.textContent ?? '').trim().slice(0, 30)}"`));
            expect(enabled, `${name}: an archived plan offers a write`).toEqual([]);
            shown += await panel.locator('.plan-row, .plan-table tbody tr:not(:has(.plan-table__empty))').count();
            configurations += await panel.locator('.plan-config').count();
        }
        await plan.locator('[data-plan-toggle]').click();
    }
    // Against empty tabs the absence of buttons would prove nothing.
    expect(shown, 'no archived plan showed a price, mapping or rule').toBeGreaterThanOrEqual(4);
    expect(configurations, 'no archived configuration was shown').toBeGreaterThan(0);
});

test('publishing or withdrawing a configuration asks first, naming it and the request type', async ({ page }) => {
    const plan = page.locator('.plan-card').filter({ has: page.locator('.plan-card__name', { hasText: 'أولوية محلية بحزم بيانات' }) });
    await plan.locator('[data-plan-toggle]').click();
    await plan.getByRole('tab', { name: 'الحزم والتهيئات', exact: true }).click();

    const unpublished = plan.locator('.plan-config', { has: page.locator('.plan-config__label', { hasText: /^1×500GB$/ }) });
    const publish = unpublished.getByRole('button', { name: 'نشر «1×500GB» في طلبات التفعيل الجديد', exact: true });
    await publish.click();
    const question = unpublished.locator('.plan-confirm');
    await expect(question).toContainText('نشر التهيئة');
    await expect(question).toContainText('1×500GB');
    await expect(question).toContainText('طلبات التفعيل الجديد');
    await expect(question.getByRole('button', { name: /^تأكيد/ })).toBeFocused();
    await question.getByRole('button', { name: 'تراجع' }).click();
    await expect(question).toHaveCount(0);
    await expect(publish, 'focus did not come back to the button that asked').toBeFocused();

    const published = plan.locator('.plan-config', { has: page.locator('.plan-config__label', { hasText: /^1×50GB$/ }) });
    await published.getByRole('button', { name: 'سحب النشر: «1×50GB» من طلبات التفعيل الجديد', exact: true }).click();
    await expect(published.locator('.plan-confirm')).toContainText('سحب التهيئة');
    await expect(published.locator('.plan-confirm')).toContainText('1×50GB');
    await page.keyboard.press('Escape');
    await expect(published.locator('.plan-confirm')).toHaveCount(0);
});

test("Starlink's price is shown only as its reference", async ({ page }) => {
    await page.locator('[data-catalog-toggle]').click();
    const products = page.locator('.plan-product');
    const count = await products.count();
    expect(count, 'the fixture has no products — this would pass on nothing').toBeGreaterThan(0);
    await expect(page.locator('.plan-product dt', { hasText: 'سعر Starlink المرجعي' })).toHaveCount(count);
    await expect(page.locator('.plan-products')).toContainText('وليس سعر بيع LEVANT');
});

test('the plans page passes an accessibility scan, a plan open and a picker open', async ({ page }) => {
    const rules = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];
    const card = page.locator('.plan-card').filter({ has: page.locator('.badge', { hasText: 'حزم بيانات' }) }).first();
    await card.locator('[data-plan-toggle]').click();
    await card.getByRole('tab', { name: 'الحزم والتهيئات', exact: true }).click();
    const open = await new AxeBuilder({ page }).withTags(rules).analyze();
    expect(open.violations.map((v) => `${v.id}: ${v.help}`)).toEqual([]);

    await card.locator('.sel--wrap .sel__trigger').first().click();
    await expect(page.locator('.sel__list')).toBeVisible();
    const picker = await new AxeBuilder({ page }).withTags(rules).analyze();
    expect(picker.violations.map((v) => `${v.id}: ${v.help}`)).toEqual([]);
});
