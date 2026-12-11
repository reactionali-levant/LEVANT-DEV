<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 *  GET /api/platform/admin/audit?module=&action=&user=&q=&page=
 *
 * Returns paginated audit events with filterable module/action/actor.
 * Read-only — audit rows are never edited from the UI.
 */
class AuditController extends Controller
{
    private const PAGE_SIZE = 50;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'module' => ['nullable', 'string', 'max:32'],
            'action' => ['nullable', 'string', 'max:64'],
            'user'   => ['nullable', 'integer'],
            'q'      => ['nullable', 'string', 'max:120'],
        ]);

        $query = AuditEvent::query()->with('actor:id,name,email')->orderByDesc('id');

        if (!empty($data['module'])) {
            $query->where('module', $data['module']);
        }
        if (!empty($data['action'])) {
            $query->where('action', $data['action']);
        }
        if (!empty($data['user'])) {
            $query->where('actor_user_id', (int) $data['user']);
        }
        if (!empty($data['q'])) {
            $query->where(function ($w) use ($data): void {
                $w->where('action', 'like', '%' . $data['q'] . '%')
                  ->orWhere('target_id', 'like', '%' . $data['q'] . '%');
            });
        }

        $page = $query->paginate(self::PAGE_SIZE);

        return response()->json([
            'events' => collect($page->items())->map(fn (AuditEvent $e) => [
                'id'           => $e->id,
                'occurred_at'  => $e->occurred_at?->toIso8601String(),
                'actor'        => $e->actor ? [
                    'id'    => $e->actor->id,
                    'name'  => $e->actor->name,
                    'email' => $e->actor->email,
                ] : null,
                'actor_ip'     => $e->actor_ip,
                'module'       => $e->module,
                'action'       => $e->action,
                'result'       => $e->result,
                'target_type'  => $e->target_type,
                'target_id'    => $e->target_id,
                'metadata'     => $e->metadata,
            ])->values(),
            'meta' => [
                'page'      => $page->currentPage(),
                'per_page'  => $page->perPage(),
                'total'     => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }
}
