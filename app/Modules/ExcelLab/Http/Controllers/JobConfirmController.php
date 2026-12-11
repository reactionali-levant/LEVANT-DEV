<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * POST /api/excel-lab/jobs/{uuid}/confirm
 *
 * Authorises the saved WritePlan to be executed against the reference
 * workbook. Gated by 2fa.fresh:15 — confirming produces a sensitive
 * artifact (the output XLSX with customer data).
 *
 * Behaviour:
 *   - 404 if the actor cannot see the job (non-owner).
 *   - 410 + `preview_expired` if either (a) the saved preview window
 *     has elapsed while the job was still awaiting_confirm, or (b) the
 *     hourly pruner has already flipped the job to failed/preview_expired.
 *   - 409 + `preview_not_available` if the job is in any OTHER state
 *     than awaiting_confirm (typical cause: the SPA double-submitted
 *     and the previous confirm already ran the pipeline). The response
 *     body carries the current `state` so the SPA can branch — if it's
 *     `ready`, the user's data is already saved and the SPA can simply
 *     re-render the result instead of bothering the user.
 *   - 202 + ExcelJobResource on success; FinalizeExcelJob is dispatched
 *     (synchronous today via `queue.default=sync`).
 */
final class JobConfirmController extends Controller
{
    public function __construct(private readonly ExcelJobService $jobs) {}

    public function __invoke(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        $job = ExcelJob::where('uuid', $uuid)->first();
        if ($job === null) {
            return $this->notFound();
        }
        try {
            $this->jobs->assertCanView($job, $actor);
        } catch (RuntimeException) {
            return $this->notFound();
        }

        if ($job->state !== ExcelJob::STATE_AWAITING_CONFIRM) {
            // Diagnostic: every state-conflict is interesting because the SPA
            // is meant to disable the confirm button while a request is in
            // flight. A burst here usually means a fast double-click or a
            // second tab. Metadata stays scalar — no cell content, no PII.
            Log::warning('excel-lab.confirm.state_conflict', [
                'job_uuid'         => $job->uuid,
                'state'            => $job->state,
                'failure_code'     => $job->failure_code,
                'has_preview_path' => $job->preview_path !== null,
            ]);

            // Pruner-flipped jobs deserve a clearer "expired" signal so the
            // SPA can prompt the user to re-upload (recoverable) instead of
            // implying the previous click duplicated (not recoverable).
            if ($job->state === ExcelJob::STATE_FAILED && $job->failure_code === 'preview_expired') {
                return response()->json([
                    'code'         => 'preview_expired',
                    'message'      => __('platform.errors.generic'),
                    'state'        => $job->state,
                    'failure_code' => $job->failure_code,
                ], 410);
            }

            return response()->json([
                'code'         => 'preview_not_available',
                'message'      => __('platform.errors.generic'),
                'state'        => $job->state,
                'failure_code' => $job->failure_code,
            ], 409);
        }
        if ($job->preview_expires_at === null || !$job->preview_expires_at->isFuture()) {
            return response()->json([
                'code'    => 'preview_expired',
                'message' => __('platform.errors.generic'),
                'state'   => $job->state,
            ], 410);
        }

        $this->jobs->recordConfirm($job, $actor);
        FinalizeExcelJob::dispatch($job->uuid);

        return (new ExcelJobResource($job->fresh()))
            ->response()
            ->setStatusCode(202);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'code'    => 'job_not_found',
            'message' => __('platform.errors.not_found'),
        ], 404);
    }
}
