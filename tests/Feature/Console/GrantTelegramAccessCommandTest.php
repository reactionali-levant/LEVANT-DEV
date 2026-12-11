<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrantTelegramAccessCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_promotion_is_audited(): void
    {
        $user = User::factory()->create(['email' => 'promote@example.test']);
        $this->assertFalse($user->isAdmin());

        $this->artisan('starlink:grant-telegram', [
            'telegram_id'  => '123456789',
            '--user-email' => 'promote@example.test',
            '--admin'      => true,
        ])->assertSuccessful();

        $user->refresh();
        $this->assertTrue($user->isAdmin());
        $this->assertSame(User::ROLE_ADMIN, $user->role);

        // The promotion must leave a forensic trail.
        $this->assertDatabaseHas('audit_events', [
            'module' => 'platform',
            'action' => 'user.role.changed',
            'result' => 'success',
        ]);
    }

    public function test_plain_link_does_not_write_a_role_change_audit(): void
    {
        $user = User::factory()->create(['email' => 'link@example.test']);

        $this->artisan('starlink:grant-telegram', [
            'telegram_id'  => '987654321',
            '--user-email' => 'link@example.test',
        ])->assertSuccessful();

        $this->assertDatabaseMissing('audit_events', [
            'module' => 'platform',
            'action' => 'user.role.changed',
        ]);
    }
}
