<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use App\Platform\Extensions\ExtensionRegistry;
use Illuminate\Http\JsonResponse;

/**
 *  GET /api/platform/extensions
 *
 * Returns the catalog of browser extensions the platform offers. The Hub
 * page (React) renders these as cards. Available to any authenticated and
 * 2FA-verified user; the catalog is intentionally small and not sensitive.
 */
class ExtensionsController extends Controller
{
    public function index(ExtensionRegistry $registry): JsonResponse
    {
        return response()->json([
            'extensions' => $registry->listForApi(),
        ]);
    }
}
