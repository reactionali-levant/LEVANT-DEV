<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ExternalChangeObserver;
use App\Modules\Accounts\Services\OperationEvents\ProviderStopReading;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read-only: which accounts may rest on a stop that was really a Starlink
 * suspension, from before LEVANT could tell the two apart.
 *
 * Until the suspension fail-safe (2026-11-15), a line Starlink suspended on
 * its own — an unpaid bill, an identity check — was written «إيقاف مؤقت» and
 * kept as a stop, and its return could owe the supplier a reactivation. Stops
 * recorded then say nothing of what was read (`stop_cause` came with 0.22.0),
 * and the fail-safe changes no history (owner, 2026-11-15). So two gaps stay
 * open, and this lists them for a person to review:
 *
 *     return_at_risk            LEVANT holds «إيقاف مؤقت» on a stop nothing
 *                               proves somebody made, and no suspension has
 *                               been read since: if the first sync to see the
 *                               line again — or an older extension — reads it
 *                               back in service, the return is owed as usual
 *     payment_on_unproven_stop  a reactivation payment already exists, and the
 *                               stop before its return is such a stop
 *
 * A stop is proven made when it was read paused or ended (`stop_cause`), or
 * when LEVANT recorded a pause, since the line last came back, that had taken
 * effect by the time the stop was read — an immediate one, or one scheduled
 * for then or earlier — and was not cancelled before it. Anything else is
 * unproven, and every operation LEVANT saw is listed beside it
 * (`levant_operations`): an update Starlink's page made that LEVANT could not
 * classify may be a plan change as easily as a stop, and a pause scheduled for
 * later, or cancelled, stopped nothing (review of #147). Unproven is a
 * question, not a finding: a stop made on Starlink's site with no extension
 * watching is unproven too, and a LEVANT pause followed by a suspension reads
 * as made. Nothing here says a payment is wrong, and nothing is a billing
 * decision.
 *
 * SELECTs only: it writes no status, no event, no payment, no audit row, and
 * sends nothing. `last_sync_version` and `reads_categories` say whether an
 * extension that reads Starlink's categories (0.22.0 and later) has synced the
 * account at all.
 */
final class ReviewSuspensionStopsCommand extends Command
{
    protected $signature = 'intake:suspension-stop-review
                            {--all : list every account a sync read stopped, not only the ones to review}
                            {--json : machine-readable output}';

    protected $description = 'Read-only: accounts and reactivation payments resting on a stop that may have been a Starlink suspension.';

    public const REVIEW_RETURN_AT_RISK = 'return_at_risk';

    public const REVIEW_PAYMENT_ON_UNPROVEN_STOP = 'payment_on_unproven_stop';

    /** A stop read paused or ended, or one LEVANT recorded an operation for. */
    public const STOP_MADE = 'made';

    /** A stop nothing proves somebody made. */
    public const STOP_UNPROVEN = 'unproven';

    /** A suspension read since the stop: a return after it owes nothing. */
    public const STOP_SUSPENSION_READ = 'suspension_read';

    /** No sync read the line stopped since it last came back: LEVANT's own record. */
    public const STOP_NOT_READ = 'not_read';

    /** The first extension that reads Starlink's suspension categories. */
    private const READS_CATEGORIES_FROM = '0.22.0';

    private const STATE_OPERATIONS = [
        Event::OP_SERVICE_PAUSE,
        Event::OP_SERVICE_PAUSE_CANCELLED,
        Event::OP_SERVICE_REACTIVATE,
        Event::OP_SUBSCRIPTION_UPDATE,
    ];

    /** What LEVANT recorded on the line that bears on a stop. */
    private const LEVANT_OPERATIONS = [Event::OP_SERVICE_PAUSE, Event::OP_SERVICE_PAUSE_CANCELLED, Event::OP_SUBSCRIPTION_UPDATE];

    private const EFFECTIVE = [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN];

    private const STOP_EVENTS = [Event::OP_SERVICE_STOP_OBSERVED, Event::OP_EXTERNAL_SERVICE_STATE];

    public function handle(): int
    {
        $ids = Event::query()->whereIn('operation', [...self::STOP_EVENTS, ...Event::SUSPENSION_READINGS])
            ->whereNotNull('starlink_account_id')->distinct()->pluck('starlink_account_id')
            ->merge(FollowUp::query()->whereNotNull('starlink_account_id')->distinct()->pluck('starlink_account_id'))
            ->map(fn (mixed $id): int => (int) $id)->unique()->sort()->values();

        $rows = [];
        foreach ($ids->chunk(500) as $chunk) {
            $accounts = StarlinkAccount::query()->whereIn('id', $chunk)->get(['id', 'account_number', 'service_status'])->keyBy('id');
            $events = Event::query()
                ->whereIn('starlink_account_id', $chunk)
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $state) => $state->whereIn('operation', self::STATE_OPERATIONS)->whereIn('result', self::EFFECTIVE))
                    ->orWhereIn('operation', [...self::STOP_EVENTS, ...Event::SUSPENSION_READINGS]))
                ->orderBy('occurred_at')->orderBy('id')
                ->get(['id', 'starlink_account_id', 'operation', 'result', 'new_value', 'details', 'extension_version', 'occurred_at'])
                ->groupBy('starlink_account_id');
            $payments = FollowUp::query()->whereIn('starlink_account_id', $chunk)->orderBy('id')
                ->get(['id', 'starlink_account_id', 'starlink_operation_event_id', 'evidence', 'status', 'reactivated_on'])
                ->groupBy('starlink_account_id');
            $syncs = ProviderSyncRun::query()->whereIn('starlink_account_id', $chunk)
                ->where('mode', ProviderSyncMode::LIVE)->where('status', ProviderSyncRun::STATUS_COMPLETED)
                ->orderBy('completed_at')->orderBy('id')
                ->get(['starlink_account_id', 'extension_version'])
                ->groupBy('starlink_account_id');

            foreach ($chunk as $id) {
                $account = $accounts->get($id);
                if ($account === null) {
                    continue;
                }
                $row = $this->row($account, $events->get($id, collect()), $payments->get($id, collect()), $syncs->get($id, collect()));
                if ($this->option('all') || $row['review'] !== []) {
                    $rows[] = $row;
                }
            }
        }

        $report = [
            'read_only' => true,
            'accounts' => count($rows),
            'by_review' => [
                self::REVIEW_RETURN_AT_RISK => count(array_filter($rows, fn (array $r): bool => in_array(self::REVIEW_RETURN_AT_RISK, $r['review'], true))),
                self::REVIEW_PAYMENT_ON_UNPROVEN_STOP => count(array_filter($rows, fn (array $r): bool => in_array(self::REVIEW_PAYMENT_ON_UNPROVEN_STOP, $r['review'], true))),
            ],
            'rows' => $rows,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Read-only. A listed account is a question for a person, not a finding (docs/project/OPERATIONS.md, suspension review).');
        foreach ($report['by_review'] as $review => $count) {
            $this->line("  {$review}: {$count}");
        }
        if ($rows === []) {
            $this->info('Nothing to review.');

            return self::SUCCESS;
        }
        $this->table(
            ['account', 'levant', 'review', 'stop', 'levant_operations', 'read_at', 'read_as', 'read_by', 'last_sync', 'reads_categories', 'payments'],
            array_map(fn (array $r): array => [
                $r['account_number'],
                $r['levant_status'] ?? '—',
                $r['review'] === [] ? '—' : implode(', ', $r['review']),
                $r['stop']['state'],
                $r['stop']['levant_operations'] === [] ? '—' : implode(', ', $r['stop']['levant_operations']),
                $r['stop']['read_at'] ?? '—',
                $r['stop']['read_as'] ?? '—',
                $r['stop']['read_by'] ?? '—',
                $r['last_sync_version'] ?? '—',
                $r['reads_categories'] ? 'yes' : 'no',
                implode(' ', array_map(fn (array $p): string => "#{$p['id']}:{$p['status']}:{$p['stop_state']}", $r['payments'])) ?: '—',
            ], $rows),
        );

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int,Event>  $events  the account's, in operation order
     * @param  Collection<int,FollowUp>  $payments
     * @param  Collection<int,ProviderSyncRun>  $syncs
     * @return array<string,mixed>
     */
    private function row(StarlinkAccount $account, Collection $events, Collection $payments, Collection $syncs): array
    {
        $status = ServiceStatus::canonical($account->service_status);
        $stop = $this->stopBefore($events->values(), $events->count());
        $review = [];
        if ($status === ServiceStatus::Suspended->value && $stop['state'] === self::STOP_UNPROVEN) {
            $review[] = self::REVIEW_RETURN_AT_RISK;
        }

        $paymentRows = [];
        foreach ($payments as $payment) {
            $at = $events->values()->search(fn (Event $e): bool => (int) $e->id === (int) $payment->starlink_operation_event_id);
            $state = $at === false ? self::STOP_NOT_READ : $this->stopBefore($events->values(), $at)['state'];
            $paymentRows[] = [
                'id' => (int) $payment->id,
                'status' => (string) $payment->status,
                'evidence' => (string) $payment->evidence,
                'reactivated_on' => $payment->reactivated_on?->toDateString(),
                'stop_state' => $state,
            ];
            if ($state === self::STOP_UNPROVEN && ! in_array(self::REVIEW_PAYMENT_ON_UNPROVEN_STOP, $review, true)) {
                $review[] = self::REVIEW_PAYMENT_ON_UNPROVEN_STOP;
            }
        }

        $versions = $syncs->pluck('extension_version')->filter(fn (mixed $v): bool => is_string($v) && preg_match('/^\d+\.\d+\.\d+$/', $v) === 1)->values();

        return [
            'account_number' => (string) $account->account_number,
            'levant_status' => $account->service_status,
            'review' => $review,
            'stop' => $stop,
            'last_sync_version' => $syncs->last()?->extension_version,
            'reads_categories' => $versions->contains(fn (string $v): bool => version_compare($v, self::READS_CATEGORIES_FROM, '>=')),
            'payments' => $paymentRows,
        ];
    }

    /**
     * The stop the line was last seen in before position `$before`, since it
     * last came back, and whether anything proves somebody made it.
     *
     * @param  Collection<int,Event>  $events  in operation order
     * @return array{state:string,read_at:?string,read_as:?string,stop_cause:?string,read_by:?string,made_by:?string,levant_operations:list<string>,suspension:?string}
     */
    private function stopBefore(Collection $events, int $before): array
    {
        $since = $events->slice(0, $before);
        $lastReturn = $since->filter(fn (Event $e): bool => $this->isReturn($e))->keys()->last();
        if ($lastReturn !== null) {
            $since = $since->slice($lastReturn + 1);
        }
        $stops = $since->filter(fn (Event $e): bool => ProviderStopReading::isSeenStop($e));
        $stop = $stops->last();
        if ($stop === null) {
            return ['state' => self::STOP_NOT_READ, 'read_at' => null, 'read_as' => null, 'stop_cause' => null, 'read_by' => null, 'made_by' => null, 'levant_operations' => [], 'suspension' => null];
        }

        $madeByCause = $stops->first(fn (Event $e): bool => ProviderStopReading::isStopSomebodyMade($e));
        $stopAt = $stop->occurred_at->getTimestamp() + ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS;
        $operations = $since->filter(fn (Event $e): bool => in_array($e->operation, self::LEVANT_OPERATIONS, true)
            && $e->occurred_at->getTimestamp() <= $stopAt)->values();
        $madeByOperation = $operations->first(fn (Event $e, int $i): bool => $this->pauseLanded($e, $stopAt)
            && ! $operations->slice($i + 1)->contains(fn (Event $later): bool => $later->operation === Event::OP_SERVICE_PAUSE_CANCELLED));
        $suspension = $since->filter(fn (Event $e): bool => in_array($e->operation, Event::SUSPENSION_READINGS, true))->last();
        // As the payment rule reads it: a stop somebody made, read fresh,
        // clearly after the suspension.
        $madeAfterSuspension = $suspension !== null && $stops->contains(fn (Event $e): bool => ProviderStopReading::clearsSuspension($e)
            && $e->occurred_at->getTimestamp() > $suspension->occurred_at->getTimestamp() + ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS);

        $state = match (true) {
            $suspension !== null && ! $madeAfterSuspension => self::STOP_SUSPENSION_READ,
            $madeByCause !== null || $madeByOperation !== null => self::STOP_MADE,
            default => self::STOP_UNPROVEN,
        };

        return [
            'state' => $state,
            'read_at' => $stop->occurred_at->toIso8601String(),
            'read_as' => $stop->operation,
            'stop_cause' => is_array($stop->details) ? ($stop->details['stop_cause'] ?? null) : null,
            'read_by' => $stop->extension_version,
            'made_by' => $madeByCause !== null ? 'stop_cause:'.($madeByCause->details['stop_cause'] ?? '') : $madeByOperation?->operation,
            'levant_operations' => $operations->map(fn (Event $e): string => $this->operationLabel($e, $stopAt))->all(),
            'suspension' => $suspension === null ? null : $suspension->operation.':'.($suspension->details['suspension_evidence'] ?? ''),
        ];
    }

    /**
     * A pause that had stopped the line by the time the stop was read: sent
     * as immediate, or scheduled for then or earlier. A pause whose schedule
     * LEVANT does not know proves nothing either.
     */
    private function pauseLanded(Event $event, int $stopAt): bool
    {
        if ($event->operation !== Event::OP_SERVICE_PAUSE) {
            return false;
        }
        $details = is_array($event->details) ? $event->details : [];
        if (($details['is_immediate'] ?? null) === true) {
            return true;
        }
        $effectiveAt = $this->effectiveAt($details);

        return ($details['is_immediate'] ?? null) === false && $effectiveAt !== null && $effectiveAt->getTimestamp() <= $stopAt;
    }

    private function operationLabel(Event $event, int $stopAt): string
    {
        if ($event->operation !== Event::OP_SERVICE_PAUSE || $this->pauseLanded($event, $stopAt)) {
            return $event->operation;
        }
        $details = is_array($event->details) ? $event->details : [];

        return $event->operation.(($details['is_immediate'] ?? null) === false && $this->effectiveAt($details) !== null ? ':scheduled_later' : ':schedule_unknown');
    }

    /** @param array<string,mixed> $details */
    private function effectiveAt(array $details): ?CarbonImmutable
    {
        $value = $details['effective_at'] ?? null;
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function isReturn(Event $event): bool
    {
        return $event->operation === Event::OP_SERVICE_REACTIVATE
            || ($event->operation === Event::OP_EXTERNAL_SERVICE_STATE
                && ServiceStatus::canonical($event->new_value) === ServiceStatus::Active->value);
    }
}
