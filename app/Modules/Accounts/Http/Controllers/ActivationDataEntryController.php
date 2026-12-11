<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «استكمال بيانات التفعيل» — the queue of accounts waiting for provider details.
 *
 * A narrow surface on purpose: a list, a filter between outstanding and
 * finished, and the four lines somebody copies into the provider's page. It is
 * not an account editor and not a second activation screen. The work itself
 * arrives back as a structured Telegram message.
 *
 * ## What the payload does not contain
 *
 * **No email.** The activation flow derives one — `ahmadsyria500@shamstar.site`
 * — and it is a credential-adjacent identifier for the provider account. It is
 * not needed to do this job, so it is not in the response at all rather than
 * hidden in the client: a field the API sends is a field that is in the browser,
 * in the network tab and in anything that logs responses, however the page
 * chooses to render it.
 *
 * Nothing else about the customer either — no name, no address, no request
 * body. What this job needs is which account and where it goes.
 */
final class ActivationDataEntryController extends Controller
{
    public function __construct(private readonly ActivationDataEntryService $service) {}

    public function index(Request $request): JsonResponse
    {
        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || ! $this->service->mayEnterData($actor)) {
            return response()->json(['code' => 'forbidden'], 403);
        }

        $filters = $request->validate([
            'status' => ['nullable', Rule::in([
                ActivationDataEntryTask::STATUS_PENDING,
                ActivationDataEntryTask::STATUS_COMPLETED,
            ])],
        ]);

        // Outstanding work by default. Somebody opening this page is here to do
        // the next item, not to browse what is finished.
        $status = $filters['status'] ?? ActivationDataEntryTask::STATUS_PENDING;
        // The history: everything that left the queue — done, or superseded
        // by a newer Starlink reading, each row saying which.
        $statuses = $status === ActivationDataEntryTask::STATUS_PENDING
            ? [ActivationDataEntryTask::STATUS_PENDING]
            : [ActivationDataEntryTask::STATUS_COMPLETED, ActivationDataEntryTask::STATUS_SUPERSEDED];

        $tasks = ActivationDataEntryTask::query()
            ->with([
                'account' => fn ($q) => $q->with([
                    'classificationRecord:id,name',
                    'entityRecord:id,name',
                    'distributionPlaceRecord:id,name',
                ]),
                'completedBy:id,name',
                'supersededBy:id,name',
                'supersededBySyncRun:id,client_operation_id',
                'submission:id,reference',
                'activationJob:id,submission_id',
                'activationJob.submission:id,reference',
                'planChangeExecution:id,current_package,target_package,intent_snapshot',
            ])
            ->whereIn('status', $statuses)
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'tasks' => $tasks
                ->filter(fn (ActivationDataEntryTask $task): bool => $task->account !== null)
                ->map(fn (ActivationDataEntryTask $task): array => $this->shape($task))
                ->values()
                ->all(),
            'status' => $status,
        ]);
    }

    /**
     * `POST /activation-data-entry/{id}/complete` — «مكتمل».
     *
     * The whole write surface of this page: it moves one work item from
     * «قيد الانتظار» to «مكتملة» and touches nothing else. The permission is
     * re-checked in the service against a re-read row, so this check is the
     * early refusal rather than the decision.
     *
     * Answers with the row in its new state, so the client has the truth without
     * constructing it: a page that removed the row locally would be showing its
     * own guess, and the guess is what a refresh would contradict.
     */
    public function complete(Request $request, int $id): JsonResponse
    {
        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || ! $this->service->mayEnterData($actor)) {
            return response()->json(['code' => 'forbidden'], 403);
        }

        $result = $this->service->complete($actor, $id);

        if ($result['error'] !== null) {
            return match ($result['error']) {
                // A bare code, like every other error in this module. The Arabic
                // lives in the SPA beside the rest of its copy.
                ActivationDataEntryService::ERR_TASK_NOT_FOUND => response()->json([
                    'code' => 'activation_data_entry_task_not_found',
                ], 404),
                // Superseded by a newer Starlink reading before this click
                // landed: nothing is marked done, and the row now reads so.
                ActivationDataEntryService::ERR_TASK_SUPERSEDED => response()->json([
                    'code' => 'activation_data_entry_task_superseded',
                ], 409),
                default => response()->json(['code' => 'forbidden'], 403),
            };
        }

        /** @var ActivationDataEntryTask $task */
        $task = $result['task'];
        $task->load(['account.classificationRecord:id,name', 'account.entityRecord:id,name',
            'account.distributionPlaceRecord:id,name', 'completedBy:id,name', 'supersededBy:id,name',
            'supersededBySyncRun:id,client_operation_id', 'planChangeExecution:id,current_package,target_package,intent_snapshot']);

        return response()->json([
            'task' => $this->shape($task),
            // `completed` the first time, `already_completed` for a repeat. The
            // client needs no branch for it — both mean the item is done — but
            // an operator reading a network log can tell a double-click from a
            // first click.
            'result' => $result['status'],
        ]);
    }

    /**
     * One queue row.
     *
     * The three hierarchy names are here because the copy text is made of them
     * and because they tell the person which account this is. They are names on
     * an authenticated page on our own servers, which is the same asymmetry the
     * Telegram flow rests on: the chat gets a number, the page gets the words.
     *
     * @return array<string,mixed>
     */
    private function shape(ActivationDataEntryTask $task): array
    {
        $account = $task->account;

        return [
            'id' => (int) $task->getKey(),
            'status' => (string) $task->status,
            /*
             * Which lifecycle event produced this item, as its own field.
             *
             * The page groups and badges by it, and it cannot be derived: stop
             * and temporary stop leave the account at the same service status,
             * so the account says nothing about which of the two this was.
             * Reading it out of display text would be guessing at something the
             * row already knows.
             */
            'operation' => (string) $task->operation,
            // The request behind the work, so the operator can look it up.
            // Null on activation tasks written before the queue was
            // generalised, which reach their submission through the job.
            'reference' => (string) ($task->submission?->reference
                ?? $task->activationJob?->submission?->reference
                ?? ''),
            'account' => [
                'id' => (int) $account->getKey(),
                // The canonical operational number, exactly as stored: `M1514`
                // for a mini, `1300` for a standard. It is what the copy text
                // ends with and what the provider's alias resolves to, so a
                // reformatted version here would be a second convention.
                'number' => (string) $account->account_number,
                'device_type' => $account->device_type?->value,
                'classification' => (string) ($account->classificationRecord?->name ?? ''),
                'entity' => (string) ($account->entityRecord?->name ?? ''),
                'distribution_place' => (string) ($account->distributionPlaceRecord?->name ?? ''),
                // Useful for ordering the day's work and for spotting an item
                // that has been sitting too long.
                'activated_at' => $account->activated_at?->toIso8601String(),
                'service_status' => $account->service_status,
            ],
            'completed_at' => $task->completed_at?->toIso8601String(),
            'completed_by' => $task->completedBy?->name,
            /*
             * Why it left the queue without being entered, when it did: the
             * reason, when, whose sync and which run. The run is named by the
             * sync's own operation id — no provider payload, token or raw
             * reading leaves the server.
             */
            /*
             * «تغيير الباقة»: canonical pair plus its explicit source, from
             * the verified execution or the immutable manual-completion
             * snapshot. Never the account's mutable package; the actor and
             * the rest of the private snapshot are not part of this response.
             */
            'plan_change' => $task->planChangeDetails(),
            'superseded' => $task->isSuperseded() ? [
                'at' => $task->superseded_at?->toIso8601String(),
                'reason' => (string) $task->superseded_reason,
                'by' => $task->supersededBy?->name,
                'sync_operation_id' => $task->supersededBySyncRun?->client_operation_id,
            ] : null,
        ];
    }
}
