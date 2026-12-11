<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice;
use App\Modules\StarlinkIntake\Models\IntakeActivationReconciliation;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final readonly class ActivationOperationsQueryService
{
    public function __construct(private PlatformPermissionService $permissions) {}

    /** @param array<string,mixed> $filters */
    public function paginate(array $filters): LengthAwarePaginator
    {
        return IntakeActivationJob::query()
            ->with([
                'submission:id,reference,status', 'classification:id,name',
                'account:id,account_number,allocation_status', 'deliveries',
                ...IntakeActivationJob::hierarchyEagerLoad(),
            ])
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(function (Builder $nested) use ($escaped): void {
                    $nested->whereHas('submission', fn (Builder $q) => $q->where('reference', 'like', '%'.$escaped.'%'))
                        ->orWhereHas('account', fn (Builder $q) => $q->where('account_number', 'like', '%'.$escaped.'%'));
                });
            })
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($filters['classification_id'] ?? null, fn (Builder $q, int $v) => $q->where('classification_id', $v))
            ->when($filters['device_type'] ?? null, fn (Builder $q, string $v) => $q->where('device_type', $v))
            ->when($filters['package'] ?? null, fn (Builder $q, string $v) => $q->where('package', $v))
            ->when($filters['delivery_status'] ?? null, fn (Builder $q, string $v) => $q->whereHas('deliveries', fn (Builder $d) => $d->where('status', $v)))
            ->when($filters['allocation_status'] ?? null, fn (Builder $q, string $v) => $q->whereHas('account', fn (Builder $a) => $a->where('allocation_status', $v)))
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '<=', $v))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    /** @return array<string,mixed>|null */
    public function detail(int $id, User $actor): ?array
    {
        $job = IntakeActivationJob::with([
            'submission', 'classification', 'account', 'processedBy:id,name,email', 'heldBy:id,name',
            'deliveries', 'actions.claimedBy:id,name,email', 'failurePrompts.billingUser:id,name,email',
            ...IntakeActivationJob::hierarchyEagerLoad(),
        ])->find($id);
        if ($job === null) {
            return null;
        }
        $showReason = $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::ACTIVATIONS_FAILURE_REASON_VIEW);
        $canRecover = $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::ACTIVATIONS_RECOVER);
        $actions = $job->actions->map(fn ($action): array => [
            'action' => $action->action->value,
            'state' => $action->consumed_at !== null ? 'consumed'
                : ($action->invalidated_at !== null ? 'invalidated'
                    : ($action->expires_at->isPast() ? 'expired' : ($action->claimed_at !== null ? 'claimed' : 'valid'))),
            'claimed_by' => $action->claimedBy?->name,
            'claimed_at' => $action->claimed_at?->toIso8601String(),
            'consumed_at' => $action->consumed_at?->toIso8601String(),
        ])->values()->all();
        $timeline = AuditEvent::query()->with('actor:id,name')
            ->where('module', 'starlink-intake')
            ->where('metadata->activation_job_id', $job->id)
            ->orderByDesc('occurred_at')->limit(100)->get()
            ->map(fn (AuditEvent $event): array => [
                'action' => $event->action, 'result' => $event->result,
                'actor' => $event->actor?->name, 'occurred_at' => $event->occurred_at->toIso8601String(),
            ])->all();

        return [
            'job' => $this->row($job),
            'snapshot' => [
                'classification' => $job->classification_name_snapshot, 'device_type' => $job->device_type->value,
                'package' => $job->package->value, 'identifier_type' => $job->identifier_type,
                'identifier_value' => $job->identifier_value, 'customer_name' => $job->customer_name,
                'entity' => $job->entity, 'distribution_place' => $job->distribution_place,
            ],
            'failure_reason' => $showReason ? $job->failure_reason : null,
            'failure_reason_visible' => $showReason,
            'deliveries' => $job->deliveries->map(fn ($d) => [
                'id' => $d->id, 'destination' => $d->destination, 'status' => $d->status->value,
                'chat_id' => $d->telegram_chat_id, 'topic_id' => $d->telegram_topic_id,
                'message_id' => $d->telegram_message_id, 'attempt_count' => $d->attempt_count,
                'last_attempt_at' => $d->last_attempt_at?->toIso8601String(), 'error_code' => $d->error_code,
            ])->values(),
            'completion_deliveries' => $job->completionDeliveries()->get()->map(function ($d) use ($job): array {
                $source = $job->deliveries->firstWhere('destination', 'activation');

                return [
                    'id' => $d->id, 'event' => $d->event, 'status' => $d->status->value,
                    'attempt_count' => $d->attempt_count, 'last_attempt_at' => $d->last_attempt_at?->toIso8601String(),
                    'error_code' => $d->error_code,
                    'chat_id' => $d->event === 'button_cleanup' ? $source?->telegram_chat_id : (string) $job->submission?->sender_telegram_id,
                    'topic_id' => $d->event === 'button_cleanup' ? $source?->telegram_topic_id : null,
                ];
            }),
            'prompts' => $job->failurePrompts->map(fn ($p) => [
                'id' => $p->id, 'status' => $p->status->value, 'expires_at' => $p->expires_at->toIso8601String(),
                'billing_user' => $p->billingUser?->name,
            ]),
            'actions' => $actions,
            'reconciliations' => $canRecover ? IntakeActivationReconciliation::query()
                ->with('actor:id,name')
                ->whereIn('activation_delivery_id', $job->deliveries->pluck('id'))
                ->orWhereIn('completion_delivery_id', $job->completionDeliveries()->pluck('id'))
                ->orderByDesc('reconciled_at')->get()->map(fn ($row) => [
                    'decision' => $row->decision, 'previous_status' => $row->previous_status,
                    'evidence_note' => $row->evidence_note, 'actor' => $row->actor?->name,
                    'reconciled_at' => $row->reconciled_at->toIso8601String(),
                ]) : [],
            'operational_alerts' => IntakeOperationalAlertDelivery::query()
                ->where('submission_id', $job->submission_id)->orderByDesc('id')->limit(50)->get()
                ->map(fn ($alert) => [
                    'type' => $alert->alert_type, 'status' => $alert->status,
                    'attempted_at' => $alert->attempted_at?->toIso8601String(), 'error_code' => $alert->error_code,
                ]),
            'attempts' => $this->attempts($job),
            // «الايميل مستخدم» on this attempt's own serial: nothing moved and
            // the request waits for people. Said in full so the page can answer
            // request / account / serial / reason / why it is not moving.
            'hold' => $job->hold_code === null ? null : [
                'code' => $job->hold_code,
                'reason_code' => 'email_used',
                'account_number' => $job->account?->account_number,
                'serial' => $job->identifier_value,
                'held_at' => $job->held_at?->toIso8601String(),
                'held_by' => $job->heldBy?->name,
                'active' => $job->status->isActive(),
            ],
            // Which of the Classification's Operators were told about this
            // attempt — «الايميل مستخدم» rolled it over, or held it — and
            // whether it reached them, with its retries.
            'operator_notices' => IntakeActivationOperatorNotice::query()
                ->with('operator.user:id,name')
                ->where('activation_job_id', $job->id)->orderBy('id')->get()
                ->map(fn (IntakeActivationOperatorNotice $notice): array => [
                    'operator' => $notice->operator?->user?->name,
                    'kind' => $notice->kind,
                    'status' => $notice->status,
                    'attempt_count' => $notice->attempt_count,
                    'last_attempt_at' => $notice->last_attempt_at?->toIso8601String(),
                    'error_code' => $notice->error_code,
                ])->values(),
            'timeline' => $timeline,
            'capabilities' => [
                'recover' => $canRecover,
                'view_failure_reason' => $showReason,
            ],
        ];
    }

    /**
     * Every attempt of the same request, in order — how a «الايميل مستخدم»
     * rollover reads: attempt 1 on one account, failed `email_used` by a named
     * processor, attempt 2 on the next account or waiting for one. Codes, never
     * the free-text reason (that stays behind its own permission).
     *
     * @return list<array<string,mixed>>
     */
    private function attempts(IntakeActivationJob $job): array
    {
        return IntakeActivationJob::query()
            ->with(['account:id,account_number,service_status', 'processedBy:id,name'])
            ->where('submission_id', $job->submission_id)
            ->orderBy('attempt_number')
            ->get()
            ->map(fn (IntakeActivationJob $attempt): array => [
                'id' => $attempt->id,
                'attempt_number' => $attempt->attempt_number,
                'status' => $attempt->status->value,
                'account_number' => $attempt->account?->account_number,
                'account_service_status' => $attempt->account?->service_status,
                'failure_reason_code' => $attempt->failure_reason_code,
                'hold_code' => $attempt->hold_code,
                'processed_by' => $attempt->processedBy?->name,
                'processed_at' => $attempt->processed_at?->toIso8601String(),
                'created_at' => $attempt->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /** @return array<string,mixed> */
    public function row(IntakeActivationJob $job): array
    {
        $deliveries = $job->deliveries->keyBy('destination');

        return [
            'id' => $job->id, 'reference' => $job->submission?->reference,
            'classification' => $job->classification_name_snapshot, 'entity' => $job->entity,
            'distribution_place' => $job->distribution_place, 'device_type' => $job->device_type->value,
            // Structured hierarchy when the job has it; `resolved` lets the SPA
            // badge older jobs as historical snapshots instead of pretending
            // their free text was a linked record.
            'hierarchy' => $job->hierarchySnapshot(),
            'package' => $job->package->value, 'account_number' => $job->account?->account_number,
            'attempt_number' => $job->attempt_number, 'failure_reason_code' => $job->failure_reason_code,
            'hold_code' => $job->hold_code,
            'allocation_status' => $job->account?->allocation_status?->value, 'status' => $job->status->value,
            'activation_delivery_status' => $deliveries->get('activation')?->status?->value,
            'billing_delivery_status' => $deliveries->get('billing')?->status?->value,
            'submission_status' => $job->submission?->status,
            'processed_at' => $job->processed_at?->toIso8601String(), 'updated_at' => $job->updated_at?->toIso8601String(),
        ];
    }
}
