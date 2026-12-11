<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Data\ActivationProcessResult;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Exceptions\ActiveActivationWorkflow;
use App\Modules\StarlinkIntake\Exceptions\AlreadyFinalised;
use App\Modules\StarlinkIntake\Exceptions\CompletionAccountNotFound;
use App\Modules\StarlinkIntake\Exceptions\SubmissionNotActionable;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationCompletionNotifier;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\ApprovalResult;
use App\Modules\StarlinkIntake\Services\Claim\RequestClaimService;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestStatusNotifier;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterProjector;
use App\Modules\StarlinkIntake\Services\RequestCenter\RequestCenterService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One Request Center, four ways of being involved in a request.
 *
 * This is a presentation and application layer over the existing intake
 * domain. It adds no request model, no status and no lifecycle: approvals go
 * through `IntakeApprovalService`, operator work through
 * `SubmissionStatusService`, activation through `ActivationWorkflowService` —
 * the same services the Telegram bots call. A second implementation of any of
 * them would be the thing that eventually disagrees with the first.
 *
 * The view is resolved from server-side facts on every request. A `view`
 * parameter may only name something the actor already holds, and even then the
 * query and the action re-derive the authority behind it, so the parameter
 * grants nothing.
 */
final class RequestCenterController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'no_view' => 403,
        'assignment_invalid' => 409,
        'identity_unresolved' => 409,
        'request_not_found' => 404,
        // «📌 حجز الطلب» (2026-10-22): another Operator claimed it first, or it
        // is no longer an Operator's to claim (finished, or with its Supervisor).
        'request_already_claimed' => 409,
        'request_not_claimable' => 409,
        'already_handled' => 409,
        'invalid_state' => 409,
        // A lifecycle «تم» whose request names no account. The request is
        // untouched and still pending; see `CompletionAccountNotFound`.
        'account_not_matched' => 404,
        'reason_required' => 422,
        'stale_action' => 409,
        'package_required' => 422,
        'package_not_accepted' => 422,
        'conflict' => 409,
        'operational_error' => 422,
        // The request was already finished, by the other surface or by a second
        // press of the same button. Not an error the operator caused.
        'state_conflict' => 409,
        // A status this surface does not offer — today, only a revert to
        // pending. See `updateAssigned()` for why.
        'invalid_status' => 422,
    ];

    private const PER_PAGE = 25;

    public function __construct(
        private readonly RequestCenterService $centre,
        private readonly RequestCenterProjector $projector,
        private readonly IntakeApprovalService $approvals,
        private readonly SubmissionStatusService $statuses,
        private readonly ActivationWorkflowService $activations,
        private readonly ActivationCompletionNotifier $notifications,
        private readonly CommandRegistry $registry,
        private readonly RequestCompletionService $completions,
        private readonly RequestStatusNotifier $requesterNotices,
        private readonly SupplierHandoffService $handoffs,
        private readonly RequestClaimService $claims,
        private readonly OperatorHierarchyScopeResolver $operatorScope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $view = $this->centre->resolveView($actor, $this->requestedView($request));
        if ($view === null) {
            // Not "an empty list" — this person has no part in requests at all,
            // and saying so is more useful than an empty table.
            return $this->fail('no_view');
        }

        $filters = $request->validate([
            'view' => ['nullable', 'string', 'max:32'],
            // One source for the whole set, so a type added to the platform is
            // filterable the day it exists rather than the day somebody
            // remembers this line. Four lists below name the same constant.
            'type' => ['nullable', Rule::in($this->registry->keys())],
            'status' => ['nullable', 'string', 'max:32'],
            'reference' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return match ($view) {
            RequestCenterService::VIEW_SENDER => $this->senderIndex($actor, $filters),
            RequestCenterService::VIEW_BILLING => $this->billingIndex($actor, $filters),
            RequestCenterService::VIEW_SUPERVISOR => $this->supervisorIndex($actor, $filters),
            RequestCenterService::VIEW_ASSIGNED => $this->assignedIndex($actor, $filters),
            default => $this->adminIndex($actor, $filters),
        };
    }

    // ---- views -----------------------------------------------------------------------

    /**
     * «طلباتي» — the requests this person filed, from either surface.
     *
     * Ownership is `IntakeSubmission::scopeFiledBy()`, which the dashboard
     * reads too; it explains the attribution-rollout fallback.
     *
     * @param  array<string,mixed>  $filters
     */
    private function senderIndex(User $actor, array $filters): JsonResponse
    {
        $page = IntakeSubmission::query()
            ->with('distributionPlace:id,public_code')
            ->filedBy($actor)
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['type']), fn ($q) => $q->where('command', $filters['type']))
            ->when(isset($filters['reference']), fn ($q) => $q->where('reference', 'like', '%'.$filters['reference'].'%'))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters['page'] ?? 1);

        return $this->payload(
            RequestCenterService::VIEW_SENDER,
            'request_center_title_sender',
            $actor,
            // No capabilities, at page level or row level. A sender files a
            // request and then waits; there is nothing here for them to press.
            array_map(fn (IntakeSubmission $s): array => $this->projector->forSender($s), $page->items()),
            $page->total(), $page->currentPage(), $page->lastPage(),
            ['can_view' => true],
            [
                'status' => IntakeSubmission::STATUSES,
                'type' => $this->registry->keys(),
            ],
        );
    }

    /** @param array<string,mixed> $filters */
    private function billingIndex(User $actor, array $filters): JsonResponse
    {
        $query = IntakeActivationJob::query()->with('submission')
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['reference']), fn ($q) => $q->whereHas(
                'submission', fn ($s) => $s->where('reference', 'like', '%'.$filters['reference'].'%'),
            ))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->orderByDesc('id');

        $page = $query->paginate(self::PER_PAGE, ['*'], 'page', $filters['page'] ?? 1);

        return $this->payload(
            RequestCenterService::VIEW_BILLING,
            'request_center_title_billing',
            $actor,
            array_map(
                fn (IntakeActivationJob $job): array => $this->projector->forBilling($job, $this->billingRowCapabilities($job)),
                $page->items(),
            ),
            $page->total(),
            $page->currentPage(),
            $page->lastPage(),
            ['can_view' => true, 'can_complete_activation' => true, 'can_fail_activation' => true],
            // The job status is the only axis worth filtering; there is no
            // classification, entity or account filter to offer, by design.
            ['status' => array_map(fn (ActivationStatus $s): string => $s->value, ActivationStatus::cases())],
        );
    }

    /** @param array<string,mixed> $filters */
    private function supervisorIndex(User $actor, array $filters): JsonResponse
    {
        $classificationId = $this->centre->supervisorClassificationId($actor);
        if ($classificationId === null) {
            return $this->fail('assignment_invalid');
        }
        $record = $this->centre->supervisorRecord($actor);
        $canDecide = $record !== null && (bool) $record->is_active;

        $page = IntakeSubmission::query()
            // Server-side scope. There is no classification parameter to forge.
            ->where('classification_id', $classificationId)
            ->when(isset($filters['status']), fn ($q) => $q->where('approval_status', $filters['status']))
            ->when(! isset($filters['status']), fn ($q) => $q->where('approval_status', IntakeSubmission::APPROVAL_PENDING))
            ->when(isset($filters['type']), fn ($q) => $q->where('command', $filters['type']))
            ->when(isset($filters['reference']), fn ($q) => $q->where('reference', 'like', '%'.$filters['reference'].'%'))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters['page'] ?? 1);

        return $this->payload(
            RequestCenterService::VIEW_SUPERVISOR,
            'request_center_title_supervisor',
            $actor,
            array_map(function (IntakeSubmission $s) use ($canDecide, $record, $actor): array {
                $pending = $s->status === IntakeSubmission::STATUS_PENDING
                    && $s->approval_status === IntakeSubmission::APPROVAL_PENDING;
                // The same authority the transaction asks, so a button is
                // offered only where pressing it can succeed — a Supervisor's
                // own direct request, or a conversion they made, shows none.
                $decidable = $canDecide && $pending && $this->approvals->supervisorCanApprove($record, $s);

                return $this->projector->forSupervisor($s, [
                    'can_approve' => $decidable,
                    'can_reject' => $decidable,
                    // Their OWN New Activation, still waiting for the package
                    // they must choose — the way back to it after leaving the
                    // filing page. A hint only: the commit re-derives all of it.
                    'can_choose_activation_package' => $pending
                        && $this->registry->approvalSelectsPackage((string) $s->command)
                        && (int) $s->created_by_user_id === (int) $actor->getKey(),
                ]);
            }, $page->items()),
            $page->total(), $page->currentPage(), $page->lastPage(),
            ['can_view' => true, 'can_approve' => $canDecide, 'can_reject' => $canDecide],
            [
                'status' => IntakeSubmission::APPROVAL_STATUSES,
                'type' => $this->registry->keys(),
            ],
            $canDecide ? null : 'supervisor_identity_incomplete',
        );
    }

    /** @param array<string,mixed> $filters */
    private function assignedIndex(User $actor, array $filters): JsonResponse
    {
        $operator = $this->centre->activeOperator($actor);
        if ($operator === null) {
            return $this->fail('permission_denied');
        }

        $held = $this->operatorScope->heldClassificationIdsFor($actor);
        // `/mine` in the bot and this list mean the same scoping — theirs, plus
        // the unowned requests they may claim. Defined once in
        // RequestCenterService::assignedWorkQuery so the agent read endpoint
        // cannot drift from it; presentation (filters, order, paging) stays here.
        $page = $this->centre->assignedWorkQuery($operator, $held)
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['type']), fn ($q) => $q->where('command', $filters['type']))
            ->when(isset($filters['reference']), fn ($q) => $q->where('reference', 'like', '%'.$filters['reference'].'%'))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters['page'] ?? 1);
        $supplierReachable = $this->handoffs->supplierDestinationReady();

        return $this->payload(
            RequestCenterService::VIEW_ASSIGNED,
            'request_center_title_assigned',
            $actor,
            array_map(fn (IntakeSubmission $s): array => $this->projector->forOperator(
                $s,
                $this->assignedRowCapabilities($s, $supplierReachable),
            ), $page->items()),
            $page->total(), $page->currentPage(), $page->lastPage(),
            ['can_view' => true, 'can_set_status' => true, 'can_add_note' => true, 'can_hand_off_to_supplier' => $supplierReachable],
            [
                'status' => IntakeSubmission::STATUSES,
                'type' => array_values(array_filter($this->registry->keys(), IntakeSubmission::isOperatorWork(...))),
            ],
        );
    }

    /** @param array<string,mixed> $filters */
    private function adminIndex(User $actor, array $filters): JsonResponse
    {
        $page = IntakeSubmission::query()->with('classification:id,name')
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['type']), fn ($q) => $q->where('command', $filters['type']))
            ->when(isset($filters['reference']), fn ($q) => $q->where('reference', 'like', '%'.$filters['reference'].'%'))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $filters['page'] ?? 1);

        return $this->payload(
            RequestCenterService::VIEW_ADMIN,
            'request_center_title_admin',
            $actor,
            // Read-only. Seeing everything is not a reason to be able to do
            // everything: processing belongs to whoever holds the operational
            // identity, and an admin who is also an operator gets that through
            // the assigned view, not this one.
            array_map(fn (IntakeSubmission $s): array => $this->projector->forAdmin($s, []), $page->items()),
            $page->total(), $page->currentPage(), $page->lastPage(),
            ['can_view' => true],
            [
                'status' => IntakeSubmission::STATUSES,
                'type' => $this->registry->keys(),
            ],
        );
    }

    // ---- actions ----------------------------------------------------------------------

    /**
     * `revision` is the `command_revision` the row showed. Required, like the
     * revision on the Telegram card: an Operator may convert the request
     * between the page loading and the press, and the decision must be about
     * the request the Supervisor read.
     *
     * `package` is the Supervisor's choice for a New Activation — approving one
     * IS choosing its package, the same `approveWithPackage()` the bot's
     * package keyboard calls. Which requests need one is the service's rule,
     * not this controller's: it refuses a New Activation without a package
     * (`package_required`) and a package on anything else
     * (`package_not_accepted`).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'package' => ['nullable', Rule::enum(ActivationPackage::class)],
        ]);
        $package = $data['package'] ?? null;

        return $this->decide($request, $id, fn ($record) => $package === null
            ? $this->approvals->approveAsFiled($record, $id, (int) $data['revision'])
            : $this->approvals->approveWithPackage($record, $id, (string) $package, (int) $data['revision']));
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);

        return $this->decide($request, $id, function ($record) use ($id, $data) {
            // A rejected CONVERSION keeps its reason for the Operators and
            // tells the requester nothing; only a rejected REQUEST writes its
            // reason to the requester.
            $result = $this->approvals->reject($record, $id, (int) $data['revision'], $data['reason']);
            if ($result->status === 'rejected') {
                $this->approvals->saveRejectionReason($record, $id, $data['reason'], (int) $data['revision']);
            }

            return $result;
        });
    }

    /**
     * «📌 حجز الطلب» on the web: the same claim the bot's button makes
     * (`RequestClaimService`), so the two surfaces race fairly — the first
     * claimant wins, under the row lock, and the other Operators' Telegram
     * cards are retired after it. Answers the claimed row with the claimant's
     * capabilities. Not visible to this Operator answers `request_not_found`,
     * like every other refusal here that must not confirm a request exists.
     */
    public function claim(Request $request, int $id): JsonResponse
    {
        $actor = $this->actor($request);
        $operator = $this->centre->activeOperator($actor);
        if ($operator === null) {
            return $this->fail('permission_denied');
        }

        ['outcome' => $outcome, 'submission' => $submission] = $this->claims->claim($operator, $id);

        return match ($outcome) {
            RequestClaimService::CLAIMED, RequestClaimService::ALREADY_YOURS => response()->json([
                'request' => $this->projector->forOperator(
                    $submission,
                    $this->assignedRowCapabilities($submission, $this->handoffs->supplierDestinationReady()),
                ),
            ]),
            RequestClaimService::TAKEN => $this->fail('request_already_claimed'),
            RequestClaimService::NOT_CLAIMABLE => $this->fail('request_not_claimable'),
            default => $this->fail('request_not_found'),
        };
    }

    /**
     * An Operator's row: an unowned one may only be claimed — no work action
     * before ownership — and one of theirs carries what they may do with it.
     *
     * @return array<string,bool>
     */
    private function assignedRowCapabilities(IntakeSubmission $submission, bool $supplierReachable): array
    {
        // The ownership masking now lives on the service so the Hermes agent
        // read endpoint shares exactly this rule — no work action on a row the
        // reader does not own.
        return $this->centre->assignedRowCapabilities($submission, $supplierReachable);
    }

    /** Operator status change and note, through the service the bot uses. */
    public function updateAssigned(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(IntakeSubmission::STATUSES)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $actor = $this->actor($request);
        $operator = $this->centre->activeOperator($actor);
        if ($operator === null) {
            return $this->fail('permission_denied');
        }

        $submission = IntakeSubmission::query()->operatorWork()->find($id);
        if ($submission === null || (int) $submission->owner_operator_id !== $operator->id) {
            return $this->fail('request_not_found');
        }

        $status = $data['status'] ?? null;

        /*
         * Re-opening a finished request is not an action this surface offers.
         *
         * The bot never offered it either — its keyboard is done/not-done — and
         * a completed lifecycle request that goes back to pending could run its
         * effects a second time: another service_status write, another
         * data-entry task, another message to the requester.
         */
        if ($status === IntakeSubmission::STATUS_PENDING) {
            return $this->fail('invalid_status');
        }

        try {
            $updated = $status === IntakeSubmission::STATUS_DONE
                && RequestLifecycleEffect::forCommand((string) $submission->command) !== null
                ? $this->completeThroughLifecycle($operator, $submission)
                : $this->changeStatusDirectly($actor, $submission, $status, $data);
        } catch (ActiveActivationWorkflow) {
            return $this->fail('invalid_state');
        } catch (SubmissionNotActionable) {
            // Waiting on its Supervisor — for approval or for a decision on a
            // type conversion. Nothing changed.
            return $this->fail('state_conflict');
        } catch (CompletionAccountNotFound) {
            // The request's number names no account, so the lifecycle change
            // had nowhere to land. Nothing changed and the request is still
            // pending — `not_done` remains available to the operator.
            return $this->fail(CompletionAccountNotFound::CODE);
        } catch (AuthorizationException) {
            return $this->fail('permission_denied');
        } catch (AlreadyFinalised) {
            return $this->fail('state_conflict');
        }

        // A note sent alongside a lifecycle completion is still the requester's
        // note, written through the ordinary writer after the effects have run.
        if ($status === IntakeSubmission::STATUS_DONE && array_key_exists('note', $data)
            && RequestLifecycleEffect::forCommand((string) $submission->command) !== null) {
            try {
                $updated = $this->statuses->change($actor, $updated, null, $data['note'] ?? null, true);
                $this->requesterNotices->noteAdded($updated);
            } catch (AuthorizationException) {
                return $this->fail('permission_denied');
            }
        }

        $fresh = $updated->fresh();

        return response()->json([
            'request' => $this->projector->forOperator(
                $fresh,
                $this->centre->operatorRowCapabilities($fresh, $this->handoffs->supplierDestinationReady()),
            ),
        ]);
    }

    /**
     * The canonical completion, reached from the page instead of only the bot.
     *
     * Everything a stop, temporary stop or reactivation carries happens here —
     * the service_status transition, the data-entry work item, the requester's
     * notification and the completion audit row — because it is the same method
     * the bot's «إنهاء» calls. Before this, the page wrote `status = done` and
     * nothing else, so an operator believed they had stopped a device that was
     * still running.
     *
     * @throws AlreadyFinalised when there was nothing left to finish
     */
    private function completeThroughLifecycle(IntakeOperator $operator, IntakeSubmission $submission): IntakeSubmission
    {
        $outcome = $this->completions->complete($operator, $submission);
        if ($outcome === null) {
            // Either somebody finished it first, or this operator may not —
            // the same answer for both, decided under the service's own lock.
            throw new AlreadyFinalised;
        }

        return $outcome->submission;
    }

    /**
     * Fault, password change, and every refusal.
     *
     * These carry no account effect: the request finishes and the person who
     * asked is told. The telling is what the web never did — the same
     * notification the bot has always sent, through one definition.
     *
     * @param  array<string,mixed>  $data
     */
    private function changeStatusDirectly(
        User $actor,
        IntakeSubmission $submission,
        ?string $status,
        array $data,
    ): IntakeSubmission {
        $updated = $this->statuses->change(
            $actor,
            $submission,
            $status,
            $data['note'] ?? null,
            array_key_exists('note', $data),
        );

        if ($status !== null) {
            $this->requesterNotices->statusChanged($updated);
        }
        if (array_key_exists('note', $data)) {
            $this->requesterNotices->noteAdded($updated);
        }

        return $updated;
    }

    public function completeActivation(Request $request, int $jobId): JsonResponse
    {
        return $this->activationOutcome(
            $request,
            $jobId,
            fn (User $actor) => $this->activations->activateForUser($actor, $jobId),
            success: true,
        );
    }

    public function failActivation(Request $request, int $jobId): JsonResponse
    {
        // Required here as well as in the service, so an empty reason never
        // reaches a transaction that would have to roll back.
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->activationOutcome(
            $request,
            $jobId,
            fn (User $actor) => $this->activations->failForUser($actor, $jobId, $data['reason']),
            success: false,
        );
    }

    // ---- plumbing ---------------------------------------------------------------------

    /** @param callable(User):ActivationProcessResult $work */
    private function activationOutcome(Request $request, int $jobId, callable $work, bool $success): JsonResponse
    {
        $actor = $this->actor($request);
        $job = $this->centre->billingJobFor($actor, $jobId);
        if ($job === null) {
            return $this->fail('request_not_found');
        }

        $result = $work($actor);

        // Notification after the commit, and only for the caller who actually
        // moved the state — the same rule the Telegram handler follows, so a
        // replay never re-notifies a sender.
        if ($result->newlyProcessed && $result->job !== null) {
            $success
                ? $this->notifications->success($result->job)
                : $this->notifications->failure($result->job);
        }

        return match ($result->status) {
            'activated', 'failed' => response()->json([
                'request' => $this->projector->forBilling(
                    ($result->job ?? $job)->fresh()->load('submission'),
                    $this->billingRowCapabilities(($result->job ?? $job)->fresh()),
                ),
                'result' => $result->status,
            ]),
            'already_processed' => $this->fail('already_handled'),
            'failure_prompt_active' => $this->fail('conflict'),
            'invalid_state', 'invalid_relationship', 'dispatch_incomplete' => $this->fail('invalid_state'),
            'invalid_reason' => $this->fail('reason_required'),
            'unauthorized' => $this->fail('permission_denied'),
            'invalid' => $this->fail('request_not_found'),
            default => $this->fail('operational_error'),
        };
    }

    /**
     * Approve or reject, through the same service and the same compatibility
     * record the Telegram button uses.
     *
     * @param  callable(IntakePartySupervisor):ApprovalResult  $decision
     */
    private function decide(Request $request, int $id, callable $decision): JsonResponse
    {
        $actor = $this->actor($request);
        $classificationId = $this->centre->supervisorClassificationId($actor);
        if ($classificationId === null) {
            return $this->fail('assignment_invalid');
        }

        $record = $this->centre->supervisorRecord($actor);
        if ($record === null) {
            // Nothing to attribute the decision to. Inventing a record here
            // would detach it from the history it belongs to.
            return $this->fail('identity_unresolved');
        }

        $submission = IntakeSubmission::query()->find($id);
        if ($submission === null || (int) $submission->classification_id !== $classificationId) {
            return $this->fail('request_not_found');
        }

        $result = $decision($record);

        return match ($result->status) {
            'approved', 'rejected', 'conversion_rejected', 'prerequisite_failed', 'incomplete_data',
            // The serial decision table's refusals are recoverable — stock
            // arrives, a status changes — so the request stays approvable and
            // the page words the result, as the approvals API always has.
            'no_stock', 'serial_not_eligible', 'serial_foreign', 'serial_duplicate', 'serial_in_flight' => response()->json([
                'request' => $this->projector->forSupervisor(
                    ($result->submission ?? $submission)->fresh(),
                    ['can_approve' => false, 'can_reject' => false],
                ),
                'result' => $result->status,
                'refusal' => $result->resolution === null ? null : [
                    'service_status' => $result->resolution->serviceStatus,
                    'notes' => $result->resolution->notes,
                ],
            ]),
            'package_required', 'package_not_accepted' => $this->fail($result->status),
            'already_handled' => $this->fail('already_handled'),
            // The request was converted since the page drew it. Not a scope
            // refusal: reload, and decide the request as it now is.
            'stale' => $this->fail('stale_action'),
            'denied' => $this->fail('permission_denied'),
            'not_found' => $this->fail('request_not_found'),
            default => $this->fail('operational_error'),
        };
    }

    /** @return array<string,bool> */
    private function billingRowCapabilities(IntakeActivationJob $job): array
    {
        // Only work that is genuinely awaiting a decision is actionable. A job
        // already activated, failed or cancelled shows its outcome and no
        // buttons — and the service refuses it regardless.
        $actionable = in_array($job->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true);

        return ['can_complete_activation' => $actionable, 'can_fail_activation' => $actionable];
    }

    /**
     * The one response shape, whatever the view.
     *
     * @param  list<array<string,mixed>>  $items
     * @param  array<string,bool>  $capabilities
     * @param  array<string,list<string>>  $filters
     */
    private function payload(
        string $mode,
        string $title,
        User $actor,
        array $items,
        int $total,
        int $page,
        int $lastPage,
        array $capabilities,
        array $filters,
        ?string $notice = null,
    ): JsonResponse {
        return response()->json([
            'mode' => $mode,
            // An i18n key. The Arabic strings live in the SPA beside every
            // other label rather than splitting the translation surface.
            'title' => $title,
            'views' => array_map(fn (string $view): array => [
                'key' => $view,
                'label' => 'request_center_view_'.$view,
            ], $this->centre->viewsFor($actor)),
            'filters' => $filters,
            'capabilities' => $capabilities,
            'items' => $items,
            'meta' => ['total' => $total, 'page' => $page, 'last_page' => $lastPage, 'per_page' => self::PER_PAGE],
            'notice' => $notice,
        ]);
    }

    private function requestedView(Request $request): ?string
    {
        $view = $request->query('view');

        return is_string($view) && $view !== '' ? $view : null;
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code], self::ERROR_STATUS[$code] ?? 422);
    }
}
