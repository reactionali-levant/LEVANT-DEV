<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class SetIntakeCommandsTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    public function test_sets_default_menu_and_one_scope_per_active_operator(): void
    {
        IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '700']);
        IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '701', 'is_active' => false]);

        $tg = $this->fakeIntakeTelegram();

        Artisan::call('intake:set-commands');

        // Default (sender) scope — called once with no scope argument.
        $tg->assertCalled('setMyCommands', fn (array $args): bool => is_array($args[0]) && $args[1] === null, 1);
        // One chat-scoped call for the single ACTIVE operator, including the note command.
        $tg->assertCalled(
            'setMyCommands',
            fn (array $args): bool => is_array($args[0])
                && in_array('note', array_column($args[0], 'command'), true)
                && is_array($args[1]) && ($args[1]['chat_id'] ?? null) === 700,
            1,
        );
    }
}
