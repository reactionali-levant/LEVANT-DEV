<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Resources;

use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\InspectionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * SPA-facing shape for an ExcelJob.
 *
 * Deliberately omits anything sensitive: the relative input/reference
 * file paths, the sha256 hashes, and the deletion timestamps stay
 * server-side. The client only sees the lifecycle state, the counts,
 * and download eligibility.
 *
 * @mixin \App\Modules\ExcelLab\Models\ExcelJob
 */
final class ExcelJobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ExcelJob $job */
        $job = $this->resource;

        return [
            'uuid'             => $job->uuid,
            'format_key'       => $job->format_key,
            'format_version'   => $job->format_version,
            'state'            => $job->state,
            'is_terminal'      => $job->isTerminal(),
            'failure_code'     => $job->failure_code,
            'parsed_count'     => (int) $job->parsed_count,
            'matched_count'    => (int) $job->matched_count,
            'ambiguous_count'  => (int) $job->ambiguous_count,
            'conflict_count'   => (int) $job->conflict_count,
            'error_count'      => (int) $job->error_count,
            'superseded_count' => (int) $job->superseded_count,
            'duration_ms'      => $job->duration_ms,
            'started_at'       => optional($job->started_at)->toIso8601String(),
            'completed_at'     => optional($job->completed_at)->toIso8601String(),
            'output_size'      => $job->output_size_bytes,
            'output_expires_at' => optional($job->output_expires_at)->toIso8601String(),
            'has_output'       => $job->state === ExcelJob::STATE_READY
                && $job->output_path !== null
                && $job->output_expires_at !== null
                && $job->output_expires_at->isFuture(),
            // Preview / confirm window — populated only while the job
            // sits in awaiting_confirm.
            'preview_expires_at' => optional($job->preview_expires_at)->toIso8601String(),
            'awaiting_confirm' => $job->state === ExcelJob::STATE_AWAITING_CONFIRM
                && $job->preview_expires_at !== null
                && $job->preview_expires_at->isFuture(),
            // Retention status of the original input file.
            'input_retention'  => [
                'opted_in'         => $job->input_retain_until !== null,
                'retained_until'   => optional($job->input_retain_until)->toIso8601String(),
                'deleted_at'       => optional($job->input_deleted_at)->toIso8601String(),
            ],
            // The unverified output (verify_failed jobs) is admin-only.
            // Owners see only the boolean — never the path.
            'has_unverified_output' => $job->state === ExcelJob::STATE_FAILED
                && $job->failure_code === 'verify_failed'
                && $job->unverified_output_path !== null
                && $job->output_expires_at !== null
                && $job->output_expires_at->isFuture(),
            // Workbook Inspector — boolean only, never the path. The
            // SPA branches by format_key to decide which result page
            // to render (inspector vs. inventory-update).
            'is_inspection'        => $job->format_key === InspectionService::FORMAT_KEY,
            'has_inspection_report' => $job->format_key === InspectionService::FORMAT_KEY
                && $job->state === ExcelJob::STATE_READY
                && $job->report_path !== null
                && $job->output_expires_at !== null
                && $job->output_expires_at->isFuture(),
        ];
    }
}
