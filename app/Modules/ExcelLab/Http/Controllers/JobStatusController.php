<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\ExcelJobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * GET /api/excel-lab/jobs/{uuid}
 *
 * Owner sees their own jobs; non-owner gets 404 (not 403 — we don't
 * leak existence). Admin sees any job, with a cross_user_view audit
 * row written on every traversal.
 */
final class JobStatusController extends Controller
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

        $this->jobs->recordCrossUserAccess($job, $actor, ExcelAuditActions::JOB_CROSS_USER_VIEW);

        return (new ExcelJobResource($job))->response();
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'code'    => 'job_not_found',
            'message' => __('platform.errors.not_found'),
        ], 404);
    }
}
