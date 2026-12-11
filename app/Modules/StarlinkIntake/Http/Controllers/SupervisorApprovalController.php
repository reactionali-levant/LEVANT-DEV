<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ApprovalResult;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The web half of the approval a supervisor already does over Telegram.
 *
 * **It is the same decision, not a second one.** Every write goes through
 * `IntakeApprovalService::approve()` / `::reject()`, which lock the submission,
 * re-check eligibility and refuse anything already handled. So a supervisor
 * tapping the Telegram button while the page is open produces one outcome and
 * one attribution, and the loser is told the request was already decided rather
 * than silently overwriting it. A parallel web implementation would have been
 * the easy thing to write and the thing that eventually disagrees.
 *
 * This is not the Request Center. No state is added, no lifecycle is redesigned,
 * and operator and billing processing are untouched.
 *
 * The classification is resolved from the actor's own assignment on every call.
 * It is never accepted from a query string, a body, or anything the page
 * remembers — a submission outside it answers exactly as one that does not
 * exist.
 *
 * The payload is the minimum needed to decide: what was asked for, by which
 * sender label, when. Not the account inventory, not financial internals, not
 * another classification's counts.
 */
final class SupervisorApprovalController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'assignment_invalid' => 409,
        'identity_unresolved' => 409,
        'submission_not_found' => 404,
        'already_handled' => 409,
        'stale_action' => 409,
        'package_required' => 422,
        'package_not_accepted' => 422,
        'approval_denied' => 403,
        'operational_error' => 422,
    ];

    public function __construct(
        private readonly IntakeApprovalService $approvals,
        private readonly UserAssignmentService $assignments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $context = $this->context($request);
        if (is_string($context)) {
            return $this->fail($context);
        }
        [$classificationId, $supervisor] = $context;

        $filters = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
        ]);
        $status = $filters['status'] ?? IntakeSubmission::APPROVAL_PENDING;

        $submissions = IntakeSubmission::query()
            // Server-side scope. There is no classification parameter to forge.
            ->where('classification_id', $classificationId)
            ->where('approval_status', $status)
            ->orderByDesc('approval_requested_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json([
            'submissions' => $submissions->map(fn (IntakeSubmission $s): array => $this->shape($s))->all(),
            'status' => $status,
            'capabilities' => [
                'can_view_approvals' => true,
                // A supervisor whose compatibility record is missing or
                // deactivated can read its own branch and decide nothing.
                'can_approve' => $supervisor !== null && (bool) $supervisor->is_active,
                'can_reject' => $supervisor !== null && (bool) $supervisor->is_active,
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $context = $this->context($request);
        if (is_string($context)) {
            return $this->fail($context);
        }
        [$classificationId] = $context;

        $submission = IntakeSubmission::query()->find($id);
        // Out of scope answers as missing, so the endpoint cannot be walked to
        // learn how many requests another classification is handling.
        if ($submission === null || (int) $submission->classification_id !== $classificationId) {
            return $this->fail('submission_not_found');
        }

        return response()->json(['submission' => $this->shape($submission, detailed: true)]);
    }

    /**
     * `revision` is the `command_revision` the page showed — required for the
     * same reason it is on the Telegram card.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            // A New Activation's package — see RequestCenterController::approve().
            'package' => ['nullable', Rule::enum(ActivationPackage::class)],
        ]);
        $package = $data['package'] ?? null;

        return $this->decide($request, $id, fn (IntakePartySupervisor $supervisor): ApprovalResult => $package === null
            ? $this->approvals->approveAsFiled($supervisor, $id, (int) $data['revision'])
            : $this->approvals->approveWithPackage($supervisor, $id, (string) $package, (int) $data['revision']));
    }

    /**
     * Reject, with the reason the existing workflow requires.
     *
     * Telegram collects the reason in a follow-up message; the web form has it
     * up front, so it is required by validation and stored through the same
     * service call the bot uses. Same rule, one implementation.
     */
    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);

        return $this->decide($request, $id, function (IntakePartySupervisor $supervisor) use ($id, $data): ApprovalResult {
            // A rejected CONVERSION keeps its reason for the Operators and
            // tells the requester nothing; only a rejected REQUEST writes its
            // reason to the requester.
            $result = $this->approvals->reject($supervisor, $id, (int) $data['revision'], $data['reason']);
            if ($result->status === 'rejected') {
                $this->approvals->saveRejectionReason($supervisor, $id, $data['reason'], (int) $data['revision']);
            }

            return $result;
        });
    }

    // ---- shared -----------------------------------------------------------------------

    /** @param callable(IntakePartySupervisor):ApprovalResult $decision */
    private function decide(Request $request, int $id, callable $decision): JsonResponse
    {
        $context = $this->context($request);
        if (is_string($context)) {
            return $this->fail($context);
        }
        [$classificationId, $supervisor] = $context;

        if ($supervisor === null) {
            // A platform supervisor with no linked compatibility record cannot
            // decide anything: the record's id is what the decision is
            // attributed to, and inventing one would break that attribution.
            return $this->fail('identity_unresolved');
        }

        $submission = IntakeSubmission::query()->find($id);
        if ($submission === null || (int) $submission->classification_id !== $classificationId) {
            return $this->fail('submission_not_found');
        }

        $result = $decision($supervisor);

        return match ($result->status) {
            'approved', 'rejected', 'conversion_rejected', 'prerequisite_failed', 'incomplete_data',
            // The serial decision table's refusals: recoverable, so they come
            // back 200 with a result the SPA words — the submission is still
            // approvable when the condition clears.
            'no_stock', 'serial_not_eligible', 'serial_foreign', 'serial_duplicate', 'serial_in_flight' => response()->json([
                'submission' => $this->shape($result->submission ?? $submission->fresh()),
                'result' => $result->status,
                'refusal' => $result->resolution === null ? null : [
                    'service_status' => $result->resolution->serviceStatus,
                    'notes' => $result->resolution->notes,
                ],
            ]),
            'already_handled' => $this->fail('already_handled'),
            'package_required', 'package_not_accepted' => $this->fail($result->status),
            'stale' => $this->fail('stale_action'),
            'denied' => $this->fail('approval_denied'),
            'not_found' => $this->fail('submission_not_found'),
            default => $this->fail('operational_error'),
        };
    }

    /**
     * The actor's classification and compatibility record, resolved server-side.
     *
     * @return array{0:int,1:?IntakePartySupervisor}|string the failure code on refusal
     */
    private function context(Request $request): array|string
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($actor->isDisabled() || $actor->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
            return 'permission_denied';
        }

        // Fails closed on a missing, duplicated, wrong-level or deactivated
        // assignment rather than widening to "any classification".
        $classificationId = $this->assignments->classificationIdFor($actor);
        if ($classificationId === null) {
            return 'assignment_invalid';
        }

        $supervisor = IntakePartySupervisor::query()
            ->where('user_id', $actor->id)
            ->where('classification_id', $classificationId)
            ->first();

        return [$classificationId, $supervisor];
    }

    /**
     * What a supervisor needs to decide, and nothing else.
     *
     * No account inventory, no financial internals, no Telegram routing
     * configuration, no scope grants, no other classification's counts. The
     * sender is shown by its label, which is what the request was filed under.
     *
     * @return array<string,mixed>
     */
    private function shape(IntakeSubmission $submission, bool $detailed = false): array
    {
        $shape = [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'command' => $submission->command,
            // What an approve/reject must send back as `revision`.
            'command_revision' => (int) $submission->command_revision,
            'identifier_type' => $submission->identifier_type,
            'identifier_value' => $submission->identifier_value,
            'sender_label' => $submission->sender_label,
            'approval_status' => $submission->approval_status,
            'status' => $submission->status,
            'requested_at' => $submission->approval_requested_at?->toIso8601String(),
            'created_at' => $submission->created_at?->toIso8601String(),
        ];

        if ($detailed) {
            $shape += [
                'holder_name' => $submission->holder_name,
                'book_number' => BookNumber::of($submission)->projection(),
                'device_type' => $submission->device_type,
                'entity' => $submission->entity,
                'distribution_place' => $submission->distribution_place,
                'package' => $submission->package,
                'note' => $submission->note,
                'approved_at' => $submission->approved_at?->toIso8601String(),
                'rejected_at' => $submission->rejected_at?->toIso8601String(),
                'rejection_reason' => $submission->rejection_reason,
                // Ids only. Which supervisor record decided it is the fact that
                // matters; the person behind it is a separate lookup.
                'approved_by_supervisor_id' => $submission->approved_by_supervisor_id,
                'rejected_by_supervisor_id' => $submission->rejected_by_supervisor_id,
            ];
        }

        return $shape;
    }

    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code], self::ERROR_STATUS[$code] ?? 422);
    }
}
