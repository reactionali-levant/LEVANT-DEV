<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Models\ExcelJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/excel-lab/jobs
 *
 * Authenticated user's own jobs, most recent first, paginated.
 * The admin cross-user list lives at /admin/jobs and is gated
 * separately. Each row goes through ExcelJobResource so the field
 * allow-list applies (no paths, hashes, or sensitive identifiers).
 */
final class JobMyListController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));

        $page = ExcelJob::query()
            ->where('user_id', $request->user()->getKey())
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'data' => ExcelJobResource::collection($page->items())->toArray($request),
            'meta' => [
                'total'        => $page->total(),
                'per_page'     => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
            ],
        ]);
    }
}
