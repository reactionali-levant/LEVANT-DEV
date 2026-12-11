<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one place an explicit service-status change happens.
 *
 * Under Activation V2, `service_status` IS the activation-eligibility source
 * of truth: `جاهز للتفعيل` marks pool stock a previously unknown serial may
 * consume, and `غير مفعل بعد` marks a known serial awaiting activation. That
 * makes a status change a domain decision — but a far smaller one than it
 * used to be. This class once moved an allocation queue (`محجوز`, positions,
 * a rollout mode, a machine column); the queue is gone, and what remains is
 * exactly three rules:
 *
 *  1. **The vocabulary is the `ServiceStatus` enum.** Aliases canonicalise on write
 *     (the hamza-less `ايقاف مؤقت` is stored as `إيقاف مؤقت`); unknown words
 *     refuse; a stored legacy value re-sent unchanged is tolerated, because
 *     an operator editing a note must not be blocked by a status they never
 *     touched.
 *  2. **`جاهز للتفعيل` must be claimable.** An account carrying a serial, an
 *     activation history, or an active job is not free stock, and letting it
 *     read as pool inventory would hand one device two identities.
 *  3. **Nothing changes under an active job.** The activation workflow owns
 *     the account's status while a job holds it; the outcome — success or
 *     failure — is what moves it next.
 *
 * `blockersFor()` stays the read-only twin `applyLocked()` enforces under the
 * lock, and Smart Import's Preview/Apply parity rides on the pair exactly as
 * it did before the rewrite.
 */
final readonly class ServiceStatusTransitionService
{
    public const ERR_NOT_APPROVED = 'service_status_not_approved';

    /** The account is held by a running activation; its status is the workflow's. */
    public const ERR_ACTIVE_JOB = 'service_status_blocked_active_job';

    /** `جاهز للتفعيل` claimed by an account that already owns a serial. */
    public const ERR_SERIAL_PRESENT = 'service_status_blocked_serial_present';

    /** `جاهز للتفعيل` claimed by an account with an activation history. */
    public const ERR_ALREADY_ACTIVATED = 'service_status_blocked_activated';

    public const EFFECT_NONE = 'none';

    public const EFFECT_ENTERED_POOL = 'entered_ready_pool';

    public const EFFECT_LEFT_POOL = 'left_ready_pool';

    public function __construct(private AuditLogger $audit) {}

    /**
     * Apply a status to a row the caller has locked, inside its transaction.
     *
     * Locked-and-inside so the check that governs the write runs beside it —
     * a preview's verdict is never trusted at write time.
     *
     * `$actor` null is LEVANT itself — the provider service-end date that
     * passed (ProviderServiceScheduleService::markDue); the audit row then
     * names no person.
     *
     * @return string one of the EFFECT_* constants
     *
     * @throws InvalidArgumentException one of the ERR_* codes
     */
    public function applyLocked(?User $actor, StarlinkAccount $locked, ?string $requested): string
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('applyLocked requires an active transaction.');
        }

        $current = $locked->service_status;
        $target = $this->approve($requested, $current);
        if ($target === false) {
            throw new InvalidArgumentException(self::ERR_NOT_APPROVED);
        }

        $blockers = $this->blockersFor($locked, $requested);
        if ($blockers !== []) {
            throw new InvalidArgumentException($blockers[0]);
        }

        $wasReady = ServiceStatus::match($current) === ServiceStatus::ReadyForActivation;
        $isReady = ServiceStatus::match($target) === ServiceStatus::ReadyForActivation;
        $effect = match (true) {
            $isReady && ! $wasReady => self::EFFECT_ENTERED_POOL,
            $wasReady && ! $isReady => self::EFFECT_LEFT_POOL,
            default => self::EFFECT_NONE,
        };

        $locked->service_status = $target;
        // Quiet on purpose: the transitional booted() mirror must not
        // reinterpret a status word as an allocation instruction. V2 writes
        // exactly one column here.
        $locked->saveQuietly();

        $this->audit->success('accounts', 'account.service_status_transitioned', $actor, [
            'account_id' => $locked->id,
            'account_number' => $locked->account_number,
            'from' => $current,
            'to' => $target,
            'inventory_effect' => $effect,
        ]);

        return $effect;
    }

    /**
     * The status this row must hand to the domain, or null for an ordinary
     * column write.
     *
     * The single definition of "this change is the pool's business", shared
     * by Smart Import's Apply and by the Preview that predicts it. Three
     * cases produce a transition: entering `جاهز للتفعيل`, leaving it, and —
     * the reconciliation arm — claiming it while the row is not actually
     * pool-eligible, so a file re-sending `جاهز` over an account that grew a
     * serial is refused visibly instead of leaving lying inventory behind.
     *
     * @param  array<string,mixed>  $fields  the columns this row would write
     */
    public function transitionTargetFor(?StarlinkAccount $current, array $fields): ?string
    {
        if (! array_key_exists('service_status', $fields)) {
            return null;
        }

        $target = is_string($fields['service_status']) ? $fields['service_status'] : null;

        $wasReady = ServiceStatus::match($current?->service_status) === ServiceStatus::ReadyForActivation;
        $isReady = ServiceStatus::match($target) === ServiceStatus::ReadyForActivation;

        if ($wasReady !== $isReady) {
            return $target;
        }

        return $isReady && $current !== null && $this->poolBlockers($current) !== []
            ? $target
            : null;
    }

    /**
     * Why this status change would be refused — empty when it would succeed.
     *
     * The read-only twin of `applyLocked()`: writes nothing, takes no lock,
     * safe from a preview. `$account` may be an unsaved model carrying the
     * columns an insert intends to write — the pool-eligibility answer then
     * accounts for them.
     *
     * @return list<string>
     */
    public function blockersFor(?StarlinkAccount $account, ?string $requested): array
    {
        $current = $account?->service_status;
        $target = $this->approve($requested, $current);
        if ($target === false) {
            return [self::ERR_NOT_APPROVED];
        }

        if ($account === null) {
            return [];
        }

        // A value that does not actually change is a no-op re-send, never a
        // transition — the whole-record form must stay usable on a held row.
        if ((string) $target === (string) $current) {
            $isReady = ServiceStatus::match($target) === ServiceStatus::ReadyForActivation;

            return $isReady ? $this->poolBlockers($account) : [];
        }

        if ($account->exists && $account->activeActivationJob()->exists()) {
            return [self::ERR_ACTIVE_JOB];
        }

        if (ServiceStatus::match($target) === ServiceStatus::ReadyForActivation) {
            return $this->poolBlockers($account);
        }

        return [];
    }

    /**
     * Why this row cannot serve as pool stock — empty when it can.
     *
     * @return list<string>
     */
    private function poolBlockers(StarlinkAccount $account): array
    {
        $blockers = [];

        if ($account->serial_number !== null && trim((string) $account->serial_number) !== '') {
            $blockers[] = self::ERR_SERIAL_PRESENT;
        }
        if ($account->activated_at !== null) {
            $blockers[] = self::ERR_ALREADY_ACTIVATED;
        }
        if ($account->exists && $account->activeActivationJob()->exists()) {
            $blockers[] = self::ERR_ACTIVE_JOB;
        }

        return $blockers;
    }

    /**
     * The value to store, or `false` for a refusal.
     *
     * `null` clears the field and is not a status, so it is allowed. An
     * approved value (or a known alias) canonicalises; a stored legacy value
     * re-sent unchanged is tolerated verbatim.
     */
    private function approve(?string $requested, ?string $current): string|null|false
    {
        if ($requested === null) {
            return null;
        }

        $canonical = ServiceStatus::canonical($requested);
        if ($canonical !== null) {
            return $canonical;
        }

        // Unchanged legacy data, re-sent by a form that sends everything.
        if ($current !== null && trim($requested) === trim($current)) {
            return $current;
        }

        return false;
    }
}
