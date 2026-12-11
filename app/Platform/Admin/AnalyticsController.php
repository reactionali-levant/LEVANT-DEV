<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 *  GET /api/platform/admin/analytics
 *
 * Read-only aggregate metrics for admins. Backed entirely by
 * audit_events + code_request_logs + personal_access_tokens — no new
 * tracking is introduced.
 */
class AnalyticsController extends Controller
{
    public function show(AnalyticsService $svc): JsonResponse
    {
        return response()->json($svc->summary());
    }
}
