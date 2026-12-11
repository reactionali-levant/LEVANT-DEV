<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `2026_10_02_000001_add_intake_identity_management_permissions`, replayed
 * against the state production had the day before it.
 *
 * `senders.manage` used to imply a Sender's branches and Telegram chat; the
 * migration copies every statement about it onto the two SENDER keys it
 * implied — role rows, and per-person rows WITH their effect — so nobody loses
 * work on deploy and nobody who was withheld it regains it through their role.
 * Nothing of it reaches an Operator or Supervisor key, chat keys included.
 */
final class IntakeIdentityManagementGrantMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CARRIED = [P::SENDERS_ENTITIES_MANAGE, P::SENDERS_TELEGRAM_MANAGE];

    private const ADMIN_ONLY = [
        P::INTAKE_OPERATORS_MANAGE,
        P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE,
        P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
        P::INTAKE_SUPERVISORS_MANAGE,
        P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE,
        P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
    ];

    /** The key this PR first used for every type's chat, removed before it shipped. */
    private const RETIRED_SHARED_CHAT_KEY = 'starlink-intake.telegram-identities.manage';

    /** E: every Sender manager keeps Sender branches and Sender chats. */
    public function test_every_role_that_held_sender_management_keeps_branches_and_chats(): void
    {
        $this->restoreTheDayBefore();
        $this->roleRow('intake_clerk', P::SENDERS_MANAGE);

        $this->migration()->up();

        foreach (['admin', 'employee', 'classification_supervisor', 'intake_clerk'] as $role) {
            foreach ([P::SENDERS_MANAGE, ...self::CARRIED] as $key) {
                $this->assertContains($key, $this->roleKeys($role), "{$role} must keep {$key}");
            }
        }
    }

    /** H: the administrator holds every new key. */
    public function test_the_administrator_holds_every_new_key(): void
    {
        $this->restoreTheDayBefore();

        $this->migration()->up();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        foreach ([...self::CARRIED, ...self::ADMIN_ONLY] as $key) {
            $this->assertContains($key, $this->roleKeys('admin'));
            $this->assertTrue(app(P::class)->allows($admin, $key), "admin must hold {$key}");
        }
    }

    /** The shared chat key is gone: not created, not known, held by nobody. */
    public function test_the_retired_shared_chat_key_does_not_exist(): void
    {
        $this->restoreTheDayBefore();
        $this->migration()->up();

        $this->assertDatabaseMissing('platform_permissions', ['key' => self::RETIRED_SHARED_CHAT_KEY]);
        $this->assertNotContains(self::RETIRED_SHARED_CHAT_KEY, app(P::class)->knownKeys());
        $this->assertFalse(app(P::class)->allows(User::factory()->create(['role' => User::ROLE_ADMIN]), self::RETIRED_SHARED_CHAT_KEY));
    }

    public function test_no_role_without_sender_management_gains_anything_and_only_admin_gets_the_rest(): void
    {
        $this->restoreTheDayBefore();

        $this->migration()->up();

        foreach (['sender', 'billing', 'finance'] as $role) {
            foreach ([...self::CARRIED, ...self::ADMIN_ONLY] as $key) {
                $this->assertNotContains($key, $this->roleKeys($role), "{$role} must not gain {$key}");
            }
        }
        // G: Sender authority reaches no Operator or Supervisor key — the chat
        // keys included — on the roles that carry it.
        foreach (self::ADMIN_ONLY as $key) {
            $this->assertContains($key, $this->roleKeys('admin'));
            $this->assertNotContains($key, $this->roleKeys('employee'));
            $this->assertNotContains($key, $this->roleKeys('classification_supervisor'));
            $this->assertFalse(app(P::class)->allows(User::factory()->create(['role' => User::ROLE_EMPLOYEE]), $key));
            $this->assertFalse(app(P::class)->allows(User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]), $key));
        }
    }

    /** G: a person's own Sender grant is not carried onto any Operator or Supervisor key. */
    public function test_a_person_s_sender_grant_reaches_no_operator_or_supervisor_key(): void
    {
        $this->restoreTheDayBefore();
        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->personRow($finance, P::SENDERS_MANAGE, P::EFFECT_ALLOW);

        $this->migration()->up();

        foreach (self::ADMIN_ONLY as $key) {
            $this->assertNull($this->personEffect($finance, $key), "nothing may be written for {$key}");
            $this->assertFalse(app(P::class)->allows($finance->fresh(), $key));
        }
    }

    /** F: an ALLOW stays an allow and a DENY stays a deny, on both Sender keys. */
    public function test_a_person_s_allow_and_deny_are_carried_with_their_effect(): void
    {
        $this->restoreTheDayBefore();
        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->personRow($finance, P::SENDERS_MANAGE, P::EFFECT_ALLOW);
        $this->personRow($employee, P::SENDERS_MANAGE, P::EFFECT_DENY);

        $this->migration()->up();

        foreach (self::CARRIED as $key) {
            $this->assertSame(P::EFFECT_ALLOW, $this->personEffect($finance, $key));
            $this->assertTrue(app(P::class)->allows($finance->fresh(), $key), "a named grant of senders.manage carries {$key}");

            // The employee ROLE carries the key now; the person's own deny of
            // senders.manage must still withhold it from them.
            $this->assertSame(P::EFFECT_DENY, $this->personEffect($employee, $key));
            $this->assertFalse(app(P::class)->allows($employee->fresh(), $key), "a named deny of senders.manage withholds {$key}");
        }

        // The control: an employee with no row of their own holds both by role.
        $other = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        foreach (self::CARRIED as $key) {
            $this->assertTrue(app(P::class)->allows($other, $key));
        }
    }

    public function test_a_statement_already_made_about_a_new_key_is_kept(): void
    {
        $this->restoreTheDayBefore();
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->personRow($employee, P::SENDERS_MANAGE, P::EFFECT_ALLOW);
        $this->insertKeys();
        $this->personRow($employee, P::SENDERS_TELEGRAM_MANAGE, P::EFFECT_DENY);

        $this->migration()->up();

        $this->assertSame(P::EFFECT_DENY, $this->personEffect($employee, P::SENDERS_TELEGRAM_MANAGE));
        $this->assertSame(P::EFFECT_ALLOW, $this->personEffect($employee, P::SENDERS_ENTITIES_MANAGE));
    }

    public function test_running_it_twice_changes_nothing_and_down_removes_only_its_keys(): void
    {
        $this->restoreTheDayBefore();
        $this->migration()->up();
        $count = DB::table('platform_role_permissions')->count();

        $this->migration()->up();
        $this->assertSame($count, DB::table('platform_role_permissions')->count());

        $this->migration()->down();
        foreach ([...self::CARRIED, ...self::ADMIN_ONLY] as $key) {
            $this->assertDatabaseMissing('platform_permissions', ['key' => $key]);
        }
        $this->assertContains(P::SENDERS_MANAGE, $this->roleKeys('employee'), 'down() leaves senders.manage alone');
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** The six keys gone, as they were before this migration ran. */
    private function restoreTheDayBefore(): void
    {
        $this->migration()->down();
    }

    private function insertKeys(): void
    {
        foreach ([...self::CARRIED, ...self::ADMIN_ONLY] as $key) {
            DB::table('platform_permissions')->insertOrIgnore(['key' => $key, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_10_02_000001_add_intake_identity_management_permissions.php');
    }

    private function roleRow(string $role, string $key): void
    {
        DB::table('platform_role_permissions')->insertOrIgnore([
            'role' => $role,
            'permission_id' => DB::table('platform_permissions')->where('key', $key)->value('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function personRow(User $user, string $key, string $effect): void
    {
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $user->id, 'permission_id' => DB::table('platform_permissions')->where('key', $key)->value('id')],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function personEffect(User $user, string $key): ?string
    {
        return DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')
            ->where('up.user_id', $user->id)->where('p.key', $key)
            ->value('up.effect');
    }

    /** @return list<string> */
    private function roleKeys(string $role): array
    {
        return app(P::class)->roleKeys($role);
    }
}
