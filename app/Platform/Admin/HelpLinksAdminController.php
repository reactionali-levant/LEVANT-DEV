<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Platform\Extensions\PlatformHelpLink;
use App\Platform\Extensions\PlatformHelpLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Admin CRUD for platform_help_links. Read paths require admin only;
 * writes additionally require fresh 2FA. Audit trail produced by the
 * service layer so we never silently mutate.
 */
final class HelpLinksAdminController extends Controller
{
    public function __construct(private readonly PlatformHelpLinkService $links) {}

    public function index(): JsonResponse
    {
        $rows = $this->links->listAll()->map(static fn (PlatformHelpLink $link) => [
            'id'         => (int) $link->id,
            'title'      => (string) $link->title,
            'url'        => (string) $link->url,
            'sort_order' => (int) $link->sort_order,
            'created_at' => optional($link->created_at)->toIso8601String(),
            'updated_at' => optional($link->updated_at)->toIso8601String(),
        ])->all();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);
        try {
            $link = $this->links->create(
                actor: $request->user(),
                title: (string) $data['title'],
                url:   (string) $data['url'],
                sortOrder: (int) ($data['sort_order'] ?? 0),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'code'    => $e->getMessage(),
                'message' => __('platform.errors.generic'),
            ], 422);
        }

        return response()->json(['data' => $this->shape($link)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $link = PlatformHelpLink::find($id);
        if ($link === null) {
            return $this->notFound();
        }
        $data = $this->validatePayload($request);
        try {
            $link = $this->links->update(
                actor: $request->user(),
                link: $link,
                title: (string) $data['title'],
                url:   (string) $data['url'],
                sortOrder: (int) ($data['sort_order'] ?? $link->sort_order),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'code'    => $e->getMessage(),
                'message' => __('platform.errors.generic'),
            ], 422);
        }
        return response()->json(['data' => $this->shape($link)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $link = PlatformHelpLink::find($id);
        if ($link === null) {
            return $this->notFound();
        }
        $this->links->delete($request->user(), $link);
        return response()->json(['data' => ['id' => $id]]);
    }

    /** @return array<string, mixed> */
    private function validatePayload(Request $request): array
    {
        return $request->validate([
            'title'      => ['required', 'string', 'max:120'],
            'url'        => ['required', 'string', 'max:2048', 'regex:#^https://#i'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [
            'url.regex' => __('platform.errors.generic'),
        ]);
    }

    /** @return array<string, mixed> */
    private function shape(PlatformHelpLink $link): array
    {
        return [
            'id'         => (int) $link->id,
            'title'      => (string) $link->title,
            'url'        => (string) $link->url,
            'sort_order' => (int) $link->sort_order,
            'created_at' => optional($link->created_at)->toIso8601String(),
            'updated_at' => optional($link->updated_at)->toIso8601String(),
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'code'    => 'help_link_not_found',
            'message' => __('platform.errors.not_found'),
        ], 404);
    }
}
