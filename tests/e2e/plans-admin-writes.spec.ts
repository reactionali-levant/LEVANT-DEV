import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * Every write the redesigned plans page sends, as the page sends it.
 *
 * The redesign (2026-11-01) was a UI correction: no endpoint, field or value
 * was to change. This drives each form through the real interface and catches
 * the request in the browser before it leaves — answered locally with an
 * empty success, so the shared fixture database is never written — then
 * compares the body with the one the old page sent for the same action.
 *
 * Ids are the fixture's (`UiFixtureSeeder::plans()`, created in a fixed order
 * on a fresh database). One viewport: the bodies do not depend on its width.
 */

let cookies: Awaited<ReturnType<BrowserContext['cookies']>> = [];
type Sent = { method: string; path: string; body: unknown };

test.beforeAll(async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'a request body does not depend on the viewport');
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
    await signIn(await context.newPage(), 'plans');
    cookies = await context.cookies();
    await context.close();
});

async function capture(page: Page): Promise<Sent[]> {
    const sent: Sent[] = [];
    await page.route('**/api/accounts/**', async (route) => {
        const request = route.request();
        if (request.method() === 'GET') return route.continue();
        sent.push({ method: request.method(), path: new URL(request.url()).pathname, body: request.postData() === null ? null : JSON.parse(request.postData()!) });

        return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });

    return sent;
}

const card = (page: Page, name: string) => page.locator('.plan-card').filter({ has: page.locator('.plan-card__name', { hasText: name }) });

async function openTab(page: Page, name: string, tab: string) {
    const plan = card(page, name);
    if (await plan.locator('[data-plan-toggle]').getAttribute('aria-expanded') === 'false') await plan.locator('[data-plan-toggle]').click();
    await plan.getByRole('tab', { name: tab, exact: true }).click();

    return plan;
}

/** The request the last action sent, once the page has reported its outcome. */
async function last(page: Page, sent: Sent[]): Promise<Sent> {
    await expect(page.locator('.plan-toast')).toBeVisible();
    await page.locator('.plan-toast__close').click();

    return sent[sent.length - 1];
}

test.beforeEach(async ({ context, page }) => {
    await context.addCookies(cookies);
    await page.goto('/admin/plans');
    await settle(page);
});

test('creating and editing a plan send the bodies the old page sent', async ({ page }) => {
    const sent = await capture(page);

    await page.getByRole('button', { name: 'إضافة باقة', exact: true }).click();
    const create = page.locator('.plan-create');
    await create.getByLabel('اسم الباقة').fill('باقة 200 GB');
    await create.getByLabel('رمز الباقة الداخلي').fill('roam-200');
    await create.getByLabel('حجم البيانات بالغيغابايت').fill('200');
    await create.getByText('عرضها في طلب تغيير باقة').click();
    await create.getByRole('button', { name: 'إنشاء الباقة كمسودة' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans', body: {
        key: 'roam-200', name_ar: 'باقة 200 GB', description: null, data_allowance_gb: 200, is_unlimited: false,
        visible_in_new_activation: false, visible_in_plan_change: true, plan_change_immediate_enabled: true,
        plan_change_next_cycle_enabled: false, sort_order: 0, configuration_kind: 'fixed',
    } });

    const hundred = await openTab(page, 'باقة 100 GB', 'نظرة عامة');
    await hundred.getByText('السماح بالتغيير عند بداية دورة الفوترة التالية').click();
    await hundred.getByRole('button', { name: 'حفظ التعديلات' }).click();
    // No key, no kind and no display order — exactly the old edit form's fields.
    expect(await last(page, sent)).toEqual({ method: 'PATCH', path: '/api/accounts/commercial-plans/1', body: {
        name_ar: 'باقة 100 GB', description: '', data_allowance_gb: 100, is_unlimited: false,
        visible_in_new_activation: true, visible_in_plan_change: true,
        plan_change_immediate_enabled: true, plan_change_next_cycle_enabled: true,
    } });

    const local = await openTab(page, 'أولوية محلية بحزم بيانات', 'نظرة عامة');
    await local.getByText('سعر نهائي ثابت لكل تهيئة', { exact: true }).click();
    await local.getByRole('button', { name: 'حفظ التعديلات' }).click();
    expect(await last(page, sent)).toEqual({ method: 'PATCH', path: '/api/accounts/commercial-plans/3', body: {
        name_ar: 'أولوية محلية بحزم بيانات', description: 'اشتراك أولوية محلية يُباع بحزم 50 GB و500 GB. السعر = الاشتراك الأساسي + سعر كل حزمة.',
        pricing_method: 'fixed', min_total_blocks: 1, visible_in_new_activation: true, visible_in_plan_change: false,
        plan_change_immediate_enabled: false, plan_change_next_cycle_enabled: true,
    } });

    await local.getByRole('button', { name: 'تفعيل في الكتالوج', exact: true }).click();
    await local.locator('.plan-confirm').getByRole('button', { name: /^تأكيد/ }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans/3/activate', body: null });
});

test('prices, mappings and classification send the bodies the old page sent', async ({ page }) => {
    const sent = await capture(page);

    const hundred = await openTab(page, 'باقة 100 GB', 'أسعار البيع');
    await hundred.getByLabel('سعر البيع للعميل').fill('70.00');
    await hundred.getByRole('button', { name: 'إضافة سعر جديد' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans/1/prices',
        body: { currency: 'USD', sell_price: '70.00', cost: null, billing_cycle: 'monthly' } });

    await hundred.getByRole('tab', { name: 'ربط Starlink', exact: true }).click();
    await hundred.locator('.sel--wrap .sel__trigger').click();
    await page.locator('.sel__option', { hasText: 'mini-mobile-regional-increased-0526' }).click();
    await hundred.getByLabel('رقم الحساب المحدد، إن وجد').fill('ACC-9');
    await hundred.getByRole('button', { name: 'إضافة الربط' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans/1/mappings',
        body: { provider_product_id: 2, direction: 'plan_change', account_constraint: 'ACC-9' } });

    await hundred.getByRole('button', { name: 'إزالة الربط' }).click();
    await hundred.locator('.plan-confirm').getByRole('button', { name: /^تأكيد/ }).click();
    expect(await last(page, sent)).toEqual({ method: 'DELETE', path: '/api/accounts/commercial-plan-mappings/1', body: null });

    // A Priority plan is offered its own base, which the old page never offered.
    const local = await openTab(page, 'أولوية محلية بحزم بيانات', 'ربط Starlink');
    await local.locator('.sel--wrap .sel__trigger').click();
    await expect(page.locator('.sel__option', { hasText: 'terminal-access-fee' })).toHaveCount(2);
    await expect(page.locator('.sel__option', { hasText: 'subscription' })).toHaveCount(0);
    await page.keyboard.press('Escape');

    await page.locator('[data-catalog-toggle]').click();
    const product = page.locator('.plan-product', { hasText: 'maritime' });
    await product.getByRole('button', { name: 'تصنيف المنتج' }).click();
    await product.locator('.sel__trigger').click();
    await page.locator('.sel__option', { hasText: 'باقة اشتراك' }).click();
    await product.getByLabel('حجم البيانات بالغيغابايت').fill('300');
    await product.getByRole('button', { name: 'حفظ التصنيف والموافقة' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/provider-products/10/classification',
        body: { product_type: 'subscription_plan', data_allowance_gb: 300, is_unlimited: false } });
});

test('block rules, block prices and configurations send the bodies the old page sent', async ({ page }) => {
    const sent = await capture(page);

    // Editing a rule starts from the rule: its product survives a change of maximum.
    const local = await openTab(page, 'أولوية محلية بحزم بيانات', 'الحزم والتهيئات');
    await local.getByRole('button', { name: /تعديل قاعدة الحجم/ }).first().click();
    await local.getByLabel('أعلى كمية').fill('12');
    await local.getByRole('button', { name: 'حفظ القاعدة' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans/3/block-rules',
        body: { block_size_gb: 50, min_quantity: 0, max_quantity: 12, provider_product_id: 4 } });

    // A blank form over an existing size is pointed out before it replaces the rule.
    await local.getByLabel('حجم الحزمة (GB)').fill('500');
    await local.getByLabel('أعلى كمية').fill('3');
    await expect(local.locator('.plan-subform .alert-warn')).toContainText('يستبدل حدودها ومنتجها');

    await local.getByLabel(/عدد حزم.*50 GB/).fill('3');
    await local.getByRole('button', { name: 'إضافة تهيئة' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans/3/configurations',
        body: { blocks: [{ block_size_gb: 50, quantity: 3 }, { block_size_gb: 500, quantity: 0 }] } });

    // Publication asks first; the body is the one flag it always was.
    const halfTerabyte = local.locator('.plan-config', { has: page.locator('.plan-config__label', { hasText: /^1×500GB$/ }) });
    await halfTerabyte.getByRole('button', { name: 'نشر «1×500GB» في طلبات التفعيل الجديد', exact: true }).click();
    expect(sent, 'publishing wrote before it was confirmed').toHaveLength(2);
    await halfTerabyte.locator('.plan-confirm').getByRole('button', { name: /^تأكيد/ }).click();
    expect(await last(page, sent)).toEqual({ method: 'PATCH', path: '/api/accounts/commercial-plan-configurations/3',
        body: { published_new_activation: true } });

    const oneBlock = local.locator('.plan-config', { has: page.locator('.plan-config__label', { hasText: /^1×50GB$/ }) });
    await oneBlock.getByRole('button', { name: 'سحب النشر: «1×50GB» من طلبات التفعيل الجديد', exact: true }).click();
    await oneBlock.locator('.plan-confirm').getByRole('button', { name: /^تأكيد/ }).click();
    expect(await last(page, sent)).toEqual({ method: 'PATCH', path: '/api/accounts/commercial-plan-configurations/1',
        body: { published_new_activation: false } });

    const twoBlocks = local.locator('.plan-config', { has: page.locator('.plan-config__label', { hasText: /^2×50GB$/ }) });
    await twoBlocks.getByLabel('السعر النهائي الثابت').fill('59.00');
    await twoBlocks.getByRole('button', { name: 'تعيين السعر النهائي' }).click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plan-configurations/2/prices',
        body: { currency: 'USD', sell_price: '59.00' } });

    await local.getByRole('tab', { name: 'أسعار البيع', exact: true }).click();
    await local.locator('.plan-subform', { hasText: 'إضافة سعر حزمة' }).locator('.sel__trigger').click();
    await page.locator('.sel__option', { hasText: '50 GB' }).first().click();
    await local.getByLabel('سعر الحزمة').fill('13.00');
    await local.getByRole('button', { name: 'إضافة سعر حزمة' }).last().click();
    expect(await last(page, sent)).toEqual({ method: 'POST', path: '/api/accounts/commercial-plans/3/block-prices',
        body: { block_size_gb: 50, currency: 'USD', unit_sell_price: '13.00' } });
});
