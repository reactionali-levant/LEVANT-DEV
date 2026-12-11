<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Landing page after login. Lists available tools — currently just
 * Starlink Helper. Future modules appear here automatically by virtue
 * of being registered with the ModuleRegistry.
 *
 * Role badges are intentionally omitted (per UX requirement: roles are
 * internal only).
 */
class DashboardController extends Controller
{
    public function index(Request $request, ModuleRegistry $registry): View
    {
        $modules = [];
        foreach ($registry->all() as $manifest) {
            $modules[] = [
                'key'  => $manifest->key(),
                'name' => $manifest->name(),
                'url'  => '/tools/' . $manifest->key(),
            ];
        }

        return view('platform.dashboard', [
            'user'    => $request->user(),
            'modules' => $modules,
        ]);
    }
}
