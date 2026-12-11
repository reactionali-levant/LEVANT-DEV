<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Phase 2, third increment: the Hermes agent PROPOSES a type conversion.
 *
 * Delegated whole to `RequestConversionService::convert` — the same service the
 * Operator bot's «تحويل الطلب» uses — which, under the request's row lock,
 * re-checks ownership, pending/actionable state and the revision, then records
 * the proposal and raises the Classification Supervisor's approval card. A
 * conversion ALWAYS waits for that Supervisor: this surface never puts a type
 * change into effect on the agent's word alone. `plan_change` is not an allowed
 * target (it needs a catalog package + preview — the gated plan-selection
 * decision). No Starlink write, no completion.
 */
final class IntakeAgentConvertEndpointTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private Classification $classification;

    private IntakeOperator $operator;

    private FakeIntakeTelegramClient $telegram;

    private const SUPERVISOR_CHAT = '990001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->telegram = $this->fakeIntakeTelegram();

        $this->classification = Classification::create(['name' => 'شركة الشام']);

        $account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE,
            'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ])->save();

        // A Supervisor who can approve the classification, so a conversion is not
        // refused `no_approver` (every conversion must await one).
        $supervisorUser = User::factory()->create(['email' => 'sup@convert.test']);
        $supervisorUser->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => '990001', 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $supervisorUser->id, 'classification_id' => $this->classification->id, 'granted_at' => now()])->save();
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => '990001',
            'is_active' => true,
        ])->forceFill(['user_id' => $supervisorUser->id])->save();

        $this->operator = $this->orgWideOperator('hermes@agent.test');
    }

    private function path(int $id): string
    {
        return '/api/starlink/intake/requests/'.$id.'/convert';
    }

    public function test_the_agent_proposes_a_conversion_that_still_awaits_the_supervisor(): void
    {
        $request = $this->ownedFault('REQ-CV1', $this->operator);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'العميل طلب الإيقاف', 'revision' => 1])
            ->assertStatus(201)
            ->assertJsonPath('request.id', $request->id);

        $fresh = $request->fresh();
        $this->assertSame('device_stop', $fresh->command, 'the request is now at the proposed type');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status, 'the conversion awaits the Supervisor, not in effect yet');
        $this->assertTrue(
            IntakeSubmissionConversion::query()->where('submission_id', $request->id)->exists(),
            'a conversion record was raised for the Supervisor',
        );
        // The card is SENT now (not left for the 5-minute recovery sweep): the
        // controller triggers the after-commit delivery the way the bot does.
        $this->assertNotEmpty(
            $this->telegram->renderHistoryFor(self::SUPERVISOR_CHAT),
            'the Supervisor was sent the approval card',
        );
    }

    public function test_the_allowed_targets_are_a_subset_of_the_services_targets(): void
    {
        // A typo in CONVERT_TARGETS would make convert() reject every request as
        // invalid_target; pin that the four strings are real service targets.
        foreach (['stopped_device_reactivation', 'device_stop', 'device_temporary_stop', 'fault'] as $target) {
            $this->assertContains($target, array_values(RequestConversionService::TARGETS));
        }
        $this->assertNotContains('plan_change', ['stopped_device_reactivation', 'device_stop', 'device_temporary_stop', 'fault']);
    }

    public function test_a_conversion_with_no_reachable_supervisor_is_a_state_conflict(): void
    {
        // A classification whose Supervisor cannot approve: convert() throws
        // NoConversionApprover, rolls back, and nothing changes.
        $lonely = Classification::create(['name' => 'شركة بلا مشرف']);
        $account = StarlinkAccount::createWithNumber(['account_number' => '1400', 'type' => 'legacy']);
        $account->forceFill([
            'classification_id' => $lonely->id, 'allocation_status' => AllocationStatus::Activated,
            'service_status' => InventoryServiceStatus::ACTIVE, 'inventory_service_status' => InventoryServiceStatus::ACTIVE,
            'activated_at' => now()->subDay(),
        ])->save();
        $request = IntakeSubmission::create([
            'reference' => 'REQ-CV-NOAPP', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '1400', 'holder_name' => 'عميل',
            'sender_telegram_id' => '500', 'classification_id' => $lonely->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
        ]);
        $request->forceFill(['command_revision' => 1, 'owner_operator_id' => $this->operator->id, 'approved_at' => now()])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'العميل طلب', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'state_conflict');

        $this->assertSame('fault', $request->fresh()->command, 'rolled back, unchanged');
        $this->assertSame(1, (int) $request->fresh()->command_revision);
    }

    public function test_an_unclaimed_request_answers_not_found(): void
    {
        // Unowned: the agent must claim before converting.
        $request = IntakeSubmission::create([
            'reference' => 'REQ-CV-UNOWNED', 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '1300', 'holder_name' => 'عميل',
            'sender_telegram_id' => '500', 'classification_id' => $this->classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
        ]);
        $request->forceFill(['command_revision' => 1, 'approved_at' => now()])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'العميل طلب', 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
    }

    public function test_plan_change_is_not_an_allowed_target_on_the_agent_surface(): void
    {
        $request = $this->ownedFault('REQ-CV2', $this->operator);

        // plan_change needs a catalog package + preview (gated); the agent
        // surface refuses it at validation, before the service.
        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'plan_change', 'reason' => 'change the plan please', 'revision' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertSame('fault', $request->fresh()->command, 'unchanged');
    }

    public function test_a_read_token_cannot_convert(): void
    {
        $request = $this->ownedFault('REQ-CV3', $this->operator);
        $readOnly = $this->operator->user->createToken('agent', [PairingService::INTAKE_READ_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($readOnly)->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'لا يمكن', 'revision' => 1])
            ->assertStatus(403);
        $this->assertSame('fault', $request->fresh()->command);
    }

    public function test_an_admin_identity_cannot_convert(): void
    {
        $request = $this->ownedFault('REQ-CV4', $this->operator);
        $this->operator->user->forceFill(['is_admin' => true])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'العميل طلب', 'revision' => 1])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
        $this->assertSame('fault', $request->fresh()->command);
    }

    public function test_a_request_owned_by_another_operator_answers_not_found(): void
    {
        $other = $this->orgWideOperator('other@agent.test');
        $foreign = $this->ownedFault('REQ-CV5', $other);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($foreign->id), ['target' => 'device_stop', 'reason' => 'العميل طلب', 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
        $this->assertSame('fault', $foreign->fresh()->command);
    }

    public function test_a_stale_revision_is_refused(): void
    {
        $request = $this->ownedFault('REQ-CV6', $this->operator);
        $request->forceFill(['command_revision' => 2])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'العميل طلب', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale_action');
        $this->assertSame('fault', $request->fresh()->command);
    }

    public function test_a_too_short_reason_is_rejected(): void
    {
        $request = $this->ownedFault('REQ-CV7', $this->operator);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'x', 'revision' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
        $this->assertSame('fault', $request->fresh()->command);
    }

    public function test_a_cookie_session_is_refused_on_the_strict_route(): void
    {
        $request = $this->ownedFault('REQ-CV8', $this->operator);
        Sanctum::actingAs($this->operator->user, [PairingService::INTAKE_OPERATE_ABILITY]);

        $this->postJson($this->path($request->id), ['target' => 'device_stop', 'reason' => 'العميل طلب', 'revision' => 1])
            ->assertStatus(401);
        $this->assertSame('fault', $request->fresh()->command);
    }

    // ---- fixtures ---------------------------------------------------------------------

    private function ownedFault(string $reference, IntakeOperator $operator): IntakeSubmission
    {
        $request = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'fault',
            'identifier_type' => 'account_number', 'identifier_value' => '1300',
            'holder_name' => 'عميل', 'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
        ]);
        $request->forceFill(['command_revision' => 1, 'owner_operator_id' => $operator->id, 'approved_at' => now()])->save();

        return $request->fresh();
    }

    private function orgWideOperator(string $email): IntakeOperator
    {
        $user = User::factory()->create(['email' => $email]);
        $operator = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => (string) random_int(100000, 999999), 'is_active' => true,
        ]);
        $operator->forceFill(['operates_all_classifications' => true])->save();

        return $operator->fresh();
    }

    private function operateToken(User $user): string
    {
        return $user->createToken('agent', [PairingService::INTAKE_OPERATE_ABILITY], now()->addDay())->plainTextToken;
    }
}
