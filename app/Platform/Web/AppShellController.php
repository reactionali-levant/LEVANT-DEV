<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * Single-page-app shell. Returns the same Blade view for every web URL
 * so the React router (BrowserRouter) can take over client-side. The
 * Blade view is intentionally tiny — no UI components live there.
 */
class AppShellController extends Controller
{
    public function __invoke(): View
    {
        return view('app');
    }
}
