<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\OperationEvents;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of «سجل عمليات Starlink».
 *
 * ## Who, and in which role
 *
 * An operation — from an Extension button or observed on Starlink's own page —
 * has a PERFORMER, the paired employee, and no observer. A change a sync found
 * that no recorded operation explains has NO performer, because nobody in
 * LEVANT did it, and an OBSERVER: the person whose sync found it. The two are
 * never mixed, and the combination is enforced here rather than trusted to
 * each caller.
 *
 * ## What is stored
 *
 * Identifiers, codes and two short display values. `details` takes only the
 * keys in DETAIL_KEYS, and only as scalars, so a caller that one day passes a
 * provider response through has it dropped here rather than persisted.
 *
 * ## When
 *
 * `occurred_at` is when the operation HAPPENED. For an operation a client
 * reported it is the client's own time when `ClientOperationTime` trusts it,
 * and otherwise the time LEVANT received the row, marked `received` so nothing
 * treats it as a proven order. An event LEVANT creates itself (a sync's
 * observation) is `server` time. `created_at` is always receipt time.
 *
 * ## Idempotent
 *
 * The event id is unique. A replay inserts nothing and returns the row that
 * is there — `wasRecentlyCreated` says which — and the caller decides whether
 * that row is the same event or somebody reusing an id, from the performer and
 * the `client_digest` it stored with the first one.
 */
final readonly class StarlinkOperationEventRecorder
{
    /** Technical facts the details drawer may show. Nothing else reaches the column. */
    public const DETAIL_KEYS = [
        'replacement_create_accepted',
        'replacement_delete_accepted',
        'replacement_readback_verified',
        'replacement_recovered',
        'http_status',
        'schedule',
        'is_immediate',
        'provider_error_codes',
        'verification',
        'sync_operation_id',
        'sync_outcome',
        // When a SCHEDULED provider effect lands (a pause's stop date), UTC.
        'effective_at',
        'reactivation_path',
        // A data-block change (OP_DATA_BLOCK_CHANGE): its path, whether it
        // applied to this cycle, and its target blocks.
        'change_path',
        'apply_to_current_month',
        'data_blocks',
        // Which flag a stop reading saw (OP_SERVICE_STOP_OBSERVED): paused,
        // suspended or inactive (ended). A suspension never clears a billing hold.
        'stop_cause',
        // What a suspension reading rested on (ProviderSuspension), and
        // Starlink's categories as read (`2,3`): numbers only.
        'suspension_evidence',
        'suspension_categories',
        // When the browser says it read a stopped line (a stop reading or an
        // observed stop): only a fresh read clears a suspension.
        'read_at',
    ];

    public const VERIFICATION_VERIFIED = 'verified';

    public const VERIFICATION_FAILED = 'failed';

    public const VERIFICATION_NOT_READ = 'not_read';

    /**
     * @param  array{service_line_id?:?string,serial_number?:?string,acc_number?:?string}  $identifiers  what the reporter read off Starlink
     * @param  array<string,mixed>  $details
     */
    public function record(
        string $eventUuid,
        string $operation,
        string $source,
        string $result,
        ?StarlinkAccount $account = null,
        ?User $performedBy = null,
        ?User $observedBy = null,
        array $identifiers = [],
        ?string $previousValue = null,
        ?string $newValue = null,
        ?string $productId = null,
        ?string $errorCode = null,
        ?string $extensionVersion = null,
        ?string $correlationId = null,
        array $details = [],
        ?string $clientDigest = null,
        ?ClientOperationTime $clientTime = null,
    ): Event {
        $this->assertCoherent($operation, $source, $result, $performedBy, $observedBy);

        $now = CarbonImmutable::now();
        $clientTime ??= ClientOperationTime::none();
        [$occurredAt, $timeSource] = match (true) {
            $source === Event::SOURCE_PROVIDER_SYNC => [$now, Event::TIME_SERVER],
            $clientTime->trusted => [$clientTime->reported, Event::TIME_CLIENT],
            default => [$now, Event::TIME_RECEIVED],
        };
        $eventUuid = strtolower($eventUuid);
        $details = $this->details($details);

        $row = [
            'event_uuid' => $eventUuid,
            'client_digest' => $clientDigest,
            'correlation_id' => $correlationId === null ? null : strtolower($correlationId),
            'operation' => $operation,
            'source' => $source,
            'result' => $result,
            'starlink_account_id' => $account?->getKey(),
            'account_number' => $this->text($account?->account_number, 32),
            'account_name' => $this->text($account?->account_name, 255),
            // Upper case, as the estate's serial grammar writes it, so the
            // page's exact serial filter finds a row however it was reported.
            'serial_number' => $this->upper($this->text($identifiers['serial_number'] ?? $account?->serial_number, 64)),
            'service_line_id' => $this->text($identifiers['service_line_id'] ?? null, 64),
            'acc_number' => $this->text($identifiers['acc_number'] ?? $account?->acc_number, 64),
            'performed_by_user_id' => $performedBy?->getKey(),
            'observed_by_user_id' => $observedBy?->getKey(),
            'previous_value' => $this->text($previousValue, 120),
            'new_value' => $this->text($newValue, 120),
            'product_id' => $this->text($productId, 128),
            'error_code' => $this->text($errorCode, 64),
            'extension_version' => $this->text($extensionVersion, 32),
            'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'occurred_at' => $occurredAt,
            'occurred_at_source' => $timeSource,
            // The claim as text: an untrusted 1960 must not fail the INSERT.
            'client_occurred_at' => $source === Event::SOURCE_PROVIDER_SYNC ? null : $clientTime->claim(),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        return DB::transaction(function () use ($account, $row, $eventUuid): Event {
            // Same account-first lock as binding: a newly recorded operation
            // cannot race explicit review acceptance and its watermark.
            if ($account !== null) {
                StarlinkAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            }
            // Only the duplicate id is a replay. Not `insertOrIgnore`: on MySQL
            // that is INSERT IGNORE, which also turns a foreign-key or data error
            // into a warning and drops the row in silence.
            try {
                DB::table('starlink_operation_events')->insert($row);
                $inserted = true;
            } catch (UniqueConstraintViolationException) {
                $inserted = false;
            }

            $event = Event::query()->where('event_uuid', $eventUuid)->firstOrFail();
            $event->wasRecentlyCreated = $inserted;

            return $event;
        });
    }

    private function assertCoherent(string $operation, string $source, string $result, ?User $performedBy, ?User $observedBy): void
    {
        if (! in_array($operation, Event::OPERATIONS, true)
            || ! in_array($source, Event::SOURCES, true)
            || ! in_array($result, Event::RESULTS, true)) {
            throw new LogicException("Unknown Starlink operation event: {$operation}/{$source}/{$result}.");
        }

        $observation = ! in_array($operation, Event::REPORTABLE_OPERATIONS, true);
        $coherent = $observation
            ? $source === Event::SOURCE_PROVIDER_SYNC && $result === Event::RESULT_OBSERVED
                && $performedBy === null && $observedBy !== null
            : in_array($source, Event::REPORTABLE_SOURCES, true) && in_array($result, Event::REPORTABLE_RESULTS, true)
                && $performedBy !== null && $observedBy === null;

        if (! $coherent) {
            throw new LogicException("An {$operation} event cannot be {$source}/{$result} with that performer and observer.");
        }
    }

    /**
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private function details(array $details): array
    {
        $kept = [];
        foreach (self::DETAIL_KEYS as $key) {
            $value = $details[$key] ?? null;
            if (is_bool($value) || is_int($value)) {
                $kept[$key] = $value;
            } elseif (is_string($value) && $value !== '') {
                $kept[$key] = mb_substr($value, 0, 64);
            } elseif ($key === 'data_blocks' && is_array($value)) {
                // Product ids and counts only, at most eight — the request's
                // own target, kept whole (a string would be cut at 64).
                $blocks = [];
                foreach (array_slice($value, 0, 8) as $block) {
                    if (is_array($block) && is_string($block['product_id'] ?? null) && preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/', $block['product_id']) === 1
                        && is_int($block['count'] ?? null) && $block['count'] >= 0 && $block['count'] <= 40) {
                        $blocks[] = ['product_id' => $block['product_id'], 'count' => $block['count']];
                    }
                }
                if ($blocks !== []) {
                    $kept[$key] = $blocks;
                }
            } elseif ($key === 'provider_error_codes' && is_array($value)) {
                $codes = array_values(array_filter(array_map(
                    static fn (mixed $code): ?string => is_string($code) && $code !== '' ? mb_substr($code, 0, 64) : null,
                    array_slice($value, 0, 5),
                )));
                if ($codes !== []) {
                    $kept[$key] = $codes;
                }
            }
        }

        return $kept;
    }

    private function upper(?string $value): ?string
    {
        return $value === null ? null : strtoupper($value);
    }

    private function text(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
