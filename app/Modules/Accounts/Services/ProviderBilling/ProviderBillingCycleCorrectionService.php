<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Resolving a row's billing cycle later, from evidence read later.
 *
 * ## Why a row can be resolved after it was recorded
 *
 * A reactivation begins while Starlink has no current cycle to publish, so the
 * money is recorded and the cycle is left unresolved — never guessed. The cycle
 * appears afterwards. This is the path that takes it, and the whole design is
 * that a person decides: the extension reads the provider, the server validates
 * and computes, and nothing is written until somebody explicitly applies it.
 *
 * ## The server computes; the client never asserts
 *
 * `apply()` takes provider EVIDENCE and re-runs `CurrentBillingCycleResolver`
 * over it. It does not take a month, a due date, a boundary or a state, and
 * there is no argument through which one could be passed. A caller able to post
 * a month could file this month's cost into a period finance had already
 * closed, which is the single thing the whole capture contract exists to stop.
 *
 * ## One fact, four columns
 *
 * `billing_due_date` is the cycle start and `billing_period_month` is its
 * `Y-m`. They are one fact and are written together with the boundary that
 * proved the cycle current, the provenance, the state and the reason — so a row
 * can never carry a month from one reading beside a due date from another.
 *
 * ## A human's answer is not overwritten by a machine's
 *
 * A row whose cycle was corrected by hand carries `billing_period_source =
 * manual`. Provider evidence may still be shown against it as a difference, but
 * this service refuses to apply over it. That is Decision 8, and it is enforced
 * here rather than in a caller so no future surface can route around it.
 *
 * ## One entry at a time, deliberately
 *
 * There is no bulk path and none is wanted. One ACC can carry several
 * historical rows; today's cycle is evidence about today and cannot reconstruct
 * what was true when a row from three months ago was recorded. Applying it
 * across them would be exactly the broad historical write this project has
 * already been burned by.
 */
final readonly class ProviderBillingCycleCorrectionService
{
    /** The row moved between the proposal being shown and this call. */
    public const ERR_STALE = 'state_conflict';

    /** The apply did not carry a complete proposal snapshot. */
    public const ERR_INCOMPLETE_EXPECTED = 'validation_error';

    /**
     * The three values an apply must echo back from the proposal it acted on.
     *
     * All three are REQUIRED, and `null` is a value rather than an absence — an
     * unresolved row legitimately has a null month and due date, so "missing"
     * cannot be allowed to mean "matches".
     */
    public const EXPECTED_KEYS = [
        'billing_period_month',
        'billing_due_date',
        'billing_period_state',
    ];

    /** The row is not current — superseded, or removed. */
    public const ERR_NOT_CURRENT = 'state_conflict';

    /**
     * The row's cycle is already answered, so there is nothing to resolve.
     *
     * ## Why this is a refusal and not a no-op
     *
     * This service exists for ONE job: a row whose cycle could not be resolved
     * when the money was recorded. A row that carries a resolved cycle and sits
     * in Needs Review for a different reason — an unmatched ACC, a contradicted
     * invoice attribution — is a different job entirely, and applying today's
     * provider cycle to it would overwrite a period that was true when the
     * payment was made with one that is true now.
     *
     * That is exactly the broad historical write this whole workstream refuses.
     * The docblock above already says today's cycle cannot reconstruct what was
     * true for a row recorded three months ago; until now it said so without
     * enforcing it, and the review queue carries four independent reasons, so
     * the row was reachable.
     *
     * Checked under the LOCK rather than on the way in, because the question is
     * about the row being written, not the row somebody looked at.
     */
    public const ERR_ALREADY_RESOLVED = 'state_conflict';

    /** A human already decided this cycle. Evidence is shown, not applied. */
    public const ERR_MANUAL_STANDS = 'manual_correction_stands';

    /** The evidence does not resolve. Nothing to apply. */
    public const ERR_UNRESOLVED = 'cycle_unresolved';

    public function __construct(
        private AuditLogger $audit,
        private CurrentBillingCycleResolver $cycles,
    ) {}

    /**
     * What the evidence WOULD do to this row. Writes nothing.
     *
     * Deliberately a separate call from `apply()` rather than a flag on it: a
     * read that can write when a parameter is set is a read somebody will
     * eventually call with the wrong parameter. This one has no path to the
     * database at all.
     *
     * @param  mixed  $evidence  the provider's `/subscriptions/query` content
     * @return array<string,mixed>
     */
    public function propose(ProviderBillingEntry $entry, mixed $evidence): array
    {
        $cycle = $this->cycles->resolve($evidence, (string) $entry->acc_snapshot);

        $current = [
            'billing_period_month' => $entry->billing_period_month,
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_period_state' => $entry->billing_period_state,
        ];

        $proposed = $cycle->isResolved()
            ? [
                'billing_period_month' => $cycle->month,
                'billing_due_date' => $cycle->startsOn?->toDateString(),
                'billing_period_state' => $cycle->state,
            ]
            : null;

        return [
            'entry_id' => $entry->public_id,
            'acc' => $entry->acc_snapshot,
            'current' => $current,
            'proposed' => $proposed,
            // Null when the evidence resolved; the refusal code otherwise.
            'unresolved_reason' => $cycle->reason,
            /*
             * Whether applying would actually change anything. A proposal that
             * matches what the row already says is not a correction, and
             * offering an Apply button for it invites somebody to "fix" a row
             * that was never wrong.
             */
            'differs' => $proposed !== null && $proposed !== $current,
            /*
             * A human's answer stands. The difference is still computed and
             * returned — hiding the provider's view would lose the one signal
             * that says a manual correction may need revisiting — but the apply
             * will refuse.
             */
            'manual_correction_stands' => $entry->billing_period_source === BillingCycle::SOURCE_MANUAL,
        ];
    }

    /**
     * Apply the cycle the evidence proves, if the row has not moved since.
     *
     * @param  mixed  $evidence  the provider's `/subscriptions/query` content
     * @param  array<string,mixed>  $expected  the COMPLETE cycle snapshot the proposal was formed against
     *
     * @throws InvalidArgumentException ERR_INCOMPLETE_EXPECTED | ERR_STALE | ERR_NOT_CURRENT | ERR_ALREADY_RESOLVED | ERR_MANUAL_STANDS | ERR_UNRESOLVED
     */
    public function apply(
        User $actor,
        ProviderBillingEntry $entry,
        mixed $evidence,
        array $expected,
    ): ProviderBillingEntry {
        /*
         * Refused before anything else, including before the evidence is read.
         *
         * A partial snapshot cannot be compared, and treating an absent key as
         * a match is what let a caller disable the stale guard entirely.
         */
        if (! self::expectedIsComplete($expected)) {
            throw new InvalidArgumentException(self::ERR_INCOMPLETE_EXPECTED);
        }

        /*
         * Resolved BEFORE the transaction opens.
         *
         * It touches no database state, and doing it inside would hold a row
         * lock across pure computation for no reason.
         */
        $cycle = $this->cycles->resolve($evidence, (string) $entry->acc_snapshot);

        if (! $cycle->isResolved()) {
            throw new InvalidArgumentException(self::ERR_UNRESOLVED);
        }

        return DB::transaction(function () use ($actor, $entry, $cycle, $expected): ProviderBillingEntry {
            /*
             * Re-read under a row lock and re-check against what the proposal
             * saw — the house pattern, not a version column.
             *
             * Two people acting on the same review item, or one person applying
             * a proposal formed ten minutes ago, would otherwise write over a
             * correction they never saw. The operator reviewed a SPECIFIC
             * change; silently applying a different one is the outcome worse
             * than refusing.
             */
            $locked = ProviderBillingEntry::query()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isCurrent()) {
                throw new InvalidArgumentException(self::ERR_NOT_CURRENT);
            }

            /*
             * Only an UNRESOLVED cycle may be resolved by this path.
             *
             * `manual_correction_stands` below is a narrower case of the same
             * principle and stays where it is — defence in depth, not a
             * duplicate: it refuses a human's answer specifically, and this
             * refuses any answered row whoever answered it.
             */
            if ($locked->billing_period_state !== BillingCycle::UNRESOLVED) {
                throw new InvalidArgumentException(self::ERR_ALREADY_RESOLVED);
            }

            // Decision 8, enforced at the write rather than at a caller.
            if ($locked->billing_period_source === BillingCycle::SOURCE_MANUAL) {
                throw new InvalidArgumentException(self::ERR_MANUAL_STANDS);
            }

            /*
             * The row must still be the ACCOUNT this evidence was resolved
             * against.
             *
             * The resolver above matched the provider's echoed ACC to
             * `$entry->acc_snapshot` as it was read BEFORE the lock. Full
             * correction can now move `acc_snapshot` and `billing_account`, so
             * between the proposal and this write the row's identity can change
             * — and a cycle proved for the old ACC would be written onto a row
             * that now names a different device.
             *
             * This is the gap Checkpoint 3 deferred as "no product writer for
             * those fields yet". Checkpoint 4 added one.
             */
            if ($locked->acc_snapshot !== $entry->acc_snapshot
                || $locked->billing_account !== $entry->billing_account) {
                throw new InvalidArgumentException(self::ERR_STALE);
            }

            if (! self::matchesExpected($locked, $expected)) {
                throw new InvalidArgumentException(self::ERR_STALE);
            }

            /*
             * The complete six-value state, captured before the write.
             *
             * It has to be all six because `changed_fields` below names six: an
             * audit row that claims a field changed while carrying no
             * before-and-after for it is not auditable, and the correction
             * contract requires old and new values INCLUDING the provenance.
             * Updating in place means this row is the only record the cycle
             * ever moved.
             */
            $before = self::cycleState($locked);

            /*
             * `forceFill` with an explicit set: the model's fillable list is not
             * consulted and nothing a caller sent can reach a column that is not
             * named right here. The five move together or not at all.
             */
            $locked->forceFill([
                'billing_period_month' => $cycle->month,
                'billing_due_date' => $cycle->startsOn,
                'billing_cycle_next_boundary_on' => $cycle->nextBoundaryOn,
                'billing_period_state' => $cycle->state,
                'billing_period_reason' => $cycle->reason,
                'billing_period_source' => $cycle->source,
            ])->save();

            $this->audit->success('accounts', 'provider_billing.entry.cycle_corrected', $actor, [
                'entry_public_id' => $locked->public_id,
                'acc' => $locked->acc_snapshot,
                'billing_account' => $locked->billing_account,
                'operation_type' => $locked->operation_type,
                // Both sides carry the same six keys as `changed_fields`, so
                // every field the row claims moved can be reconstructed from
                // this one entry.
                'before' => $before,
                'after' => self::cycleState($locked),
                'changed_fields' => array_keys($before),
            ]);

            return $locked;
        });
    }

    /**
     * Is the row still what the proposal was formed against?
     *
     * ## Why every key is required
     *
     * This compared only the keys the caller happened to send, which meant
     * `{}` — or omitting `expected` altogether — matched everything and turned
     * the stale guard off. The endpoint advertised protection a caller could
     * switch off by accident, which is worse than having none: nobody would
     * have gone looking for the concurrency bug it was supposed to prevent.
     *
     * So the snapshot must be COMPLETE, and `null` is a value rather than an
     * absence. An unresolved row legitimately has a null month and a null due
     * date, so "this key is missing" must never be able to mean "this key
     * matches".
     *
     * @param  array<string,mixed>  $expected
     */
    private static function matchesExpected(ProviderBillingEntry $entry, array $expected): bool
    {
        $actual = [
            'billing_period_month' => $entry->billing_period_month,
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_period_state' => $entry->billing_period_state,
        ];

        foreach ($actual as $key => $value) {
            if ($expected[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * The whole cycle state of a row, as one shape.
     *
     * Used for both audit sides so they cannot drift apart, and so the key list
     * that `changed_fields` publishes is derived from the same place rather
     * than typed a third time.
     *
     * @return array<string,mixed>
     */
    private static function cycleState(ProviderBillingEntry $entry): array
    {
        return [
            'billing_period_month' => $entry->billing_period_month,
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_cycle_next_boundary_on' => $entry->billing_cycle_next_boundary_on?->toDateString(),
            'billing_period_state' => $entry->billing_period_state,
            'billing_period_reason' => $entry->billing_period_reason,
            'billing_period_source' => $entry->billing_period_source,
        ];
    }

    /**
     * Does the apply carry a complete snapshot of what the operator saw?
     *
     * Checked separately from staleness so the two answers stay distinguishable:
     * an incomplete snapshot is a malformed REQUEST (422) while a complete but
     * outdated one is a genuine CONFLICT (409). Collapsing them would tell a
     * client to retry when it should fix its payload, or the reverse.
     *
     * @param  array<string,mixed>  $expected
     */
    public static function expectedIsComplete(array $expected): bool
    {
        foreach (self::EXPECTED_KEYS as $key) {
            if (! array_key_exists($key, $expected)) {
                return false;
            }
        }

        return true;
    }
}
