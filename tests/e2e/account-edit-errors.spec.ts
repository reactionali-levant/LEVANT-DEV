import { expect, test } from '@playwright/test';
import { settle, signIn } from './support/session';

/**
 * Exercise the real drawer with API refusals. These PATCH responses are
 * intercepted: checking error presentation must not mutate the UI fixture.
 * One login avoids spending the fixture user's TOTP step a second time.
 */
test('account edits show a lone field error and respect independent write capabilities', async ({ page }) => {
    await signIn(page);

    let capabilities: 'ordinary' | 'location-only' = 'ordinary';
    await page.route('**/api/accounts/starlink-accounts/filters', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.capabilities.can_update = capabilities === 'ordinary';
        body.capabilities.can_update_location = true;
        body.capabilities.can_update_service_status = false;
        body.capabilities.can_view_sensitive = true;
        await route.fulfill({ response, json: body });
    });

    let rejectedField = 'account_name';
    let fieldMessage = 'اسم الحساب أطول من الحد المسموح.';
    await page.route(/\/api\/accounts\/starlink-accounts\/\d+$/, async (route) => {
        if (route.request().method() !== 'PATCH') {
            await route.continue();
            return;
        }
        await route.fulfill({
            status: 422,
            json: {
                code: 'validation_error',
                message: 'راجع الحقول المحدّدة.',
                errors: { [rejectedField]: [fieldMessage] },
            },
        });
    });

    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-table tbody .row-menu__trigger').first().click();
    await page.getByRole('menuitem', { name: 'تعديل الحساب', exact: true }).click();

    const drawer = page.getByRole('dialog', { name: 'تعديل الحساب', exact: true });
    await expect(drawer.locator('#account_name')).toBeEnabled();
    await expect(drawer.locator('#service_status')).toBeDisabled();

    const cases: Array<[string, string, string]> = [
        ['account_name', 'اسم الحساب', 'اسم الحساب أطول من الحد المسموح.'],
        ['payment_date', 'تاريخ الدفع', 'قيمة تاريخ الدفع أطول من الحد المسموح.'],
        ['billing_account', 'حساب الفوترة', 'حساب الفوترة أطول من الحد المسموح.'],
    ];
    for (const [field, label, message] of cases) {
        rejectedField = field;
        fieldMessage = message;
        await drawer.locator(`#${field}`).fill('قيمة تجريبية');
        await drawer.getByRole('button', { name: 'حفظ', exact: true }).click();

        const summary = drawer.locator('.form-error-summary');
        await expect(summary).toBeVisible();
        await expect(summary.locator('li')).toHaveCount(1);
        await expect(summary.locator('li')).toContainText(label);
        await expect(summary.locator('li')).toContainText(message);
        await expect(drawer.locator(`#${field}`).locator('..').locator('.err')).toHaveText(message);
    }

    // The separate location action opens this same drawer. Its user must be
    // able to save a move while ordinary fields and status stay unavailable.
    capabilities = 'location-only';
    await page.goto('/tools/accounts');
    await settle(page);
    await page.locator('.accounts-table tbody .row-menu__trigger').first().click();
    await page.getByRole('menuitem', { name: 'تغيير التصنيف والجهة والجهة الفرعية', exact: true }).click();
    await expect(drawer.locator('#account_name')).toBeDisabled();
    await expect(drawer.locator('#service_status')).toBeDisabled();
    await expect(drawer.getByRole('button', { name: 'حفظ', exact: true })).toBeEnabled();
});
