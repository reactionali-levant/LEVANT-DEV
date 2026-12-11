<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PruneIntakeConversationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_deletes_only_expired_conversations(): void
    {
        IntakeConversation::create(['telegram_id' => 'a', 'command' => 'new_activation', 'step' => 'ask_name', 'collected' => [], 'expires_at' => now()->subMinute()]);
        IntakeConversation::create(['telegram_id' => 'b', 'command' => 'new_activation', 'step' => 'ask_name', 'collected' => [], 'expires_at' => now()->addMinutes(10)]);

        $this->artisan('intake:prune-conversations')->assertExitCode(0);

        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => 'a']);
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => 'b']);
    }
}
