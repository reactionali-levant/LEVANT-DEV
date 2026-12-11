<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 2, first increment: the Hermes agent claims a request.
 *
 * The write path is a SEPARATE ability (`module.starlink.intake.operate`) from
 * the read bridge, and it delegates whole to `RequestClaimService` — the same
 * service the web «📌 حجز الطلب» and the bot use — so the agent and the humans
 * race fairly under one row lock. These pin: the operate ability is the device
 * gate and the operator identity the authorisation; a read token cannot claim;
 * first-claim-wins; and the lifecycle refusals (taken / not-claimable / out of
 * scope) carry through unchanged. The MySQL lock race itself is
 * `MySqlRequestClaimConcurrencyTest`; this is the HTTP surface over it.
 */
final class IntakeAgentClaimEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function claimPath(int $id): string
    {
        return '/api/starlink/intake/requests/'.$id.'/claim';
    }

    public function test_org_wide_operator_claims_an_unowned_request_and_it_is_audited(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-C1');

        $operator = $this->orgWideOperator();
        $token = $this->operateToken($operator->user);

        $this->withToken($token)->postJson($this->claimPath($request->id))
            ->assertOk()
            ->assertJsonPath('request.id', $request->id)
            ->assertJsonPath('request.capabilities.can_claim', false);

        $this->assertSame((int) $operator->id, (int) $request->fresh()->owner_operator_id, 'the request is now the claimant\'s');
        $this->assertDatabaseHas('audit_events', [
            'action' => 'intake.request.claimed',
            'result' => 'success',
        ]);
    }

    public function test_first_claim_wins_and_a_second_operator_is_told_it_is_taken(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-C2');

        $first = $this->orgWideOperator();
        $this->withToken($this->operateToken($first->user))->postJson($this->claimPath($request->id))->assertOk();

        // A second org-wide operator presses the already-claimed request.
        $second = $this->operator('second@agent.test', orgWide: true);
        $this->withToken($this->operateToken($second->user))->postJson($this->claimPath($request->id))
            ->assertStatus(409)
            ->assertJsonPath('code', 'request_already_claimed');

        $this->assertSame((int) $first->id, (int) $request->fresh()->owner_operator_id, 'the first claimant keeps it');
    }

    public function test_the_operate_ability_is_not_the_authorisation(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-C3');

        // A valid operate token, but the user is not an operator at all.
        $user = User::factory()->create(['email' => 'stranger@agent.test']);
        $token = $user->createToken('agent', [PairingService::INTAKE_OPERATE_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->postJson($this->claimPath($request->id))
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');

        $this->assertNull($request->fresh()->owner_operator_id, 'a non-operator claims nothing');
    }

    public function test_a_read_token_cannot_claim(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-C4');

        // The read ability must never reach the write path.
        $operator = $this->orgWideOperator();
        $readOnly = $operator->user->createToken('agent', [PairingService::INTAKE_READ_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($readOnly)->postJson($this->claimPath($request->id))->assertStatus(403);
        $this->assertNull($request->fresh()->owner_operator_id);
    }

    public function test_a_cookie_session_is_refused_on_the_strict_claim_route(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-C5');

        // `,strict` admits a real bearer only — a TransientToken says yes to any
        // ability, so the gate must refuse a signed-in session before the write.
        $operator = $this->orgWideOperator();
        Sanctum::actingAs($operator->user, [PairingService::INTAKE_OPERATE_ABILITY]);

        $this->postJson($this->claimPath($request->id))->assertStatus(401);
        $this->assertNull($request->fresh()->owner_operator_id);
    }

    public function test_a_disabled_users_token_is_refused_at_the_gate(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-C6');

        $operator = $this->orgWideOperator();
        $token = $this->operateToken($operator->user);
        $operator->user->forceFill(['disabled_at' => now()])->save();

        $this->withToken($token)->postJson($this->claimPath($request->id))
            ->assertStatus(401)
            ->assertJsonPath('code', 'account_disabled');
        $this->assertNull($request->fresh()->owner_operator_id);
    }

    public function test_an_admin_operator_cannot_claim_on_the_agent_surface(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-ADMIN');

        // The operate surface serves only the non-admin service identity. An
        // admin would reach operatorCanManage()'s is_admin shortcut (which
        // bypasses classification scope) on a route with no fresh-2FA, so the
        // controller refuses it before the claim.
        $operator = $this->orgWideOperator();
        $operator->user->forceFill(['is_admin' => true])->save();
        $token = $this->operateToken($operator->user);

        $this->withToken($token)->postJson($this->claimPath($request->id))
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
        $this->assertNull($request->fresh()->owner_operator_id, 'an admin claims nothing on the agent surface');
    }

    public function test_an_out_of_scope_request_answers_not_found(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-OOS');

        // A plain operator holding no classification: the request is not theirs
        // to take, answered as not-found so the id cannot be probed.
        $operator = $this->operator('plain@agent.test', orgWide: false);
        $token = $this->operateToken($operator->user);

        $this->withToken($token)->postJson($this->claimPath($request->id))
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
        $this->assertNull($request->fresh()->owner_operator_id);
    }

    public function test_a_repeat_claim_by_the_owner_is_idempotent(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $request = $this->claimableRequest($classification, 'REQ-IDEM');

        $operator = $this->orgWideOperator();
        $token = $this->operateToken($operator->user);

        $this->withToken($token)->postJson($this->claimPath($request->id))->assertOk()
            ->assertJsonPath('request.id', $request->id);
        // A retry (flaky network) by the same owner is ALREADY_YOURS -> 200, not
        // an error — the claim is naturally idempotent.
        $this->withToken($token)->postJson($this->claimPath($request->id))->assertOk()
            ->assertJsonPath('request.id', $request->id);

        $this->assertSame((int) $operator->id, (int) $request->fresh()->owner_operator_id);
    }

    public function test_pairing_never_mints_the_agent_abilities(): void
    {
        // Dormancy: abilitiesFor() is the only minting path, and it must never
        // emit the read or operate ability — for an admin or an employee alike —
        // so no paired token can reach the agent surfaces.
        $pairing = app(PairingService::class);

        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true, 'role' => User::ROLE_ADMIN])->save();
        $employee = User::factory()->create();

        foreach ([$admin, $employee] as $user) {
            $abilities = $pairing->abilitiesFor($user);
            $this->assertNotContains(PairingService::INTAKE_READ_ABILITY, $abilities);
            $this->assertNotContains(PairingService::INTAKE_OPERATE_ABILITY, $abilities);
        }
    }

    public function test_a_new_activation_is_not_claimable(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $newActivation = IntakeSubmission::create([
            'reference' => 'REQ-NA', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'ut-na',
            'holder_name' => 'عميل', 'sender_telegram_id' => '501',
            'classification_id' => $classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved', 'command_revision' => 1,
        ]);

        $operator = $this->orgWideOperator();
        $token = $this->operateToken($operator->user);

        // A New Activation is not operator work; it is never an operator's to
        // claim (RequestClaimService -> isOperatorActionable()).
        $this->withToken($token)->postJson($this->claimPath($newActivation->id))
            ->assertStatus(409)
            ->assertJsonPath('code', 'request_not_claimable');
        $this->assertNull($newActivation->fresh()->owner_operator_id);
    }

    // ---- fixtures ---------------------------------------------------------------------

    private function claimableRequest(Classification $classification, string $reference): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference, 'command' => 'stopped_device_reactivation',
            'identifier_type' => 'serial', 'identifier_value' => 'ut-'.$reference,
            'holder_name' => 'عميل', 'sender_telegram_id' => '500',
            'classification_id' => $classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved', 'command_revision' => 1,
        ]);
    }

    private function orgWideOperator(): IntakeOperator
    {
        return $this->operator('hermes@agent.test', orgWide: true);
    }

    private function operator(string $email, bool $orgWide): IntakeOperator
    {
        $user = User::factory()->create(['email' => $email]);
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => (string) random_int(100000, 999999),
            'is_active' => true,
        ]);
        if ($orgWide) {
            $operator->forceFill(['operates_all_classifications' => true])->save();
        }

        return $operator->fresh();
    }

    private function operateToken(User $user): string
    {
        return $user->createToken('agent', [PairingService::INTAKE_OPERATE_ABILITY], now()->addDay())->plainTextToken;
    }
}
