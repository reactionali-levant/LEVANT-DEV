<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/excel-lab/jobs/{uuid}/download
 *
 * Streams the produced output XLSX. Same authz model as the status
 * endpoint (404 for non-owner, audit row for cross-user admin
 * download). Refuses if the output is missing, expired, or the job
 * never reached the `ready` state.
 */
final class JobDownloadController extends Controller
{
    public function __construct(
        private readonly ExcelJobService $jobs,
        private readonly ExcelStorage $storage,
    ) {}

    public function __invoke(Request $request, string $uuid): Response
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

        if ($job->state !== ExcelJob::STATE_READY) {
            return $this->state('output_not_ready');
        }
        if ($job->output_path === null
            || $job->output_expires_at === null
            || !$job->output_expires_at->isFuture()) {
            return $this->state('output_expired');
        }

        $absolute = $this->storage->resolveExisting(
            (string) $job->output_path,
            ExcelStorage::KIND_OUTPUT,
        );
        if ($absolute === null) {
            return $this->state('output_missing');
        }

        $this->jobs->recordCrossUserAccess($job, $actor, ExcelAuditActions::JOB_CROSS_USER_DOWNLOAD);
        $this->jobs->recordDownload($job, $actor);

        $filename = sprintf('excel-lab-%s.xlsx', substr($job->uuid, 0, 8));

        return (new BinaryFileResponse($absolute))
            ->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'code'    => 'job_not_found',
            'message' => __('platform.errors.not_found'),
        ], 404);
    }

    private function state(string $code): JsonResponse
    {
        return response()->json([
            'code'    => $code,
            'message' => __('platform.errors.generic'),
        ], 409);
    }
}
