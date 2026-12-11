<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sender workspace over HTTP.
 *
 * The API is the authority, not the page. Every test here sends what a
 * tampered-with frontend could send — a foreign entity, another
 * classification's filter, a role in the payload — and expects the server to
 * refuse it on its own.
 */
final class SenderManagementApiTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private Classification $own;

    private Classification $foreign;

    private Entity $ownEntity;

    private Entity $foreignEntity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->own = Classification::create(['name' => 'تصنيف أ']);
        $this->foreign = Classification::create(['name' => 'تصنيف ب']);
        $this->ownEntity = $this->entity($this->own, 'جهة أ١');
        $this->foreignEntity = $this->entity($this->foreign, 'جهة ب١');
    }

    // ---- who gets in ----------------------------------------------------------------

    public function test_an_anonymous_request_is_rejected(): void
    {
        $this->getJson('/api/platform/intake/senders')->assertStatus(401);
    }

    public function test_a_role_without_sender_management_is_refused(): void
    {
        $this->loginFresh('billing@example.test', User::ROLE_BILLING, false);

        $this->getJson('/api/platform/intake/senders')
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_an_admin_sees_every_classification(): void
    {
        $this->senderRow('10001', $this->own);
        $this->senderRow('10002', $this->foreign);
        $this->freshAdmin();

        $this->getJson('/api/platform/intake/senders')
            ->assertOk()
            ->assertJsonCount(2, 'senders')
            ->assertJsonPath('scope.is_fixed', false)
            ->assertJsonPath('capabilities.can_choose_classification', true);
    }

    // ---- the scope is not a request parameter --------------------------------------

    public function test_a_supervisor_sees_only_its_own_classification(): void
    {
        $this->senderRow('10003', $this->own);
        $this->senderRow('10004', $this->foreign);
        $this->supervisorOf($this->own);

        $this->getJson('/api/platform/intake/senders')
            ->assertOk()
            ->assertJsonCount(1, 'senders')
            ->assertJsonPath('senders.0.classification.id', $this->own->id)
            ->assertJsonPath('scope.is_fixed', true)
            ->assertJsonPath('capabilities.can_choose_classification', false);
    }

    public function test_a_supervisor_cannot_filter_its_way_into_another_classification(): void
    {
        $this->senderRow('10005', $this->foreign);
        $this->supervisorOf($this->own);

        // The parameter is accepted by validation and then ignored: the bound
        // classification wins.
        $this->getJson('/api/platform/intake/senders?classification_id='.$this->foreign->id)
            ->assertOk()->assertJsonCount(0, 'senders');
    }

    public function test_a_foreign_sender_answers_as_missing_rather_than_forbidden(): void
    {
        $foreign = $this->senderRow('10006', $this->foreign);
        $this->supervisorOf($this->own);

        // Non-enumerating: the same answer as an id that was never used, so the
        // endpoint cannot be walked to count another branch's senders.
        $this->getJson("/api/platform/intake/senders/{$foreign->id}")
            ->assertStatus(404)->assertJsonPath('code', 'sender_not_found');
    }

    public function test_the_hierarchy_endpoint_shows_a_supervisor_only_its_own_branch(): void
    {
        $this->supervisorOf($this->own);

        $response = $this->getJson('/api/platform/intake/senders/hierarchy')->assertOk();

        $response->assertJsonCount(1, 'classifications')
            ->assertJsonPath('classifications.0.id', $this->own->id)
            ->assertJsonPath('is_fixed', true);
        // Not merely unselectable in the UI — absent from the payload.
        $this->assertSame(
            [$this->ownEntity->id],
            array_column($response->json('entities'), 'id'),
        );
    }

    // ---- invitation ------------------------------------------------------------------

    public function test_an_admin_can_invite_a_sender(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'new@example.test',
            'name' => 'مرسل',
            'classification_id' => $this->own->id,
            'entity_id' => $this->ownEntity->id,
        ])->assertStatus(201)->assertJsonPath('invite.email', 'new@example.test');

        $this->assertDatabaseHas('user_invites', [
            'email' => 'new@example.test', 'role' => User::ROLE_SENDER,
        ]);
    }

    public function test_an_invitation_accepts_multiple_entities_and_normalizes_duplicates(): void
    {
        $second = $this->entity($this->own, 'جهة أ٢');
        $this->freshAdmin();

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'multi@example.test',
            'entity_ids' => [$this->ownEntity->id, $second->id, $second->id],
            'classification_id' => $this->own->id,
        ])->assertCreated();

        $this->assertSame(
            [$this->ownEntity->id, $second->id],
            IntakeIdentityProvisioning::query()
                ->whereHas('invite', fn ($query) => $query->where('email', 'multi@example.test'))
                ->value('entity_ids'),
        );
    }

    public function test_an_invitation_rejects_entities_from_two_classifications_without_partial_rows(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'mixed@example.test',
            'classification_id' => $this->own->id,
            'entity_ids' => [$this->ownEntity->id, $this->foreignEntity->id],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'entities_must_share_classification');

        $this->assertDatabaseMissing('user_invites', ['email' => 'mixed@example.test']);
        $this->assertDatabaseCount('intake_identity_provisionings', 0);
    }

    public function test_a_role_in_the_payload_cannot_escalate_the_invitation(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'new@example.test',
            'entity_id' => $this->ownEntity->id,
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ])->assertStatus(201);

        $this->assertDatabaseHas('user_invites', [
            'email' => 'new@example.test', 'role' => User::ROLE_SENDER,
        ]);
        $this->assertDatabaseMissing('user_invites', ['role' => User::ROLE_ADMIN]);
    }

    public function test_a_supervisor_cannot_invite_into_a_foreign_entity(): void
    {
        $this->supervisorOf($this->own);

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'new@example.test',
            // Both forged together, which is the realistic attempt.
            'classification_id' => $this->foreign->id,
            'entity_id' => $this->foreignEntity->id,
        ])->assertStatus(422)->assertJsonPath('code', 'entity_outside_classification');

        $this->assertDatabaseCount('user_invites', 0);
    }

    public function test_a_mismatched_classification_and_entity_pair_is_refused(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'new@example.test',
            'classification_id' => $this->foreign->id,
            'entity_id' => $this->ownEntity->id,
        ])->assertStatus(422)->assertJsonPath('code', 'entity_outside_classification');
    }

    // ---- writes need fresh 2FA ---------------------------------------------------------

    public function test_a_stale_two_factor_session_cannot_write(): void
    {
        $this->freshAdmin();
        // Verified this session, but not recently enough for a sensitive write.
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'new@example.test',
            'entity_id' => $this->ownEntity->id,
        ])->assertStatus(403);

        $this->assertDatabaseCount('user_invites', 0);
    }

    public function test_reads_do_not_need_fresh_two_factor(): void
    {
        $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->getJson('/api/platform/intake/senders')->assertOk();
    }

    // ---- entity assignment ---------------------------------------------------------------

    public function test_an_admin_can_assign_an_entity(): void
    {
        $sender = $this->senderRow('10007', $this->own);
        $this->freshAdmin();

        $this->postJson("/api/platform/intake/senders/{$sender->id}/entity", [
            'entity_id' => $this->ownEntity->id,
        ])->assertOk()->assertJsonPath('sender.entity.id', $this->ownEntity->id);
    }

    public function test_a_supervisor_cannot_move_a_sender_out_of_its_classification(): void
    {
        $sender = $this->senderRow('10008', $this->own);
        $this->supervisorOf($this->own);

        $this->postJson("/api/platform/intake/senders/{$sender->id}/entity", [
            'entity_id' => $this->foreignEntity->id,
        ])->assertStatus(422)->assertJsonPath('code', 'entity_outside_classification');

        $this->assertNull($sender->fresh()->entity_id);
    }

    // ---- what a response may not contain ---------------------------------------------------

    public function test_no_secret_ever_reaches_the_page(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER, 'telegram_chat_id' => '10009',
        ]);
        app(TwoFactorService::class)->beginSetup($user);
        $sender = $this->senderRow('10009', $this->own);
        $sender->forceFill(['user_id' => $user->id])->save();

        $this->freshAdmin();
        $body = $this->getJson('/api/platform/intake/senders')->assertOk()->getContent();

        // `has_password` and `has_two_factor` are booleans about state and are
        // meant to be there; what must not appear is the thing itself.
        foreach (['"password"', '$2y$', 'secret', 'recovery', 'token_hash'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, (string) $body);
        }
    }

    public function test_the_invitation_token_is_returned_once_and_never_listed(): void
    {
        $this->freshAdmin();

        $accept = $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'new@example.test',
            'entity_id' => $this->ownEntity->id,
        ])->assertStatus(201)->json('accept_url');

        $token = (string) parse_url((string) $accept, PHP_URL_QUERY);
        $this->assertNotSame('', $token);

        // The list knows an invitation is outstanding; it does not know how to
        // accept it.
        $body = (string) $this->getJson('/api/platform/intake/senders')->assertOk()->getContent();
        $this->assertStringContainsString('new@example.test', $body);
        $this->assertStringNotContainsString(str_replace('t=', '', $token), $body);
    }

    public function test_the_placeholder_chat_id_is_never_shown_as_an_identifier(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER]);
        $sender = IntakeSender::create([
            'telegram_id' => 'pending:'.$user->id, 'label' => 'مرسل', 'is_active' => true,
        ]);
        $sender->forceFill(['user_id' => $user->id, 'classification_id' => $this->own->id])->save();

        $this->freshAdmin();

        $this->getJson('/api/platform/intake/senders')
            ->assertOk()
            ->assertJsonPath('senders.0.telegram_id', null)
            ->assertJsonPath('senders.0.telegram_linked', false);
    }

    // ---- lifecycle ---------------------------------------------------------------------------

    public function test_an_unreferenced_sender_can_be_hard_deleted(): void
    {
        $sender = $this->senderRow('10010', $this->own);
        $this->freshAdmin();

        $this->getJson("/api/platform/intake/senders/{$sender->id}/deletion-impact")
            ->assertOk()->assertJsonPath('impact.can_hard_delete', true);
        $this->deleteJson("/api/platform/intake/senders/{$sender->id}")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertDatabaseMissing('intake_senders', ['id' => $sender->id]);
    }

    public function test_a_sender_with_historical_submissions_cannot_be_hard_deleted(): void
    {
        $sender = $this->senderRow('10012', $this->own);
        IntakeSubmission::create([
            'reference' => 'REF10012',
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '10012',
            'classification_id' => $this->own->id,
            'status' => IntakeSubmission::STATUS_DONE,
        ]);
        $this->freshAdmin();

        $this->getJson("/api/platform/intake/senders/{$sender->id}/deletion-impact")
            ->assertOk()->assertJsonPath('impact.can_hard_delete', false);
        $this->deleteJson("/api/platform/intake/senders/{$sender->id}")
            ->assertStatus(409)->assertJsonPath('code', 'sender_delete_blocked');
        $this->assertDatabaseHas('intake_senders', ['id' => $sender->id]);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'sender.delete_blocked',
            'result' => 'denied',
        ]);
    }

    public function test_disabling_and_reactivating_round_trips(): void
    {
        $sender = $this->senderRow('10011', $this->own);
        $this->freshAdmin();

        $this->postJson("/api/platform/intake/senders/{$sender->id}/active", ['is_active' => false])
            ->assertOk()->assertJsonPath('sender.is_active', false);

        $this->postJson("/api/platform/intake/senders/{$sender->id}/active", ['is_active' => true])
            ->assertOk()->assertJsonPath('sender.is_active', true);
    }

    // ---- fixtures ------------------------------------------------------------------------------

    private function senderRow(string $telegramId, Classification $classification): IntakeSender
    {
        $sender = IntakeSender::create([
            'telegram_id' => $telegramId, 'label' => 'مرسل', 'is_active' => true,
        ]);
        $sender->forceFill(['classification_id' => $classification->id])->save();

        return $sender;
    }

    private function supervisorOf(Classification $classification): User
    {
        $user = $this->loginFresh('sup@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'granted_at' => now(),
        ])->save();

        return $user;
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }
}
