<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\RequestCenter;

use App\Models\User;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffEligibility;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who this person is, in request terms, and what they may therefore see.
 *
 * The platform has four ways of being involved in a request, and they are not
 * the same thing as the five platform roles. A supervisor decides whether a
 * request may proceed. An operator handles the one assigned to them — an
 * additive assignment, not a role, so an employee or an admin may also be one.
 * Billing activates the account. An admin watches all of it.
 *
 * So the Request Center resolves **views**, not roles, and a person may hold
 * more than one. Each view is established from a server-side fact:
 *
 *   supervisor      role + a usable classification assignment
 *   assigned        an active IntakeOperator row for this user
 *   billing         the activation-processing permission
 *   admin_overview  platform admin
 *
 * A view the actor does not hold is not merely hidden — every query and every
 * action re-derives it, so `?view=admin_overview` grants nothing.
 */
final readonly class RequestCenterService
{
    public const VIEW_ADMIN = 'admin_overview';

    public const VIEW_SUPERVISOR = 'supervisor';

    public const VIEW_ASSIGNED = 'assigned';

    public const VIEW_BILLING = 'billing';

    /**
     * «طلباتي» — the requests this person filed.
     *
     * Held by anyone who has ever filed one, which in practice means a sender.
     * Unlike the other four it confers no authority over anything: it is a
     * window onto rows the actor created, and it carries no action at all.
     */
    public const VIEW_SENDER = 'sender';

    /** Presentation order: the narrowest, most actionable view first. */
    private const ORDER = [self::VIEW_SENDER, self::VIEW_BILLING, self::VIEW_SUPERVISOR, self::VIEW_ASSIGNED, self::VIEW_ADMIN];

    public function __construct(
        private PlatformPermissionService $permissions,
        private UserAssignmentService $assignments,
        private OperatorHierarchyScopeResolver $operatorScope,
        private SupplierHandoffEligibility $handoffs,
    ) {}

    /**
     * Every view this actor genuinely holds, in presentation order.
     *
     * @return list<string>
     */
    public function viewsFor(User $actor): array
    {
        if ($actor->isDisabled()) {
            return [];
        }

        $views = [];
        if ($this->ownsRequests($actor)) {
            $views[] = self::VIEW_SENDER;
        }
        if ($this->billingContext($actor)) {
            $views[] = self::VIEW_BILLING;
        }
        if ($this->supervisorClassificationId($actor) !== null) {
            $views[] = self::VIEW_SUPERVISOR;
        }
        if ($this->activeOperator($actor) !== null) {
            $views[] = self::VIEW_ASSIGNED;
        }
        if ($actor->isAdmin()) {
            $views[] = self::VIEW_ADMIN;
        }

        return array_values(array_intersect(self::ORDER, $views));
    }

    /**
     * The view to serve, given what the client asked for.
     *
     * A request may only name a view the actor already holds; anything else
     * falls back to their first. This is a convenience, not a gate — the query
     * and the action re-derive the actor's authority regardless.
     */
    public function resolveView(User $actor, ?string $requested): ?string
    {
        $held = $this->viewsFor($actor);
        if ($held === []) {
            return null;
        }

        return $requested !== null && in_array($requested, $held, true) ? $requested : $held[0];
    }

    /**
     * Does this actor have requests of their own to look at?
     *
     * The role, not a count. A sender with no requests yet still holds the
     * view — they get an empty list, which is the correct answer and a far
     * better one than "you have no part in requests" the moment before they
     * file their first.
     *
     * Anybody else does not hold it. An admin's own historical requests, if any
     * existed, are visible through the overview; giving them a second view of
     * the same rows would just be two answers to one question.
     */
    public function ownsRequests(User $actor): bool
    {
        return ! $actor->isDisabled() && $actor->role === User::ROLE_SENDER;
    }

    /**
     * The classification a supervisor may act inside, or null.
     *
     * Resolved from the actor's own assignment. Fails closed when that
     * assignment is missing, duplicated, at the wrong level or points at a
     * deactivated record — the same rule the rest of the platform applies.
     */
    public function supervisorClassificationId(User $actor): ?int
    {
        if ($actor->isDisabled() || $actor->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
            return null;
        }

        return $this->assignments->classificationIdFor($actor);
    }

    /**
     * The compatibility record a supervisor's decisions are attributed to.
     *
     * Without it there is nothing to attribute an approval to, and inventing
     * one would detach the history it is supposed to join.
     */
    public function supervisorRecord(User $actor): ?IntakePartySupervisor
    {
        $classificationId = $this->supervisorClassificationId($actor);
        if ($classificationId === null) {
            return null;
        }

        return IntakePartySupervisor::query()
            ->where('user_id', $actor->id)
            ->where('classification_id', $classificationId)
            ->first();
    }

    /**
     * The operator assignment, if this user currently holds an active one.
     *
     * Additive: it says nothing about the platform role and is never inferred
     * from one.
     */
    public function activeOperator(User $actor): ?IntakeOperator
    {
        // The web variant: this person authenticated with a session and two
        // factors, so their Telegram binding is not evidence this question
        // needs. Same single definition of "active operator" as everywhere
        // else — only the identification differs, and it differs by name.
        return $this->operatorScope->operatorFor($actor);
    }

    /**
     * What an Operator may do to one of their own rows — the page's hints; the
     * services decide again under the row lock.
     *
     * Billing owns New Activation outcomes. Other request types remain
     * Operator-owned, and an in-flight activation, a Supervisor's pending
     * decision or an active «إحالة للمورد» masks their controls
     * (`isOperatorActionable()`). A handoff is offered on exactly the rows a
     * status change is, and needs the supplier's destination configured —
     * `SupplierHandoffEligibility`, the rule the Operator bot's button and
     * the creation itself read too.
     *
     * An active handoff can always be withdrawn by the Operator who owns the
     * request — a card that never reached the supplier must not hold it
     * forever.
     *
     * @return array{can_set_status:bool,can_add_note:bool,can_hand_off_to_supplier:bool,can_withdraw_supplier_handoff:bool}
     */
    public function operatorRowCapabilities(IntakeSubmission $submission, bool $supplierReachable): array
    {
        $canAct = $submission->command !== 'new_activation'
            && ! $submission->activeActivationJob()->exists()
            && $submission->isOperatorActionable();

        return [
            'can_set_status' => $canAct,
            'can_add_note' => $submission->command !== 'new_activation',
            'can_hand_off_to_supplier' => $this->handoffs->offerable($submission, $supplierReachable),
            'can_withdraw_supplier_handoff' => $submission->hasActiveSupplierHandoff(),
        ];
    }

    /**
     * Ownership-aware row capabilities for the assigned view, shared by the web
     * Request Center and the Hermes agent read endpoint so neither shows a work
     * action on a request its reader does not own.
     *
     * An unowned (claimable) row offers only «📌 حجز الطلب» — never set-status or
     * note (owner rule 2026-10-22: no work before ownership). An owned row gets
     * the full operator capabilities. These are hints for drawing buttons; the
     * services re-authorise every action under the row lock regardless.
     *
     * @return array<string,bool>
     */
    public function assignedRowCapabilities(IntakeSubmission $submission, bool $supplierReachable): array
    {
        if ($submission->owner_operator_id === null) {
            return [
                'can_claim' => true,
                'can_set_status' => false,
                'can_add_note' => false,
                'can_hand_off_to_supplier' => false,
                'can_withdraw_supplier_handoff' => false,
            ];
        }

        return ['can_claim' => false] + $this->operatorRowCapabilities($submission, $supplierReachable);
    }

    /**
     * The operator's work list as a query — theirs, plus the unowned requests
     * they may claim. Shared verbatim by the web Request Center's assigned view
     * and the Hermes agent read endpoint, so those two cannot drift apart. (The
     * Telegram bot's `/mine` is a separate, narrower list — it restricts even
     * owned rows by status and approval; it is not this query.)
     *
     * - `owner_operator_id === operator` — already theirs (any workable state).
     * - OR unowned, in a classification they hold, pending, approved (or not
     *   needing approval), and not with the supplier — theirs to claim.
     *
     * A New Activation is nobody's here (`operatorWork()`). `$heldIds === []`
     * folds to `[0]` so "no classifications" matches no rows rather than all.
     * Presentation (filters, ordering, pagination) stays at the caller.
     *
     * @param  list<int>  $heldClassificationIds
     * @return Builder<IntakeSubmission>
     */
    public function assignedWorkQuery(IntakeOperator $operator, array $heldClassificationIds): Builder
    {
        return IntakeSubmission::query()
            ->operatorWork()
            ->where(fn ($q) => $q->where('owner_operator_id', $operator->id)
                ->orWhere(fn ($claimable) => $claimable->whereNull('owner_operator_id')
                    ->whereIn('classification_id', $heldClassificationIds === [] ? [0] : $heldClassificationIds)
                    ->where('status', IntakeSubmission::STATUS_PENDING)
                    ->whereIn('approval_status', [IntakeSubmission::APPROVAL_NOT_REQUIRED, IntakeSubmission::APPROVAL_APPROVED])
                    ->whereNotExists(fn ($handoff) => $handoff->selectRaw('1')
                        ->from('intake_supplier_handoffs')
                        ->whereColumn('intake_supplier_handoffs.submission_id', 'intake_submissions.id')
                        ->where('intake_supplier_handoffs.active_slot', 1))));
    }

    /**
     * Whether this actor may process activations at all.
     *
     * The permission, not the role: `billing` holds it, and so may anyone else
     * an administrator has granted it. Nothing here reads `users.role`.
     */
    public function billingContext(User $actor): bool
    {
        return ! $actor->isDisabled()
            && $this->permissions->allows($actor, PlatformPermissionService::ACTIVATIONS_PROCESS);
    }

    /**
     * An activation job this actor may act on, or null.
     *
     * Null for "does not exist" and for "not yours" alike, so the caller cannot
     * tell them apart and neither can anybody probing ids.
     */
    public function billingJobFor(User $actor, int $jobId): ?IntakeActivationJob
    {
        if (! $this->billingContext($actor)) {
            return null;
        }

        return IntakeActivationJob::query()->with('submission')->find($jobId);
    }
}
