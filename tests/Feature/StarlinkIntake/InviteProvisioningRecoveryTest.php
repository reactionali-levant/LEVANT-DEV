<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use App\Modules\StarlinkIntake\Services\Identity\SupervisorIdentityService;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Platform\Auth\Models\UserInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Accepting an invitation is all of it or none of it.
 *
 * The failure that matters is a sender whose entity assignment does not get
 * written: the account can sign in, sees nothing, has no invitation left to
 * retry, and only a database edit repairs it. So nothing is written unless
 * everything is, and the link still works afterwards.
 *
 * The injected failure here is a real one rather than a mock: the entity is
 * deactivated between sending the invitation and accepting it, which is exactly
 * how this goes wrong in practice.
 */
final class InviteProvisioningRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'جهة أ١',
        ])->save();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    // ---- the happy path still holds ------------------------------------------------

    public function test_a_sender_acceptance_produces_exactly_one_assignment_and_one_record(): void
    {
        $token = $this->inviteSender();

        $this->accept($token)
            ->assertOk()
            ->assertJsonPath('user.role', User::ROLE_SENDER)
            ->assertJsonPath('next', 'setup_2fa');

        $user = $this->invitee();
        $this->assertSame(1, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertSame(1, IntakeSender::where('user_id', $user->id)->count());
        $this->assertNotNull(IntakeIdentityProvisioning::first()->completed_at);
    }

    public function test_a_supervisor_acceptance_produces_exactly_one_classification_assignment(): void
    {
        $token = $this->inviteSupervisor();

        $this->accept($token)
            ->assertOk()
            ->assertJsonPath('user.role', User::ROLE_CLASSIFICATION_SUPERVISOR)
            ->assertJsonPath('next', 'setup_2fa');

        $user = $this->invitee();
        $grants = UserScopeGrant::where('user_id', $user->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame($this->classification->id, (int) $grants->first()->classification_id);
    }

    public function test_a_supervisor_invited_without_a_telegram_chat_can_still_decide(): void
    {
        // The defect this exists for, reported from production: a supervisor
        // provisioned for the web alone got a user, a role and an assignment,
        // and no compatibility record — so `supervisorRecord()` was null
        // forever, every approval button was inert, and the workspace showed
        // "your account is not finished" with nothing anybody could do about
        // it. `linkExistingUser` needs a record to link, `linkTelegram` needs
        // one to bind, and the admin create route demands a real chat id, so
        // there was no repair path from any surface.
        //
        // A sender in the same position has always been fine: it gets the
        // reserved placeholder id. The two paths now agree.
        $token = $this->inviteSupervisor();

        $this->accept($token)->assertOk();

        $user = $this->invitee();
        $records = IntakePartySupervisor::where('user_id', $user->id)->get();

        $this->assertCount(1, $records, 'a web-only supervisor was left with nothing to decide with');
        $record = $records->first();
        $this->assertTrue((bool) $record->is_active);
        $this->assertSame($this->classification->id, (int) $record->classification_id);
        // Not a chat id, and no matcher will ever route to it — the bot stays
        // silent for this person until an administrator links a real chat.
        $this->assertSame('pending:'.$user->id, $record->telegram_id);
        $this->assertSame($record->id, (int) IntakeIdentityProvisioning::first()->intake_party_supervisor_id);

        // Stated at the symptom too, because the assertions above would all
        // hold for a record the Request Center still refused to accept.
        $this->assertNotNull(app(RequestCenterService::class)->supervisorRecord($user));
    }

    public function test_a_web_only_supervisor_can_later_be_given_a_telegram_chat(): void
    {
        // The other half of the repair path: the placeholder is replaced in
        // place, so the record keeps the primary key every approval names.
        $this->accept($this->inviteSupervisor())->assertOk();

        $user = $this->invitee();
        $record = IntakePartySupervisor::where('user_id', $user->id)->firstOrFail();

        app(SupervisorIdentityService::class)->linkTelegram($this->admin, $record->id, '7654321');

        $this->assertSame($record->id, IntakePartySupervisor::where('user_id', $user->id)->firstOrFail()->id);
        $this->assertSame('7654321', $record->fresh()->telegram_id);
        $this->assertSame('7654321', $user->fresh()->telegram_chat_id);
    }

    public function test_the_role_is_forced_by_the_server_not_the_payload(): void
    {
        $token = $this->inviteSender();

        $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ])->assertOk()->assertJsonPath('user.role', User::ROLE_SENDER);

        $this->assertFalse((bool) $this->invitee()->is_admin);
    }

    public function test_finalisation_is_idempotent_when_the_provisioning_row_is_already_complete(): void
    {
        $token = $this->inviteSender();
        $this->accept($token)->assertOk();
        $user = $this->invitee();

        // Calling the finalizer again directly is the replay this guards
        // against — the token itself is already spent.
        app(SenderIdentityService::class)->finalizeInvitation(
            IntakeIdentityProvisioning::firstOrFail(), $user,
        );

        $this->assertSame(1, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertSame(1, IntakeSender::where('user_id', $user->id)->count());
    }

    // ---- failure leaves nothing behind ------------------------------------------------

    /** @return array<string,array{string}> */
    public static function invitationKinds(): array
    {
        return ['sender' => ['sender'], 'supervisor' => ['supervisor']];
    }

    #[DataProvider('invitationKinds')]
    public function test_a_failure_during_provisioning_writes_nothing_at_all(string $kind): void
    {
        $token = $kind === 'sender' ? $this->inviteSender() : $this->inviteSupervisor();
        $this->breakHierarchy($kind);

        $this->accept($token)
            ->assertStatus(409)
            ->assertJsonPath('code', 'provisioning_failed')
            ->assertJsonPath('retryable', true)
            ->assertJsonPath('next', 'retry_invitation');

        // No account, no password, no assignment, no compatibility record.
        $this->assertNull(User::where('email', 'invitee@example.test')->first());
        $this->assertSame(0, UserScopeGrant::query()->count());
        $this->assertSame(0, IntakeSender::query()->count());
        $this->assertSame(0, IntakePartySupervisor::query()->count());
        $this->assertNull(IntakeIdentityProvisioning::first()->completed_at);
    }

    #[DataProvider('invitationKinds')]
    public function test_a_failed_acceptance_leaves_the_invitation_usable(string $kind): void
    {
        $token = $kind === 'sender' ? $this->inviteSender() : $this->inviteSupervisor();
        $this->breakHierarchy($kind);

        $this->accept($token)->assertStatus(409);

        $invite = UserInvite::firstOrFail();
        $this->assertNull($invite->accepted_at);
        $this->assertNull($invite->accepted_user_id);
        $this->assertTrue($invite->isUsable());
    }

    public function test_a_failed_acceptance_never_logs_anybody_in(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');

        $this->accept($token)->assertStatus(409);

        $this->assertGuest();
    }

    public function test_the_failure_response_carries_a_safe_reason_and_no_secrets(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');

        $body = (string) $this->accept($token)->assertStatus(409)->getContent();

        // A short code from this codebase, not an exception message.
        $this->assertStringContainsString('entity_inactive', $body);
        $this->assertStringNotContainsString($token, $body);
        $this->assertStringNotContainsString('CorrectHorse99', $body);
        foreach (['secret', 'token_hash', 'Exception', 'SQLSTATE', 'stack'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $body);
        }
    }

    public function test_the_failure_is_audited_without_secrets(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');

        $this->accept($token)->assertStatus(409);

        $metadata = (string) DB::table('audit_events')
            ->where('action', 'user.invite.provisioning_failed')->value('metadata');

        $this->assertStringContainsString('entity_inactive', $metadata);
        $this->assertStringNotContainsString($token, $metadata);
        $this->assertStringNotContainsString('invitee@example.test', $metadata);
        // And no success was recorded for an acceptance that did not happen.
        $this->assertDatabaseMissing('audit_events', ['action' => 'user.invite.accepted']);
    }

    public function test_a_failed_supervisor_acceptance_grants_no_approval_authority(): void
    {
        $token = $this->inviteSupervisor();
        $this->breakHierarchy('supervisor');

        $this->accept($token)->assertStatus(409);

        $this->assertSame(0, User::where('role', User::ROLE_CLASSIFICATION_SUPERVISOR)->count());
        $this->assertSame(0, IntakePartySupervisor::query()->count());
        $this->assertSame(0, UserScopeGrant::query()->count());
    }

    // ---- retry ---------------------------------------------------------------------------

    #[DataProvider('invitationKinds')]
    public function test_retrying_after_the_cause_is_fixed_completes_the_same_invitation(string $kind): void
    {
        $token = $kind === 'sender' ? $this->inviteSender() : $this->inviteSupervisor();
        $this->breakHierarchy($kind);
        $this->accept($token)->assertStatus(409);

        $this->repairHierarchy($kind);

        // Retry is the invitee opening the same link again. There is no
        // separate recovery mechanism because there is no partial state.
        $this->accept($token)->assertOk()->assertJsonPath('next', 'setup_2fa');

        $user = $this->invitee();
        $this->assertSame(1, User::where('email', 'invitee@example.test')->count());
        $this->assertSame(1, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertSame(
            1,
            $kind === 'sender'
                ? IntakeSender::where('user_id', $user->id)->count()
                : IntakeIdentityProvisioning::whereNotNull('completed_at')->count(),
        );
        $this->assertNotNull(IntakeIdentityProvisioning::first()->completed_at);
    }

    public function test_a_repeated_failure_does_not_accumulate_users_or_grants(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');

        $this->accept($token)->assertStatus(409);
        $this->accept($token)->assertStatus(409);
        $this->accept($token)->assertStatus(409);

        $this->assertSame(0, User::where('email', 'invitee@example.test')->count());
        $this->assertSame(0, UserScopeGrant::query()->count());
        $this->assertSame(0, IntakeSender::query()->count());
    }

    public function test_a_successful_retry_does_not_reset_a_password_or_two_factor_of_an_existing_sender(): void
    {
        // An existing sender being re-invited: the failed attempt must not have
        // touched their password, and the retry must not either beyond setting
        // the one they just chose.
        $existing = User::factory()->create([
            'email' => 'invitee@example.test', 'role' => User::ROLE_SENDER,
        ]);
        $originalHash = $existing->password;
        $originalPasswordSetAt = $existing->password_set_at;

        $token = $this->inviteSender();
        $this->breakHierarchy('sender');
        $this->accept($token)->assertStatus(409);

        // Untouched by the failure.
        $this->assertSame($originalHash, $existing->fresh()->password);
        $this->assertEquals($originalPasswordSetAt, $existing->fresh()->password_set_at);

        $this->repairHierarchy('sender');
        $this->accept($token)->assertOk();

        $after = $existing->fresh();
        $this->assertSame($existing->id, $after->id);
        $this->assertNotSame($originalHash, $after->password);
        // TOTP enrolment is never cleared by acceptance; the invitee is simply
        // routed to set it up if they have none.
        $this->assertSame(0, DB::table('user_two_factor')->where('user_id', $after->id)->count());
    }

    public function test_the_invitation_is_still_single_use_after_a_successful_acceptance(): void
    {
        $token = $this->inviteSender();
        $this->accept($token)->assertOk();

        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'invite_invalid');

        $this->assertSame(1, User::where('email', 'invitee@example.test')->count());
        $this->assertSame(1, UserScopeGrant::query()->count());
    }

    public function test_an_expired_invitation_is_still_refused(): void
    {
        $token = $this->inviteSender();
        UserInvite::firstOrFail()->forceFill(['expires_at' => now()->subDay()])->save();

        $this->accept($token)->assertStatus(410)->assertJsonPath('code', 'invite_invalid');
    }

    public function test_a_completed_acceptance_records_exactly_one_success(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');
        $this->accept($token)->assertStatus(409);
        $this->repairHierarchy('sender');
        $this->accept($token)->assertOk();
        // And the spent link cannot add a second.
        $this->accept($token)->assertStatus(410);

        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.invite.accepted')->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'sender.user.linked')->count());
        $this->assertSame(1, IntakeIdentityProvisioning::whereNotNull('completed_at')->count());
    }

    public function test_two_finalisations_racing_on_the_same_provisioning_row_complete_it_once(): void
    {
        $token = $this->inviteSender();
        $this->accept($token)->assertOk();

        $user = $this->invitee();
        $provisioning = IntakeIdentityProvisioning::firstOrFail();
        $completedAt = $provisioning->completed_at;

        // Both hold a stale copy from before completion, which is what a
        // genuine race looks like from each side.
        $stale = $provisioning->replicate();
        $stale->id = $provisioning->id;
        $stale->completed_at = null;

        app(SenderIdentityService::class)->finalizeInvitation($stale, $user);
        app(SenderIdentityService::class)->finalizeInvitation($stale, $user);

        $this->assertEquals($completedAt, $provisioning->fresh()->completed_at);
        $this->assertSame(1, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertSame(1, IntakeSender::where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'sender.user.linked')->count());
    }

    // ---- the verifier sees the difference -------------------------------------------------

    public function test_the_verifier_is_clean_after_a_failed_acceptance_because_nothing_exists(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');
        $this->accept($token)->assertStatus(409);

        // Nothing partial was created, so there is nothing broken to report —
        // which is the whole point of the atomic design.
        $this->artisan('intake:verify-platform-identities')->assertExitCode(0);
        $this->artisan('users:verify-assignments')->assertExitCode(0);
    }

    public function test_the_verifier_is_clean_after_a_successful_retry(): void
    {
        $token = $this->inviteSender();
        $this->breakHierarchy('sender');
        $this->accept($token)->assertStatus(409);
        $this->repairHierarchy('sender');
        $this->accept($token)->assertOk();

        $this->artisan('intake:verify-platform-identities')->assertExitCode(0);
        $this->artisan('users:verify-assignments')->assertExitCode(0);
    }

    // ---- helpers -------------------------------------------------------------------------------

    private function inviteSender(): string
    {
        return app(SenderIdentityService::class)->invite($this->admin, [
            'email' => 'invitee@example.test',
            'name' => 'مدعو',
            'entity_id' => $this->entity->id,
        ])['token'];
    }

    private function inviteSupervisor(): string
    {
        return app(SupervisorIdentityService::class)->invite($this->admin, [
            'email' => 'invitee@example.test',
            'name' => 'مدعو',
            'classification_id' => $this->classification->id,
        ])['token'];
    }

    /**
     * The realistic injected failure: somebody deactivated the target between
     * the invitation being sent and the invitee opening it.
     */
    private function breakHierarchy(string $kind): void
    {
        $kind === 'sender'
            ? $this->entity->forceFill(['is_active' => false])->save()
            : $this->classification->forceFill(['is_active' => false])->save();
    }

    private function repairHierarchy(string $kind): void
    {
        $kind === 'sender'
            ? $this->entity->forceFill(['is_active' => true])->save()
            : $this->classification->forceFill(['is_active' => true])->save();
    }

    private function accept(string $token): TestResponse
    {
        return $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ]);
    }

    private function invitee(): User
    {
        return User::where('email', 'invitee@example.test')->firstOrFail();
    }
}
