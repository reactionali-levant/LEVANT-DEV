<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Telling Data Entry that a completed request needs entering in the workbook.
 *
 * Called after the triggering decision and its task have committed, never
 * inside that transaction. A manual plan-change notice describes the recorded
 * completion, without claiming a provider read or an account write occurred.
 *
 * ## A missing topic is a configuration fault, not a failed completion
 *
 * If the dedicated topic is unset this refuses to send and logs. It explicitly
 * does NOT fall back to the activation topic or to General: an item posted
 * where the wrong people are reading is worse than one not posted, because it
 * trains that audience to skim the thread and it still leaves Data Entry
 * unaware. The work is not lost either way — the task is in the queue and on
 * the web page, which is the durable record; Telegram is the nudge.
 *
 * And it never unwinds the committed decision. A misconfigured chat id is not
 * a reason to pretend the completion or provider verification did not happen.
 */
final readonly class DataEntryNotifier
{
    public function __construct(
        private IntakeTelegramClient $telegram,
        private DataEntryMessage $message,
    ) {}

    /**
     * Superseded follow-ups' notices, edited to say they are not to be
     * entered. After the superseding sync committed; presentation only — the
     * item is already out of the queue, and an edit Telegram refuses (too
     * old, deleted) changes nothing but the chat.
     *
     * @param  list<ActivationDataEntryTask>  $tasks
     */
    public function retireSuperseded(array $tasks): void
    {
        foreach ($tasks as $task) {
            if ($task->notice_chat_id === null || $task->notice_message_id === null) {
                continue;
            }
            try {
                $number = (string) (StarlinkAccount::query()->whereKey($task->starlink_account_id)->value('account_number') ?? '—');
                $this->telegram->editMessageText($task->notice_chat_id, (int) $task->notice_message_id, $this->message->superseded($task, $number));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * The one notice for a «تغيير الباقة» item (2026-10-22), sent after the
     * transaction that verified or manually completed the change committed.
     * Same destination rule as a completion's — the Data Entry topic, or
     * nothing and a log line —
     * and never for an item that is no longer pending or already announced,
     * so a repeated report or sync sends nothing.
     */
    public function notifyPlanChange(int $taskId): void
    {
        $task = ActivationDataEntryTask::query()->with('planChangeExecution')->find($taskId);
        if ($task === null || ! $task->isPending() || $task->notice_message_id !== null || $task->planChangeDetails() === null) {
            Log::info('intake.data_entry.notice_skipped', [
                'task_id' => $taskId,
                'status' => $task?->status,
                'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
            ]);

            return;
        }

        $settings = IntakeBotSetting::query()->find(IntakeBotSetting::SINGLETON_ID);
        $chatId = trim((string) ($settings?->activation_group_chat_id ?? ''));
        $topicId = $settings?->data_entry_group_topic_id;
        if ($chatId === '' || $topicId === null) {
            Log::warning('intake.data_entry.destination_unconfigured', [
                'submission_id' => $task->submission_id,
                'task_id' => $task->id,
                'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
                'has_group' => $chatId !== '',
                'has_topic' => $topicId !== null,
                'consequence' => 'the follow-up task exists and is visible on the web page; no Telegram notice was sent',
            ]);

            return;
        }

        $result = $this->telegram->sendMessageDetailed($chatId, $this->message->forPlanChange($task, $task->planChangeExecution), (int) $topicId);
        if ($result->ok && $result->messageId !== null) {
            $task->forceFill(['notice_chat_id' => $chatId, 'notice_message_id' => $result->messageId])->saveQuietly();

            return;
        }
        if (! $result->ok) {
            Log::warning('intake.data_entry.delivery_failed', [
                'submission_id' => $task->submission_id,
                'task_id' => $task->id,
                'operation' => ActivationDataEntryTask::OPERATION_PLAN_CHANGE,
            ]);
        }
    }

    public function notify(CompletedRequest $completed): void
    {
        if ($completed->task === null || $completed->effect === null) {
            /*
             * Nothing for the workbook.
             *
             * A manual plan change has its own after-commit notifier. For
             * lifecycle work, all other reasons here are ordinary: the account could
             * not be resolved (already logged), the operator chose `not_done`
             * so no operation happened, or the request type has no account
             * effect at all. A completion card existing is not a reason to send
             * Data Entry work for an account nobody touched.
             */
            return;
        }

        $settings = IntakeBotSetting::query()->find(IntakeBotSetting::SINGLETON_ID);
        $chatId = trim((string) ($settings?->activation_group_chat_id ?? ''));
        $topicId = $settings?->data_entry_group_topic_id;

        if ($chatId === '' || $topicId === null) {
            Log::warning('intake.data_entry.destination_unconfigured', [
                'submission_id' => $completed->submission->id,
                'task_id' => $completed->task->id,
                'operation' => $completed->effect->operation,
                'has_group' => $chatId !== '',
                'has_topic' => $topicId !== null,
                // Said plainly, because this is the line somebody will read
                // when they ask why Data Entry never heard about a completion.
                'consequence' => 'the follow-up task exists and is visible on the web page; no Telegram notice was sent',
            ]);

            return;
        }

        /*
         * Never a stale «استكمال بيانات». The item was created in the
         * completion's own transaction, but a sync can supersede — or a
         * person close — it before this runs; a notice for work that is no
         * longer owed would be read as work.
         */
        $task = ActivationDataEntryTask::query()->find($completed->task->id);
        if ($task === null || ! $task->isPending()) {
            Log::info('intake.data_entry.notice_skipped', [
                'task_id' => $completed->task->id,
                'status' => $task?->status,
            ]);

            return;
        }

        $result = $this->telegram->sendMessageDetailed($chatId, $this->message->forCompletion($completed), (int) $topicId);
        $sent = $result->ok;
        if ($sent && $result->messageId !== null) {
            // Where it landed, so a later supersession can say so on it.
            $task->forceFill(['notice_chat_id' => $chatId, 'notice_message_id' => $result->messageId])->saveQuietly();
        }

        if (! $sent) {
            // Delivery failed after a committed change. Logged for retry, and
            // deliberately not thrown: the estate is correct, and the queue
            // still holds the work.
            Log::warning('intake.data_entry.delivery_failed', [
                'submission_id' => $completed->submission->id,
                'task_id' => $completed->task->id,
            ]);
        }
    }
}
