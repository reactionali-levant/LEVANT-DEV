<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Lightweight liveness check. Returns the app name + 'ok'.
 * Invokable so route:cache can serialize it (closures can't).
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'name'   => config('app.name'),
            'status' => 'ok',
        ]);
    }
}
