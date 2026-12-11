<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\InspectionService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * GET /api/excel-lab/jobs/{uuid}/inspection
 *
 * Reads the persisted JSON inspection report and returns it. Same
 * 404-for-non-owner / cross-user-audit semantics as the other
 * job-scoped read endpoints.
 *
 * The response surfaces sheet names and header values — these are the
 * user's own uploaded data, returned to the user who uploaded it. The
 * audit trail still carries only aggregate counts (see
 * `excel-lab.job.inspected` metadata).
 */
final class JobInspectionController extends Controller
{
    public function __construct(
        private readonly ExcelJobService $jobs,
        private readonly InspectionService $inspection,
        private readonly ExcelStorage $storage,
    ) {}

    public function __invoke(Request $request, string $uuid): JsonResponse
    {
        $actor = $request->user();
        $job = ExcelJob::where('uuid', $uuid)->first();
        if ($job === null) {
            return $this->notFound();
        }
        if ($job->format_key !== InspectionService::FORMAT_KEY) {
            return response()->json([
                'code'    => 'not_an_inspection_job',
                'message' => __('platform.errors.generic'),
            ], 409);
        }
        try {
            $this->jobs->assertCanView($job, $actor);
        } catch (RuntimeException) {
            return $this->notFound();
        }

        if ($job->state !== ExcelJob::STATE_READY) {
            return response()->json([
                'code'    => 'inspection_not_ready',
                'message' => __('platform.errors.generic'),
            ], 409);
        }
        if ($job->report_path === null
            || $job->output_expires_at === null
            || !$job->output_expires_at->isFuture()) {
            return response()->json([
                'code'    => 'output_expired',
                'message' => __('platform.errors.generic'),
            ], 410);
        }

        $abs = $this->storage->resolveExisting(
            (string) $job->report_path,
            ExcelStorage::KIND_REPORT,
        );
        if ($abs === null) {
            return response()->json([
                'code'    => 'report_missing',
                'message' => __('platform.errors.not_found'),
            ], 404);
        }

        $payload = json_decode((string) @file_get_contents($abs), true);
        if (!is_array($payload)) {
            return response()->json([
                'code'    => 'report_corrupt',
                'message' => __('platform.errors.generic'),
            ], 500);
        }

        $this->inspection->recordInspectionViewed($job, $actor);

        return response()->json([
            'data' => array_merge(['job_uuid' => $job->uuid], $payload),
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'code'    => 'job_not_found',
            'message' => __('platform.errors.not_found'),
        ], 404);
    }
}
