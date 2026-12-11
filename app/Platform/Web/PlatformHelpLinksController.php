<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use App\Platform\Extensions\PlatformHelpLinkService;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/platform/help-links
 *
 * Read-only list of platform-wide help links surfaced on the
 * Extensions Hub above the cards. Auth: cookie-session + 2fa.verified
 * (handled at the route group). No admin gate — every authenticated
 * employee sees the same curated list.
 */
final class PlatformHelpLinksController extends Controller
{
    public function __construct(private readonly PlatformHelpLinkService $links) {}

    public function index(): JsonResponse
    {
        $rows = $this->links->listAll()->map(static fn ($link) => [
            'id'         => (int) $link->id,
            'title'      => (string) $link->title,
            'url'        => (string) $link->url,
            'sort_order' => (int) $link->sort_order,
        ])->all();

        return response()->json(['data' => $rows]);
    }
}
