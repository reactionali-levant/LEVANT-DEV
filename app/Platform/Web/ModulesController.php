<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Http\JsonResponse;

/**
 * Returns the list of tools the React dashboard should render. Currently
 * every authenticated user sees every registered module — Phase 4 (RBAC)
 * will filter this list by per-user permissions.
 */
class ModulesController extends Controller
{
    public function index(ModuleRegistry $registry): JsonResponse
    {
        $modules = [];
        foreach ($registry->all() as $manifest) {
            $modules[] = [
                'key'  => $manifest->key(),
                'name' => $manifest->name(),
                'url'  => '/tools/' . $manifest->key(),
            ];
        }
        return response()->json(['modules' => $modules]);
    }
}
