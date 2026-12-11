<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditMetadata;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Modules\ExcelLab\Services\Workbook\InspectionReport;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Owns the create+persist+audit lifecycle for read-only inspection jobs.
 *
 * Mirrors the shape of ExcelJobService (uuid, per-job storage dir,
 * audit on every state transition, layered authorization checks),
 * but the "result" is a JSON inspection report rather than a workbook.
 *
 * The actual analysis happens inside InspectWorkbookJob; this service
 * only handles the surrounding lifecycle so the inspection job stays
 * thin and matches the rest of the module's I/O discipline.
 */
final class InspectionService
{
    public const FORMAT_KEY     = 'workbook-inspect-v1';
    public const FORMAT_VERSION = '1';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ExcelStorage $storage,
    ) {}

    /**
     * Persist the uploaded XLSX, create the ExcelJob row, and emit
     * the `excel-lab.job.created` audit row. The caller is expected
     * to dispatch InspectWorkbookJob immediately after.
     */
    public function create(User $actor, string $sourceTempPath, int $sizeBytes, string $extension, bool $retainInput): ExcelJob
    {
        $extension = strtolower($extension);
        if ($extension !== 'xlsx') {
            throw new RuntimeException('inspect_unsupported_extension');
        }

        $uuid = (string) Str::uuid();
        $relativeInputDir = $this->storage->jobDirectoryRelative($uuid, ExcelStorage::KIND_INPUT);
        if ($relativeInputDir === null) {
            throw new RuntimeException('storage_init_failed');
        }
        $absoluteInputDir = storage_path('app/private/' . $relativeInputDir);
        if (!is_dir($absoluteInputDir)) {
            mkdir($absoluteInputDir, 0700, true);
        }
        $relativeInputFile = $relativeInputDir . '/source.xlsx';
        $absoluteInputFile = storage_path('app/private/' . $relativeInputFile);

        if (!@rename($sourceTempPath, $absoluteInputFile)) {
            if (!@copy($sourceTempPath, $absoluteInputFile)) {
                throw new RuntimeException('input_persist_failed');
            }
            @unlink($sourceTempPath);
        }
        @chmod($absoluteInputFile, 0600);

        $hash = hash_file('sha256', $absoluteInputFile) ?: '';
        $retainHours = (int) config('excel_lab.retention.input_retention_hours', 24);

        $job = DB::transaction(function () use (
            $actor, $uuid, $relativeInputFile, $sizeBytes, $hash, $retainInput, $retainHours,
        ) {
            $row = ExcelJob::create([
                'uuid'                => $uuid,
                'user_id'             => $actor->getKey(),
                'format_key'          => self::FORMAT_KEY,
                'format_version'      => self::FORMAT_VERSION,
                'input_filename_hash' => $hash,
                'input_size_bytes'    => $sizeBytes,
                'input_extension'     => 'xlsx',
                'input_path'          => $relativeInputFile,
                'input_retain_until'  => $retainInput ? Carbon::now()->addHours($retainHours) : null,
            ]);
            $row->forceFill(['state' => ExcelJob::STATE_QUEUED])->save();
            return $row;
        });

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_CREATED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'           => $uuid,
                'format_key'         => self::FORMAT_KEY,
                'format_version'     => self::FORMAT_VERSION,
                'input_size_bytes'   => $sizeBytes,
                'input_extension'    => 'xlsx',
                'input_sha256_short' => substr($hash, 0, 16),
                'retain_input'       => $retainInput,
            ]),
        );

        return $job->fresh() ?? $job;
    }

    /**
     * Persist the report as JSON inside the per-job storage dir,
     * stamp output_expires_at so the existing pruner sweeps it on
     * the same TTL as a regular output file, and emit the
     * `excel-lab.job.inspected` audit row carrying ONLY the
     * aggregate counts (never sheet names / header values / etc).
     */
    public function persistReport(ExcelJob $job, InspectionReport $report): void
    {
        $relativeDir = $this->storage->jobDirectoryRelative($job->uuid, ExcelStorage::KIND_REPORT);
        if ($relativeDir === null) {
            throw new RuntimeException('report_path_invalid');
        }
        $absoluteDir = storage_path('app/private/' . $relativeDir);
        if (!is_dir($absoluteDir)) {
            mkdir($absoluteDir, 0700, true);
        }
        $relative = $relativeDir . '/report.json';
        $absolute = storage_path('app/private/' . $relative);

        $tempPath = $absolute . '.tmp.' . bin2hex(random_bytes(8));
        $payload = json_encode($report->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($payload === false || file_put_contents($tempPath, $payload) === false) {
            throw new RuntimeException('report_write_failed');
        }
        @chmod($tempPath, 0600);
        if (!@rename($tempPath, $absolute)) {
            @unlink($tempPath);
            throw new RuntimeException('report_atomic_rename_failed');
        }

        $ttlHours = (int) config('excel_lab.retention.output_ttl_hours', 24);
        $duration = $job->started_at
            ? max(0, Carbon::now()->diffInMilliseconds($job->started_at, true))
            : null;

        $job->forceFill([
            'state'             => ExcelJob::STATE_READY,
            'report_path'       => $relative,
            'output_expires_at' => Carbon::now()->addHours($ttlHours),
            'completed_at'      => Carbon::now(),
            'duration_ms'       => $duration,
            'parsed_count'      => $report->totalSheets,
            'matched_count'     => 0,
            'ambiguous_count'   => 0,
            'conflict_count'    => 0,
            'error_count'       => 0,
            'output_size_bytes' => @filesize($absolute) ?: null,
        ])->save();

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_INSPECTED, $job->user,
            ExcelAuditMetadata::sanitize(array_merge(
                ['job_uuid' => $job->uuid, 'duration_ms' => $duration],
                $report->auditCounts(),
            )),
        );
    }

    public function recordInspectionViewed(ExcelJob $job, User $actor): void
    {
        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_INSPECTION_VIEWED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'   => $job->uuid,
                'cross_user' => (int) $job->user_id !== (int) $actor->getKey(),
            ]),
        );
    }
}
