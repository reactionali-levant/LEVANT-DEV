<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Requests\CreateJobRequest;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * POST /api/excel-lab/jobs
 *
 * Auth: cookie-session, 2fa.verified, 2fa.fresh:15, throttled.
 * Behaviour:
 *   1. Validate the request via CreateJobRequest (format key, file
 *      extension allow-list, size cap).
 *   2. Hand the temp paths to ExcelJobService::create() — it persists
 *      both files under the per-job directory and writes the
 *      `excel-lab.job.created` audit row.
 *   3. Dispatch ProcessExcelJob synchronously (queue.default=sync).
 *      In production this will run inside a queue worker once the
 *      `database` driver is enabled — no code change required.
 *
 * Failure shape conforms to .claude/rules/api-contract.md — every
 * non-2xx response carries { code, message }.
 */
final class JobUploadController extends Controller
{
    public function __construct(private readonly ExcelJobService $jobs) {}

    public function __invoke(CreateJobRequest $request): JsonResponse
    {
        $actor = $request->user();
        $inputFile = $request->file('input');
        $referenceFile = $request->file('reference');

        try {
            $job = $this->jobs->create(
                actor: $actor,
                formatKey: (string) $request->input('format_key'),
                sourceTempPath: (string) $inputFile->getRealPath(),
                sizeBytes: (int) $inputFile->getSize(),
                extension: strtolower((string) ($inputFile->getClientOriginalExtension() ?: $inputFile->extension())),
                retainInput: $request->shouldRetainInput(),
                referenceTempPath: $referenceFile?->getRealPath() ?: null,
                referenceSize: $referenceFile?->getSize() ?: null,
                referenceExtension: $referenceFile
                    ? strtolower((string) ($referenceFile->getClientOriginalExtension() ?: $referenceFile->extension()))
                    : null,
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'code'    => $e->getMessage(),
                'message' => __('platform.errors.generic'),
            ], 422);
        }

        ProcessExcelJob::dispatch($job->uuid);

        return (new ExcelJobResource($job->fresh()))
            ->response()
            ->setStatusCode(202);
    }
}
