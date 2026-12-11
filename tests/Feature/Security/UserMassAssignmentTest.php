<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins the mass-assignment boundary for the User model.
 *
 * Trust-sensitive columns (is_admin, role, telegram binding, disabled_at, …)
 * must NEVER be settable through ->fill()/::create()/->update(). They are set
 * only via service-layer forceFill (see .claude/rules/laravel-api.md § 7).
 * A regression here is a privilege-escalation hole, so it gets a pinned test.
 */
class UserMassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_sensitive_columns_are_not_in_fillable(): void
    {
        $fillable = (new User())->getFillable();

        foreach ([
            'is_admin',
            'role',
            'disabled_at',
            'password_set_at',
            'last_login_at',
            'allowed_aliases',
            'telegram_chat_id',
            'telegram_linked_at',
            'telegram_linked_by_user_id',
        ] as $column) {
            $this->assertNotContains(
                $column,
                $fillable,
                "{$column} must not be mass-assignable — set it via forceFill in the owning service."
            );
        }

        // Pin both ends of the boundary: if someone adds a new column to
        // $fillable, this fails and forces a deliberate review.
        $this->assertEqualsCanonicalizing(
            ['name', 'email', 'password', 'invited_by_user_id', 'invited_at'],
            $fillable,
            'User::$fillable changed — confirm no sensitive column slipped in.'
        );
    }

    public function test_mass_assignment_cannot_escalate_privileges(): void
    {
        $user = User::create([
            'name'                       => 'Mallory',
            'email'                      => 'mallory@example.test',
            'password'                   => 'CorrectHorse99',
            // Hostile payload — every one of these must be ignored.
            'is_admin'                   => true,
            'role'                       => User::ROLE_ADMIN,
            'telegram_chat_id'           => '999000111',
            'disabled_at'                => null,
            'allowed_aliases'            => ['*@attacker.test'],
            'password_set_at'            => now(),
            'last_login_at'              => now(),
            'telegram_linked_at'         => now(),
            'telegram_linked_by_user_id' => 1,
        ])->fresh();

        // Safe fields took effect.
        $this->assertSame('Mallory', $user->name);
        $this->assertSame('mallory@example.test', $user->email);

        // Sensitive fields were dropped — defaults stand, no escalation.
        $this->assertFalse((bool) $user->is_admin);
        $this->assertFalse($user->isAdmin());
        $this->assertSame(User::ROLE_EMPLOYEE, $user->role);
        $this->assertNull($user->telegram_chat_id);
        $this->assertNull($user->allowed_aliases);
        $this->assertNull($user->password_set_at);
        $this->assertNull($user->last_login_at);
        $this->assertNull($user->telegram_linked_at);
        $this->assertNull($user->telegram_linked_by_user_id);
    }

    public function test_runtime_update_cannot_flip_admin(): void
    {
        $user = User::factory()->create();

        // A careless ->update() with untrusted input must not grant admin.
        $user->update([
            'name'     => 'Renamed',
            'is_admin' => true,
            'role'     => User::ROLE_ADMIN,
        ]);
        $user->refresh();

        $this->assertSame('Renamed', $user->name);
        $this->assertFalse($user->isAdmin());
    }

    public function test_factory_admin_state_still_produces_admin(): void
    {
        // The factory runs unguarded, so legitimate admin seeding keeps working
        // even though is_admin/role are no longer fillable.
        $admin = User::factory()->admin()->create();

        $this->assertTrue($admin->isAdmin());
        $this->assertSame(User::ROLE_ADMIN, $admin->role);
    }
}
