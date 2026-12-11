<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditMetadata;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/excel-lab/admin/jobs/{uuid}/unverified-download
 *
 * Admin-only — streams the *__UNVERIFIED.xlsx file produced when the
 * post-save verifier rejected the writer's output. Useful for
 * reproducing the failure offline. Filename starts with
 * `excel-lab-UNVERIFIED-` to make it impossible to confuse with a
 * trusted artifact.
 *
 * Every download writes a `excel-lab.job.downloaded` audit row tagged
 * with `cross_user=true` and `unverified=true`.
 */
final class JobUnverifiedDownloadController extends Controller
{
    public function __construct(
        private readonly ExcelStorage $storage,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Request $request, string $uuid): Response
    {
        $actor = $request->user();
        $job = ExcelJob::where('uuid', $uuid)->first();
        if ($job === null) {
            return $this->notFound();
        }
        if ($job->state !== ExcelJob::STATE_FAILED || $job->failure_code !== 'verify_failed') {
            return response()->json([
                'code'    => 'unverified_output_unavailable',
                'message' => __('platform.errors.generic'),
            ], 409);
        }
        if ($job->unverified_output_path === null
            || $job->output_expires_at === null
            || !$job->output_expires_at->isFuture()) {
            return response()->json([
                'code'    => 'output_expired',
                'message' => __('platform.errors.generic'),
            ], 410);
        }

        $absolute = $this->storage->resolveExisting(
            (string) $job->unverified_output_path,
            ExcelStorage::KIND_OUTPUT,
        );
        if ($absolute === null) {
            return $this->notFound();
        }

        $this->audit->success(
            ExcelAuditActions::MODULE,
            ExcelAuditActions::JOB_DOWNLOADED,
            $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'   => $job->uuid,
                'output_size' => @filesize($absolute) ?: null,
                'cross_user' => (int) $job->user_id !== (int) $actor->getKey(),
                'unverified' => true,
            ]),
        );

        $filename = sprintf('excel-lab-UNVERIFIED-%s.xlsx', substr($job->uuid, 0, 8));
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
}
