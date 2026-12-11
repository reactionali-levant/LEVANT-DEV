<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Phase 0 liveness probe. Returns 200 when the module is mounted and the
 * caller has cleared `auth + 2fa.verified`. The body intentionally
 * carries no module state — it exists to confirm the auth chain is wired,
 * nothing more.
 */
final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'module' => 'excel-lab',
        ]);
    }
}
