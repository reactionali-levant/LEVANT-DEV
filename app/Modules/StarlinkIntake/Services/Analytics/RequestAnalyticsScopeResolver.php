<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Models\User;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;

/**
 * Whose requests a person's dashboard counts, or null for nobody's.
 *
 * ONE identity decides, taken in this order, and the first that applies is
 * the whole answer:
 *
 *   admin       every request                      (Request Center overview)
 *   supervisor  their ONE Classification           (`UserAssignmentService`, via the Request Center)
 *   operator    every Classification they hold     (`OperatorHierarchyScopeResolver`)
 *   sender      the requests they filed            (`IntakeSubmission::scopeFiledBy`)
 *
 * ## Precedence, never a union
 *
 * A Classification Supervisor is exactly one Classification; being
 * multi-Classification is an Operator's shape and nobody else's. The first
 * version unioned the two, so a Supervisor who also held an Operator
 * assignment for another Classification saw that one's requests on their
 * dashboard — a Supervisor turned into a multi-Classification viewer by a
 * second row. The owner ruled that out: the Supervisor identity wins, and the
 * Operator assignment is left exactly as it is. The same reading applies down
 * the list, so an Operator who is also a Sender is an Operator here.
 *
 * Nothing reads a role string to widen anything, and a generic RBAC scope
 * grant confers no request visibility: a Sender's and a Supervisor's reach is
 * their intake assignment, owned by its own flows. A person who is none of the
 * above — Finance, the supplier, an ordinary employee — gets null, and the
 * dashboard omits every request section for them.
 */
final readonly class RequestAnalyticsScopeResolver
{
    public function __construct(
        private RequestCenterService $centre,
        private OperatorHierarchyScopeResolver $operatorScope,
    ) {}

    public function for(User $user): ?RequestAnalyticsScope
    {
        if ($user->isDisabled()) {
            return null;
        }

        if ($user->isAdmin()) {
            return new RequestAnalyticsScope(global: true, includesApprovals: true);
        }

        $supervised = $this->centre->supervisorClassificationId($user);
        if ($supervised !== null) {
            return new RequestAnalyticsScope(
                global: false,
                classificationIds: [$supervised],
                includesApprovals: true,
                supervisedClassificationId: $supervised,
            );
        }

        /*
         * `heldClassificationIdsFor()`, the workload reading: a request sitting
         * in a branch retired last week is still this Operator's to close, and
         * dropping it from their numbers would hide work that is still in their
         * queue. A REVOKED assignment is gone from both readings. An Operator
         * row holding no Classification confers nothing, so the next identity
         * is asked instead.
         */
        $operated = $this->centre->activeOperator($user) === null
            ? []
            : array_values(array_unique(array_map('intval', $this->operatorScope->heldClassificationIdsFor($user))));
        if ($operated !== []) {
            sort($operated);

            return new RequestAnalyticsScope(
                global: false,
                classificationIds: $operated,
                operatorUserId: (int) $user->getKey(),
            );
        }

        return $this->centre->ownsRequests($user)
            ? new RequestAnalyticsScope(global: false, filer: $user)
            : null;
    }
}
