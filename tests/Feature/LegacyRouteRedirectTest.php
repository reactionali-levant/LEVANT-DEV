<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Verifies the v1 → v2 deprecation redirects: the original Telegram bot
 * and Chrome extension keep working without redeployment, because the
 * legacy URLs return a 308 to the module-scoped paths.
 */
class LegacyRouteRedirectTest extends TestCase
{
    public function test_legacy_latest_code_redirects_to_module_path(): void
    {
        $this->postJson('/api/latest-code', ['alias_or_email' => 'm600'])
            ->assertStatus(308)
            ->assertHeader('Location', url('/api/starlink/latest-code'));
    }

    public function test_legacy_telegram_webhook_redirects_to_module_path(): void
    {
        $this->postJson('/api/telegram/webhook', [])
            ->assertStatus(308)
            ->assertHeader('Location', url('/api/starlink/telegram/webhook'));
    }
}
