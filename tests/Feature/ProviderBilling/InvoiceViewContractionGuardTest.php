<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The migration that withdraws the admin ledger default, and its refusal.
 *
 * ## Why a comment was not enough
 *
 * The migration used to delete the role row unconditionally and carry a note
 * saying "grant the named people first". That sequence is not available under an
 * ordinary deployment: `php artisan migrate` runs the migration that CREATES
 * `provider-billing.correct-full` and this one back to back, with no moment in
 * between at which anybody could issue a grant. The written procedure required
 * somebody to interrupt migrations at exactly the right file, and a contraction
 * that strands Finance should not rest on that.
 *
 * So it checks and fails closed, and these tests are the evidence it does. A
 * guard nobody has watched refuse is a guard nobody knows works.
 *
 * ## The two halves
 *
 * On a POPULATED installation it refuses until somebody actually holds the
 * replacement authority by name. On a FRESH one it must not: a new database has
 * nobody to lock out, and refusing there would make the product uninstallable to
 * prove a point about an estate that does not exist.
 */
final class InvoiceViewContractionGuardTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_09_17_000003_remove_admin_role_default_for_provider_billing_view';

    private const VIEW = 'provider-billing.view';

    private const CORRECT_FULL = 'provider-billing.correct-full';

    /**
     * Re-run the contraction against whatever state the test has built.
     *
     * `RefreshDatabase` has already applied it once against an empty database,
     * so the role row is gone and the migration is recorded. Both are undone
     * here so the guard is exercised from the state a real deployment meets.
     */
    private function runContraction(): void
    {
        $this->restoreAdminRoleDefault();
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();

        $this->artisan('migrate', ['--force' => true])->run();
    }

    private function restoreAdminRoleDefault(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::VIEW)->value('id');
        DB::table('platform_role_permissions')->insertOrIgnore([[
            'role' => 'admin',
            'permission_id' => $id,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);
    }

    private function adminRoleStillHoldsTheView(): bool
    {
        $id = DB::table('platform_permissions')->where('key', self::VIEW)->value('id');

        return DB::table('platform_role_permissions')
            ->where('permission_id', $id)->where('role', 'admin')->exists();
    }

    private function grant(User $user, string $key): void
    {
        app(PlatformPermissionService::class)
            ->bootstrapGrant($user->fresh(), $key, new GrantExplicitPermissionCommand);
    }

    // ---- the refusal ---------------------------------------------------------

    public function test_it_refuses_on_a_populated_installation_with_no_replacement_grants(): void
    {
        // Somebody real to lock out, and nobody prepared to take over.
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        try {
            $this->runContraction();
            $this->fail('the contraction ran against an unprepared installation');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(self::VIEW, $e->getMessage());
            $this->assertStringContainsString('grant-explicit-permission', $e->getMessage());
        }

        // The whole point: nothing was taken away.
        $this->assertTrue($this->adminRoleStillHoldsTheView(), 'the role default was removed despite the refusal');
    }

    public function test_it_still_refuses_when_only_one_of_the_two_keys_is_prepared(): void
    {
        /*
         * Half-prepared is not prepared. A named viewer with nobody holding
         * correct-full leaves the estate able to read the ledger and unable to
         * fix a wrong amount from the page, which is a state somebody would
         * discover during a month-end rather than during a deployment.
         */
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->grant(User::factory()->create(['role' => User::ROLE_EMPLOYEE]), self::VIEW);

        try {
            $this->runContraction();
            $this->fail('the contraction ran with only half the preparation');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(self::CORRECT_FULL, $e->getMessage());
            $this->assertStringNotContainsString('  - '.self::VIEW, $e->getMessage(), 'it named a key that WAS prepared');
        }

        $this->assertTrue($this->adminRoleStillHoldsTheView());
    }

    public function test_a_grant_on_a_disabled_person_is_not_preparation(): void
    {
        /*
         * A grant on somebody who cannot sign in is not preparation, and
         * counting it would let the guard pass while the estate is exactly as
         * stranded as before — the worst kind of green.
         */
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        foreach ([self::VIEW, self::CORRECT_FULL] as $key) {
            $person = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
            $this->grant($person, $key);
            $person->forceFill(['disabled_at' => now()])->saveQuietly();
        }

        $this->expectException(RuntimeException::class);
        $this->runContraction();
    }

    // ---- the pass ------------------------------------------------------------

    public function test_it_contracts_once_both_keys_are_held_by_name(): void
    {
        // The control. Without this the refusal above would also pass if the
        // migration had simply become impossible to run.
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $person = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($person, self::VIEW);
        $this->grant($person, self::CORRECT_FULL);

        $this->runContraction();

        $this->assertFalse($this->adminRoleStillHoldsTheView(), 'the role default survived a prepared contraction');
    }

    public function test_a_fresh_installation_migrates_with_nobody_to_protect(): void
    {
        /*
         * No users at all. There is nobody to strand, so refusing would make the
         * product uninstallable in order to protect an estate that does not
         * exist. RefreshDatabase has already proved this once by getting here —
         * it is asserted rather than left implicit.
         */
        $this->assertSame(0, User::query()->count());

        $this->runContraction();

        $this->assertFalse($this->adminRoleStillHoldsTheView());
    }

    public function test_the_refusal_names_what_to_do_next(): void
    {
        /*
         * The message is the handover. Somebody reads it mid-deployment, at
         * speed, and has to learn what to run without opening the migration —
         * "migration failed" would send them to the code or to a rollback.
         */
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        try {
            $this->runContraction();
            $this->fail('expected a refusal');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('php artisan platform:grant-explicit-permission', $message);
            $this->assertStringContainsString(self::VIEW, $message);
            $this->assertStringContainsString(self::CORRECT_FULL, $message);
            // And that nothing was changed, so nobody reaches for a rollback.
            $this->assertStringContainsString('Nothing has been changed', $message);
        }
    }
}
