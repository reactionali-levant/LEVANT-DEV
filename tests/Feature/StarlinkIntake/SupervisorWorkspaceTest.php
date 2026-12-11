<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A classification supervisor's whole workspace, from the API's side.
 *
 * The theme throughout is that the classification is never something the
 * request gets to say. It is resolved from the actor's own assignment on every
 * call, and a record outside it answers exactly as one that does not exist —
 * so the API cannot be walked to learn the shape of the rest of the estate.
 */
final class SupervisorWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private Classification $own;

    private Classification $foreign;

    private Entity $ownEntity;

    private Entity $foreignEntity;

    private User $supervisor;

    private IntakePartySupervisor $record;

    protected function setUp(): void
    {
        parent::setUp();

        $this->own = Classification::create(['name' => 'تصنيف أ']);
        $this->foreign = Classification::create(['name' => 'تصنيف ب']);
        $this->ownEntity = $this->entity($this->own, 'جهة أ١');
        $this->foreignEntity = $this->entity($this->foreign, 'جهة ب١');

        $this->supervisor = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR, '6100001');
        $this->grant($this->supervisor, ['classification_id' => $this->own->id]);
        $this->record = IntakePartySupervisor::create([
            'classification_id' => $this->own->id,
            'name' => 'مشرف', 'telegram_id' => '6100001', 'is_active' => true,
        ]);
        $this->record->forceFill(['user_id' => $this->supervisor->id])->save();
    }

    // ---- accounts -----------------------------------------------------------------

    public function test_a_supervisor_sees_only_its_own_classification(): void
    {
        $this->account('100', $this->place($this->ownEntity, 'مكان أ'));
        $this->account('200', $this->place($this->foreignEntity, 'مكان ب'));

        $response = $this->getJson('/api/accounts/starlink-accounts')
            ->assertOk();

        $this->assertSame(['100'], array_column($response->json('items'), 'account_number'));
    }

    public function test_available_inventory_is_absent_for_a_supervisor(): void
    {
        $place = $this->place($this->ownEntity, 'مكان أ');
        $this->account('100', $place);
        $this->account('101', $place, ['allocation_status' => 'available']);

        $response = $this->getJson('/api/accounts/starlink-accounts')->assertOk();

        $this->assertSame(['100'], array_column($response->json('items'), 'account_number'));
    }

    public function test_the_projection_is_the_restricted_field_set_and_nothing_more(): void
    {
        $this->account('100', $this->place($this->ownEntity, 'مكان أ'));

        $row = $this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items.0');

        foreach (['classification_id', 'entity_id', 'distribution_place_id', 'allocation_status', 'row_color'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $row, $hidden.' must not reach a supervisor');
        }
        // Names, not ids: an id would let a client address a hierarchy record
        // it has no business reading.
        $this->assertArrayHasKey('classification_name', $row);
        $this->assertArrayHasKey('entity_name', $row);
    }

    public function test_a_foreign_account_detail_is_non_enumerating(): void
    {
        $foreign = $this->account('200', $this->place($this->foreignEntity, 'مكان ب'));

        $this->getJson("/api/accounts/starlink-accounts/{$foreign->id}")
            ->assertStatus(404);
    }

    // `test_a_supervisor_cannot_import_accounts` was here. Its subject was the
    // classic importer's preview endpoint, which no longer exists, so the test
    // had become a 404 dressed up as a 403 — a refusal for the wrong reason.
    //
    // It is not replaced in kind because the claim it made is not true of the
    // importer that survives: Smart Import does not refuse a classification
    // supervisor, it confines one to its own branch. That is asserted by
    // SmartImportPreviewTest::test_a_supervisor_previews_only_its_own_classification
    // and by the apply-side re-resolution in SmartImportApplyTest.

    // ---- hierarchy -----------------------------------------------------------------

    public function test_only_own_entities_are_listed(): void
    {
        $response = $this->getJson('/api/accounts/master-data/admin/entities')->assertOk();

        $this->assertSame(
            [$this->ownEntity->id],
            array_column($response->json('items'), 'id'),
        );
    }

    public function test_a_foreign_entity_detail_is_non_enumerating(): void
    {
        $this->getJson("/api/accounts/master-data/admin/entities/{$this->foreignEntity->id}")
            ->assertStatus(404)->assertJsonPath('code', 'target_not_found');
    }

    public function test_a_supervisor_can_create_an_entity_inside_its_own_classification(): void
    {
        $this->postJson('/api/accounts/master-data/admin/entities', [
            'name' => 'جهة جديدة',
            'classification_id' => $this->own->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('entities', [
            'name' => 'جهة جديدة', 'classification_id' => $this->own->id,
        ]);
    }

    public function test_a_forged_parent_classification_is_refused(): void
    {
        $this->postJson('/api/accounts/master-data/admin/entities', [
            'name' => 'جهة مسروقة',
            // A real classification; just not this supervisor's.
            'classification_id' => $this->foreign->id,
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $this->assertDatabaseMissing('entities', ['name' => 'جهة مسروقة']);
    }

    public function test_a_supervisor_cannot_update_a_foreign_entity(): void
    {
        $this->patchJson("/api/accounts/master-data/admin/entities/{$this->foreignEntity->id}", [
            'name' => 'اسم جديد',
        ])->assertStatus(403);

        $this->assertSame('جهة ب١', $this->foreignEntity->fresh()->name);
    }

    public function test_a_supervisor_can_create_a_place_inside_its_own_entity(): void
    {
        $this->postJson('/api/accounts/master-data/admin/distribution-places', [
            'name' => 'مكان جديد',
            'entity_id' => $this->ownEntity->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('distribution_places', ['name' => 'مكان جديد']);
    }

    public function test_a_place_under_a_foreign_entity_is_refused(): void
    {
        $this->postJson('/api/accounts/master-data/admin/distribution-places', [
            'name' => 'مكان مسروق',
            'entity_id' => $this->foreignEntity->id,
        ])->assertStatus(403);

        $this->assertDatabaseMissing('distribution_places', ['name' => 'مكان مسروق']);
    }

    public function test_a_supervisor_cannot_mutate_its_own_classification(): void
    {
        // The one thing a scoped manager must never have: administering the
        // record that defines its own boundary.
        $this->patchJson("/api/accounts/master-data/admin/classifications/{$this->own->id}", [
            'name' => 'اسم آخر',
        ])->assertStatus(403);

        $this->postJson("/api/accounts/master-data/admin/classifications/{$this->own->id}/status", [
            'is_active' => false,
        ])->assertStatus(403);

        $this->assertSame('تصنيف أ', $this->own->fresh()->name);
        $this->assertTrue((bool) $this->own->fresh()->is_active);
    }

    public function test_a_supervisor_cannot_create_a_classification(): void
    {
        $this->postJson('/api/accounts/master-data/admin/classifications', ['name' => 'تصنيف مسروق'])
            ->assertStatus(403);

        $this->assertDatabaseMissing('classifications', ['name' => 'تصنيف مسروق']);
    }

    public function test_a_supervisor_cannot_manage_scope_grants_or_intake_routing(): void
    {
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->ownEntity->id}/users", [
            'user_id' => $this->supervisor->id,
        ])->assertStatus(403);

        $this->postJson("/api/accounts/master-data/admin/classifications/{$this->own->id}/intake-group", [
            'intake_group_id' => null,
        ])->assertStatus(403);
    }

    // ---- requests and approvals -------------------------------------------------------

    public function test_only_own_classification_requests_are_listed(): void
    {
        $mine = $this->submission($this->own);
        $this->submission($this->foreign);

        $response = $this->getJson('/api/platform/intake/approvals')->assertOk();

        $this->assertSame([$mine->id], array_column($response->json('submissions'), 'id'));
        $this->assertTrue($response->json('capabilities.can_approve'));
    }

    public function test_a_foreign_request_detail_is_non_enumerating(): void
    {
        $foreign = $this->submission($this->foreign);

        $this->getJson("/api/platform/intake/approvals/{$foreign->id}")
            ->assertStatus(404)->assertJsonPath('code', 'submission_not_found');
    }

    public function test_the_list_carries_only_what_a_decision_needs(): void
    {
        $this->submission($this->own);

        $row = $this->getJson('/api/platform/intake/approvals')->assertOk()->json('submissions.0');

        // Enough to decide; nothing about inventory, money or routing.
        $this->assertArrayHasKey('identifier_value', $row);
        foreach (['payload', 'sender_telegram_id', 'allocation_status', 'account_number', 'classification_id'] as $absent) {
            $this->assertArrayNotHasKey($absent, $row);
        }
    }

    public function test_a_supervisor_can_approve_a_request_in_its_own_classification(): void
    {
        $submission = $this->submission($this->own);

        // The fixture is a New Activation, and approving one IS choosing its
        // package — the web now sends it, exactly as the bot's package keyboard
        // does. Without one the service refuses (WebNewActivationParityTest).
        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertOk()->assertJsonPath('result', 'approved');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        // Attributed to the same compatibility record the bot would have used.
        $this->assertSame($this->record->id, (int) $fresh->approved_by_supervisor_id);
    }

    public function test_a_supervisor_can_reject_with_a_reason(): void
    {
        $submission = $this->submission($this->own);

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/reject", [
            'reason' => 'المعرّف غير صحيح',
            'revision' => 0,
        ])->assertOk()->assertJsonPath('result', 'rejected');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $fresh->approval_status);
        $this->assertSame($this->record->id, (int) $fresh->rejected_by_supervisor_id);
        $this->assertSame('المعرّف غير صحيح', $fresh->rejection_reason);
    }

    public function test_rejection_requires_a_reason(): void
    {
        $submission = $this->submission($this->own);

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/reject", [])
            ->assertStatus(422);
        $this->postJson("/api/platform/intake/approvals/{$submission->id}/reject", ['reason' => 'x', 'revision' => 0])
            ->assertStatus(422);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    public function test_a_foreign_request_cannot_be_approved(): void
    {
        $foreign = $this->submission($this->foreign);

        $this->postJson("/api/platform/intake/approvals/{$foreign->id}/approve", ['revision' => 0])
            ->assertStatus(404);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $foreign->fresh()->approval_status);
    }

    public function test_a_telegram_decision_and_a_web_decision_cannot_both_win(): void
    {
        $submission = $this->submission($this->own);

        // The bot gets there first, through the same service the web uses —
        // its package keyboard, since this is a New Activation.
        app(IntakeApprovalService::class)->approveWithPackage($this->record, $submission->id, '100gb', 0);

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0, 'package' => '100gb'])
            ->assertStatus(409)->assertJsonPath('code', 'already_handled');

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $fresh->approval_status);
        $this->assertNull($fresh->rejected_by_supervisor_id);
        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'intake.submission.approved')->count(),
        );
    }

    public function test_a_web_rejection_cannot_overturn_a_telegram_approval(): void
    {
        $submission = $this->submission($this->own);
        app(IntakeApprovalService::class)->approveWithPackage($this->record, $submission->id, '100gb', 0);

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/reject", ['reason' => 'تراجع', 'revision' => 0])
            ->assertStatus(409);

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
    }

    public function test_a_deactivated_supervisor_record_cannot_decide(): void
    {
        $submission = $this->submission($this->own);
        $this->record->forceFill(['is_active' => false])->save();

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0])
            ->assertStatus(403)->assertJsonPath('code', 'approval_denied');

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    public function test_a_supervisor_with_no_compatibility_record_cannot_decide(): void
    {
        $submission = $this->submission($this->own);
        $this->record->forceFill(['user_id' => null])->save();

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0])
            ->assertStatus(409)->assertJsonPath('code', 'identity_unresolved');
    }

    public function test_a_broken_assignment_cannot_decide(): void
    {
        $submission = $this->submission($this->own);
        UserScopeGrant::query()->where('user_id', $this->supervisor->id)->delete();

        $this->getJson('/api/platform/intake/approvals')
            ->assertStatus(409)->assertJsonPath('code', 'assignment_invalid');
        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0])
            ->assertStatus(409);
    }

    public function test_approvals_need_fresh_two_factor(): void
    {
        $submission = $this->submission($this->own);
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson("/api/platform/intake/approvals/{$submission->id}/approve", ['revision' => 0])
            ->assertStatus(403);

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    // ---- identity status ------------------------------------------------------------------

    public function test_a_healthy_supervisor_sees_a_complete_identity(): void
    {
        $this->getJson('/api/platform/intake/my-identity')
            ->assertOk()
            ->assertJsonPath('identity.account_active', true)
            ->assertJsonPath('identity.assignment_valid', true)
            ->assertJsonPath('identity.supervisor_record_linked', true)
            ->assertJsonPath('identity.can_decide_requests', true)
            ->assertJsonPath('identity.classification.id', $this->own->id)
            ->assertJsonPath('identity.problems', []);
    }

    public function test_an_incomplete_identity_names_what_is_missing(): void
    {
        $this->record->forceFill(['user_id' => null])->save();

        $this->getJson('/api/platform/intake/my-identity')
            ->assertOk()
            ->assertJsonPath('identity.supervisor_record_linked', false)
            ->assertJsonPath('identity.can_decide_requests', false)
            ->assertJsonPath('identity.problems.0', 'supervisor_record_unlinked');
    }

    public function test_the_identity_response_carries_no_secrets(): void
    {
        $body = (string) $this->getJson('/api/platform/intake/my-identity')->assertOk()->getContent();

        foreach (['secret', 'recovery', 'token', 'password'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $body);
        }
    }

    // ---- fixtures ---------------------------------------------------------------------------

    private function submission(Classification $classification): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => 'SUP'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '7100001',
            'sender_label' => 'مرسل',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
            'approval_requested_at' => now(),
            'classification_id' => $classification->id,
        ]);
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    /** @param array<string,mixed> $overrides */
    private function account(string $number, DistributionPlace $place, array $overrides = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'distribution_place_id' => $place->id,
            'entity_id' => $place->entity_id,
            'classification_id' => $place->entity->classification_id,
        ] + $overrides)->save();

        return $account;
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    private function login(string $role, ?string $chatId = null): User
    {
        $user = User::factory()->create(['email' => $role.'@ws.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chatId])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
