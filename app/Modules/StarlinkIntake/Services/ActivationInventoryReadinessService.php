<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use Illuminate\Support\Facades\DB;

/**
 * Inventory readiness under Activation V2.
 *
 * The pool is GLOBAL — a request of either device type may draw any
 * `جاهز للتفعيل` account — so the classification grouping below is
 * information about where stock physically sits, never a partition a
 * request is confined to. The counts are the V2 truths:
 *
 *   ready      — pool-eligible: `جاهز للتفعيل`, no serial, no history, free
 *   in_flight  — held by an active activation job
 *   activated  — `activated_at` present (the permanent record)
 *
 * and the anomalies are the V2 invariants the estate can violate, each one a
 * row somebody should look at. The V1 queue anomalies (allocation orders,
 * machine-column disagreement, reserved-without-job) retired with the queue.
 */
final readonly class ActivationInventoryReadinessService
{
    /** @return array{buckets:list<array<string,mixed>>,anomalies:array<string,int>} */
    public function report(): array
    {
        $ready = StarlinkAccount::query()
            ->select(['classification_id', 'device_type', DB::raw('COUNT(*) as aggregate')])
            ->where('service_status', ServiceStatus::ReadyForActivation->value)
            ->where(fn ($q) => $q->whereNull('serial_number')->orWhere('serial_number', ''))
            ->whereNull('activated_at')
            ->whereDoesntHave('activeActivationJob')
            ->whereNotNull('device_type')
            ->groupBy('classification_id', 'device_type')->get();

        $inFlight = IntakeActivationJob::query()
            ->where('active_slot', 1)
            ->whereNotNull('starlink_account_id')
            ->select(['classification_id', 'device_type', DB::raw('COUNT(*) as aggregate')])
            ->groupBy('classification_id', 'device_type')->get();

        $activated = StarlinkAccount::query()
            ->select(['classification_id', 'device_type', DB::raw('COUNT(*) as aggregate')])
            ->whereNotNull('activated_at')
            ->whereNotNull('device_type')
            ->groupBy('classification_id', 'device_type')->get();

        $key = fn ($row): string => ($row->classification_id ?? 0).':'.($row->device_type?->value ?? (string) $row->device_type);
        // toBase(): an Eloquent collection's merge() keys by model, and these
        // are plain bucket strings by now.
        $keys = $ready->map($key)->toBase()
            ->concat($inFlight->map($key)->toBase())
            ->concat($activated->map($key)->toBase())
            ->unique()->values();
        $names = Classification::query()
            ->whereIn('id', $keys->map(fn (string $k) => (int) explode(':', $k)[0])->filter())
            ->pluck('name', 'id');

        $countIn = function ($rows, string $wanted) use ($key): int {
            return (int) ($rows->first(fn ($row) => $key($row) === $wanted)?->aggregate ?? 0);
        };

        $buckets = $keys->map(function (string $bucket) use ($ready, $inFlight, $activated, $names, $countIn): array {
            [$classificationId, $device] = explode(':', $bucket, 2);

            return [
                'classification_id' => (int) $classificationId ?: null,
                'classification' => $names[(int) $classificationId] ?? null,
                'device_type' => $device,
                'ready' => $countIn($ready, $bucket),
                'in_flight' => $countIn($inFlight, $bucket),
                'activated' => $countIn($activated, $bucket),
            ];
        })->sortBy(fn (array $row): string => ($row['classification'] ?? '').':'.$row['device_type'])->values()->all();

        return ['buckets' => $buckets, 'anomalies' => $this->anomalies()];
    }

    /** @return array<string,int> */
    private function anomalies(): array
    {
        $malformed = 0;
        foreach (StarlinkAccount::query()->whereNotNull('device_type')->cursor() as $account) {
            try {
                AccountNumber::from($account->account_number, $account->device_type);
            } catch (\InvalidArgumentException) {
                $malformed++;
            }
        }

        $duplicateSerials = (int) DB::query()->fromSub(
            StarlinkAccount::query()
                ->selectRaw('UPPER(TRIM(serial_number)) as normalized_serial')
                ->whereNotNull('serial_number')->where('serial_number', '<>', '')
                ->groupBy('normalized_serial')->havingRaw('COUNT(*) > 1'),
            'duplicate_serials',
        )->count();

        return [
            // Pool rows that lie: they read as stock and can never be issued.
            'ready_with_serial' => StarlinkAccount::query()
                ->where('service_status', ServiceStatus::ReadyForActivation->value)
                ->whereNotNull('serial_number')->where('serial_number', '<>', '')->count(),
            'ready_with_activation_history' => StarlinkAccount::query()
                ->where('service_status', ServiceStatus::ReadyForActivation->value)
                ->whereNotNull('activated_at')->count(),

            // A known device should carry its identity.
            'not_yet_activated_without_serial' => StarlinkAccount::query()
                ->where('service_status', ServiceStatus::NotYetActivated->value)
                ->where(fn ($q) => $q->whereNull('serial_number')->orWhere('serial_number', ''))->count(),

            // One physical device, two accounts — the duplicate the resolver
            // hard-refuses at request time.
            'duplicate_serial' => $duplicateSerials,

            // In-flight bookkeeping. Legacy waiting jobs are the pre-V2 drain
            // queue; an active decided-state job without an account is broken.
            'legacy_waiting_jobs' => IntakeActivationJob::query()
                ->where('status', ActivationStatus::WaitingForAccount->value)
                ->where('active_slot', 1)->count(),
            'active_job_without_account' => IntakeActivationJob::query()
                ->where('active_slot', 1)
                ->where('status', '<>', ActivationStatus::WaitingForAccount->value)
                ->whereNull('starlink_account_id')->count(),

            'malformed_account_numbers' => $malformed,

            // An account cannot be both "awaiting a classification decision"
            // and already filed under one.
            'pending_classification_with_classification' => StarlinkAccount::query()
                ->whereNotNull('pending_classification_hash')
                ->whereNotNull('classification_id')->count(),
        ];
    }
}
