<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * POST /api/excel-lab/jobs/{uuid}/cancel
 *
 * Voluntary cancel of an awaiting_confirm job. Marks the job failed
 * with code `cancelled` and unlinks the saved plan + reference. The
 * job row remains for audit headroom.
 */
final class JobCancelController extends Controller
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
            return response()->json([
                'code'    => 'preview_not_available',
                'message' => __('platform.errors.generic'),
            ], 409);
        }

        $this->jobs->markCancelled($job, $actor);

        return (new ExcelJobResource($job->fresh()))->response();
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'code'    => 'job_not_found',
            'message' => __('platform.errors.not_found'),
        ], 404);
    }
}
