<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeSlaPolicy;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read-only operational view for intake SLA monitoring. Mounted under the
 * platform admin auth stack; it does not mutate trust or request state.
 */
final class IntakeOperationsController extends Controller
{
    public function __construct(
        private readonly OperatorHierarchyScopeResolver $operatorScope,
        private readonly IntakeSlaPolicy $slaPolicy,
    ) {}

    public function show(): JsonResponse
    {
        $sla = $this->slaHours();
        $pending = IntakeSubmission::with(['ownerOperator.user', 'party.group'])
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->orderBy('created_at')
            ->get();

        $resolved = IntakeSubmission::with(['ownerOperator.user', 'party.group'])
            ->whereIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
            ->whereNotNull('status_updated_at')
            ->get();

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'sla_hours' => $sla,
            'summary' => [
                'pending' => $pending->count(),
                'overdue' => $pending->filter(fn (IntakeSubmission $s) => $this->isOverdue($s, $sla))->count(),
                'resolved' => $resolved->count(),
                'avg_resolution_hours' => $this->avgResolutionHours($resolved),
            ],
            'overdue' => $pending
                ->filter(fn (IntakeSubmission $s) => $this->isOverdue($s, $sla))
                ->map(fn (IntakeSubmission $s) => $this->submissionRow($s, $sla))
                ->values(),
            // Operator workload counts Operator work only: a New Activation
            // is the supplier's and Billing's, whatever owner it was filed with.
            'pending_by_operator' => $this->pendingByOperator($this->operatorWork($pending), $sla),
            'pending_by_party' => $this->pendingByParty($pending, $sla),
            'operator_stats' => $this->operatorStats($this->operatorWork($pending), $this->operatorWork($resolved), $sla),
        ]);
    }

    /** @return array<string,int> */
    private function slaHours(): array
    {
        return $this->slaPolicy->configured();
    }

    /** @param array<string,int> $sla */
    private function isOverdue(IntakeSubmission $submission, array $sla): bool
    {
        $created = $submission->created_at;
        if ($created === null) {
            return false;
        }

        return $created->copy()->addHours($this->slaFor($submission, $sla))->isPast();
    }

    /** @param array<string,int> $sla */
    private function slaFor(IntakeSubmission $submission, array $sla): int
    {
        return $sla[$submission->command] ?? IntakeSlaPolicy::DEFAULT_HOURS;
    }

    /** @param array<string,int> $sla @return array<string,mixed> */
    private function submissionRow(IntakeSubmission $submission, array $sla): array
    {
        return [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'command' => $submission->command,
            'priority' => $submission->priority,
            'priority_label' => $this->priorityLabel($submission->priority),
            'identifier_value' => $submission->identifier_value,
            'sender_label' => $submission->sender_label,
            'party_name' => $submission->party?->name,
            'group_name' => $submission->party?->group?->name,
            'owner_name' => $submission->ownerOperator?->user?->name,
            'created_at' => $submission->created_at?->toIso8601String(),
            'age_hours' => $this->ageHours($submission->created_at),
            'sla_hours' => $this->slaFor($submission, $sla),
        ];
    }

    private function ageHours(?Carbon $createdAt): ?float
    {
        return $createdAt === null ? null : round($createdAt->floatDiffInHours(now()), 1);
    }

    private function priorityLabel(?string $priority): string
    {
        return match ($priority) {
            'critical' => 'عاجل جداً',
            'urgent' => 'عاجل',
            'high' => 'مرتفع',
            'normal' => 'عادي',
            'low' => 'منخفض',
            default => '—',
        };
    }

    /** @param Collection<int,IntakeSubmission> $rows */
    private function avgResolutionHours(Collection $rows): ?float
    {
        $valid = $rows->filter(fn (IntakeSubmission $s) => $s->created_at !== null && $s->status_updated_at !== null);
        if ($valid->isEmpty()) {
            return null;
        }

        return round($valid->avg(fn (IntakeSubmission $s) => $s->created_at->floatDiffInHours($s->status_updated_at)), 1);
    }

    /** @param Collection<int,IntakeSubmission> $pending @param array<string,int> $sla */
    private function pendingByOperator(Collection $pending, array $sla): array
    {
        return $this->activeOperators()
            ->map(function (IntakeOperator $operator) use ($pending, $sla): array {
                $operatorPending = $this->responsibleRows($operator, $pending);

                return [
                    'operator_id' => $operator->id,
                    'operator_name' => $operator->user?->name,
                    'pending' => $operatorPending->count(),
                    'overdue' => $operatorPending->filter(fn (IntakeSubmission $s) => $this->isOverdue($s, $sla))->count(),
                ];
            })
            ->filter(fn (array $row): bool => $row['pending'] > 0)
            ->sortByDesc('pending')
            ->values()
            ->all();
    }

    /** @param Collection<int,IntakeSubmission> $pending @param array<string,int> $sla */
    private function pendingByParty(Collection $pending, array $sla): array
    {
        $classifications = Classification::with(['group', 'operators' => fn ($query) => $query
            ->where('intake_operators.is_active', true)
            ->whereHas('user', fn ($userQuery) => $userQuery->whereNull('disabled_at'))])
            ->whereIn('id', $pending->pluck('classification_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        return $pending
            ->groupBy(fn (IntakeSubmission $s) => (string) ($s->classification_id ?? 'unassigned'))
            ->map(function (Collection $rows, string $key) use ($sla, $classifications): array {
                $classification = $key === 'unassigned' ? null : $classifications->get((int) $key);

                return [
                    'classification_id' => $classification?->id,
                    'classification_name' => $classification?->name,
                    'group_name' => $classification?->group?->name,
                    'pending' => $rows->count(),
                    'overdue' => $rows->filter(fn (IntakeSubmission $s) => $this->isOverdue($s, $sla))->count(),
                    'assigned_operators_count' => $classification?->operators->count() ?? 0,
                ];
            })
            ->sortByDesc('pending')
            ->values()
            ->all();
    }

    /** @param Collection<int,IntakeSubmission> $pending @param Collection<int,IntakeSubmission> $resolved @param array<string,int> $sla */
    private function operatorStats(Collection $pending, Collection $resolved, array $sla): array
    {
        return $this->activeOperators()->map(function (IntakeOperator $operator) use ($pending, $resolved, $sla): array {
            $operatorPending = $this->responsibleRows($operator, $pending);
            $operatorResolved = $this->responsibleRows($operator, $resolved);

            return [
                'operator_id' => $operator->id,
                'operator_name' => $operator->user?->name,
                'pending' => $operatorPending->count(),
                'overdue' => $operatorPending->filter(fn (IntakeSubmission $s) => $this->isOverdue($s, $sla))->count(),
                'resolved' => $operatorResolved->count(),
                'avg_resolution_hours' => $this->avgResolutionHours($operatorResolved),
            ];
        })->all();
    }

    /** @return EloquentCollection<int,IntakeOperator> */
    private function activeOperators(): EloquentCollection
    {
        return IntakeOperator::with(['user', 'assignedClassifications'])
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->whereNull('disabled_at'))
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  Collection<int,IntakeSubmission>  $rows
     * @return Collection<int,IntakeSubmission>
     */
    private function operatorWork(Collection $rows): Collection
    {
        return $rows->filter(fn (IntakeSubmission $submission): bool => IntakeSubmission::isOperatorWork((string) $submission->command))->values();
    }

    /**
     * @param  Collection<int,IntakeSubmission>  $rows
     * @return Collection<int,IntakeSubmission>
     */
    private function responsibleRows(IntakeOperator $operator, Collection $rows): Collection
    {
        /*
         * `heldClassificationIdsFor()`, not the active-only list.
         *
         * This is a workload report, not an authority: a request sitting in a
         * branch that was retired last week is still somebody's to close, and
         * dropping it here would make it disappear from every dashboard while
         * remaining in the queue. Revocation still removes it — the resolver's
         * two methods differ on the classification's state, never on whether
         * the operator holds it.
         */
        $classificationIds = $this->operatorScope->heldClassificationIdsFor($operator->user);

        return $rows
            ->filter(fn (IntakeSubmission $submission): bool => $submission->owner_operator_id === $operator->id
                || ($submission->classification_id !== null && in_array($submission->classification_id, $classificationIds, true)))
            ->unique('id')
            ->values();
    }
}
