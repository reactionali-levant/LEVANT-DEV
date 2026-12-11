<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Activation V2 decision table: given one normalised serial, which account
 * — if any — does this request get?
 *
 *  - Serial stored once, `غير مفعل بعد`, same hierarchy → **that** account.
 *  - Serial stored once, anything else → refused with the status and notes.
 *  - Serial stored under another hierarchy → refused before the status is
 *    read, carrying nothing (a foreign serial confirms nothing).
 *  - Serial stored more than once → a data-integrity stop, audited, no
 *    first-match, neither row touched.
 *  - Serial unknown → the **global** `جاهز للتفعيل` pool, filtered by device
 *    type and the safety predicates only. No classification, no FIFO — the
 *    lowest id wins, deterministically.
 *
 * ## What replaced the queue
 *
 * The old allocator drew from a per-(classification, device type) FIFO guarded
 * by `allocation_status`/`allocation_order`. V2's hold is the active job row:
 * `intake_activation_job_account_active_unique` guarantees one active job per
 * account, the unique active-identifier index guarantees one active attempt
 * per serial, and `lockForUpdate()` (pass `forUpdate: true` inside the
 * approval transaction) serialises two approvals racing for one row. Nothing
 * else is needed, so nothing else is here.
 */
final readonly class ActivationSerialResolver
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * `$forUpdate` locks the rows this answer is built from and MUST be true
     * when the caller is about to bind a job (inside its transaction). The
     * unlocked form exists for intake-time early feedback, where the answer
     * is advisory and the approval re-resolves authoritatively.
     */
    public function resolve(
        SerialNumber $serial,
        DeviceType $deviceType,
        ?int $destinationClassificationId,
        ?int $destinationEntityId,
        bool $forUpdate = false,
        ?int $ignoreJobId = null,
    ): SerialResolution {
        $matches = $this->lockable(
            StarlinkAccount::query()
                ->whereNotNull('serial_number')
                // The normalised comparison, in SQL, so rows that predate
                // serial normalisation still match. UPPER/TRIM cover the
                // stored-lowercase and stored-padded forms; both engines
                // agree because serials are ASCII. The estate is a few
                // thousand rows, so the unindexable expression costs nothing
                // that matters.
                ->whereRaw('UPPER(TRIM(serial_number)) = ?', [$serial->value]),
            $forUpdate,
        )->get();

        if ($matches->count() > 1) {
            $this->audit->error('starlink-intake', 'intake.activation.serial_ambiguous', null, [
                'account_ids' => $matches->pluck('id')->all(),
                'match_count' => $matches->count(),
            ]);

            return SerialResolution::refusedDuplicate();
        }

        if ($matches->count() === 1) {
            return $this->resolveExisting($matches->first(), $destinationClassificationId, $destinationEntityId);
        }

        if ($this->hasActiveAttempt($serial, $ignoreJobId)) {
            return SerialResolution::refusedInFlight();
        }

        $stock = $this->lockable($this->readyStock($deviceType), $forUpdate)->first();

        return $stock === null
            ? SerialResolution::noStock()
            : SerialResolution::newStock($stock);
    }

    private function resolveExisting(
        StarlinkAccount $account,
        ?int $destinationClassificationId,
        ?int $destinationEntityId,
    ): SerialResolution {
        /*
         * Foreign is decided before anything else about the account is read.
         *
         * The order is the privacy property: a requester holding another
         * Entity's serial learns only that the device is another Entity's —
         * not its status, not its notes, not whether an activation is running
         * on it. Deciding status first would leak exactly that.
         */
        if ($this->isForeign($account, $destinationClassificationId, $destinationEntityId)) {
            $this->audit->denied('starlink-intake', 'intake.activation.serial_foreign_hierarchy', null, [
                'starlink_account_id' => $account->id,
                'account_entity_id' => $account->entity_id,
                'requested_entity_id' => $destinationEntityId,
            ]);

            return SerialResolution::refusedForeign();
        }

        if ($account->activeActivationJob()->exists()) {
            return SerialResolution::refusedInFlight();
        }

        return ServiceStatus::match($account->service_status) === ServiceStatus::NotYetActivated
            ? SerialResolution::existingAccount($account)
            : SerialResolution::refusedStatus($account->service_status, $account->notes);
    }

    /**
     * The account is another hierarchy's when it names an Entity — or, for
     * unbranched stock, a Classification — that is not the request's
     * destination. An account with no hierarchy at all belongs to nobody yet
     * and is never foreign.
     */
    private function isForeign(
        StarlinkAccount $account,
        ?int $destinationClassificationId,
        ?int $destinationEntityId,
    ): bool {
        if ($account->entity_id !== null) {
            return $destinationEntityId === null || (int) $account->entity_id !== $destinationEntityId;
        }

        if ($account->classification_id !== null) {
            return $destinationClassificationId === null
                || (int) $account->classification_id !== $destinationClassificationId;
        }

        return false;
    }

    /**
     * The global ready pool: `جاهز للتفعيل` of the right device type, plus the
     * safety predicates — no serial (a ready row carrying one is inconsistent
     * inventory the verifier reports, never selectable), no activation
     * history, and no active job holding it.
     *
     * Deliberately absent: classification (the owner removed the partition),
     * `availability_status` (a display switch, never an eligibility gate),
     * and any ordering other than id (no FIFO survives V2).
     *
     * @return Builder<StarlinkAccount>
     */
    private function readyStock(DeviceType $deviceType): Builder
    {
        return StarlinkAccount::query()
            ->where('service_status', ServiceStatus::ReadyForActivation->value)
            ->where('device_type', $deviceType->value)
            ->where(function (Builder $query): void {
                $query->whereNull('serial_number')->orWhere('serial_number', '');
            })
            ->whereNull('activated_at')
            /*
             * A half-mapped import leftover cannot be issued: success stamps
             * the request's classification onto the account, and MySQL's
             * pending-classification CHECK refuses a classification while the
             * pending pair is set. Excluded here so the refusal happens as
             * "not stock" at selection, never as a constraint violation at
             * the moment Billing presses تم التفعيل.
             */
            ->whereNull('pending_classification_hash')
            ->whereDoesntHave('activeActivationJob')
            ->orderBy('id');
    }

    /**
     * A previously unknown serial with an activation already running on some
     * other account: the second request must not bind a second one. The
     * unique `(identifier_value, active_slot)` index is the structural
     * backstop; this check is what turns the race into a clean refusal
     * instead of a constraint violation.
     */
    private function hasActiveAttempt(SerialNumber $serial, ?int $ignoreJobId): bool
    {
        return IntakeActivationJob::query()
            ->where('identifier_value', $serial->value)
            ->where('active_slot', 1)
            /*
             * The drain path resolves ON BEHALF of a pre-cutover waiting job,
             * and that job already carries the serial with an active slot —
             * counting it would make every stranded job refuse itself forever.
             * The approval path passes nothing here.
             */
            ->when($ignoreJobId !== null, fn ($query) => $query->whereKeyNot($ignoreJobId))
            ->exists();
    }

    /** @param Builder<StarlinkAccount> $query */
    private function lockable(Builder $query, bool $forUpdate): Builder
    {
        return $forUpdate ? $query->lockForUpdate() : $query;
    }
}
