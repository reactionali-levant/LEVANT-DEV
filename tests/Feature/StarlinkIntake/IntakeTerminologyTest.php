<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Services\BotAdminService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\TestCase;

final class IntakeTerminologyTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    /**
     * Was: the bot admin menu said «إضافة تصنيف» and «ربط مشغّل بتصنيف», never
     * «جهة». The menu is gone (2026-10-16: the intake bot administers nothing),
     * and what replaced it names the Classification in the business's word.
     */
    public function test_the_bot_admin_reply_uses_classification_wording(): void
    {
        IntakeBotAdmin::create([
            'telegram_id' => '700',
            'is_active' => true,
            'can_manage_parties' => true,
            'can_manage_operators' => true,
        ]);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessage')
            ->once()
            ->withArgs(fn ($chat, $message): bool => $chat === '700'
                && str_contains($message, 'التصنيفات')
                && ! str_contains($message, 'جهة'))
            ->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $this->assertTrue(app(BotAdminService::class)->handle('700', '/admin', []));
    }

    /** The legacy «إضافة جهة» is still recognised — and answered like every retired command. */
    public function test_legacy_add_party_phrase_is_recognised_and_answered_as_retired(): void
    {
        IntakeBotAdmin::create(['telegram_id' => '700', 'is_active' => true, 'can_manage_parties' => true]);
        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessage')->once()->with('700', BotAdminService::movedToThePlatform())->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $this->assertTrue(app(BotAdminService::class)->startCommandIfAllowed('700', 'إضافة جهة'));
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '700']);
    }
}
