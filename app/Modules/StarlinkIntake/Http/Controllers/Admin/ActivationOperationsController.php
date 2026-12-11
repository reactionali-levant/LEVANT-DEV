<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Http\Requests\ReconcileActivationDeliveryRequest;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Services\ActivationInventoryReadinessService;
use App\Modules\StarlinkIntake\Services\ActivationOperationsQueryService;
use App\Modules\StarlinkIntake\Services\ActivationReconciliationService;
use App\Modules\StarlinkIntake\Services\ActivationRecoveryService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class ActivationOperationsController extends Controller
{
    public function __construct(
        private readonly ActivationOperationsQueryService $queries,
        private readonly ActivationInventoryReadinessService $inventory,
        private readonly ActivationRecoveryService $recovery,
        private readonly ActivationReconciliationService $reconciliation,
        private readonly PlatformPermissionService $permissions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->viewActor($request);
        if ($actor === null) {
            return response()->json(['code' => 'forbidden'], 403);
        }
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(['waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed', 'activated', 'failed', 'cancelled'])],
            'classification_id' => ['nullable', 'integer', 'min:1'],
            'device_type' => ['nullable', Rule::in(['standard', 'mini'])],
            'package' => ['nullable', Rule::in(['100gb', 'unlimited'])],
            'delivery_status' => ['nullable', Rule::in(['pending', 'sending', 'sent', 'failed', 'uncertain'])],
            'allocation_status' => ['nullable', Rule::in(['available', 'reserved', 'activated', 'disabled'])],
            'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $page = $this->queries->paginate($filters);

        return response()->json([
            'items' => collect($page->items())->map(fn ($job) => $this->queries->row($job)),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function inventoryReadiness(Request $request): JsonResponse
    {
        if ($this->viewActor($request) === null) {
            return response()->json(['code' => 'forbidden'], 403);
        }

        return response()->json($this->inventory->report());
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $actor = $this->viewActor($request);
        if ($actor === null) {
            return response()->json(['code' => 'forbidden'], 403);
        }
        $detail = $this->queries->detail($id, $actor);

        return $detail === null ? response()->json(['code' => 'activation_job_not_found'], 404) : response()->json($detail);
    }

    public function recoverAllocation(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->denyUnlessRecover($request, $id)) {
            return $denied;
        }

        return $this->result(fn () => $this->recovery->recoverWaiting($id, false, $request->user()), $request->user(), $id);
    }

    public function retryDelivery(Request $request, int $id, string $destination): JsonResponse
    {
        if ($denied = $this->denyUnlessRecover($request, $id)) {
            return $denied;
        }
        if (! in_array($destination, ['activation', 'billing'], true)) {
            return response()->json(['code' => 'delivery_not_found'], 404);
        }

        return $this->result(fn () => $this->recovery->retryDispatch($id, $destination, false, $request->user()), $request->user(), $id);
    }

    public function retryCompletion(Request $request, int $id, int $delivery): JsonResponse
    {
        if ($denied = $this->denyUnlessRecover($request, $id)) {
            return $denied;
        }
        $row = IntakeActivationCompletionDelivery::query()->whereKey($delivery)->where('activation_job_id', $id)->first();
        if ($row === null) {
            return response()->json(['code' => 'completion_delivery_not_found'], 404);
        }

        return $this->result(fn () => $this->recovery->retryCompletion($row->id, false, $request->user()), $request->user(), $id);
    }

    public function reconcileCompletion(ReconcileActivationDeliveryRequest $request, int $id, int $delivery): JsonResponse
    {
        if ($denied = $this->denyUnlessRecover($request, $id)) {
            return $denied;
        }
        $data = $request->validated();
        try {
            $result = $this->reconciliation->reconcileCompletion(
                $request->user(), $delivery, $id, $data['decision'], $data['evidence_note'],
                $data['telegram_chat_id'], $data['telegram_topic_id'] ?? null, $data['telegram_message_id'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => $e->getMessage()], $e->getMessage() === 'permission_denied' ? 403 : 422);
        }

        return $this->resultResponse($result->status, $result->jobId, $id);
    }

    public function recoverPrompt(Request $request, int $id, int $prompt): JsonResponse
    {
        if ($denied = $this->denyUnlessRecover($request, $id)) {
            return $denied;
        }
        $row = IntakeActivationFailurePrompt::query()->whereKey($prompt)->where('activation_job_id', $id)->first();
        if ($row === null) {
            return response()->json(['code' => 'failure_prompt_not_found'], 404);
        }

        return $this->result(fn () => $this->recovery->recoverExpiredPrompt($row->id, false, $request->user()), $request->user(), $id);
    }

    public function reconcile(ReconcileActivationDeliveryRequest $request, int $id, int $delivery): JsonResponse
    {
        if ($denied = $this->denyUnlessRecover($request, $id)) {
            return $denied;
        }
        $data = $request->validated();
        try {
            $result = $this->reconciliation->reconcile(
                $request->user(), $delivery, $id, $data['decision'], $data['evidence_note'],
                $data['telegram_chat_id'], $data['telegram_topic_id'] ?? null, $data['telegram_message_id'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => $e->getMessage()], $e->getMessage() === 'permission_denied' ? 403 : 422);
        }

        return $this->resultResponse($result->status, $result->jobId, $id);
    }

    private function denyUnlessRecover(Request $request, ?int $jobId): ?JsonResponse
    {
        $actor = User::query()->find($request->user()?->id);
        if ($actor !== null && $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::ACTIVATIONS_RECOVER)) {
            return null;
        }
        if ($actor !== null) {
            $this->recovery->auditManualDenial($actor, $jobId);
        }

        return response()->json(['code' => 'permission_denied'], 403);
    }

    private function viewActor(Request $request): ?User
    {
        $actor = User::query()->find($request->user()?->id);

        return $actor !== null && $this->permissions->allows($actor, PlatformPermissionService::ACTIVATIONS_VIEW) ? $actor : null;
    }

    private function result(callable $operation, User $actor, ?int $jobId): JsonResponse
    {
        try {
            $result = $operation();
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === 'permission_denied') {
                $this->recovery->auditManualDenial($actor, $jobId);
            }

            return response()->json(['code' => $e->getMessage()], 403);
        }

        return $this->resultResponse($result->status, $result->jobId);
    }

    private function resultResponse(string $status, ?int $jobId, ?int $expectedJob = null): JsonResponse
    {
        if ($expectedJob !== null && $jobId !== null && $jobId !== $expectedJob) {
            return response()->json(['code' => 'resource_mismatch'], 409);
        }
        $http = match ($status) {
            'not_found' => 404,
            'state_conflict', 'context_conflict', 'not_eligible', 'retry_deferred_or_exhausted' => 409,
            'disabled' => 409,
            default => 200,
        };

        return response()->json(['status' => $status, 'job_id' => $jobId], $http);
    }
}
