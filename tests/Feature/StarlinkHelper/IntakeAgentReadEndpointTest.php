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
 * Phase 1 of the Hermes agent integration: the read bridge.
 *
 * The automated operator reads its work queue through the same scoping as a
 * human operator, authenticated by the `module.starlink.intake.read` ability
 * and authorised by the operator identity behind the token. The security point
 * these tests pin: the ability is NOT the authorisation (a non-operator holding
 * the token is refused), and org-wide reach is the `operates_all_classifications`
 * flag on the operator — not a property of the ability or the endpoint.
 */
final class IntakeAgentReadEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = '/api/starlink/intake/requests';

    public function test_org_wide_operator_sees_a_claimable_request_in_an_unassigned_classification(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $submission = $this->claimableRequest($classification, 'REQ-A1');

        $operator = $this->orgWideOperator();
        $token = $this->readToken($operator->user);

        $response = $this->withToken($token)->getJson(self::INDEX);

        $response->assertOk();
        $ids = array_column($response->json('requests'), 'id');
        $this->assertContains($submission->id, $ids, 'the org-wide operator must see the claimable request');
        $response->assertJsonPath('meta.operator_scope', 'all_classifications');
        $response->assertJsonPath('meta.autonomous_enabled', false);
    }

    public function test_a_plain_operator_without_the_flag_or_assignment_sees_nothing(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $this->claimableRequest($classification, 'REQ-A2');

        // An active operator, but org-wide OFF and no classification assigned.
        $operator = $this->operator('plain@agent.test', orgWide: false);
        $token = $this->readToken($operator->user);

        $response = $this->withToken($token)->getJson(self::INDEX);

        $response->assertOk();
        $this->assertSame([], $response->json('requests'), 'scope is not blanket: no flag, no assignment, no rows');
        $response->assertJsonPath('meta.operator_scope', 'assigned_classifications');
    }

    public function test_the_ability_is_not_the_authorisation(): void
    {
        // A valid read token, but the user is not an operator at all.
        $user = User::factory()->create(['email' => 'stranger@agent.test']);
        $token = $user->createToken('agent', [PairingService::INTAKE_READ_ABILITY], now()->addDay())->plainTextToken;

        // Worded with the shared `permission_denied`, the same code and status
        // the web assigned view returns for "not an active Operator".
        $this->withToken($token)->getJson(self::INDEX)
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
    }

    public function test_a_token_without_the_intake_read_ability_is_refused(): void
    {
        $operator = $this->orgWideOperator();
        $codeOnly = $operator->user->createToken('legacy', [PairingService::TOKEN_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($codeOnly)->getJson(self::INDEX)
            ->assertStatus(403);
    }

    public function test_show_returns_a_request_in_scope_and_collapses_out_of_scope_to_not_found(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $submission = $this->claimableRequest($classification, 'REQ-A3');

        $operator = $this->orgWideOperator();
        $token = $this->readToken($operator->user);

        $this->withToken($token)->getJson(self::INDEX.'/'.$submission->id)
            ->assertOk()
            ->assertJsonPath('request.id', $submission->id);

        // A new activation is not operator work — read is refused, worded as
        // not-found so an id cannot be probed.
        $newActivation = IntakeSubmission::create([
            'reference' => 'REQ-NA', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'ut-na',
            'holder_name' => 'عميل', 'sender_telegram_id' => '501',
            'classification_id' => $classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => 'approved', 'command_revision' => 1,
        ]);

        $this->withToken($token)->getJson(self::INDEX.'/'.$newActivation->id)
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');

        $this->withToken($token)->getJson(self::INDEX.'/999999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
    }

    public function test_show_refuses_a_request_owned_by_another_operator(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $other = $this->operator('other@agent.test', orgWide: false);
        $foreign = $this->claimableRequest($classification, 'REQ-FO');
        $foreign->forceFill(['owner_operator_id' => $other->id])->save();

        $operator = $this->orgWideOperator();
        $token = $this->readToken($operator->user);

        // Org-wide reach is for working its own/claimable queue — not a window
        // onto another operator's claimed request.
        $this->withToken($token)->getJson(self::INDEX.'/'.$foreign->id)
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');

        $ids = array_column($this->withToken($token)->getJson(self::INDEX)->json('requests'), 'id');
        $this->assertNotContains($foreign->id, $ids, 'a foreign-owned request is not in the agent queue');
    }

    public function test_a_disabled_users_token_is_refused_at_the_gate(): void
    {
        $operator = $this->orgWideOperator();
        $token = $this->readToken($operator->user);
        $operator->user->forceFill(['disabled_at' => now()])->save();

        $this->withToken($token)->getJson(self::INDEX)
            ->assertStatus(401)
            ->assertJsonPath('code', 'account_disabled');
    }

    public function test_claimable_rows_offer_only_claim_never_work_actions(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $this->claimableRequest($classification, 'REQ-CAP');

        $operator = $this->orgWideOperator();
        $token = $this->readToken($operator->user);

        $capabilities = $this->withToken($token)->getJson(self::INDEX)->json('requests.0.capabilities');
        $this->assertTrue($capabilities['can_claim'], 'an unowned request is claimable');
        $this->assertFalse($capabilities['can_set_status'], 'no work action before ownership');
        $this->assertFalse($capabilities['can_add_note'], 'no work action before ownership');
    }

    public function test_an_admin_operator_gets_no_shortcut_to_a_foreign_request(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $other = $this->operator('other-admin@agent.test', orgWide: false);
        $foreign = $this->claimableRequest($classification, 'REQ-ADMIN');
        $foreign->forceFill(['owner_operator_id' => $other->id])->save();

        // The org-wide operator is ALSO a platform admin. The read path must not
        // inherit `operatorCanManage`'s is_admin shortcut: an admin-operator sees
        // only what its operator scope gives, never another operator's claim.
        $operator = $this->orgWideOperator();
        $operator->user->forceFill(['is_admin' => true])->save();
        $token = $this->readToken($operator->user);

        $this->withToken($token)->getJson(self::INDEX.'/'.$foreign->id)
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');

        $ids = array_column($this->withToken($token)->getJson(self::INDEX)->json('requests'), 'id');
        $this->assertNotContains($foreign->id, $ids, 'admin is not a window onto another operator\'s request');
    }

    public function test_a_cookie_session_is_refused_on_the_strict_read_route(): void
    {
        // `,strict` admits a real bearer only. An acting-as (TransientToken)
        // session — a signed-in human — says yes to every ability, so the strict
        // gate must refuse it before the controller runs.
        $operator = $this->orgWideOperator();
        Sanctum::actingAs($operator->user, [PairingService::INTAKE_READ_ABILITY]);

        $this->getJson(self::INDEX)->assertStatus(401);
    }

    public function test_a_request_still_awaiting_approval_is_not_claimable(): void
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $pending = $this->claimableRequest($classification, 'REQ-APPR');
        $pending->forceFill(['approval_status' => IntakeSubmission::APPROVAL_PENDING])->save();

        $operator = $this->orgWideOperator();
        $token = $this->readToken($operator->user);

        $ids = array_column($this->withToken($token)->getJson(self::INDEX)->json('requests'), 'id');
        $this->assertNotContains($pending->id, $ids, 'an unapproved request is not yet an operator\'s to claim');

        $this->withToken($token)->getJson(self::INDEX.'/'.$pending->id)
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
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
            // unowned => claimable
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

    private function readToken(User $user): string
    {
        return $user->createToken('agent', [PairingService::INTAKE_READ_ABILITY], now()->addDay())->plainTextToken;
    }
}
