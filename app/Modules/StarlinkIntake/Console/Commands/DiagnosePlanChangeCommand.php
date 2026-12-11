<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Console\Command;

/**
 * Locate the missing step between completion/verification and Data Entry for
 * one exact request. SELECTs only: no repairs, retries, audit or external calls.
 *
 * Completion is not provider proof. Nor does a missing notice id prove that
 * Telegram received nothing: the send may have succeeded before its id was
 * saved. Reporting those uncertainties must never turn into a second write.
 */
final class DiagnosePlanChangeCommand extends Command
{
    protected $signature = 'intake:diagnose-plan-change
        {reference : the exact Intake request reference}
        {--json : machine-readable output}';

    protected $description = 'Read-only: diagnose Plan Change verification, Data Entry task and Telegram notice records.';

    public function handle(): int
    {
        $reference = trim((string) $this->argument('reference'));
        $request = $reference === '' ? null : IntakeSubmission::withTrashed()
            ->where('reference', $reference)
            ->first(['id', 'reference', 'command', 'command_revision', 'status', 'approval_status', 'deleted_at']);

        // MySQL's collation may match a different case or trailing spaces.
        // A diagnostic must not silently choose a different reference.
        if ($request === null || $request->reference !== $reference) {
            $this->renderReport([
                'read_only' => true,
                'classification' => 'request_not_found',
                'request' => null,
                'explanation' => 'No request has this exact reference.',
                'next_action' => 'Copy the complete reference from the request and run the diagnostic again.',
            ]);

            return self::FAILURE;
        }

        $report = [
            'read_only' => true,
            'request' => [
                'id' => (int) $request->id,
                'reference' => $request->reference,
                'command' => $request->command,
                'command_revision' => $request->command_revision,
                'status' => $request->status,
                'approval_status' => $request->approval_status,
                'deleted_at' => $request->deleted_at?->toIso8601String(),
            ],
        ];

        if ($request->command !== 'plan_change') {
            $this->renderReport($report + [
                'classification' => 'not_plan_change',
                'explanation' => 'This reference currently belongs to another request type.',
                'next_action' => 'Check the request type and any conversion history before investigating its completion workflow.',
            ]);

            return self::FAILURE;
        }

        // Project safe columns explicitly; payloads, customer details, tokens
        // and raw provider errors have no place in a diagnostic pasted to chat.
        $executions = Execution::query()->where('submission_id', $request->id)->orderBy('id')->get([
            'id', 'public_id', 'command_revision', 'state', 'active_slot', 'starlink_account_id',
            'current_package', 'target_package', 'claimed_at', 'lease_expires_at',
            'reported_at', 'verified_at', 'verified_via',
        ]);
        $task = ActivationDataEntryTask::query()
            ->where('submission_id', $request->id)
            ->where('operation', ActivationDataEntryTask::OPERATION_PLAN_CHANGE)
            ->first(['id', 'operation', 'status', 'starlink_account_id', 'plan_change_execution_id', 'plan_change_completion', 'completed_at', 'notice_chat_id', 'notice_message_id']);
        $settings = IntakeBotSetting::query()->find(IntakeBotSetting::SINGLETON_ID, ['activation_group_chat_id', 'data_entry_group_topic_id']);
        $chatId = trim((string) ($settings?->activation_group_chat_id ?? ''));
        $topicId = $settings?->data_entry_group_topic_id;
        $verified = $executions->contains(static fn (Execution $execution): bool => $execution->state === Execution::STATE_VERIFIED
            && $execution->command_revision === $request->command_revision);
        $linkedExecution = $task === null ? null : $executions->firstWhere('id', $task->plan_change_execution_id);
        $noticeRecorded = $task !== null && $task->notice_message_id > 0 && trim((string) $task->notice_chat_id) !== '';
        $manual = $task !== null && $task->plan_change_execution_id === null
            && $task->manualPlanChangeIntent() !== null;
        $completion = $manual ? $task->plan_change_completion : null;
        $completionRevision = is_int($completion['command_revision'] ?? null) ? $completion['command_revision'] : null;

        $classification = match (true) {
            $task === null && $verified => 'verified_task_missing',
            $task === null && $request->status === IntakeSubmission::STATUS_DONE => 'completed_follow_up_missing',
            $task === null => 'unverified_no_task',
            $manual && $completionRevision !== $request->command_revision => 'task_completion_revision_mismatch',
            $linkedExecution !== null && $linkedExecution->command_revision !== $request->command_revision => 'task_execution_revision_mismatch',
            ! $manual && $linkedExecution?->state !== Execution::STATE_VERIFIED => 'task_without_verified_execution',
            ! $noticeRecorded => 'task_notice_unconfirmed',
            default => 'notice_recorded',
        };

        $this->renderReport($report + [
            'classification' => $classification,
            'verification' => [
                'status' => $verified ? 'verified' : 'unverified',
                'command_revision' => $request->command_revision,
                'executions' => $executions->map(static fn (Execution $execution): array => [
                    'id' => (int) $execution->id,
                    'public_id' => $execution->public_id,
                    'command_revision' => $execution->command_revision,
                    'state' => $execution->state,
                    'hold' => $execution->hold(),
                    'active_slot' => $execution->active_slot,
                    'starlink_account_id' => $execution->starlink_account_id === null ? null : (int) $execution->starlink_account_id,
                    'current_package' => $execution->current_package,
                    'target_package' => $execution->target_package,
                    'claimed_at' => $execution->claimed_at->toIso8601String(),
                    'lease_expires_at' => $execution->lease_expires_at->toIso8601String(),
                    'reported_at' => $execution->reported_at?->toIso8601String(),
                    'verified_at' => $execution->verified_at?->toIso8601String(),
                    'verified_via' => $execution->verified_via,
                ])->all(),
            ],
            'task' => $task === null ? null : [
                'id' => (int) $task->id,
                'status' => $task->status,
                'starlink_account_id' => (int) $task->starlink_account_id,
                'plan_change_execution_id' => $task->plan_change_execution_id === null ? null : (int) $task->plan_change_execution_id,
                'source' => $manual ? ActivationDataEntryTask::PLAN_CHANGE_SOURCE_MANUAL_COMPLETION
                    : ($linkedExecution?->state === Execution::STATE_VERIFIED ? ActivationDataEntryTask::PLAN_CHANGE_SOURCE_PROVIDER_VERIFICATION : null),
                // Project only these fields, never the arbitrary JSON body.
                'manual_completion' => ! $manual ? null : [
                    'command_revision' => $completionRevision,
                    'completed_by_user_id' => is_int($completion['completed_by_user_id'] ?? null) ? $completion['completed_by_user_id'] : null,
                    'completed_at' => is_string($completion['completed_at'] ?? null) ? $completion['completed_at'] : null,
                ],
                'completed_at' => $task->completed_at?->toIso8601String(),
                'notice_status' => $noticeRecorded ? 'recorded' : 'unconfirmed',
                'notice_chat_id' => $task->notice_chat_id,
                'notice_message_id' => $task->notice_message_id,
            ],
            // These are today's settings, not evidence of an old send's topic.
            // Plan Change and Reactivation both use these same settings.
            'current_destination' => [
                'configured' => $chatId !== '' && $topicId !== null && $topicId > 0,
                'chat_id' => $chatId === '' ? null : $chatId,
                'topic_id' => $topicId,
            ],
            'observation_note' => 'These are separate database reads. If the request is changing, rerun before interpreting a missing step.',
        ] + $this->guidance($classification));

        return self::SUCCESS;
    }

    /** @return array{explanation: string, next_action: string} */
    private function guidance(string $classification): array
    {
        [$explanation, $nextAction] = match ($classification) {
            'unverified_no_task' => [
                'The current request is not done, and no VERIFIED provider execution for its current revision or Data Entry task is recorded. This does not reconstruct any earlier completion or reopening.',
                'Review the request completion/reopening history, Extension execution and correlated live provider sync. Do not repeat an unresolved provider write or mark it verified from request completion.',
            ],
            'completed_follow_up_missing' => [
                'The request is done but has no Plan Change Data Entry task. Manual completion now creates its own follow-up; this missing task is distinct from missing provider verification.',
                'Inspect the deployed version/migrations, account linkage and completion history for this reference. Older completed requests are not automatically backfilled or resent. Do not repeat the provider change.',
            ],
            'verified_task_missing' => [
                'A VERIFIED provider execution exists for the current request revision, but no Plan Change Data Entry task is recorded.',
                'Inspect intake.plan_change.data_entry_unqueued logs, account linkage, and the deployed version/migrations for this reference. Do not repeat the provider change.',
            ],
            'task_without_verified_execution' => [
                'A Data Entry task exists, but it has neither valid manual completion evidence nor a linked VERIFIED execution for this request. A task or notice does not supply provider proof.',
                'Inspect the manual completion evidence, task/execution linkage and history before any repair. Do not use request completion or a Telegram notice as provider verification.',
            ],
            'task_completion_revision_mismatch' => [
                'The manual Data Entry task has a missing or different command revision. Its historical notice does not establish a follow-up for the current request revision.',
                'Inspect the immutable completion snapshot and request conversion history before any repair. Do not recreate work or repeat a provider change based on an older notice.',
            ],
            'task_execution_revision_mismatch' => [
                'The Data Entry task belongs to an execution from another request revision. Its task and notice records do not prove the current revision was verified or announced.',
                'Inspect the request conversion history and task/execution revisions before any repair. Do not recreate work or repeat a provider change based on an older notice.',
            ],
            'task_notice_unconfirmed' => [
                'The Data Entry task exists, but Telegram delivery is unconfirmed: no complete acknowledgement is stored. The notice may already have been sent.',
                'Check the task status, actual Telegram group/topic, current destination settings, and intake.data_entry.destination_unconfigured / intake.data_entry.delivery_failed logs. Do not blindly resend or repeat the provider change.',
            ],
            default => [
                'A Telegram acknowledgement is stored for the task. This does not prove current Telegram visibility or that Data Entry has completed it.',
                'Check the stored notice_chat_id and notice_message_id in Telegram and the task status on the web. The current configured topic is not a historical send record.',
            ],
        };

        return ['explanation' => $explanation, 'next_action' => $nextAction];
    }

    /** @param array<string, mixed> $report */
    private function renderReport(array $report): void
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return;
        }

        $this->line('Read-only diagnosis: no changes, retries or external requests.');
        $this->line('Classification: '.$report['classification']);
        if ($report['request'] !== null) {
            $this->fields('Request', $report['request']);
        }
        if (isset($report['verification'])) {
            $this->line('Provider verification: '.$report['verification']['status']);
            foreach ($report['verification']['executions'] as $execution) {
                $this->fields('Execution', $execution);
            }
            if ($report['task'] === null) {
                $this->line('Data Entry task: none');
            } else {
                $this->fields('Data Entry task', $report['task']);
            }
            $this->fields('Current destination (not a historical send record)', $report['current_destination']);
            $this->line($report['observation_note']);
        }
        $this->line($report['explanation']);
        $this->line('Next action: '.$report['next_action']);
    }

    /** @param array<string, mixed> $fields */
    private function fields(string $heading, array $fields): void
    {
        $this->line($heading.':');
        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            }
            $this->line('  '.$key.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : ($value ?? 'none')));
        }
    }
}
