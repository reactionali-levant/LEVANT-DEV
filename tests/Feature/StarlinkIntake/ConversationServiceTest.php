<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ConversationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function svc(): ConversationService
    {
        return $this->app->make(ConversationService::class);
    }

    public function test_start_creates_conversation_at_first_step(): void
    {
        $c = $this->svc()->start('77', 'new_activation');
        $this->assertSame('ask_identifier', $c->step);
        $this->assertSame([], $c->collected);
        $this->assertTrue($c->expires_at->isFuture());
    }

    public function test_start_replaces_any_existing_conversation(): void
    {
        $this->svc()->start('77', 'new_activation');
        $this->svc()->start('77', 'new_activation');
        $this->assertSame(1, IntakeConversation::where('telegram_id', '77')->count());
    }

    public function test_advance_merges_collected_and_moves_step(): void
    {
        $c = $this->svc()->start('77', 'new_activation');
        $c = $this->svc()->advance($c, ['identifier_type' => 'serial', 'identifier_value' => 'utx'], 'ask_name');
        $this->assertSame('ask_name', $c->step);
        $this->assertSame(['identifier_type' => 'serial', 'identifier_value' => 'utx'], $c->collected);
    }

    public function test_current_ignores_expired_rows(): void
    {
        $this->svc()->start('77', 'new_activation');
        IntakeConversation::where('telegram_id', '77')->update(['expires_at' => now()->subMinute()]);
        $this->assertNull($this->svc()->current('77'));
    }

    public function test_cancel_and_complete_delete_the_row(): void
    {
        $this->svc()->start('77', 'new_activation');
        $this->svc()->cancel('77');
        $this->assertNull($this->svc()->current('77'));

        $this->svc()->start('88', 'new_activation');
        $this->svc()->complete('88');
        $this->assertSame(0, IntakeConversation::where('telegram_id', '88')->count());
    }
}
