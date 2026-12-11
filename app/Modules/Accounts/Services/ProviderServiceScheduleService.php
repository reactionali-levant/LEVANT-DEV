<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\OperationEvents\ProviderStopReading;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class ProviderServiceScheduleService
{
    public function __construct(
        private AuditLogger $audit,
        private ServiceStatusTransitionService $statuses,
    ) {}

    /** Called only by a clean, successful LIVE sync, under its account lock.
     * Missing fields are not cancellation. Explicit null is a watermark too,
     * so a delayed earlier schedule cannot revive a cancelled one.
     *
     * @return array<string,mixed>|null
     */
    public function observe(StarlinkAccount $account, ProviderSnapshot $snapshot, User $actor, ?string $stopCause = null): ?array
    {
        $row = ProviderServiceSchedule::where('starlink_account_id', $account->getKey())->lockForUpdate()->first();
        $now = CarbonImmutable::now('UTC');
        $read = $snapshot->observedAt?->utc();
        $subscription = $snapshot->subscription ?? [];
        if ($snapshot->readFailed('service_line') || ! $read
            || $read->lt($now->subSeconds(ProviderStopReading::FRESH_BEHIND_SECONDS))
            || $read->gt($now->addSeconds(ProviderStopReading::FRESH_AHEAD_SECONDS))
            || ! $snapshot->serviceLineId || ! $snapshot->providerAccountReference
            || $snapshot->serviceLineAccountReference !== $snapshot->providerAccountReference
            || ($row && $read->lte($row->observed_at))) {
            return null;
        }
        $hasEnd = array_key_exists('end_date', $subscription);
        $stopped = in_array($stopCause, ['paused', 'inactive'], true);
        $sameIdentity = $row && $row->identity_hash === $this->identity($account)
            && $row->service_line_id === $snapshot->serviceLineId
            && $row->provider_account_reference === $snapshot->providerAccountReference;
        $existingPending = $sameIdentity && in_array($row->state, ['scheduled', 'due_unverified', 'fulfilled'], true);
        if (! $hasEnd && ! ($existingPending && $stopped)) {
            return null;
        }
        // Clearing a completed schedule (e.g. after reactivation) is not its
        // cancellation. Keep the historical proof and only advance ordering.
        if ($sameIdentity && $row->state === 'fulfilled' && $hasEnd && $subscription['end_date'] === null) {
            $row->fill(['observed_at' => $read, 'client_operation_id' => $snapshot->clientOperationId])->save();

            return null;
        }
        $end = $hasEnd && $subscription['end_date'] !== null
            ? CarbonImmutable::parse($subscription['end_date'])->utc() : null;
        $row ??= new ProviderServiceSchedule(['starlink_account_id' => $account->getKey()]);
        $previous = $this->summary($row->exists ? $row : null);
        $fulfilled = $stopped && ($end || ($existingPending && $row->effective_at));
        $effective = $end ?? ($sameIdentity ? $row->effective_at : null);
        // Confirmed once: a later read of the same stopped schedule advances
        // the watermark, never the instant its stop was first confirmed (as
        // clearing the date above keeps it). Another date is a new schedule.
        $alreadyConfirmed = $fulfilled && $sameIdentity && $row->state === 'fulfilled'
            && $row->confirmed_at !== null && $effective !== null && $row->effective_at?->equalTo($effective);
        // A new date is a new schedule: whether LEVANT applied the old one by
        // date says nothing about this one.
        $sameSchedule = $sameIdentity && $effective !== null && $row->effective_at?->equalTo($effective);
        $row->fill([
            'status_applied_at' => $sameSchedule ? $row->status_applied_at : null,
            'service_line_id' => $snapshot->serviceLineId,
            'provider_account_reference' => $snapshot->providerAccountReference,
            'identity_hash' => $this->identity($account),
            'kind' => 'provider_service_end',
            'state' => $fulfilled ? 'fulfilled' : ($end ? ($end->lte($now) ? 'due_unverified' : 'scheduled') : 'cancelled'),
            'effective_at' => $effective,
            'observed_at' => $read,
            'confirmed_at' => $fulfilled ? ($alreadyConfirmed ? $row->confirmed_at : $read) : null,
            'can_resume_service' => $subscription['can_resume_service'] ?? null,
            'client_operation_id' => $snapshot->clientOperationId,
        ]);
        $row->save();
        $summary = $this->summary($row);
        // Observation watermarks advance without producing repetitive audit noise.
        if ($summary !== null && ($previous === null || $previous['state'] !== $summary['state'] || $previous['effective_at'] !== $summary['effective_at'] || ! $sameIdentity)) {
            $this->audit->success('accounts', 'provider_service_schedule_observed', $actor,
                ['account_id' => $account->getKey(), 'previous' => $previous, 'schedule' => $summary]);
        }

        return $summary;
    }

    /**
     * The date has come (owner, 2026-11-20): Starlink stops a cancelled line at
     * the end of the paid cycle — the date its page shows ("Your service is
     * scheduled to end on …") — so LEVANT writes «إيقاف مؤقت» then, itself,
     * through the one status writer. Only an ACTIVE line moves; any other
     * status LEVANT holds is left. A Resume before the date cancels the
     * schedule (the read after it shows no end date), so nothing reaches here.
     *
     * The row stays `due_unverified` until a read sees the line stopped, and
     * `status_applied_at` marks the status as LEVANT's own: not a stop anybody
     * read, so a return from it owes the supplier nothing until one is
     * (ReactivationStopEvidence::appliedByDateUnread). No provider call.
     */
    public function markDue(int $limit = 100, bool $dryRun = false, int $timeBudgetSeconds = 30): int
    {
        // Cooperative budget: an in-flight DB lock wait is bounded by the DB,
        // not this timer. Rows are rechecked under lock even if runners overlap.
        $deadline = hrtime(true) + max(0, min(60, $timeBudgetSeconds)) * 1_000_000_000;
        $now = CarbonImmutable::now('UTC');
        $ids = ProviderServiceSchedule::where('state', 'scheduled')->where('effective_at', '<=', $now->format('Y-m-d H:i:s.u'))
            ->orderBy('effective_at')->limit(max(1, min(1000, $limit)))->pluck('starlink_account_id');
        $changed = 0;
        foreach ($ids as $id) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $changed += DB::transaction(function () use ($id, $now, $dryRun): int {
                // Same lock order as sync and account edits.
                $account = StarlinkAccount::whereKey($id)->lockForUpdate()->first();
                $row = ProviderServiceSchedule::where('starlink_account_id', $id)->lockForUpdate()->first();
                if (! $account || ! $row || $row->state !== 'scheduled' || $row->effective_at?->gt($now)) {
                    return 0;
                }
                if (! $dryRun) {
                    $row->state = $row->identity_hash === $this->identity($account) ? 'due_unverified' : 'cancelled';
                    $applied = $row->state === 'due_unverified' && $this->applyPause($account);
                    if ($applied) {
                        $row->status_applied_at = $now;
                    }
                    $row->save();
                    $this->audit->success('accounts', 'provider_service_schedule_due', null, [
                        'account_id' => $id, 'schedule' => $this->summary($row),
                        'reason' => $row->state === 'cancelled' ? 'identity_changed' : 'awaiting_provider_confirmation',
                        'status_applied' => $applied,
                    ]);
                }

                return 1;
            });
        }

        return $changed;
    }

    /**
     * «إيقاف مؤقت» for an active line, through the one status writer; false
     * when the line is not active or the writer refuses (a running activation).
     */
    private function applyPause(StarlinkAccount $locked): bool
    {
        if (ServiceStatus::match($locked->service_status) !== ServiceStatus::Active
            || $this->statuses->blockersFor($locked, ServiceStatus::Suspended->value) !== []) {
            return false;
        }
        $this->statuses->applyLocked(null, $locked, ServiceStatus::Suspended->value);

        return true;
    }

    /** Aggregate backlog only; not proof of provider execution. */
    public function remainingDueCount(): int
    {
        return ProviderServiceSchedule::where('state', 'scheduled')
            ->where('effective_at', '<=', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'))->count();
    }

    /** Stored local state, not fresh provider evidence. */
    public function forAccount(StarlinkAccount $account): ?array
    {
        if (! $account->relationLoaded('providerServiceSchedule')) {
            return null;
        }
        $row = $account->getRelation('providerServiceSchedule');

        return $row && $row->identity_hash === $this->identity($account) ? $this->summary($row) : null;
    }

    private function identity(StarlinkAccount $account): string
    {
        return hash('sha256', json_encode([$account->acc_number, $account->serial_number, $account->kit_number, $account->ut_number], JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed>|null */
    private function summary(?ProviderServiceSchedule $row): ?array
    {
        return $row && $row->effective_at ? ['state' => $row->state, 'kind' => $row->kind,
            'effective_at' => $row->effective_at?->utc()->toIso8601String(),
            'observed_at' => $row->observed_at?->utc()->toIso8601String(),
            'confirmed_at' => $row->confirmed_at?->utc()->toIso8601String()] : null;
    }
}
