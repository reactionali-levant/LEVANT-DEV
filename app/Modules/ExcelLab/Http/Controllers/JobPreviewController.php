<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * GET /api/excel-lab/jobs/{uuid}/preview
 *
 * Returns the saved DiffPlan for a job in `awaiting_confirm`. Same
 * 404-for-non-owner / cross-user-audit semantics as the other
 * read endpoints.
 *
 * The response shape exposes the DiffPlan (per-cell existing / planned
 * + the changed/unchanged counts) but NOT the raw WritePlan — the
 * confirm path replays the plan from disk; the SPA never needs the
 * machine-shape directly.
 */
final class JobPreviewController extends Controller
{
    public function __construct(
        private readonly ExcelJobService $jobs,
        private readonly ExcelStorage $storage,
    ) {}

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
        if ($job->preview_path === null
            || $job->preview_expires_at === null
            || !$job->preview_expires_at->isFuture()) {
            return response()->json([
                'code'    => 'preview_expired',
                'message' => __('platform.errors.generic'),
            ], 410);
        }

        $abs = $this->storage->resolveExisting(
            (string) $job->preview_path,
            ExcelStorage::KIND_PREVIEW,
        );
        if ($abs === null) {
            return response()->json([
                'code'    => 'preview_missing',
                'message' => __('platform.errors.not_found'),
            ], 404);
        }

        $payload = json_decode((string) @file_get_contents($abs), true);
        if (!is_array($payload) || !isset($payload['diff_plan'])) {
            return response()->json([
                'code'    => 'preview_corrupt',
                'message' => __('platform.errors.generic'),
            ], 500);
        }

        $this->jobs->recordPreviewViewed($job, $actor);

        // Cap the entries we ship to the SPA — the diff can be large
        // and the SPA only needs a representative sample plus the
        // counts. Server-side pagination is overkill for v1.
        $entries = (array) ($payload['diff_plan']['entries'] ?? []);
        $cap = 500;
        $sample = array_slice($entries, 0, $cap);

        return response()->json([
            'data' => [
                'job_uuid'          => $job->uuid,
                'sheet'             => (string) ($payload['diff_plan']['sheet'] ?? ''),
                'changed_count'     => (int)    ($payload['diff_plan']['changed_count']   ?? 0),
                'unchanged_count'   => (int)    ($payload['diff_plan']['unchanged_count'] ?? 0),
                'entries'           => $sample,
                'entries_truncated' => count($entries) > $cap,
                'preview_expires_at' => optional($job->preview_expires_at)->toIso8601String(),
            ],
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
