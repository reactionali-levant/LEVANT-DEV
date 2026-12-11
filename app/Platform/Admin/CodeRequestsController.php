<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 *  GET  /api/platform/admin/code-requests
 *
 * Full archive of code_request_logs for admins. Mirrors the shape of
 * the audit-log list (q-search + filters + pagination); the analytics
 * "Recent Requests" panel is the glance view, this is the drill-down.
 *
 * Filters (all optional):
 *   q        — substring match across email, alias_input, source_identifier
 *   status   — exact match
 *   source   — exact match (api / telegram / extension / web)
 *   user_id  — exact match
 *   success  — '1' / '0' string for the boolean column
 *   since    — ISO date or datetime; created_at >= since
 *   until    — ISO date or datetime; created_at <= until
 *   page     — 1-based page number, defaults to 1
 *
 * Authorization is the same as the rest of the admin panel: auth +
 * 2fa.verified + admin (applied at the route level).
 *
 * Plaintext emails are returned — admins are expected to see the
 * full record so they can audit and follow up. Verification codes,
 * tokens, and secrets are not stored on this table at all.
 */
class CodeRequestsController extends Controller
{
    private const PAGE_SIZE = 50;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q'        => ['nullable', 'string', 'max:120'],
            'status'   => ['nullable', 'string', 'max:32'],
            'source'   => ['nullable', Rule::in(['api', 'telegram', 'extension', 'web'])],
            'user_id'  => ['nullable', 'integer'],
            'success'  => ['nullable', Rule::in(['0', '1'])],
            'since'    => ['nullable', 'date'],
            'until'    => ['nullable', 'date'],
            'page'     => ['nullable', 'integer', 'min:1'],
        ]);

        $q = CodeRequestLog::query()->orderByDesc('id');

        if (!empty($data['q'])) {
            $needle = $data['q'];
            $q->where(function ($w) use ($needle): void {
                $w->where('email', 'like', "%{$needle}%")
                  ->orWhere('alias_input', 'like', "%{$needle}%")
                  ->orWhere('source_identifier', 'like', "%{$needle}%");
            });
        }
        if (!empty($data['status']))  $q->where('status', $data['status']);
        if (!empty($data['source']))  $q->where('source', $data['source']);
        if (!empty($data['user_id'])) $q->where('user_id', (int) $data['user_id']);
        if (isset($data['success']) && $data['success'] !== null) {
            $q->where('success', $data['success'] === '1');
        }
        if (!empty($data['since']))   $q->where('created_at', '>=', $data['since']);
        if (!empty($data['until']))   $q->where('created_at', '<=', $data['until']);

        $page = $q->paginate(self::PAGE_SIZE);

        // Batch-fetch the user names so we don't N+1 across the page.
        $userIds = collect($page->items())->pluck('user_id')->filter()->unique()->all();
        $userMap = User::whereIn('id', $userIds)
            ->get(['id', 'name', 'email'])
            ->keyBy('id');

        $items = collect($page->items())->map(function (CodeRequestLog $r) use ($userMap) {
            $u = $r->user_id ? ($userMap[$r->user_id] ?? null) : null;
            return [
                'id'                => $r->id,
                'occurred_at'       => $r->created_at?->toIso8601String(),
                'user_id'           => $r->user_id,
                'user_name'         => $u?->name,
                'user_email'        => $u?->email,
                'email'             => (string) $r->email,
                'alias_input'       => (string) $r->alias_input,
                'status'            => (string) $r->status,
                'source'            => (string) $r->source,
                'source_identifier' => $r->source_identifier,
                'success'           => (bool) $r->success,
            ];
        })->values();

        return response()->json([
            'items' => $items,
            'meta'  => [
                'page'      => $page->currentPage(),
                'per_page'  => $page->perPage(),
                'total'     => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }
}
