<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ClassificationIntakeConfigService;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * A supervisor's primary key is the only record of who approved or rejected
 * each activation request. The person it names may have left years ago and
 * there is nothing to reconstruct it from, so the row is never deleted —
 * deactivating is what taking somebody off the rota means.
 *
 * These cover both halves of that: the application refuses to delete, and the
 * database refuses too, for when the application is not what is running.
 */
final class SupervisorApprovalAttributionTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'تصنيف أ']);
    }

    // ---- the record survives ----------------------------------------------------

    public function test_deactivating_preserves_the_primary_key_the_user_link_and_both_approval_references(): void
    {
        $supervisor = $this->supervisor('30001');
        $originalId = $supervisor->id;
        $user = $this->linkedUser($supervisor, '30001');

        $approved = $this->submission(['approved_by_supervisor_id' => $supervisor->id]);
        $rejected = $this->submission(['rejected_by_supervisor_id' => $supervisor->id]);

        $admin = $this->intakeAdmin();
        $this->deleteJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}")
            ->assertOk()->assertJsonPath('deactivated', true);

        $fresh = $supervisor->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($originalId, $fresh->id);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertSame($user->id, (int) $fresh->user_id);
        $this->assertSame($this->classification->id, (int) $fresh->classification_id);
        // The Telegram identity stays too — a historical view has to be able to
        // say who this was, not just that somebody existed.
        $this->assertSame('30001', $fresh->telegram_id);

        $this->assertSame($originalId, (int) $approved->fresh()->approved_by_supervisor_id);
        $this->assertSame($originalId, (int) $rejected->fresh()->rejected_by_supervisor_id);
    }

    public function test_a_historical_submission_still_resolves_the_supervisor_and_its_person(): void
    {
        $supervisor = $this->supervisor('30002');
        $user = $this->linkedUser($supervisor, '30002');
        $this->submission(['approved_by_supervisor_id' => $supervisor->id]);
        $admin = $this->intakeAdmin();

        $this->service()->disableSupervisor($admin, $this->classification, $supervisor->id);

        $row = DB::table('intake_submissions as s')
            ->join('intake_party_supervisors as v', 'v.id', '=', 's.approved_by_supervisor_id')
            ->leftJoin('users as u', 'u.id', '=', 'v.user_id')
            ->first(['v.id as supervisor_id', 'v.name', 'u.email']);

        $this->assertSame($supervisor->id, (int) $row->supervisor_id);
        $this->assertSame('مشرف', $row->name);
        $this->assertSame($user->email, $row->email);
    }

    // ---- operational eligibility --------------------------------------------------

    public function test_a_deactivated_supervisor_cannot_approve_or_reject(): void
    {
        $supervisor = $this->supervisor('30003');
        $submission = $this->submission([
            'classification_id' => $this->classification->id,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);

        $approvals = app(IntakeApprovalService::class);
        $this->assertTrue($approvals->supervisorCanApprove($supervisor, $submission->fresh()));

        $admin = $this->intakeAdmin();
        $this->service()->disableSupervisor($admin, $this->classification, $supervisor->id);

        $this->assertFalse($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()));
        // And it is no longer reachable by chat id either, so the bot will not
        // even offer it the decision.
        $this->assertNull($approvals->activeSupervisorByTelegramIdForSubmission('30003', $submission->id));
    }

    // ---- a revoked platform account keeps nothing --------------------------------

    /**
     * Disabling the person must end their approval authority over the bot.
     *
     * `UsersController::disable()` sets `users.disabled_at` and deletes API
     * tokens, and that is the platform's canonical revocation — but it does not
     * touch `intake_party_supervisors`, and approval authorized on that row's
     * `is_active` flag alone. So an offboarded supervisor whose chat id still
     * worked kept approve/reject over every pending request in their
     * classification, through a channel the platform UI does not show.
     *
     * Both halves are asserted: the bot must not resolve them from a chat id,
     * and the decision itself must refuse even if a resolved row is handed to
     * it — the second is what makes the transactional re-check inside
     * `approve()`/`reject()` fail closed too.
     */
    public function test_a_disabled_platform_user_loses_supervisor_approval_authority(): void
    {
        $supervisor = $this->supervisor('30020');
        $user = $this->linkedUser($supervisor, '30020');
        $submission = $this->submission([
            'classification_id' => $this->classification->id,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);

        $approvals = app(IntakeApprovalService::class);

        // The control: while enabled, this person can decide.
        $this->assertTrue($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()));
        $this->assertNotNull($approvals->activeSupervisorByTelegramIdForSubmission('30020', $submission->id));

        // The platform's canonical revocation, and nothing else.
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertNull($approvals->activeSupervisorByTelegramIdForSubmission('30020', $submission->id),
            'a disabled account is still reachable by chat id');
        $this->assertFalse($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()),
            'a disabled account can still approve');

        // The row itself is untouched — revocation is not deletion, and the
        // approval attribution this file exists to protect still resolves.
        $this->assertTrue((bool) $supervisor->fresh()->is_active);
    }

    public function test_re_enabling_the_person_restores_approval_authority(): void
    {
        // Fail-closed must be reversible, or "disabled" becomes "destroyed".
        $supervisor = $this->supervisor('30021');
        $user = $this->linkedUser($supervisor, '30021');
        $submission = $this->submission([
            'classification_id' => $this->classification->id,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
        $approvals = app(IntakeApprovalService::class);

        $user->forceFill(['disabled_at' => now()])->save();
        $this->assertFalse($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()));

        $user->forceFill(['disabled_at' => null])->save();
        $this->assertTrue($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()));
        $this->assertNotNull($approvals->activeSupervisorByTelegramIdForSubmission('30021', $submission->id));
    }

    /**
     * An UNLINKED row is governed by `is_active`, exactly as before.
     *
     * `user_id` is nullable and is written only by `SupervisorIdentityService`,
     * so rows predating identity linking carry none. Requiring a platform user
     * would revoke every one of them at once — a change to who may approve,
     * which is not what this finding is about. The defect was that a REVOKED
     * account kept authority; an unlinked row has no account to revoke, and an
     * administrator deactivates it directly.
     */
    public function test_a_supervisor_with_no_platform_user_is_unaffected(): void
    {
        $supervisor = $this->supervisor('30022');
        $submission = $this->submission([
            'classification_id' => $this->classification->id,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
        $approvals = app(IntakeApprovalService::class);

        $this->assertNull($supervisor->user_id);
        $this->assertTrue($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()));
        $this->assertNotNull($approvals->activeSupervisorByTelegramIdForSubmission('30022', $submission->id));
    }

    /**
     * A linked identity can never point at a person who does not exist.
     *
     * The guard fails closed when `user_id` resolves to nothing, and this
     * asserts why that branch is belt-and-braces rather than the load-bearing
     * part: the foreign key refuses the dangling link outright, so the state is
     * unreachable even from raw SQL. Worth pinning — if the constraint were
     * ever relaxed, the guard would silently become the only thing standing
     * between a deleted account and approval authority.
     */
    public function test_the_database_refuses_to_link_a_supervisor_to_a_missing_user(): void
    {
        $supervisor = $this->supervisor('30023');

        $this->expectException(QueryException::class);
        $supervisor->forceFill(['user_id' => 999_999])->save();
    }

    public function test_reactivation_restores_operational_eligibility(): void
    {
        $supervisor = $this->supervisor('30004');
        $submission = $this->submission([
            'classification_id' => $this->classification->id,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);

        $admin = $this->intakeAdmin();
        $this->service()->disableSupervisor($admin, $this->classification, $supervisor->id);
        $this->service()->reactivateSupervisor($admin, $this->classification, $supervisor->id);

        $approvals = app(IntakeApprovalService::class);
        $this->assertTrue($approvals->supervisorCanApprove($supervisor->fresh(), $submission->fresh()));
        $this->assertSame(
            $supervisor->id,
            $approvals->activeSupervisorByTelegramIdForSubmission('30004', $submission->id)?->id,
        );
        $this->assertDatabaseHas('audit_events', [
            'module' => 'accounts', 'action' => 'classification.supervisor.reactivated',
        ]);
    }

    public function test_reactivation_needs_fresh_two_factor_and_admin(): void
    {
        $supervisor = $this->supervisor('30005');
        $supervisor->forceFill(['is_active' => false])->save();

        $this->intakeAdmin();
        $this->withSession(['2fa_verified_at' => time() - 3600]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
        $this->postJson(
            "/api/accounts/master-data/admin/classifications/{$this->classification->id}/supervisors/{$supervisor->id}/reactivate"
        )->assertStatus(403);

        $this->assertFalse((bool) $supervisor->fresh()->is_active);
    }

    public function test_an_admin_can_reactivate_over_http(): void
    {
        $supervisor = $this->supervisor('30006');
        $supervisor->forceFill(['is_active' => false])->save();

        $this->intakeAdmin();
        $this->postJson(
            "/api/accounts/master-data/admin/classifications/{$this->classification->id}/supervisors/{$supervisor->id}/reactivate"
        )->assertOk()
            ->assertJsonPath('reactivated', true)
            ->assertJsonPath('supervisor.is_active', true);

        $this->assertTrue((bool) $supervisor->fresh()->is_active);
    }

    // ---- nothing can delete it -------------------------------------------------------

    public function test_no_api_route_hard_deletes_a_supervisor(): void
    {
        $supervisor = $this->supervisor('30007');
        $this->intakeAdmin();

        // Both delete-shaped routes. Neither removes the row.
        $this->deleteJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}")->assertOk();
        $this->deleteJson(
            "/api/accounts/master-data/admin/classifications/{$this->classification->id}/supervisors/{$supervisor->id}"
        )->assertOk();

        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $supervisor->id]);
        $this->assertSame(1, IntakePartySupervisor::count());
    }

    public function test_the_model_refuses_a_direct_delete(): void
    {
        $supervisor = $this->supervisor('30008');

        try {
            $supervisor->delete();
            $this->fail('a supervisor identity must not be deletable');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('supervisor_delete_forbidden', $e->getMessage());
        }

        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $supervisor->id]);
    }

    public function test_the_database_refuses_to_delete_a_supervisor_that_approved_something(): void
    {
        $supervisor = $this->supervisor('30009');
        $this->submission(['approved_by_supervisor_id' => $supervisor->id]);

        // Bypassing the model guard entirely — this is the two-in-the-morning
        // case the foreign key exists for.
        $this->enableForeignKeys();

        $this->expectException(QueryException::class);
        DB::table('intake_party_supervisors')->where('id', $supervisor->id)->delete();
    }

    public function test_the_database_refuses_to_delete_a_supervisor_that_rejected_something(): void
    {
        $supervisor = $this->supervisor('30010');
        $this->submission(['rejected_by_supervisor_id' => $supervisor->id]);

        $this->enableForeignKeys();

        $this->expectException(QueryException::class);
        DB::table('intake_party_supervisors')->where('id', $supervisor->id)->delete();
    }

    public function test_deleting_a_deprecated_party_no_longer_takes_its_supervisors_with_it(): void
    {
        // The cascade that used to exist here was the quiet path: nobody asked
        // to remove a supervisor, and the approval attribution went anyway.
        $party = DB::table('intake_parties')->insertGetId([
            'name' => 'جهة قديمة',
            'classification_id' => $this->classification->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $supervisor = $this->supervisor('30011');
        $supervisor->forceFill(['intake_party_id' => $party])->save();
        $submission = $this->submission(['approved_by_supervisor_id' => $supervisor->id]);

        $this->enableForeignKeys();
        DB::table('intake_parties')->where('id', $party)->delete();

        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $supervisor->id]);
        $this->assertNull($supervisor->fresh()->intake_party_id);
        $this->assertSame($supervisor->id, (int) $submission->fresh()->approved_by_supervisor_id);
        $this->assertSame($this->classification->id, (int) $supervisor->fresh()->classification_id);
    }

    public function test_the_approval_foreign_keys_restrict_rather_than_null(): void
    {
        // The documented choice, asserted rather than assumed. On SQLite the
        // rule lives in the table's own DDL.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('DDL inspection here is SQLite-specific; MySQL is covered by the refusal tests.');
        }

        $sql = (string) DB::table('sqlite_master')
            ->where('type', 'table')->where('name', 'intake_submissions')->value('sql');

        foreach (['approved_by_supervisor_id', 'rejected_by_supervisor_id'] as $column) {
            $this->assertMatchesRegularExpression(
                '/foreign key\("'.$column.'"\) references "?intake_party_supervisors"?\("id"\) on delete restrict/i',
                $sql,
                $column.' must restrict, not null out',
            );
        }
    }

    /**
     * Was: the legacy allow-list screen deactivated a linked Sender rather than
     * deleting it. That screen is retired (2026-10-16), and the protection it
     * relied on is the model's own: a row that has become somebody's platform
     * identity is never deleted out from under them.
     */
    public function test_a_linked_sender_is_never_removed_out_from_under_its_user(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER]);
        $sender = IntakeSender::create([
            'telegram_id' => '30020', 'label' => 'مرسل', 'is_active' => true,
        ]);
        $sender->forceFill(['user_id' => $user->id, 'classification_id' => $this->classification->id])->save();

        $this->intakeAdmin();
        $this->deleteJson("/api/platform/admin/intake/senders/{$sender->id}")->assertNotFound();

        try {
            $sender->delete();
            $this->fail('a linked Sender was deleted');
        } catch (RuntimeException) {
        }
        $this->assertDatabaseHas('intake_senders', ['id' => $sender->id]);
        $this->assertSame($user->id, (int) $sender->fresh()->user_id);
    }

    public function test_the_model_refuses_to_delete_a_linked_sender(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER]);
        $sender = IntakeSender::create([
            'telegram_id' => '30021', 'label' => 'مرسل', 'is_active' => true,
        ]);
        $sender->forceFill(['user_id' => $user->id])->save();

        try {
            $sender->delete();
            $this->fail('a linked sender must not be deletable');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sender_delete_forbidden', $e->getMessage());
        }

        $this->assertDatabaseHas('intake_senders', ['id' => $sender->id]);
    }

    // ---- fixtures ------------------------------------------------------------------------

    private function service(): ClassificationIntakeConfigService
    {
        return app(ClassificationIntakeConfigService::class);
    }

    /**
     * An admin holding the explicit classification-management permission, which
     * is what ClassificationIntakeConfigService requires, plus the Referer the
     * module's stateful routes need.
     */
    private function intakeAdmin(): User
    {
        $user = $this->freshAdmin();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user->fresh();
    }

    private function supervisor(string $telegramId): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف',
            'telegram_id' => $telegramId,
            'is_active' => true,
        ]);
    }

    private function linkedUser(IntakePartySupervisor $supervisor, string $chatId): User
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => $chatId,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();
        $supervisor->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    /** @param array<string,mixed> $overrides */
    private function submission(array $overrides = []): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => 'REF'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'classification_id' => $this->classification->id,
        ] + $overrides);
    }

    /**
     * SQLite ignores foreign keys unless asked not to, and the test connection
     * does not ask. These assertions are about the constraint, so they need it.
     */
    private function enableForeignKeys(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }
        $this->assertTrue(Schema::hasTable('intake_party_supervisors'));
    }
}
