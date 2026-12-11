<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * A sender is a platform user, an entity assignment and an allow-list row that
 * all agree. These cover the ways that agreement can be attacked: a forged
 * entity, a supervisor reaching outside its own classification, a role smuggled
 * in through the payload, and a replayed acceptance.
 */
final class SenderIdentityProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private Classification $ownClassification;

    private Classification $foreignClassification;

    private Entity $ownEntity;

    private Entity $foreignEntity;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownClassification = Classification::create(['name' => 'تصنيف أ']);
        $this->foreignClassification = Classification::create(['name' => 'تصنيف ب']);
        $this->ownEntity = $this->entity($this->ownClassification, 'جهة أ١');
        $this->foreignEntity = $this->entity($this->foreignClassification, 'جهة ب١');

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    // ---- invitation ------------------------------------------------------------

    public function test_admin_invitation_forces_the_sender_role_and_records_the_hierarchy(): void
    {
        $result = $this->service()->invite($this->admin, [
            'email' => 'Invitee@Example.test',
            'name' => 'مرسل',
            'entity_id' => $this->ownEntity->id,
            'classification_id' => $this->ownClassification->id,
            // Whatever a client sends, the role is this service's constant.
            'role' => User::ROLE_ADMIN,
        ]);

        $this->assertSame(User::ROLE_SENDER, $result['invite']->role);
        $this->assertSame('invitee@example.test', $result['invite']->email);
        $this->assertSame(User::ROLE_SENDER, $result['provisioning']->role);
        $this->assertSame($this->ownEntity->id, $result['provisioning']->entity_id);
        $this->assertSame($this->ownClassification->id, $result['provisioning']->classification_id);
        $this->assertNull($result['provisioning']->completed_at);
    }

    public function test_the_raw_token_is_returned_once_and_never_stored_or_audited(): void
    {
        $result = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
        ]);

        $token = $result['token'];
        $this->assertNotSame('', $token);
        $this->assertNotSame($token, $result['invite']->token_hash);
        $this->assertDatabaseMissing('user_invites', ['token_hash' => $token]);
        $this->assertDatabaseMissing('intake_identity_provisionings', ['telegram_chat_id' => $token]);

        foreach (\DB::table('audit_events')->pluck('metadata') as $metadata) {
            $this->assertStringNotContainsString($token, (string) $metadata);
        }
    }

    public function test_a_classification_that_is_not_the_entitys_own_is_a_forgery(): void
    {
        $this->expectExceptionMessage('entity_outside_classification');

        $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
            'classification_id' => $this->foreignClassification->id,
        ]);
    }

    public function test_a_supervisor_cannot_invite_into_another_classification(): void
    {
        $supervisor = $this->supervisorFor($this->ownClassification);

        $this->expectExceptionMessage('entity_outside_classification');

        $this->service()->invite($supervisor, [
            'email' => 'invitee@example.test',
            // The entity is real; it just is not this supervisor's.
            'entity_id' => $this->foreignEntity->id,
        ]);
    }

    public function test_a_supervisor_without_a_usable_assignment_fails_closed(): void
    {
        $stranded = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);

        $this->expectExceptionMessage('assignment_invalid');

        $this->service()->actingClassificationId($stranded);
    }

    public function test_an_inactive_entity_cannot_be_invited_into(): void
    {
        $this->ownEntity->forceFill(['is_active' => false])->save();

        $this->expectExceptionMessage('entity_inactive');

        $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
        ]);
    }

    public function test_an_entity_under_a_deactivated_classification_cannot_be_invited_into(): void
    {
        $this->ownClassification->forceFill(['is_active' => false])->save();

        $this->expectExceptionMessage('classification_inactive');

        $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
        ]);
    }

    public function test_inviting_an_existing_non_sender_is_refused_rather_than_re_roled(): void
    {
        User::factory()->create(['email' => 'staff@example.test', 'role' => User::ROLE_EMPLOYEE]);

        $this->expectExceptionMessage('user_role_conflict');

        $this->service()->invite($this->admin, [
            'email' => 'staff@example.test',
            'entity_id' => $this->ownEntity->id,
        ]);
    }

    // ---- re-inviting somebody who is already a sender ---------------------------

    public function test_re_inviting_an_existing_sender_completes_instead_of_failing(): void
    {
        /*
         * The reported failure. Somebody already carries an `intake_senders`
         * row — added directly by an admin, or from an earlier invitation —
         * and is invited again to widen or repair their access. Acceptance
         * answered `provisioning_failed` and wrote nothing.
         *
         * `upsertCompatibilityRow` looked for a row to adopt by the
         * provisioning's own `intake_sender_id` and by the pre-bound chat id,
         * but never by the user. With neither of those recorded it built a
         * SECOND row for a user who already had one, and
         * `intake_senders_user_unique` refused it — as a QueryException, which
         * is not one of this flow's named refusals, so the reason degraded to
         * the generic code and the operator was told nothing at all.
         */
        $existing = User::factory()->create([
            'email' => 'again@example.test',
            'role' => User::ROLE_SENDER,
        ]);
        $sender = new IntakeSender;
        $sender->forceFill([
            'user_id' => $existing->id,
            'telegram_id' => 'pending:'.$existing->id,
            'label' => 'مرسل قديم',
            'entity_id' => $this->ownEntity->id,
            'classification_id' => $this->ownClassification->id,
            'is_active' => true,
        ])->save();

        $second = $this->entity($this->ownClassification, 'جهة أ٣');
        $token = $this->service()->invite($this->admin, [
            'email' => 'again@example.test',
            'entity_ids' => [$this->ownEntity->id, $second->id],
            'classification_id' => $this->ownClassification->id,
        ])['token'];

        $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ])->assertOk();

        // One row for one person, which is what the unique index says.
        $this->assertSame(1, IntakeSender::where('user_id', $existing->id)->count());
        $adopted = IntakeSender::where('user_id', $existing->id)->firstOrFail();
        $this->assertSame($sender->id, $adopted->id, 'a second allow-list row was created beside the first');
        $this->assertTrue((bool) $adopted->is_active);

        // And the widened access actually landed.
        $this->assertSame(
            [$this->ownEntity->id, $second->id],
            UserScopeGrant::where('user_id', $existing->id)->pluck('entity_id')
                ->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        );
        $this->assertNotNull(IntakeIdentityProvisioning::first()->completed_at);
    }

    public function test_a_sender_row_belonging_to_somebody_else_is_still_refused_by_name(): void
    {
        /*
         * The control. Adopting by user must not become "adopt whatever row is
         * lying around" — a chat id that belongs to a different person stays a
         * named refusal, not a silent takeover.
         */
        $other = User::factory()->create(['email' => 'other@example.test', 'role' => User::ROLE_SENDER]);
        $sender = new IntakeSender;
        $sender->forceFill([
            'user_id' => $other->id,
            'telegram_id' => '900700',
            'label' => 'شخص آخر',
            'entity_id' => $this->ownEntity->id,
            'classification_id' => $this->ownClassification->id,
            'is_active' => true,
        ])->save();

        // Refused at the invitation, before a link is ever issued — which is
        // better than refusing at acceptance, because the person never
        // receives a link that cannot work.
        $this->expectExceptionMessage('sender_already_linked');

        $this->service()->invite($this->admin, [
            'email' => 'fresh@example.test',
            'entity_id' => $this->ownEntity->id,
            'telegram_chat_id' => '900700',
        ]);
    }

    // ---- acceptance -------------------------------------------------------------

    public function test_accepting_the_invitation_creates_the_user_the_grant_and_the_allow_list_row(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'name' => 'مرسل',
            'entity_id' => $this->ownEntity->id,
        ])['token'];

        $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ])->assertOk()
            ->assertJsonPath('user.role', User::ROLE_SENDER)
            // Forced onboarding is untouched by any of this.
            ->assertJsonPath('next', 'setup_2fa');

        $user = User::where('email', 'invitee@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_SENDER, $user->role);

        $grants = UserScopeGrant::where('user_id', $user->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame($this->ownEntity->id, (int) $grants->first()->entity_id);
        $this->assertNull($grants->first()->classification_id);

        $sender = IntakeSender::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($this->ownEntity->id, (int) $sender->entity_id);
        $this->assertSame($this->ownClassification->id, (int) $sender->classification_id);
        $this->assertTrue((bool) $sender->is_active);

        $this->assertNotNull(IntakeIdentityProvisioning::first()->completed_at);
    }

    public function test_accepting_multiple_entities_in_one_classification_creates_every_grant(): void
    {
        $second = $this->entity($this->ownClassification, 'جهة أ٢');
        $token = $this->service()->invite($this->admin, [
            'email' => 'multi@example.test',
            'entity_ids' => [$second->id, $this->ownEntity->id],
            'classification_id' => $this->ownClassification->id,
        ])['token'];

        $this->acceptWith($token);

        $user = User::where('email', 'multi@example.test')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            [$this->ownEntity->id, $second->id],
            UserScopeGrant::where('user_id', $user->id)->pluck('entity_id')->map(
                fn ($id): int => (int) $id,
            )->all(),
        );
        $sender = IntakeSender::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($this->ownClassification->id, (int) $sender->classification_id);
        $this->assertSame($this->ownEntity->id, (int) $sender->entity_id);
    }

    public function test_acceptance_rejects_legacy_mixed_entity_ids_and_rolls_everything_back(): void
    {
        $result = $this->service()->invite($this->admin, [
            'email' => 'legacy-mixed@example.test',
            'entity_id' => $this->ownEntity->id,
        ]);
        $result['provisioning']->forceFill([
            'entity_ids' => [$this->ownEntity->id, $this->foreignEntity->id],
        ])->save();

        $this->postJson('/api/platform/invite/accept', [
            'token' => $result['token'],
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'provisioning_failed')
            ->assertJsonPath('reason', 'entities_must_share_classification');

        $this->assertDatabaseMissing('users', ['email' => 'legacy-mixed@example.test']);
        $this->assertDatabaseCount('user_scope_grants', 0);
        $this->assertDatabaseCount('intake_senders', 0);
        $this->assertNull($result['provisioning']->fresh()->completed_at);
        $this->assertNull($result['invite']->fresh()->accepted_at);
    }

    public function test_an_invitee_with_no_chat_yet_gets_a_placeholder_no_telegram_id_can_collide_with(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
        ])['token'];

        $this->acceptWith($token);

        $sender = IntakeSender::firstOrFail();
        $this->assertStringStartsWith('pending:', (string) $sender->telegram_id);
    }

    public function test_a_pre_bound_chat_id_lands_on_both_the_user_and_the_allow_list_row(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
            'telegram_chat_id' => '55501',
        ])['token'];

        $this->acceptWith($token);

        $user = User::where('email', 'invitee@example.test')->firstOrFail();
        $this->assertSame('55501', $user->telegram_chat_id);
        $this->assertSame('55501', IntakeSender::firstOrFail()->telegram_id);
    }

    public function test_acceptance_adopts_an_existing_allow_list_row_rather_than_creating_a_second(): void
    {
        $existing = IntakeSender::create(['telegram_id' => '55502', 'label' => 'قديم', 'is_active' => true]);

        $token = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
            'telegram_chat_id' => '55502',
        ])['token'];

        $this->acceptWith($token);

        $this->assertSame(1, IntakeSender::count());
        // The primary key survives, because submissions point at it.
        $this->assertSame($existing->id, IntakeSender::firstOrFail()->id);
        $this->assertSame('قديم', IntakeSender::firstOrFail()->label);
    }

    public function test_replaying_acceptance_does_not_produce_a_second_assignment(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
        ])['token'];

        $this->acceptWith($token);
        $user = User::where('email', 'invitee@example.test')->firstOrFail();

        // The token is consumed, so the replay is rejected outright; the point
        // is that nothing downstream doubled up.
        $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ])->assertStatus(410);

        $this->assertSame(1, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertSame(1, IntakeSender::where('user_id', $user->id)->count());
    }

    // ---- entity assignment --------------------------------------------------------

    public function test_reassigning_replaces_the_single_grant_rather_than_adding_one(): void
    {
        $secondEntity = $this->entity($this->ownClassification, 'جهة أ٢');
        $user = $this->acceptedSender();
        $sender = IntakeSender::where('user_id', $user->id)->firstOrFail();

        $this->service()->assignEntity($this->admin, $sender->id, $secondEntity->id);

        $grants = UserScopeGrant::where('user_id', $user->id)->get();
        $this->assertCount(1, $grants);
        $this->assertSame($secondEntity->id, (int) $grants->first()->entity_id);
        $this->assertSame($secondEntity->id, (int) $sender->fresh()->entity_id);
        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake',
            'action' => 'sender.entity.changed',
        ]);
    }

    public function test_a_supervisor_cannot_move_a_sender_into_a_foreign_entity(): void
    {
        $user = $this->acceptedSender();
        $sender = IntakeSender::where('user_id', $user->id)->firstOrFail();
        $supervisor = $this->supervisorFor($this->ownClassification);

        $this->expectExceptionMessage('entity_outside_classification');

        $this->service()->assignEntity($supervisor, $sender->id, $this->foreignEntity->id);
    }

    public function test_a_supervisor_cannot_see_or_touch_a_sender_in_another_classification(): void
    {
        $foreignSender = IntakeSender::create([
            'telegram_id' => '55503', 'label' => 'غريب', 'is_active' => true,
        ]);
        $foreignSender->forceFill(['classification_id' => $this->foreignClassification->id])->save();

        $supervisor = $this->supervisorFor($this->ownClassification);

        // Non-enumerating: the same answer as for a sender that does not exist.
        $this->expectExceptionMessage('sender_not_found');

        $this->service()->assignEntity($supervisor, $foreignSender->id, $this->ownEntity->id);
    }

    // ---- linking an existing user ---------------------------------------------------

    public function test_an_existing_user_is_linked_only_on_an_exact_chat_id_match(): void
    {
        $sender = IntakeSender::create(['telegram_id' => '55504', 'label' => 'قائم', 'is_active' => true]);
        $sender->forceFill([
            'classification_id' => $this->ownClassification->id,
            'entity_id' => $this->ownEntity->id,
        ])->save();

        $matching = User::factory()->create([
            'role' => User::ROLE_SENDER, 'telegram_chat_id' => '55504',
        ]);

        $linked = $this->service()->linkExistingUser($this->admin, $sender->id, $matching->id);

        $this->assertSame($matching->id, (int) $linked->user_id);
        $this->assertSame(
            $this->ownEntity->id,
            (int) UserScopeGrant::where('user_id', $matching->id)->firstOrFail()->entity_id,
        );
    }

    public function test_a_user_whose_chat_id_differs_is_a_conflict_not_a_repair(): void
    {
        $sender = IntakeSender::create(['telegram_id' => '55505', 'label' => 'قائم', 'is_active' => true]);
        $other = User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '99999']);

        $this->expectExceptionMessage('telegram_conflict');

        $this->service()->linkExistingUser($this->admin, $sender->id, $other->id);
    }

    public function test_linking_never_changes_somebody_elses_role_to_make_it_fit(): void
    {
        $sender = IntakeSender::create(['telegram_id' => '55506', 'label' => 'قائم', 'is_active' => true]);
        $employee = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '55506',
        ]);

        try {
            $this->service()->linkExistingUser($this->admin, $sender->id, $employee->id);
            $this->fail('expected a role conflict');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('role_conflict', $e->getMessage());
        }

        $this->assertSame(User::ROLE_EMPLOYEE, $employee->fresh()->role);
        $this->assertNull($sender->fresh()->user_id);
    }

    public function test_one_user_cannot_hold_two_allow_list_rows(): void
    {
        $user = $this->acceptedSender();
        $second = IntakeSender::create(['telegram_id' => '55507', 'label' => 'ثانٍ', 'is_active' => true]);

        $this->expectExceptionMessage('user_already_linked');

        $this->service()->linkExistingUser($this->admin, $second->id, $user->id);
    }

    // ---- lifecycle --------------------------------------------------------------------

    public function test_disabling_a_sender_disables_its_user_and_keeps_the_row(): void
    {
        $user = $this->acceptedSender();
        $sender = IntakeSender::where('user_id', $user->id)->firstOrFail();

        $this->service()->setActive($this->admin, $sender->id, false);

        $this->assertFalse((bool) $sender->fresh()->is_active);
        $this->assertNotNull($user->fresh()->disabled_at);
        $this->assertSame(1, IntakeSender::count());

        $this->service()->setActive($this->admin, $sender->id, true);
        $this->assertNull($user->fresh()->disabled_at);
    }

    public function test_unlinking_telegram_leaves_the_identity_and_the_assignment_intact(): void
    {
        $token = $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
            'telegram_chat_id' => '55508',
        ])['token'];
        $this->acceptWith($token);

        $sender = IntakeSender::firstOrFail();
        $this->service()->unlinkTelegram($this->admin, $sender->id);

        $user = User::where('email', 'invitee@example.test')->firstOrFail();
        $this->assertNull($user->telegram_chat_id);
        $this->assertSame(User::ROLE_SENDER, $user->role);
        $this->assertSame(1, UserScopeGrant::where('user_id', $user->id)->count());
        $this->assertStringStartsWith('pending:', (string) $sender->fresh()->telegram_id);
    }

    public function test_a_chat_id_already_held_by_another_user_cannot_be_re_used(): void
    {
        User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => '55509']);

        $this->expectExceptionMessage('telegram_id_taken');

        $this->service()->invite($this->admin, [
            'email' => 'invitee@example.test',
            'entity_id' => $this->ownEntity->id,
            'telegram_chat_id' => '55509',
        ]);
    }

    // ---- helpers ------------------------------------------------------------------------

    private function service(): SenderIdentityService
    {
        return app(SenderIdentityService::class);
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function supervisorFor(Classification $classification): User
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id,
            'classification_id' => $classification->id,
            'granted_at' => now(),
        ])->save();

        return $supervisor->fresh();
    }

    private function acceptWith(string $token): void
    {
        $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ])->assertOk();
    }

    private function acceptedSender(string $email = 'invitee@example.test'): User
    {
        $token = $this->service()->invite($this->admin, [
            'email' => $email,
            'entity_id' => $this->ownEntity->id,
        ])['token'];
        $this->acceptWith($token);

        return User::where('email', $email)->firstOrFail();
    }
}
