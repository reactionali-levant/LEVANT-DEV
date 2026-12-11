<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\TelegramAccountLookup\Services\LookupAudit;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Reads the lookup bot's audit trail.
 *
 * Deliberately a reader over `audit_events`, not a second audit store. A
 * separate table would drift from the platform's trail and give two answers to
 * "what happened" — and the one people trust would be whichever they opened.
 *
 * Rows are projected, never dumped: the response exposes outcome, search type,
 * counts, duration and the resolved account reference, and nothing else that
 * happens to be in the metadata.
 */
final class LookupAuditController extends Controller
{
    /** Actions this page will show. Anything else in the module is not a lookup event. */
    private const ACTIONS = [
        LookupAudit::ATTEMPT,
        LookupAudit::SUCCEEDED,
        LookupAudit::MULTIPLE,
        LookupAudit::NOT_FOUND,
        LookupAudit::DENIED,
        LookupAudit::RATE_LIMITED,
        LookupAudit::SEND_FAILED,
        LookupAudit::DUPLICATE_UPDATE,
        LookupAudit::LINK_SET,
        LookupAudit::LINK_REMOVED,
    ];

    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function index(Request $request): JsonResponse
    {
        if (! $this->permissions->allows($request->user(), PlatformPermissionService::TELEGRAM_LOOKUP_AUDIT_VIEW)) {
            return response()->json(['code' => 'permission_denied'], 403);
        }

        $data = $request->validate([
            'action' => ['sometimes', Rule::in(self::ACTIONS)],
            'result' => ['sometimes', Rule::in([AuditEvent::RESULT_SUCCESS, AuditEvent::RESULT_DENIED, AuditEvent::RESULT_ERROR])],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'since' => ['sometimes', 'date_format:Y-m-d'],
            'until' => ['sometimes', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditEvent::query()
            ->with('actor:id,name,email')
            ->where('module', LookupAudit::MODULE)
            ->whereIn('action', self::ACTIONS)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        if (isset($data['action'])) {
            $query->where('action', $data['action']);
        }
        if (isset($data['result'])) {
            $query->where('result', $data['result']);
        }
        if (isset($data['user_id'])) {
            $query->where('actor_user_id', (int) $data['user_id']);
        }
        if (isset($data['since'])) {
            $query->whereDate('occurred_at', '>=', $data['since']);
        }
        if (isset($data['until'])) {
            $query->whereDate('occurred_at', '<=', $data['until']);
        }

        $page = $query->paginate(
            perPage: (int) ($data['per_page'] ?? 25),
            page: (int) ($data['page'] ?? 1),
        );

        $accountNumbers = $this->accountNumbers(collect($page->items()));

        return response()->json([
            'items' => collect($page->items())->map(
                fn (AuditEvent $event): array => $this->row($event, $accountNumbers),
            )->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            'actions' => self::ACTIONS,
        ]);
    }

    /**
     * @param  array<int,string>  $accountNumbers
     * @return array<string,mixed>
     */
    private function row(AuditEvent $event, array $accountNumbers): array
    {
        $meta = is_array($event->metadata) ? $event->metadata : [];
        $accountId = isset($meta['account_id']) ? (int) $meta['account_id'] : null;

        return [
            'id' => $event->id,
            'occurred_at' => $event->occurred_at->toIso8601String(),
            'action' => $event->action,
            'result' => $event->result,
            'user_id' => $event->actor_user_id,
            'user_name' => $event->actor?->name,
            'search_type' => isset($meta['search_type']) ? (string) $meta['search_type'] : null,
            'result_count' => isset($meta['result_count']) ? (int) $meta['result_count'] : null,
            'duration_ms' => isset($meta['duration_ms']) ? (int) $meta['duration_ms'] : null,
            // The account NUMBER, which is the business identity; the internal
            // id stays server-side.
            'account_number' => $accountId === null ? null : ($accountNumbers[$accountId] ?? null),
            // The denial reason and outbound error code are failure categories,
            // not payloads — they are the whole point of opening this page.
            'failure_category' => isset($meta['reason']) ? (string) $meta['reason']
                : (isset($meta['error_code']) ? (string) $meta['error_code'] : null),
            'sensitive_included' => isset($meta['sensitive_included']) ? (bool) $meta['sensitive_included'] : null,
        ];
    }

    /**
     * @param  Collection<int,AuditEvent>  $events
     * @return array<int,string>
     */
    private function accountNumbers(Collection $events): array
    {
        $ids = $events
            ->map(fn (AuditEvent $event) => is_array($event->metadata) ? ($event->metadata['account_id'] ?? null) : null)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        if ($ids === []) {
            return [];
        }

        return StarlinkAccount::query()
            ->whereKey($ids)
            ->pluck('account_number', 'id')
            ->map(fn ($number): string => (string) $number)
            ->all();
    }
}
