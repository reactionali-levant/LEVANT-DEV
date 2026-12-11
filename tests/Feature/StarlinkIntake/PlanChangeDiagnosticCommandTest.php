<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PlanChangeDiagnosticCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_completed_request_with_no_follow_up_is_named_without_fabricating_provider_verification(): void
    {
        $request = $this->request(['status' => IntakeSubmission::STATUS_DONE]);

        $report = $this->report($request->reference);

        $this->assertSame('completed_follow_up_missing', $report['classification']);
        $this->assertSame('done', $report['request']['status']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame([], $report['verification']['executions']);
        $this->assertNull($report['task']);
        $this->assertFalse($report['current_destination']['configured']);
        $this->assertDatabaseCount('intake_bot_settings', 0);
        $this->assertDatabaseCount('activation_data_entry_tasks', 0);
    }

    public function test_all_attempts_are_reported_without_treating_an_unknown_result_as_a_refusal(): void
    {
        $request = $this->request();
        $refused = $this->execution($request, Execution::STATE_REFUSED);
        $unknown = $this->execution($request, Execution::STATE_VERIFICATION_UNKNOWN);

        $report = $this->report($request->reference);

        $this->assertSame('unverified_no_task', $report['classification']);
        $this->assertSame([(int) $refused->id, (int) $unknown->id], array_column($report['verification']['executions'], 'id'));
        $this->assertSame(['refused', 'verification_unknown'], array_column($report['verification']['executions'], 'state'));
        $this->assertSame([null, 'unresolved'], array_column($report['verification']['executions'], 'hold'));
        $this->assertStringContainsString('Do not repeat an unresolved provider write', $report['next_action']);
    }

    public function test_a_verified_execution_with_no_task_is_distinguished_from_missing_provider_proof(): void
    {
        $request = $this->request();
        $execution = $this->execution($request);

        $report = $this->report($request->reference);

        $this->assertSame('verified_task_missing', $report['classification']);
        $this->assertSame('verified', $report['verification']['status']);
        $this->assertSame('provider_sync', $report['verification']['executions'][0]['verified_via']);
        $this->assertSame($execution->verified_at->toIso8601String(), $report['verification']['executions'][0]['verified_at']);
        $this->assertNull($report['task']);
    }

    public function test_a_historical_verified_execution_is_not_proof_for_the_current_request_revision(): void
    {
        $request = $this->request();
        $execution = $this->execution($request);
        $request->forceFill(['command_revision' => 1])->saveQuietly();

        $report = $this->report($request->reference);

        $this->assertSame('unverified_no_task', $report['classification']);
        $this->assertSame(1, $report['request']['command_revision']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame(1, $report['verification']['command_revision']);
        $this->assertSame((int) $execution->id, $report['verification']['executions'][0]['id']);
        $this->assertSame('verified', $report['verification']['executions'][0]['state']);
        $this->assertSame(0, $report['verification']['executions'][0]['command_revision']);
    }

    public function test_an_old_revision_task_is_flagged_without_hiding_its_recorded_notice(): void
    {
        $request = $this->request();
        $this->task($request, $this->execution($request), [
            'notice_chat_id' => '-1009001',
            'notice_message_id' => 321,
        ]);
        $request->forceFill(['command_revision' => 1])->saveQuietly();

        $report = $this->report($request->reference);

        $this->assertSame('task_execution_revision_mismatch', $report['classification']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame('recorded', $report['task']['notice_status']);
        $this->assertSame(321, $report['task']['notice_message_id']);
        $this->assertSame('-1009001', $report['task']['notice_chat_id']);
    }

    public function test_a_task_without_a_message_id_means_unconfirmed_delivery_even_when_a_chat_is_stored(): void
    {
        $request = $this->request();
        $task = $this->task($request, $this->execution($request), ['notice_chat_id' => '-1009001']);
        $this->destination();

        $report = $this->report($request->reference);

        $this->assertSame('task_notice_unconfirmed', $report['classification']);
        $this->assertSame((int) $task->id, $report['task']['id']);
        $this->assertSame('pending', $report['task']['status']);
        $this->assertSame('unconfirmed', $report['task']['notice_status']);
        $this->assertNull($report['task']['notice_message_id']);
        $this->assertSame('-1009001', $report['task']['notice_chat_id']);
        $this->assertSame(['configured' => true, 'chat_id' => '-1009001', 'topic_id' => 77], $report['current_destination']);
        $this->assertStringContainsString('may already have been sent', $report['explanation']);
        $this->assertStringContainsString('Do not blindly resend', $report['next_action']);
    }

    public function test_a_recorded_notice_preserves_its_destination_and_does_not_claim_current_visibility(): void
    {
        $request = $this->request();
        $this->task($request, $this->execution($request), [
            'status' => ActivationDataEntryTask::STATUS_COMPLETED,
            'completed_at' => now(),
            'notice_chat_id' => '-1008001',
            'notice_message_id' => 321,
        ]);
        $this->destination();

        $report = $this->report($request->reference);

        $this->assertSame('notice_recorded', $report['classification']);
        $this->assertSame('completed', $report['task']['status']);
        $this->assertSame('recorded', $report['task']['notice_status']);
        $this->assertSame('-1008001', $report['task']['notice_chat_id']);
        $this->assertSame(321, $report['task']['notice_message_id']);
        $this->assertSame('-1009001', $report['current_destination']['chat_id']);
        $this->assertStringContainsString('does not prove current Telegram visibility', $report['explanation']);
        // The old task has no stored topic: today's configured topic is not
        // evidence of where an earlier notice was sent.
        $this->assertArrayNotHasKey('notice_topic_id', $report['task']);
    }

    public function test_a_task_cannot_supply_its_own_missing_provider_proof(): void
    {
        $request = $this->request();
        $this->task($request, $this->execution($request, Execution::STATE_VERIFICATION_UNKNOWN), [
            'notice_chat_id' => '-1009001',
            'notice_message_id' => 321,
        ]);

        $report = $this->report($request->reference);

        $this->assertSame('task_without_verified_execution', $report['classification']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame('recorded', $report['task']['notice_status']);
    }

    public function test_a_manual_task_does_not_require_or_invent_provider_verification(): void
    {
        $request = $this->request(['status' => IntakeSubmission::STATUS_DONE]);
        $task = $this->manualTask($request);

        $report = $this->report($request->reference);

        $this->assertSame('task_notice_unconfirmed', $report['classification']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame([], $report['verification']['executions']);
        $this->assertSame('manual_completion', $report['task']['source']);
        $this->assertNull($report['task']['plan_change_execution_id']);
        $this->assertSame(0, $report['task']['manual_completion']['command_revision']);
        $this->assertSame($task->plan_change_completion['completed_by_user_id'], $report['task']['manual_completion']['completed_by_user_id']);
        $this->assertStringContainsString('may already have been sent', $report['explanation']);
        $this->assertStringNotContainsString('DO-NOT-PRINT', (string) json_encode($report));
        $this->assertDatabaseCount('intake_plan_change_executions', 0);
    }

    public function test_a_manual_notice_acknowledgement_is_not_provider_verification(): void
    {
        $request = $this->request(['status' => IntakeSubmission::STATUS_DONE]);
        $this->manualTask($request, ['notice_chat_id' => '-1009001', 'notice_message_id' => 321]);

        $report = $this->report($request->reference);

        $this->assertSame('notice_recorded', $report['classification']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame('manual_completion', $report['task']['source']);
        $this->assertSame('recorded', $report['task']['notice_status']);
        $this->assertStringContainsString('does not prove current Telegram visibility', $report['explanation']);
    }

    public function test_a_manual_snapshot_from_an_old_revision_is_flagged_without_hiding_its_notice(): void
    {
        $request = $this->request(['status' => IntakeSubmission::STATUS_DONE]);
        $this->manualTask($request, ['notice_chat_id' => '-1009001', 'notice_message_id' => 321]);
        $request->forceFill(['command_revision' => 1])->saveQuietly();

        $report = $this->report($request->reference);

        $this->assertSame('task_completion_revision_mismatch', $report['classification']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertSame(0, $report['task']['manual_completion']['command_revision']);
        $this->assertSame(321, $report['task']['notice_message_id']);
    }

    public function test_a_malformed_manual_source_is_not_accepted_as_completion_evidence(): void
    {
        $request = $this->request(['status' => IntakeSubmission::STATUS_DONE]);
        $task = $this->manualTask($request);
        $task->forceFill(['plan_change_completion' => array_replace($task->plan_change_completion, ['source' => 'unknown'])])->saveQuietly();

        $report = $this->report($request->reference);

        $this->assertSame('task_without_verified_execution', $report['classification']);
        $this->assertSame('unverified', $report['verification']['status']);
        $this->assertNull($report['task']['source']);
        $this->assertNull($report['task']['manual_completion']);
    }

    public function test_diagnosis_reads_only_and_never_repairs_tasks_or_retries_delivery(): void
    {
        $missingTask = $this->request(['reference' => 'PLN0202']);
        $this->execution($missingTask);
        $missingNotice = $this->request();
        $this->task($missingNotice, $this->execution($missingNotice));
        $manual = $this->request(['reference' => 'PLN0303', 'status' => IntakeSubmission::STATUS_DONE]);
        $this->manualTask($manual);
        $this->destination();
        config(['starlink_intake.bot_token' => 'DO-NOT-PRINT-TOKEN']);

        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        $before = $this->snapshot();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $reports = [$this->report($missingTask->reference), $this->report($missingNotice->reference), $this->report($manual->reference)];

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $query['query'], 'The diagnostic must execute SELECTs only.');
        }
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        foreach ($reports as $report) {
            $this->assertTrue($report['read_only']);
            $output = (string) json_encode($report);
            $this->assertStringNotContainsString('DO-NOT-PRINT', $output);
            $this->assertStringNotContainsString('provider_error_codes', $output);
            $this->assertStringNotContainsString('payload', $output);
        }
    }

    public function test_reference_matching_is_exact_and_does_not_accept_a_prefix_or_different_case(): void
    {
        $this->request();

        foreach (['PLN01', 'pln0101', 'DOES-NOT-EXIST'] as $reference) {
            $report = $this->report($reference, 1);
            $this->assertSame('request_not_found', $report['classification']);
            $this->assertNull($report['request']);
        }
    }

    public function test_another_request_type_is_named_without_diagnosing_it_as_a_plan_change(): void
    {
        $request = $this->request(['command' => 'reactivation']);

        $report = $this->report($request->reference, 1);

        $this->assertSame('not_plan_change', $report['classification']);
        $this->assertSame('reactivation', $report['request']['command']);
        $this->assertArrayNotHasKey('verification', $report);
    }

    public function test_a_soft_deleted_request_remains_available_for_read_only_diagnosis(): void
    {
        $request = $this->request();
        $request->delete();

        $report = $this->report($request->reference);

        $this->assertSame('unverified_no_task', $report['classification']);
        $this->assertNotNull($report['request']['deleted_at']);
        $this->assertSoftDeleted($request);
    }

    public function test_human_output_explains_unconfirmed_delivery(): void
    {
        $request = $this->request();
        $this->task($request, $this->execution($request));

        $this->artisan('intake:diagnose-plan-change', ['reference' => $request->reference])
            ->expectsOutputToContain('task_notice_unconfirmed')
            ->expectsOutputToContain('delivery is unconfirmed')
            ->expectsOutputToContain('Do not blindly resend')
            ->assertSuccessful();
    }

    public function test_human_output_renders_manual_source_and_safe_metadata(): void
    {
        $request = $this->request(['status' => IntakeSubmission::STATUS_DONE]);
        $this->manualTask($request);

        $this->artisan('intake:diagnose-plan-change', ['reference' => $request->reference])
            ->expectsOutputToContain('Provider verification: unverified')
            ->expectsOutputToContain('source: manual_completion')
            ->expectsOutputToContain('"command_revision":0')
            ->assertSuccessful();
    }

    /** @return array<string, mixed> */
    private function report(string $reference, int $exit = 0): array
    {
        $this->assertSame($exit, Artisan::call('intake:diagnose-plan-change', ['reference' => $reference, '--json' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $columns */
    private function request(array $columns = []): IntakeSubmission
    {
        return IntakeSubmission::create($columns + [
            'reference' => 'PLN0101',
            'command' => 'plan_change',
            'identifier_type' => 'account_number',
            'identifier_value' => '101',
            'holder_name' => 'DO-NOT-PRINT-CUSTOMER',
            'device_type' => 'standard',
            'sender_telegram_id' => '880100',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'priority' => 'normal',
            'note' => 'DO-NOT-PRINT-NOTE',
            'payload' => ['private_value' => 'DO-NOT-PRINT-PAYLOAD'],
        ]);
    }

    private function execution(IntakeSubmission $request, string $state = Execution::STATE_VERIFIED): Execution
    {
        $account = StarlinkAccount::query()->where('account_number', '101')->first();
        if ($account === null) {
            $account = (new StarlinkAccount)->forceFill(['account_number' => '101']);
            $account->save();
        }
        $execution = (new Execution)->forceFill([
            'public_id' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'submission_id' => $request->id,
            'submission_reference' => $request->reference,
            'command_revision' => 0,
            'current_package' => '100gb',
            'target_package' => 'unlimited',
            'starlink_account_id' => $account->id,
            'account_number' => '101',
            'state' => $state,
            'active_slot' => $state === Execution::STATE_REFUSED ? null : 1,
            'claimed_at' => now()->subMinutes(3),
            'lease_expires_at' => now()->subMinute(),
            'reported_at' => now(),
            'verified_at' => $state === Execution::STATE_VERIFIED ? now() : null,
            'verified_via' => $state === Execution::STATE_VERIFIED ? Execution::VERIFIED_BY_PROVIDER_SYNC : null,
            'provider_error_codes' => ['DO-NOT-PRINT-PROVIDER-DETAILS'],
        ]);
        $execution->save();

        return $execution;
    }

    /** @param array<string, mixed> $columns */
    private function task(IntakeSubmission $request, Execution $execution, array $columns = []): ActivationDataEntryTask
    {
        $task = (new ActivationDataEntryTask)->forceFill($columns + [
            'submission_id' => $request->id,
            'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
            'starlink_account_id' => $execution->starlink_account_id,
            'plan_change_execution_id' => $execution->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ]);
        $task->save();

        return $task;
    }

    private function destination(): void
    {
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1009001',
            'data_entry_group_topic_id' => 77,
        ])->save();
    }

    /** @param array<string, mixed> $columns */
    private function manualTask(IntakeSubmission $request, array $columns = []): ActivationDataEntryTask
    {
        $account = StarlinkAccount::query()->where('account_number', '101')->first();
        if ($account === null) {
            $account = (new StarlinkAccount)->forceFill(['account_number' => '101']);
            $account->save();
        }
        $actor = User::factory()->create();
        $task = (new ActivationDataEntryTask)->forceFill($columns + [
            'submission_id' => $request->id,
            'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
            'starlink_account_id' => $account->id,
            'plan_change_execution_id' => null,
            'plan_change_completion' => [
                'source' => 'manual_completion',
                'command_revision' => (int) $request->command_revision,
                'account_number' => '101',
                'submission_reference' => $request->reference,
                'current_package' => '100gb',
                'target_package' => 'unlimited',
                'completed_by_user_id' => (int) $actor->id,
                'completed_at' => now()->toIso8601String(),
                'private_value' => 'DO-NOT-PRINT-MANUAL-SNAPSHOT',
            ],
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ]);
        $task->save();

        return $task;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['intake_submissions', 'intake_plan_change_executions', 'activation_data_entry_tasks', 'starlink_accounts', 'intake_bot_settings'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $snapshot;
    }
}
