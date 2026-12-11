<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkHelper;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeDataEntryFollowUp;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * Phase 2, fourth increment: the Hermes agent finalises a request — but a `done`
 * ONLY on verified execution evidence, never on its own assertion (owner rule).
 *
 * This is the one place the agent deliberately does MORE than the web operator:
 * the web «تم» completes a plan change as a MANUAL one on the operator's word;
 * the agent may mark `done` only against a VERIFIED plan-change execution. These
 * pin: a verified plan change completes (and queues its Data-Entry item once); a
 * plan change with no verified execution is refused `completion_evidence_required`;
 * every other lifecycle `done` is refused `completion_evidence_unavailable`;
 * `not_done` is always allowed (records the non-success); and the shared gates
 * (ownership → 404, stale → 409, read-token/admin/cookie refused) hold.
 */
final class IntakeAgentCompleteEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private IntakeOperator $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(IntakeTelegramClient::class, new FakeIntakeTelegramClient);

        $this->classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $account = StarlinkAccount::createWithNumber(['account_number' => '1300', 'type' => 'legacy']);
        $account->forceFill([
            'classification_id' => $this->classification->id,
            'service_status' => 'فعال', 'package' => '100gb', 'financial_value_amount' => '65',
        ])->saveQuietly();

        $this->operator = $this->orgWideOperator('hermes@agent.test');
    }

    private function path(int $id): string
    {
        return '/api/starlink/intake/requests/'.$id.'/complete';
    }

    public function test_a_verified_plan_change_completes_and_queues_its_data_entry_once(): void
    {
        $request = $this->planChange('PLN-C1', $this->operator);
        $this->verifiedExecutionFor($request);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertOk()
            ->assertJsonPath('request.id', $request->id);

        $this->assertSame(IntakeSubmission::STATUS_DONE, $request->fresh()->status);
        $this->assertSame(
            1,
            ActivationDataEntryTask::query()->where('submission_id', $request->id)->where('operation', 'plan_change')->count(),
            'exactly one Data-Entry item (idempotent on submission+operation)',
        );
    }

    public function test_a_verified_change_whose_data_entry_was_already_queued_adds_no_duplicate(): void
    {
        // The real path: verification queued the Data-Entry item (with its
        // execution link). The agent completion must return that same item, not
        // create a second — the (submission_id, operation) unique key.
        $request = $this->planChange('PLN-DUP', $this->operator);
        $execution = $this->verifiedExecutionFor($request);
        DB::transaction(fn () => app(PlanChangeDataEntryFollowUp::class)->queue($execution));
        $this->assertSame(1, ActivationDataEntryTask::query()->count(), 'fixture: verification queued one item');

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertOk();

        $task = ActivationDataEntryTask::query()->sole();
        $this->assertSame((int) $execution->id, (int) $task->plan_change_execution_id, 'the verification item is kept, not relabelled manual');
    }

    public function test_the_completed_audit_names_the_agent_channel_and_evidence(): void
    {
        $request = $this->planChange('PLN-AUD', $this->operator);
        $execution = $this->verifiedExecutionFor($request);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])->assertOk();

        $row = AuditEvent::where('action', 'intake.request.completed')->sole();
        $this->assertSame('agent', $row->metadata['channel'] ?? null);
        $this->assertSame($execution->public_id, $row->metadata['evidence_execution_id'] ?? null);
    }

    public function test_an_evidence_refusal_is_audited_as_a_denial(): void
    {
        $request = $this->planChange('PLN-DEN', $this->operator);
        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409);

        $this->assertSame(
            'completion_evidence_required',
            AuditEvent::where('action', 'intake.agent.completion_refused')->sole()->metadata['reason'] ?? null,
        );
    }

    public function test_not_done_is_refused_while_an_execution_is_in_flight(): void
    {
        $request = $this->planChange('PLN-HOLD', $this->operator);
        $this->verifiedExecutionFor($request); // active_slot = 1 → holdFor non-null

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'not_done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'state_conflict');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_staged_completion_draft_blocks_the_agent(): void
    {
        $request = $this->planChange('PLN-DRAFT', $this->operator);
        $this->verifiedExecutionFor($request);
        (new IntakeCompletionDraft)->forceFill([
            'submission_id' => $request->id, 'target_status' => 'done', 'operator_telegram_id' => $this->operator->telegram_id,
        ])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'state_conflict');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_plan_change_awaiting_the_supervisor_is_not_completable(): void
    {
        $request = $this->planChange('PLN-SUP', $this->operator);
        $this->verifiedExecutionFor($request);
        // A converted request awaiting approval: evidence passes, but the service
        // refuses under the lock (isOperatorActionable false).
        $request->forceFill(['approval_status' => IntakeSubmission::APPROVAL_PENDING])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'state_conflict');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_verified_change_whose_account_vanished_answers_account_not_matched(): void
    {
        $request = $this->planChange('PLN-ACC', $this->operator);
        $this->verifiedExecutionFor($request);
        StarlinkAccount::query()->where('account_number', '1300')->delete();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_matched');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_bad_outcome_is_a_validation_error(): void
    {
        $request = $this->lifecycle('REQ-BAD', $this->operator, command: 'stopped_device_reactivation');
        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'maybe', 'revision' => 1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    public function test_the_service_revision_guard_aborts_a_moved_request_under_the_lock(): void
    {
        // The TOCTOU guard directly: the completion aborts when the request's
        // revision has moved since the caller's evidence was gathered.
        $request = $this->lifecycle('REQ-REV', $this->operator, command: 'stopped_device_reactivation');

        $this->assertNull(
            app(RequestCompletionService::class)->complete($this->operator, $request->fresh(), IntakeSubmission::STATUS_NOT_DONE, expectedRevision: 999),
            'a moved revision aborts the completion under the lock',
        );
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_plan_change_without_a_verified_execution_is_refused(): void
    {
        $request = $this->planChange('PLN-C2', $this->operator);
        // No execution at all.
        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'completion_evidence_required');

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status, 'nothing changed');
        $this->assertSame(0, ActivationDataEntryTask::query()->count());
    }

    public function test_an_execution_for_a_different_revision_is_not_evidence(): void
    {
        $request = $this->planChange('PLN-C3', $this->operator);
        // Verified, but for revision 2 — the request is at revision 1.
        $this->verifiedExecutionFor($request, revision: 2);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'completion_evidence_required');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_an_unverified_execution_is_not_evidence(): void
    {
        $request = $this->planChange('PLN-C4', $this->operator);
        $this->verifiedExecutionFor($request, state: IntakePlanChangeExecution::STATE_VERIFICATION_UNKNOWN);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'completion_evidence_required');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_non_plan_change_done_is_refused_as_evidence_unavailable(): void
    {
        $request = $this->lifecycle('REQ-C5', $this->operator, command: 'stopped_device_reactivation');

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'completion_evidence_unavailable');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_not_done_is_always_allowed_and_writes_no_account_effect(): void
    {
        $request = $this->lifecycle('REQ-C6', $this->operator, command: 'stopped_device_reactivation');

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'not_done', 'revision' => 1])
            ->assertOk();

        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $request->fresh()->status);
        $this->assertSame(0, ActivationDataEntryTask::query()->count(), 'a not_done writes no account effect');
    }

    public function test_a_request_owned_by_another_operator_answers_not_found(): void
    {
        $other = $this->orgWideOperator('other@agent.test');
        $request = $this->planChange('PLN-C7', $other);
        $this->verifiedExecutionFor($request);

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(404)
            ->assertJsonPath('code', 'request_not_found');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_stale_revision_is_refused(): void
    {
        $request = $this->planChange('PLN-C8', $this->operator);
        $this->verifiedExecutionFor($request);
        $request->forceFill(['command_revision' => 2])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'done', 'revision' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale_action');
    }

    public function test_a_read_token_cannot_complete(): void
    {
        $request = $this->lifecycle('REQ-C9', $this->operator, command: 'stopped_device_reactivation');
        $readOnly = $this->operator->user->createToken('agent', [PairingService::INTAKE_READ_ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($readOnly)->postJson($this->path($request->id), ['outcome' => 'not_done', 'revision' => 1])->assertStatus(403);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_an_admin_identity_cannot_complete(): void
    {
        $request = $this->lifecycle('REQ-C10', $this->operator, command: 'stopped_device_reactivation');
        $this->operator->user->forceFill(['is_admin' => true])->save();

        $this->withToken($this->operateToken($this->operator->user))
            ->postJson($this->path($request->id), ['outcome' => 'not_done', 'revision' => 1])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_a_cookie_session_is_refused_on_the_strict_route(): void
    {
        $request = $this->lifecycle('REQ-C11', $this->operator, command: 'stopped_device_reactivation');
        Sanctum::actingAs($this->operator->user, [PairingService::INTAKE_OPERATE_ABILITY]);

        $this->postJson($this->path($request->id), ['outcome' => 'not_done', 'revision' => 1])->assertStatus(401);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->fresh()->status);
    }

    // ---- fixtures ---------------------------------------------------------------------

    private function planChange(string $reference, IntakeOperator $operator): IntakeSubmission
    {
        $request = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => '1300',
            'holder_name' => 'عميل', 'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
        ]);
        $request->forceFill(['command_revision' => 1, 'owner_operator_id' => $operator->id, 'approved_at' => now()])->save();

        return $request->fresh();
    }

    private function lifecycle(string $reference, IntakeOperator $operator, string $command): IntakeSubmission
    {
        $request = IntakeSubmission::create([
            'reference' => $reference, 'command' => $command,
            'identifier_type' => 'account_number', 'identifier_value' => '1300',
            'holder_name' => 'عميل', 'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id, 'priority' => 'normal',
            'status' => 'pending', 'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
        ]);
        $request->forceFill(['command_revision' => 1, 'owner_operator_id' => $operator->id, 'approved_at' => now()])->save();

        return $request->fresh();
    }

    private function verifiedExecutionFor(IntakeSubmission $submission, int $revision = 1, string $state = IntakePlanChangeExecution::STATE_VERIFIED): IntakePlanChangeExecution
    {
        $execution = new IntakePlanChangeExecution;
        $execution->forceFill([
            'public_id' => 'exec-'.uniqid(),
            'correlation_id' => 'corr-'.uniqid(),
            'submission_id' => $submission->id,
            'submission_reference' => $submission->reference,
            'command_revision' => $revision,
            'current_package' => '100gb',
            'target_package' => 'unlimited',
            'account_number' => '1300',
            'starlink_account_id' => StarlinkAccount::query()->where('account_number', '1300')->value('id'),
            'executed_by_user_id' => $this->operator->user_id,
            'state' => $state,
            'active_slot' => $state === IntakePlanChangeExecution::STATE_REFUSED ? null : 1,
            'verified_at' => $state === IntakePlanChangeExecution::STATE_VERIFIED ? now() : null,
            'claimed_at' => now(),
            'lease_expires_at' => now()->addHour(),
        ])->save();

        return $execution;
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
