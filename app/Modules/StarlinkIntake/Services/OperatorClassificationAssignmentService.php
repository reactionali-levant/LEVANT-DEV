<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Replacing the whole set of Classifications an Operator serves, in one act.
 *
 * The pivot has always been many-to-many; the only way to WRITE it was from the
 * other end — open a classification, attach the operator, repeat. Assigning
 * somebody to five branches meant five pages and five saves, and nothing
 * anywhere showed the set one operator holds.
 *
 * This is the same `intake_operator_party` rows seen from the operator's side.
 * Not a second assignment system: `ClassificationIntakeConfigService`'s
 * attach/detach keeps working, on the same rows, and the two never disagree
 * because there is only one table.
 *
 * ## It is a diff, not a rewrite
 *
 * Only genuinely new rows are inserted and only genuinely removed ones are
 * deleted. An unchanged assignment keeps its primary key and its timestamps,
 * because those are the record of when somebody was actually given a branch —
 * a delete-and-reinsert would rewrite that history on every unrelated save.
 *
 * ## One transaction
 *
 * The set is one act. A refused member must not leave the accepted ones
 * half-applied, and a grant and its matching revocation must not be separately
 * observable — an operator briefly holding both the old and the new branch is a
 * window in which they can file into one they were being moved out of.
 *
 * ## What it does not touch
 *
 * Sender and Classification Supervisor. Their business rule is exactly one
 * classification, and the existence of a pivot is not a reason to hand it to
 * them — it would give them a second, weaker route to authority the
 * single-classification model deliberately bounds.
 */
final readonly class OperatorClassificationAssignmentService
{
    public function __construct(
        private AuditLogger $audit,
        private IntakeIdentityManagementAuthorizer $authorizer,
        private RequestOwnershipReleaseService $releases,
    ) {}

    /**
     * Nobody changes their own Operator's Classifications.
     *
     * The assignment key is global — its holder may give any Operator any
     * branch — so a holder who is also an Operator could otherwise widen their
     * own request scope to every Classification in one save. Narrowing is
     * refused too: the rule is "not your own set", not "not wider".
     *
     * The one exception is an administrator (by ROLE: the legacy `is_admin`
     * flag alone is not one), who already holds platform-wide authority and
     * edited their own Operator's branches before the key existed. It is an
     * exception to this rule only; the permission is still the authorization.
     *
     * One method for both writers of the pivot — `sync()` here and the
     * classification page's attach / detach — so the rule and its exception
     * cannot drift between them. `user_id` never changes after an Operator is
     * created, so this is decided once, before any write.
     *
     * @param  string  $surface  which page asked, for the audit row
     *
     * @throws InvalidArgumentException cannot_self
     */
    public function refuseOwnOperator(User $actor, IntakeOperator $operator, string $surface): void
    {
        if ((int) $operator->user_id !== (int) $actor->getKey() || $actor->role === User::ROLE_ADMIN) {
            return;
        }

        $this->audit->denied('starlink-intake', 'intake.operator.classifications.change_refused', $actor, [
            'operator_id' => (int) $operator->getKey(),
            'surface' => $surface,
            'reason' => 'cannot_self',
        ]);

        throw new InvalidArgumentException('cannot_self');
    }

    /**
     * @param  list<int>  $classificationIds
     * @return list<int> the operator's classification ids after the change
     *
     * @throws InvalidArgumentException with a machine-readable code
     */
    public function sync(User $actor, IntakeOperator $operator, array $classificationIds): array
    {
        // `starlink-intake.operator-classifications.manage`, and only that:
        // managing the Operator's record does not confer the branches it acts
        // for, and holding the branches key does not need the record's.
        $this->authorizer->authorize($actor, IntakeIdentityManagementAuthorizer::OPERATOR, assignment: true);

        $this->refuseOwnOperator($actor, $operator, 'operators_page');

        $desired = array_values(array_unique(array_map(intval(...), $classificationIds)));
        sort($desired);

        /*
         * Every named classification must exist AND be active, checked before
         * the transaction opens so the refusal is decided on one read rather
         * than discovered halfway through the writes.
         *
         * Active is required because this grants forward-looking authority:
         * assigning somebody to a retired branch would create an assignment
         * that authorises nothing and reads, on the page, as though it did.
         * Revoking one is unaffected — a retired branch simply stops appearing
         * in the set anybody sends back.
         */
        if ($desired !== []) {
            $found = Classification::query()
                ->whereIn('id', $desired)
                ->where('is_active', true)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if (count($found) !== count($desired)) {
                throw new InvalidArgumentException('classification_not_found');
            }
        }

        $detached = [];
        $result = DB::transaction(function () use ($actor, $operator, $desired, &$detached): array {
            /*
             * Rows with a null `classification_id` are ignored on both sides.
             *
             * The pivot's classification FK is `nullOnDelete`, so such a row is
             * an inert remnant that grants nothing. Reading it would produce a
             * phantom member of the set; deleting it here would make an
             * unrelated save quietly destroy a historical row.
             */
            $current = DB::table('intake_operator_party')
                ->where('intake_operator_id', $operator->getKey())
                ->whereNotNull('classification_id')
                ->pluck('classification_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $attach = array_values(array_diff($desired, $current));
            $detach = array_values(array_diff($current, $desired));
            sort($attach);
            sort($detach);

            if ($detach !== []) {
                DB::table('intake_operator_party')
                    ->where('intake_operator_id', $operator->getKey())
                    ->whereIn('classification_id', $detach)
                    ->delete();
            }

            foreach ($attach as $classificationId) {
                /*
                 * insertOrIgnore against the (operator, classification) unique
                 * index, the same way the classification-side attach writes, so
                 * a concurrent grant from the other page is absorbed rather
                 * than raising.
                 *
                 * The retired `intake_party_id` is deliberately NOT written.
                 *
                 * `intake_parties` is a read-only compatibility window that
                 * goes in the contract release, and nothing may write a party
                 * column as a source of truth — `IntakePartyOwnershipContractTest`
                 * enforces it. Leaving it null is what a row created after the
                 * consolidation should look like; the legacy
                 * UNIQUE (operator, party) index tolerates several nulls, so an
                 * operator can still hold as many classifications as they are
                 * given.
                 */
                DB::table('intake_operator_party')->insertOrIgnore([
                    'intake_operator_id' => $operator->getKey(),
                    'classification_id' => $classificationId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($attach !== [] || $detach !== []) {
                $this->audit->success('starlink-intake', 'intake.operator.classifications.synced', $actor, [
                    'operator_id' => (int) $operator->getKey(),
                    'user_id' => $operator->user_id,
                    'attached' => $attach,
                    'detached' => $detach,
                    'resulting_count' => count($desired),
                ]);
            }
            $detached = $detach;

            return $desired;
        });

        // A Classification taken away takes its pending requests with it: they
        // stop being this Operator's and are offered to its remaining
        // Operators — never stranded, never handed to anybody in particular.
        $this->releases->release($operator, $detached, RequestOwnershipReleaseService::REASON_ASSIGNMENT_REVOKED, $actor);

        return $result;
    }
}
