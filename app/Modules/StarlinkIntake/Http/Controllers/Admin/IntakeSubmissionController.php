<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkIntake\Exceptions\ActiveActivationWorkflow;
use App\Modules\StarlinkIntake\Exceptions\CompletionAccountNotFound;
use App\Modules\StarlinkIntake\Http\Requests\UpdateIntakeSubmissionRequest;
use App\Modules\StarlinkIntake\Http\Resources\IntakeSubmissionResource;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 *  GET   /api/platform/admin/intake/submissions
 *  PATCH /api/platform/admin/intake/submissions/{id}   (fresh 2FA)
 *
 * Filters: status, type (=device_type), sender (telegram id substring),
 * since, until. Paginated.
 */
final class IntakeSubmissionController extends Controller
{
    public function __construct(
        private readonly SubmissionStatusService $statuses,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        // Validate every filter at the boundary: constrains the enum/date shapes
        // and keeps LIKE metacharacters out of the `sender` substring search
        // (Telegram ids are numeric).
        $request->validate([
            'status' => ['sometimes', Rule::in(IntakeSubmission::STATUSES)],
            'approval_status' => ['sometimes', Rule::in(IntakeSubmission::APPROVAL_STATUSES)],
            'type' => ['sometimes', Rule::in(['mini', 'standard'])],
            'sender' => ['sometimes', 'string', 'max:32', 'regex:/^-?\d+$/'],
            'since' => ['sometimes', 'date_format:Y-m-d'],
            'until' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $q = IntakeSubmission::query()
            ->with(['ownerOperator.user', 'approvedByOperator.user', 'rejectedByOperator.user', 'approvedBySupervisor', 'rejectedBySupervisor', 'activeActivationJob', ...IntakeSubmission::hierarchyEagerLoad()])
            ->orderByDesc('id');

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }
        if ($approvalStatus = $request->query('approval_status')) {
            $q->where('approval_status', $approvalStatus);
        }
        if ($type = $request->query('type')) {
            $q->where('device_type', $type);
        }
        if ($sender = $request->query('sender')) {
            $q->where('sender_telegram_id', 'like', '%'.$sender.'%');
        }
        if ($since = $request->query('since')) {
            $q->whereDate('created_at', '>=', $since);
        }
        if ($until = $request->query('until')) {
            $q->whereDate('created_at', '<=', $until);
        }

        $page = $q->paginate(perPage: 25, page: (int) $request->query('page', '1'));

        return response()->json([
            'items' => IntakeSubmissionResource::collection($page->items()),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    public function update(UpdateIntakeSubmissionRequest $request, int $id): JsonResponse
    {
        $submission = IntakeSubmission::find($id);
        if (! $submission) {
            return response()->json([
                'message' => __('platform.intake.submission_not_found'),
                'code' => 'intake_submission_not_found',
            ], 404);
        }

        $data = $request->validated();

        try {
            $this->statuses->change(
                $request->user(),
                $submission,
                $data['status'] ?? null,
                $data['note'] ?? null,
                array_key_exists('note', $data),
            );
        } catch (ActiveActivationWorkflow) {
            return response()->json([
                'message' => 'لا يمكن إنهاء الطلب أثناء سير التفعيل.',
                'code' => 'intake_activation_workflow_active',
            ], 409);
        } catch (CompletionAccountNotFound) {
            return response()->json([
                'message' => 'لا يوجد حساب مطابق لرقم الحساب في هذا الطلب. تحقّق من الرقم ثم أعد المحاولة؛ لم يُنهَ الطلب.',
                'code' => CompletionAccountNotFound::CODE,
            ], 404);
        }

        return response()->json(['submission' => new IntakeSubmissionResource($submission->fresh(['ownerOperator.user', 'approvedByOperator.user', 'rejectedByOperator.user', 'approvedBySupervisor', 'rejectedBySupervisor', 'activeActivationJob', ...IntakeSubmission::hierarchyEagerLoad()]))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $submission = IntakeSubmission::find($id);
        if (! $submission) {
            return response()->json([
                'message' => __('platform.intake.submission_not_found'),
                'code' => 'intake_submission_not_found',
            ], 404);
        }

        $reference = $submission->reference;
        $submission->delete();

        $this->audit->success('starlink-intake', 'intake.submission.deleted', $request->user(), [
            'submission_id' => $id,
            'reference' => $reference,
        ]);

        return response()->json(['ok' => true]);
    }
}
