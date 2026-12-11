<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\ExcelLab\Http\Resources\ExcelJobResource;
use App\Modules\ExcelLab\Models\ExcelJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/excel-lab/admin/jobs
 *
 * Admin-only paginated list of every Excel Lab job across all users.
 * Filters: ?state=ready|failed|... (optional). Each row goes through
 * ExcelJobResource so the same field allow-list applies as for owners.
 */
final class JobAdminListController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));
        $state   = $request->query('state');

        $query = ExcelJob::query()->orderByDesc('created_at');
        if (is_string($state) && $state !== '') {
            $query->where('state', $state);
        }

        $page = $query->paginate($perPage);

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
