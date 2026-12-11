<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * Phase 2, second increment: the Hermes agent escalates a request to the
 * supplier — «إحالة للمورد» — and withdraws its own escalation.
 *
 * Like the claim surface, the writes are a SEPARATE ability
 * (`module.starlink.intake.operate`) and delegate whole to
 * `SupplierHandoffService` — the same service the web «إحالة للمورد» and the
 * Operator bot use — so the agent and the humans decide under one row lock.
 * Neither writes on the customer's Starlink line nor completes the request: an
 * escalation routes it to the supplier, a withdrawal returns it.
 *
 * These pin: the operate ability is the device gate and the operator identity
 * the authorisation; a read token cannot escalate; only the request's OWN
 * operator may hand it off (a foreign-owned/unowned id is `request_not_found`);
 * the stale-revision, destination-missing and state refusals carry through; the
 * agent surface takes `payment_due` ONLY (no free text to the supplier group);
 * the audit names the `agent` channel; an admin identity is refused on every
 * operate route; and the agent can withdraw what it escalated.
 */
final class IntakeAgentEscalateEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Supplier destination configured, so `supplierDestinationReady()` is
        // true for the happy path; one test clears it to prove the refusal.
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        // No real Telegram call leaves the test: the card to the supplier is a
        // no-op fake, exactly as in the web handoff tests.
        $this->app->instance(IntakeTelegramClient::class, new FakeIntakeTelegramClient);
    }

    private function path(int $id): string
    {
        return '/api/starlink/intake/requests/'.$id.'/supplier-handoff';
    }

    private function withdrawPath(int $id): string
    {
        return '/api/starlink/intake/requests/'.$id.'/supplier-handoff/withdraw';
    }

    // ---- escalate ---------------------------------------------------------------------

    public function test_the_owning_operator_escalates_a_request_and_it_is_audited_as_agent(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E1', $operator);

        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(201)
            ->assertJsonPath('request.id', $request->id)
            ->assertJsonPath('request.capabilities.can_hand_off_to_supplier', false)
            ->assertJsonPath('request.capabilities.can_withdraw_supplier_handoff', true);

        $this->assertTrue($request->fresh()->hasActiveSupplierHandoff(), 'the request is now with the supplier');

        // The channel is the only field that tells an automated escalation apart
        // from a human one — it must read `agent`, not `web`.
        $created = AuditEvent::where('action', 'intake.supplier_handoff.created')->sole();
        $this->assertSame('success', $created->result);
        $this->assertSame('agent', $created->metadata['channel'] ?? null);
    }

    public function test_a_read_token_cannot_escalate(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E2', $operator);

        // The read ability must never reach the write path — the strict operate
        // gate refuses a token that lacks it.
        $readOnly = $operator->user->createToken('agent', [PairingService::INTAKE_READ_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($readOnly)->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(403);
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    public function test_the_operate_ability_is_not_the_authorisation(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E3', $operator);

        // A valid operate token, but the user is not an operator at all. The
        // refusal is audited as an agent denial, with nothing written.
        $stranger = User::factory()->create(['email' => 'stranger@agent.test']);
        $token = $stranger->createToken('agent', [PairingService::INTAKE_OPERATE_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());

        $denied = AuditEvent::where('action', 'intake.agent.denied')->sole();
        $this->assertSame('not_operator', $denied->metadata['reason'] ?? null);
        $this->assertSame('agent', $denied->metadata['channel'] ?? null);
    }

    public function test_an_admin_operator_cannot_escalate_and_the_denial_is_audited(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $operator->user->forceFill(['is_admin' => true])->save();
        $request = $this->ownedRequest($classification, 'REQ-E4', $operator);

        // The operate surface serves only the non-admin service identity; an
        // admin is refused before the service call, so the operatorCanManage
        // is_admin shortcut is never reached on this fresh-2FA-less route.
        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());

        $denied = AuditEvent::where('action', 'intake.agent.denied')->sole();
        $this->assertSame('admin_identity', $denied->metadata['reason'] ?? null);
    }

    public function test_a_request_owned_by_another_operator_answers_not_found(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $hermes = $this->orgWideOperator();

        // Owned by a DIFFERENT operator — the isolation invariant: an org-wide
        // Hermes must not hand off somebody else's request. Not-owner, missing
        // and out-of-scope are one answer, so an id cannot be probed.
        $other = $this->plainOperator('other@agent.test', $classification);
        $foreign = $this->ownedRequest($classification, 'REQ-E5', $other);

        $this->withToken($this->operateToken($hermes->user))
            ->postJson($this->path($foreign->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');

        $this->assertFalse($foreign->fresh()->hasActiveSupplierHandoff());
        $this->assertSame((int) $other->id, (int) $foreign->fresh()->owner_operator_id, 'ownership is untouched');

        // The service wrote a denied row naming the agent channel.
        $denied = AuditEvent::where('action', 'intake.supplier_handoff.denied')->sole();
        $this->assertSame('not_owner', $denied->metadata['reason'] ?? null);
        $this->assertSame('agent', $denied->metadata['channel'] ?? null);
    }

    public function test_an_unowned_request_must_be_claimed_first(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();

        // Unowned: the agent must CLAIM (own it) before it may escalate.
        $unowned = $this->claimableRequest($classification, 'REQ-E6');

        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($unowned->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
        $this->assertFalse($unowned->fresh()->hasActiveSupplierHandoff());
    }

    public function test_a_stale_revision_is_refused(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E7', $operator);

        // The agent read revision 1; the request has moved to 2 since.
        $request->forceFill(['command_revision' => 2])->save();

        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale_action');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    public function test_a_second_escalation_is_a_state_conflict(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E8', $operator);
        $token = $this->operateToken($operator->user);

        $this->withToken($token)->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(201);
        // Already with the supplier — escalating again is a state conflict, not
        // a second handoff. (A replay after a lost 201 lands here too; the agent
        // re-reads the request first, per the contract.)
        $this->withToken($token)->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'state_conflict');

        $this->assertSame(1, IntakeSupplierHandoff::query()->where('submission_id', $request->id)->where('status', IntakeSupplierHandoff::STATUS_ACTIVE)->count());
    }

    public function test_a_non_handoffable_type_is_a_state_conflict(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        // A plan_change is never handed off (NEVER_HANDED_OFF), even when owned.
        $request = $this->ownedRequest($classification, 'REQ-E9', $operator, command: 'plan_change');

        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'state_conflict');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    public function test_a_missing_supplier_destination_is_refused(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E10', $operator);

        IntakeBotSetting::query()->update(['activation_group_chat_id' => null]);

        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'supplier_destination_missing');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    public function test_a_free_text_reason_is_rejected_on_the_agent_surface(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E11', $operator);

        // `other` carries free text to the supplier's Telegram group, which an
        // agent must never author — the surface accepts `payment_due` only.
        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'other', 'reason_text' => 'أي كلام', 'revision' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    public function test_a_cookie_session_is_refused_on_the_strict_route(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E12', $operator);

        // `,strict` admits a real bearer only — a signed-in session's
        // TransientToken says yes to any ability, so the gate refuses it.
        Sanctum::actingAs($operator->user, [PairingService::INTAKE_OPERATE_ABILITY]);

        $this->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(401);
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    public function test_a_disabled_users_token_is_refused_at_the_gate(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-E13', $operator);
        $token = $this->operateToken($operator->user);
        $operator->user->forceFill(['disabled_at' => now()])->save();

        $this->withToken($token)->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(401)
            ->assertJsonPath('code', 'account_disabled');
        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff());
    }

    // ---- withdraw ---------------------------------------------------------------------

    public function test_the_agent_withdraws_its_own_escalation(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-W1', $operator);
        $token = $this->operateToken($operator->user);

        $this->withToken($token)->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(201);
        $handoffId = (int) IntakeSupplierHandoff::query()->where('submission_id', $request->id)->sole()->id;

        $this->withToken($token)->postJson($this->withdrawPath($request->id), ['handoff_id' => $handoffId, 'revision' => 1])
            ->assertStatus(200)
            ->assertJsonPath('request.id', $request->id)
            // Back in the operator's hands: offerable to the supplier again.
            ->assertJsonPath('request.capabilities.can_withdraw_supplier_handoff', false);

        $this->assertFalse($request->fresh()->hasActiveSupplierHandoff(), 'the handoff is ended');
        $this->assertSame('agent', AuditEvent::where('action', 'intake.supplier_handoff.withdrawn')->sole()->metadata['channel'] ?? null);
    }

    public function test_an_operator_cannot_withdraw_another_operators_handoff(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $other = $this->plainOperator('other@agent.test', $classification);
        $foreign = $this->ownedRequest($classification, 'REQ-W2', $other);

        // The other operator escalates its own request.
        $this->withToken($this->operateToken($other->user))
            ->postJson($this->path($foreign->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(201);
        $handoffId = (int) IntakeSupplierHandoff::query()->where('submission_id', $foreign->id)->sole()->id;

        // Hermes (org-wide) must not withdraw it — not its request.
        $hermes = $this->orgWideOperator();
        $this->withToken($this->operateToken($hermes->user))
            ->postJson($this->withdrawPath($foreign->id), ['handoff_id' => $handoffId, 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');

        $this->assertTrue($foreign->fresh()->hasActiveSupplierHandoff(), 'the handoff stands');
    }

    public function test_an_admin_cannot_withdraw_on_the_agent_surface(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $request = $this->ownedRequest($classification, 'REQ-W3', $operator);
        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->path($request->id), ['reason' => 'payment_due', 'revision' => 1])
            ->assertStatus(201);
        $handoffId = (int) IntakeSupplierHandoff::query()->where('submission_id', $request->id)->sole()->id;

        $operator->user->forceFill(['is_admin' => true])->save();

        $this->withToken($this->operateToken($operator->user))
            ->postJson($this->withdrawPath($request->id), ['handoff_id' => $handoffId, 'revision' => 1])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
        $this->assertTrue($request->fresh()->hasActiveSupplierHandoff());
    }

    // ---- the whole operate surface ----------------------------------------------------

    public function test_no_operate_route_serves_an_admin_identity(): void
    {
        // A table-driven guard so the admin refusal is non-optional across the
        // operate group: a new action that forgets resolveOperator() fails here.
        // The admin is refused before validation, so empty bodies are fine.
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $operator = $this->orgWideOperator();
        $operator->user->forceFill(['is_admin' => true])->save();
        $request = $this->ownedRequest($classification, 'REQ-ADMIN', $operator);
        $token = $this->operateToken($operator->user);

        $routes = [
            ['path' => '/api/starlink/intake/requests/'.$request->id.'/claim', 'body' => []],
            ['path' => $this->path($request->id), 'body' => ['reason' => 'payment_due', 'revision' => 1]],
            ['path' => $this->withdrawPath($request->id), 'body' => ['handoff_id' => 1, 'revision' => 1]],
        ];

        foreach ($routes as $route) {
            $this->withToken($token)->postJson($route['path'], $route['body'])
                ->assertStatus(403)
                ->assertJsonPath('code', 'permission_denied');
        }
    }

    public function test_pairing_never_mints_the_operate_ability(): void
    {
        // Dormancy: the only minting path must never emit the operate ability,
        // for an admin or an employee, so no paired token reaches this surface.
        $pairing = app(PairingService::class);
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true, 'role' => User::ROLE_ADMIN])->save();

        foreach ([$admin, User::factory()->create()] as $user) {
            $this->assertNotContains(PairingService::INTAKE_OPERATE_ABILITY, $pairing->abilitiesFor($user));
        }
    }

    // ---- fixtures ---------------------------------------------------------------------

    private function claimableRequest(Classification $classification, string $reference, string $command = 'stopped_device_reactivation'): IntakeSubmission
    {
        $request = IntakeSubmission::create([
            'reference' => $reference, 'command' => $command,
            'identifier_type' => 'serial', 'identifier_value' => 'ut-'.$reference,
            'holder_name' => 'عميل', 'sender_telegram_id' => '500',
            'classification_id' => $classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved',
        ]);
        // `command_revision` is not fillable (it is the conversion count the
        // buttons carry); set it deterministically so the stale-action guard
        // has a known value for the agent to echo.
        $request->forceFill(['command_revision' => 1])->save();

        return $request->fresh();
    }

    private function ownedRequest(Classification $classification, string $reference, IntakeOperator $operator, string $command = 'stopped_device_reactivation'): IntakeSubmission
    {
        $request = $this->claimableRequest($classification, $reference, $command);
        $request->forceFill(['owner_operator_id' => $operator->id])->save();

        return $request->fresh();
    }

    private function orgWideOperator(): IntakeOperator
    {
        $operator = $this->plainOperator('hermes@agent.test');
        $operator->forceFill(['operates_all_classifications' => true])->save();

        return $operator->fresh();
    }

    private function plainOperator(string $email, ?Classification $classification = null): IntakeOperator
    {
        $user = User::factory()->create(['email' => $email]);
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => (string) random_int(100000, 999999),
            'is_active' => true,
        ]);
        if ($classification !== null) {
            $operator->assignedClassifications()->sync([$classification->id]);
        }

        return $operator->fresh();
    }

    private function operateToken(User $user): string
    {
        return $user->createToken('agent', [PairingService::INTAKE_OPERATE_ABILITY], now()->addDay())->plainTextToken;
    }
}
