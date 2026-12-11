<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The admin-only supervisor identity surface: invite one, link an existing
 * record, see what is still unresolved. Nothing more until the supervisor
 * workspace lands.
 */
final class SupervisorIdentityApiTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'تصنيف أ']);
    }

    public function test_an_employee_cannot_reach_it(): void
    {
        $this->freshEmployee();

        $this->getJson('/api/platform/admin/intake/supervisor-identities')->assertStatus(403);
    }

    public function test_a_supervisor_cannot_create_another_supervisor(): void
    {
        $user = $this->loginFresh('sup@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $this->postJson('/api/platform/admin/intake/supervisor-identities/invite', [
            'email' => 'another@example.test',
            'classification_id' => $this->classification->id,
        ])->assertStatus(403);

        $this->assertDatabaseCount('user_invites', 0);
    }

    public function test_an_admin_sees_which_records_are_unresolved(): void
    {
        $unresolved = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف', 'telegram_id' => '20001', 'is_active' => true,
        ]);
        $this->freshAdmin();

        $this->getJson('/api/platform/admin/intake/supervisor-identities')
            ->assertOk()
            ->assertJsonPath('supervisors.0.id', $unresolved->id)
            ->assertJsonPath('supervisors.0.is_resolved', false)
            ->assertJsonPath('supervisors.0.user', null);
    }

    public function test_an_admin_can_invite_a_supervisor_and_the_role_is_forced(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/admin/intake/supervisor-identities/invite', [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
            'role' => User::ROLE_ADMIN,
        ])->assertStatus(201);

        $this->assertDatabaseHas('user_invites', [
            'email' => 'sup@example.test', 'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
        ]);
    }

    public function test_linking_keeps_the_record_id_that_approvals_reference(): void
    {
        $record = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف', 'telegram_id' => '20002', 'is_active' => true,
        ]);
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '20002',
        ]);
        $this->freshAdmin();

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/link-user", [
            'user_id' => $user->id,
        ])->assertOk()
            ->assertJsonPath('supervisor.id', $record->id)
            ->assertJsonPath('supervisor.is_resolved', true);

        $this->assertSame($user->id, (int) $record->fresh()->user_id);
    }

    public function test_a_mismatched_chat_id_is_a_conflict_not_a_repair(): void
    {
        $record = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'مشرف', 'telegram_id' => '20003', 'is_active' => true,
        ]);
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '99999',
        ]);
        $this->freshAdmin();

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/link-user", [
            'user_id' => $user->id,
        ])->assertStatus(409)->assertJsonPath('code', 'telegram_conflict');

        $this->assertNull($record->fresh()->user_id);
    }

    // ---- the non-destructive lifecycle -------------------------------------------

    public function test_an_admin_can_filter_by_classification_and_resolution(): void
    {
        $other = Classification::create(['name' => 'تصنيف ب']);
        $unresolved = $this->record($this->classification, '21001');
        $resolved = $this->record($this->classification, '21002');
        $this->record($other, '21003');

        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '21002',
        ]);
        $resolved->forceFill(['user_id' => $user->id])->save();

        $this->freshAdmin();

        $this->getJson('/api/platform/admin/intake/supervisor-identities?classification_id='.$this->classification->id)
            ->assertOk()->assertJsonCount(2, 'supervisors');

        $this->getJson('/api/platform/admin/intake/supervisor-identities?resolved=0')
            ->assertOk()
            ->assertJsonPath('supervisors.0.id', $unresolved->id)
            ->assertJsonCount(2, 'supervisors');

        $this->getJson('/api/platform/admin/intake/supervisor-identities?resolved=1')
            ->assertOk()
            ->assertJsonCount(1, 'supervisors')
            ->assertJsonPath('supervisors.0.id', $resolved->id);
    }

    public function test_the_page_exposes_safe_delete_and_disable_separately(): void
    {
        $this->freshAdmin();

        $this->getJson('/api/platform/admin/intake/supervisor-identities')
            ->assertOk()
            ->assertJsonPath('capabilities.can_delete', true)
            ->assertJsonPath('capabilities.can_disable', true)
            ->assertJsonPath('capabilities.can_reactivate', true);
    }

    public function test_an_unreferenced_supervisor_can_be_hard_deleted(): void
    {
        $record = $this->record($this->classification, '21004');
        $this->freshAdmin();

        // Nothing is routed there — 404 for no route, 405 if one existed with
        // another verb. Either way the record is still there afterwards.
        $this->getJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/deletion-impact")
            ->assertOk()->assertJsonPath('impact.can_hard_delete', true);
        $this->deleteJson("/api/platform/admin/intake/supervisor-identities/{$record->id}")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertDatabaseMissing('intake_party_supervisors', ['id' => $record->id]);
    }

    public function test_a_supervisor_named_by_an_approval_cannot_be_hard_deleted(): void
    {
        $record = $this->record($this->classification, '21005');
        IntakeSubmission::create([
            'reference' => 'REF21005',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id,
            'status' => IntakeSubmission::STATUS_DONE,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'approved_by_supervisor_id' => $record->id,
        ]);
        $this->freshAdmin();

        $this->getJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/deletion-impact")
            ->assertOk()->assertJsonPath('impact.can_hard_delete', false);
        $this->deleteJson("/api/platform/admin/intake/supervisor-identities/{$record->id}")
            ->assertStatus(409)->assertJsonPath('code', 'supervisor_delete_blocked');
        $this->assertDatabaseHas('audit_events', [
            'action' => 'supervisor.delete_blocked',
            'result' => 'denied',
        ]);
        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $record->id]);
    }

    public function test_an_admin_can_resend_a_pending_invitation(): void
    {
        $this->freshAdmin();
        $first = $this->postJson('/api/platform/admin/intake/supervisor-identities/invite', [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
        ])->assertStatus(201)->json('accept_url');

        $inviteId = DB::table('user_invites')->where('email', 'sup@example.test')->value('id');

        $second = $this->postJson("/api/platform/admin/intake/supervisor-identities/invites/{$inviteId}/resend")
            ->assertOk()->json('accept_url');

        // A new token each time, and still exactly one invitation.
        $this->assertNotSame($first, $second);
        $this->assertSame(1, DB::table('user_invites')->where('email', 'sup@example.test')->count());
    }

    public function test_an_admin_can_link_and_unlink_telegram(): void
    {
        $record = $this->record($this->classification, '21005');
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        $record->forceFill(['user_id' => $user->id])->save();
        $this->freshAdmin();

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/telegram", [
            'telegram_chat_id' => '21999',
        ])->assertOk()->assertJsonPath('supervisor.telegram_id', '21999');

        $this->assertSame('21999', $user->fresh()->telegram_chat_id);

        $this->deleteJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/telegram")
            ->assertOk()
            // The placeholder is an implementation detail, not an identifier.
            ->assertJsonPath('supervisor.telegram_id', null);

        $this->assertNull($user->fresh()->telegram_chat_id);
        // The record survives, keeping the id its approvals name.
        $this->assertSame($record->id, $record->fresh()->id);
    }

    public function test_an_admin_can_deactivate_and_reactivate_without_touching_history(): void
    {
        $record = $this->record($this->classification, '21006');
        // The user answers to the record's own chat. Reactivation now refuses
        // a record whose user no longer matches it (IntakeIdentityDriftGuardTest);
        // this test is about history surviving the round trip, so its identity
        // is a consistent one.
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '21006']);
        $record->forceFill(['user_id' => $user->id])->save();

        $submission = DB::table('intake_submissions')->insertGetId([
            'reference' => 'LIFE001', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'ut-life', 'sender_telegram_id' => '500', 'status' => 'done',
            'approval_status' => 'approved', 'approved_by_supervisor_id' => $record->id,
            'classification_id' => $this->classification->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->freshAdmin();

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/active", ['is_active' => false])
            ->assertOk()->assertJsonPath('supervisor.is_active', false);
        // Disabling the record disables the person too, so somebody taken off
        // the Telegram rota cannot keep deciding on the web.
        $this->assertNotNull($user->fresh()->disabled_at);

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/active", ['is_active' => true])
            ->assertOk()->assertJsonPath('supervisor.is_active', true);
        $this->assertNull($user->fresh()->disabled_at);

        $this->assertSame(
            $record->id,
            (int) DB::table('intake_submissions')->where('id', $submission)->value('approved_by_supervisor_id'),
        );
    }

    public function test_lifecycle_writes_are_denied_to_an_employee(): void
    {
        $record = $this->record($this->classification, '21007');
        $this->freshEmployee();

        $this->postJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/active", ['is_active' => false])
            ->assertStatus(403);
        $this->deleteJson("/api/platform/admin/intake/supervisor-identities/{$record->id}/telegram")
            ->assertStatus(403);

        $this->assertTrue((bool) $record->fresh()->is_active);
    }

    private function record(Classification $classification, string $telegramId): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $classification->id,
            'name' => 'مشرف', 'telegram_id' => $telegramId, 'is_active' => true,
        ]);
    }

    public function test_writes_need_fresh_two_factor(): void
    {
        $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson('/api/platform/admin/intake/supervisor-identities/invite', [
            'email' => 'sup@example.test',
            'classification_id' => $this->classification->id,
        ])->assertStatus(403);

        $this->assertDatabaseCount('user_invites', 0);
    }
}
