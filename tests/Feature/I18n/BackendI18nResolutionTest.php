<?php

declare(strict_types=1);

namespace Tests\Feature\I18n;

use Tests\TestCase;

/**
 * Guards the platform's Arabic message layer.
 *
 * The lang files live in app/Platform/lang and the entire codebase calls
 * them as default-namespace dot-forms — __('platform.x'), __('auth.x').
 * For those to resolve (and for our auth.php to override Laravel's English
 * fallback) the directory must be registered as a real translation path
 * (PlatformServiceProvider). Before that fix these calls leaked the literal
 * key string or English to users on auth/2FA/pairing/admin error paths.
 */
class BackendI18nResolutionTest extends TestCase
{
    public function test_platform_namespace_dot_forms_resolve_to_arabic(): void
    {
        app()->setLocale('ar');

        $this->assertSame('هذا الإجراء متاح للمسؤولين فقط.', __('platform.admin.forbidden'));
        $this->assertSame('رمز الإقران غير صحيح أو منتهي الصلاحية.', __('platform.pairing.invalid'));
        $this->assertSame(
            'هذا الحساب غير مضاف ضمن صلاحياتك. تواصل مع المسؤول.',
            __('platform.starlink.forbidden_account')
        );

        // The literal key must never be what the user sees.
        $this->assertNotSame('platform.admin.forbidden', __('platform.admin.forbidden'));
    }

    public function test_auth_dot_forms_resolve_to_arabic_not_framework_english(): void
    {
        app()->setLocale('ar');

        // auth.failed/throttle collide with Laravel's built-in English auth.php;
        // our file must win.
        $this->assertSame('البريد الإلكتروني أو كلمة المرور غير صحيحة.', __('auth.failed'));
        $this->assertStringNotContainsString('credentials', __('auth.failed'));
        $this->assertSame('الرمز غير صحيح. حاول مرة أخرى.', __('auth.2fa.invalid_code'));

        // Placeholder interpolation still works through the resolved path.
        $this->assertSame('تجاوزت عدد المحاولات. حاول بعد 30 ثانية.', __('auth.throttle', ['seconds' => 30]));
    }

    public function test_default_locale_is_arabic(): void
    {
        // Defends GAP-2: Arabic must not depend on a correct .env. The config
        // default itself is Arabic, so a missing APP_LOCALE never silently
        // drops the whole app to English.
        $this->assertSame('ar', config('app.locale'));
    }
}
