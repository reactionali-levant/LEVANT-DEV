<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * Which columns an import must not write while an activation is RUNNING on an
 * account — and, just as deliberately, which it still may.
 *
 * "Running" is the whole of it. A finished activation leaves history, not a
 * claim: see `strip()` for why a completed one stopped withholding anything and
 * where the guard that matters actually lives.
 *
 * ## Why this is not "skip the whole row"
 *
 * That was the previous rule, inherited from the importer this one replaced: an
 * account that was reserved or carried a live activation job was left entirely
 * alone. Safe, and too blunt. A payment date or a billing account has nothing to
 * do with an activation in flight, and refusing to record it because the account
 * happens to be mid-workflow means the estate's own data silently stops
 * updating for exactly the accounts that are busiest.
 *
 * The opposite is worse. "Update everything except the allocation" was the first
 * thing tried here, and it is wrong for a reason that is only visible from the
 * activation side: the job does not merely read the account, it *writes back* to
 * it on success.
 *
 * ## What the running job actually owns
 *
 * Read out of `ActivationWorkflowService`, not assumed. On completion it writes:
 *
 *     allocation_status, entity, distribution_place, package, account_name,
 *     inventory_service_status, service_status, activated_at,
 *     activated_by_user_id, reserved_at,
 *     and ut_number or serial_number — whichever matches the job's identifier
 *
 * and while running it reads `device_type`, `classification_id`,
 * `allocation_status` and `account_number` to dispatch and match.
 *
 * Intersect that with the columns an import may write and this list is what
 * comes out. The interesting entry is `serial_number`: it looks like inert
 * descriptive data and it is not. The job writes the identifier it activated
 * into `serial_number` or `ut_number` depending on `identifier_type`, so an
 * import editing either mid-activation is racing a write it cannot see. Both are
 * withheld rather than only the one that matches, because which one matters is a
 * property of the job, and a rule that has to look it up is a rule that will one
 * day look it up wrongly.
 *
 * ## What stays writable
 *
 * Everything else: the financial and administrative columns, the remaining
 * identifiers, and the hierarchy ids. The job carries its own free-text
 * `entity` and `distribution_place` snapshots taken from the submission, so the
 * account's structured hierarchy is not what it reads.
 */
final readonly class ActivationOwnedAccountFields
{
    /** The allocation columns, withheld whenever the workflow holds the account. */
    public const ALLOCATION = ['allocation_status', 'allocation_order', 'inventory_service_status'];

    /**
     * Columns the running job reads or writes, so an import must not.
     *
     * @var list<string>
     */
    public const IN_FLIGHT = [
        // Written back by the job on success.
        'account_name', 'service_status', 'serial_number', 'ut_number',

        // Read by the job to dispatch and to match inventory.
        'device_type', 'classification_id',

        // The reservation snapshots. Written on success from the job's own
        // record and cleared on failure.
        'entity', 'distribution_place', 'package',

        // The structured hierarchy. Included on review, and the reasoning is
        // worth keeping because the first version of this list left them out.
        //
        // The workflow never reads or writes `entity_id` or
        // `distribution_place_id`, so there is no lost update on them in the
        // literal sense — which is exactly why they looked administrative and
        // safe. The hazard is quieter: an account allocated out of one branch
        // and activated into another is filed, when the job completes, under a
        // branch the activation never saw. The job's own `entity` and
        // `distribution_place` snapshots would then disagree with the account's
        // ids, and the disagreement is invisible because nothing compares them.
        //
        // An operator's hierarchy edit is worth deferring until the activation
        // finishes. It is reported rather than dropped.
        'entity_id', 'distribution_place_id',
    ];

    public const REASON_ALLOCATION = 'allocation_change_skipped_activation_in_progress';

    public const REASON_FIELDS = 'field_change_skipped_activation_in_progress';

    /**
     * Is an activation genuinely in flight on this account right now?
     *
     * The only question either bulk surface asks. It asks whether a job is
     * currently open and therefore currently capable of writing these columns —
     * nothing about what an activation did in the past. There was once a
     * broader `holds()` beside it that answered yes for any activation
     * history; `strip()` records why that is gone.
     *
     * The definition is the domain's, not a list repeated here. `active_slot`
     * is set from `ActivationStatus::isActive()` on every save, so `activated`,
     * `failed` and `cancelled` drop out of `activeActivationJob` the moment
     * they are written, and a status added to the enum later is classified by
     * the enum rather than by this file.
     *
     * The finished job rows stay exactly where they are. They are the record of
     * what was activated for whom; releasing a column must not cost that.
     */
    public static function inFlight(?StarlinkAccount $account): bool
    {
        return $account !== null && $account->activeActivationJob !== null;
    }

    /**
     * Which of these columns an open activation would be racing.
     *
     * Returned rather than removed, because the caller decides what to do about
     * a collision: an import strips them and reports, a row sync that promised
     * to be authoritative refuses the row whole.
     *
     * @param  array<string,mixed>  $fields
     * @return list<string>
     */
    public static function ownedIn(array $fields): array
    {
        return array_values(array_intersect(
            array_keys($fields),
            [...self::ALLOCATION, ...self::IN_FLIGHT],
        ));
    }

    /**
     * The fields to remove, and the reasons to report for having removed them.
     *
     * Returns the reasons separately from the field list because the two are
     * reported differently: the operator is shown a reason, and the writer is
     * given a set of columns. Combining them would make the caller unpack a
     * structure to do either.
     *
     * ## Only a LIVE activation withholds anything
     *
     * This used to ask a broader question — `holds()` — which also answered yes
     * for `activated_at`, and for the V1 `reserved` and `activated` allocation
     * statuses. The effect was permanent: once a device had been activated, an
     * import could never again correct its identity, hierarchy, service status
     * or serial. On the real workbook that silently withheld fields from 81
     * accounts whose only disqualification was having a history.
     *
     * The old rule was written to stop one specific harm: a file saying
     * `غير فعال` for a live device putting it back in the pool to be handed to
     * a second customer. That harm is prevented where it actually lives —
     * `ServiceStatusTransitionService::poolBlockers()` refuses
     * `جاهز للتفعيل` with `service_status_blocked_activated` whenever
     * `activated_at` is set, whatever wrote the row. Withholding here as well
     * was a second lock on a door that is already bolted, and it cost the
     * estate its ability to be corrected from the authoritative file.
     *
     * What remains is the hazard that has no other guard: a job open RIGHT NOW
     * writes these columns back on completion, so an import editing them is
     * racing a write it cannot see. `inFlight()` is exactly that question, and
     * it is the same one `ExcelAccountSyncService` already asked — the two bulk
     * surfaces now agree rather than protecting different sets of accounts.
     *
     * @param  array<string,mixed>  $fields
     * @return array{fields:array<string,mixed>,reasons:list<string>}
     */
    public static function strip(array $fields, ?StarlinkAccount $current): array
    {
        if (! self::inFlight($current)) {
            return ['fields' => $fields, 'reasons' => []];
        }

        $reasons = [];

        $allocation = array_intersect_key($fields, array_flip(self::ALLOCATION));
        if ($allocation !== []) {
            $reasons[] = self::REASON_ALLOCATION;
            $fields = array_diff_key($fields, $allocation);
        }

        $inFlight = array_intersect_key($fields, array_flip(self::IN_FLIGHT));
        if ($inFlight !== []) {
            $reasons[] = self::REASON_FIELDS;
            $fields = array_diff_key($fields, $inFlight);
        }

        return ['fields' => $fields, 'reasons' => $reasons];
    }
}
