<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class AdminIntakePartySupervisorsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    /**
     * Was: the deprecated party endpoint created a Supervisor from a typed name
     * and chat. Since 2026-10-16 a Supervisor is a Platform User, and this
     * endpoint delegates to the same service, which refuses the typed shape
     * (`supervisor_requires_user`) and writes nothing.
     */
    public function test_the_party_endpoint_no_longer_creates_a_supervisor_from_a_typed_chat(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);

        $this->postJson('/api/platform/admin/intake/party-supervisors', [
            'party_id' => $party->id,
            'name' => 'مشرف الجهة',
            'telegram_id' => '700',
        ])->assertUnprocessable()->assertJsonPath('code', 'supervisor_requires_user');

        $this->assertSame(0, IntakePartySupervisor::query()->count());
        $this->assertDatabaseMissing('audit_events', ['action' => 'classification.supervisor.added']);
    }

    public function test_admin_can_list_party_supervisors(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'مشرف', 'telegram_id' => '700']);

        $this->getJson('/api/platform/admin/intake/party-supervisors')
            ->assertOk()
            ->assertJsonPath('supervisors.0.party_id', $party->id)
            ->assertJsonPath('supervisors.0.party_name', 'جهة')
            ->assertJsonPath('supervisors.0.name', 'مشرف');
    }

    public function test_admin_can_update_party_supervisor(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        $supervisor = IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'قديم', 'telegram_id' => '700']);

        $this->patchJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}", [
            'name' => 'جديد',
            'telegram_id' => '701',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('supervisor.name', 'جديد')
            ->assertJsonPath('supervisor.telegram_id', '701')
            ->assertJsonPath('supervisor.is_active', false);

        $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => 'classification.supervisor.updated']);
    }

    public function test_the_delete_route_deactivates_a_supervisor_that_has_no_history_yet(): void
    {
        // This used to hard-delete when there was nothing to lose. It does not
        // any more: the row also carries the platform-user link now, and
        // "nothing to lose yet" is a state that changes the moment somebody
        // approves a request.
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        $supervisor = IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'مشرف', 'telegram_id' => '700', 'is_active' => false]);

        $this->deleteJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}")
            ->assertOk()
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('deactivated', true);

        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $supervisor->id, 'is_active' => false]);
        $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => 'classification.supervisor.disabled']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'classification.supervisor.deleted']);
        // Still listed, because it still exists.
        $this->getJson('/api/platform/admin/intake/party-supervisors')
            ->assertOk()
            ->assertJsonCount(1, 'supervisors');
    }

    public function test_the_delete_route_deactivates_a_supervisor_with_approval_history_without_breaking_the_submission(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        $supervisor = IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'مشرف', 'telegram_id' => '700']);
        $submission = IntakeSubmission::create([
            'reference' => 'HIST2345',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'party_id' => $party->id,
            'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'approved_by_supervisor_id' => $supervisor->id,
            'approved_at' => now(),
        ]);

        $this->deleteJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}")
            ->assertOk()
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('supervisor.is_active', false);

        $this->assertFalse($supervisor->fresh()->is_active);
        $this->assertSame($supervisor->id, $submission->fresh()->approved_by_supervisor_id);
        $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => 'classification.supervisor.disabled']);
    }

    public function test_non_admin_cannot_access_supervisor_endpoints(): void
    {
        $this->freshEmployee();

        $this->getJson('/api/platform/admin/intake/party-supervisors')->assertForbidden();
    }

    public function test_writes_require_fresh_2fa(): void
    {
        $this->intakeAdmin();
        $this->withSession(['2fa_verified_at' => time() - 3600]);
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        $supervisor = IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'مشرف قديم', 'telegram_id' => '701']);

        $this->postJson('/api/platform/admin/intake/party-supervisors', [
            'party_id' => $party->id,
            'name' => 'مشرف',
            'telegram_id' => '700',
        ])->assertForbidden();

        $this->deleteJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $supervisor->id]);
    }

    public function test_non_admin_cannot_deactivate_party_supervisor(): void
    {
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        $supervisor = IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'مشرف', 'telegram_id' => '700']);
        $this->freshEmployee();

        $this->deleteJson("/api/platform/admin/intake/party-supervisors/{$supervisor->id}")->assertForbidden();
        $this->assertDatabaseHas('intake_party_supervisors', ['id' => $supervisor->id]);
    }

    public function test_duplicate_same_telegram_id_under_same_party_is_rejected(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);
        IntakePartySupervisor::create(['intake_party_id' => $party->id, 'name' => 'أ', 'telegram_id' => '700']);

        $this->postJson('/api/platform/admin/intake/party-supervisors', [
            'party_id' => $party->id,
            'name' => 'ب',
            'telegram_id' => '700',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('telegram_id');
    }

    /**
     * Was: the same chat could be typed in for a second party's Supervisor.
     * Creation from a typed chat is retired (see above); a chat stays one
     * person's, and the second record is never written.
     */
    public function test_a_typed_chat_already_supervising_elsewhere_is_never_written_again(): void
    {
        $this->intakeAdmin();
        $first = IntakeParty::create(['name' => 'أ']);
        $this->classificationFor($first);
        $second = IntakeParty::create(['name' => 'ب']);
        $this->classificationFor($second);
        IntakePartySupervisor::create(['intake_party_id' => $first->id, 'name' => 'أ', 'telegram_id' => '700']);

        $this->postJson('/api/platform/admin/intake/party-supervisors', [
            'party_id' => $second->id,
            'name' => 'ب',
            'telegram_id' => '700',
        ])->assertUnprocessable();

        $this->assertSame(1, IntakePartySupervisor::query()->where('telegram_id', '700')->count());
    }

    /**
     * A platform admin who also holds the explicit classifications permission.
     *
     * The deprecated endpoints delegate to the classification service, and that
     * service requires the explicit grant — so an admin session alone is not
     * enough, by design.
     */
    private function intakeAdmin(): User
    {
        $user = $this->freshAdmin();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
