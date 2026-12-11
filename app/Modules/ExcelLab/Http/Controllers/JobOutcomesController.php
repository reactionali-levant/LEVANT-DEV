<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\ExcelJobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * GET /api/excel-lab/jobs/{uuid}/outcomes
 *
 * Returns a per-status breakdown of the records the matcher processed.
 * Each bucket carries:
 *   count     — total records with that status
 *   sample    — first N (record_index, detail_code) pairs, capped to
 *               keep the response small even on 50k-record jobs
 *
 * The shape deliberately surfaces ONLY:
 *   - record_index (an integer, 0-based, never the row content)
 *   - detail_code  (an allow-listed machine string like 'acc_mismatch')
 *
 * Raw cell values, customer identifiers, and matched row numbers stay
 * server-side — neither the audit log nor this endpoint expose them.
 */
final class JobOutcomesController extends Controller
{
    private const SAMPLE_PER_STATUS = 50;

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

        $statuses = [
            ExcelJobOutcome::STATUS_MATCHED,
            ExcelJobOutcome::STATUS_UNMATCHED,
            ExcelJobOutcome::STATUS_AMBIGUOUS,
            ExcelJobOutcome::STATUS_CONFLICT,
            ExcelJobOutcome::STATUS_ERROR,
        ];

        $buckets = [];
        foreach ($statuses as $status) {
            $query = ExcelJobOutcome::query()
                ->where('excel_job_id', $job->getKey())
                ->where('status', $status);
            $count = (int) (clone $query)->count();
            $sample = (clone $query)
                ->orderBy('record_index')
                ->limit(self::SAMPLE_PER_STATUS)
                ->get(['record_index', 'detail_code'])
                ->map(static fn (ExcelJobOutcome $o) => [
                    'record_index' => (int) $o->record_index,
                    'detail_code'  => $o->detail_code,
                ])
                ->all();
            $buckets[$status] = [
                'count'  => $count,
                'sample' => $sample,
                'sample_truncated' => $count > count($sample),
            ];
        }

        return response()->json([
            'data' => [
                'job_uuid'           => $job->uuid,
                'state'              => $job->state,
                'parsed_count'       => (int) $job->parsed_count,
                'superseded_count'   => (int) $job->superseded_count,
                'sample_per_status'  => self::SAMPLE_PER_STATUS,
                'buckets'            => $buckets,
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
