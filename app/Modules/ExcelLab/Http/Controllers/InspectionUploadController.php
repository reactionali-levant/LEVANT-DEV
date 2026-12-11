<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Requests\CreateInspectionRequest;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Jobs\InspectWorkbookJob;
use App\Modules\ExcelLab\Services\InspectionService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * POST /api/excel-lab/inspect
 *
 * Auth: cookie-session, 2fa.verified, 2fa.fresh:15, throttled
 * (excel-lab-upload). Uploads stay private — never public storage.
 *
 * Returns 202 + ExcelJobResource. The SPA polls the existing
 * GET /jobs/{uuid} until state=ready, then fetches
 * GET /jobs/{uuid}/inspection for the report payload.
 */
final class InspectionUploadController extends Controller
{
    public function __construct(private readonly InspectionService $inspection) {}

    public function __invoke(CreateInspectionRequest $request): JsonResponse
    {
        $actor = $request->user();
        $inputFile = $request->file('input');

        try {
            $job = $this->inspection->create(
                actor: $actor,
                sourceTempPath: (string) $inputFile->getRealPath(),
                sizeBytes: (int) $inputFile->getSize(),
                extension: strtolower((string) ($inputFile->getClientOriginalExtension() ?: $inputFile->extension())),
                retainInput: $request->shouldRetainInput(),
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'code'    => $e->getMessage(),
                'message' => __('platform.errors.generic'),
            ], 422);
        }

        InspectWorkbookJob::dispatch($job->uuid);

        return (new ExcelJobResource($job->fresh()))
            ->response()
            ->setStatusCode(202);
    }
}
