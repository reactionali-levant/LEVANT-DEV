<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\TelegramAccountLookup\Services\LookupAudit;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TelegramLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Who can use the lookup bot, and which chat each of them speaks from.
 *
 * Linking delegates to the platform's existing TelegramLinkService rather than
 * writing `users.telegram_chat_id` here: that service already owns the
 * uniqueness pre-check, the legacy-table mirror and the audit record. A second
 * writer would be a second set of rules to keep in step.
 *
 * The route requires admin + fresh 2FA, because changing which chat a user
 * answers from is a change of identity, not of preference.
 */
final class LookupUserController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'target_not_found' => 404,
        // 422 as on the Users page and in the api-contract: one code, one
        // status, whichever page links the chat (FE-10).
        'telegram_id_taken' => 422,
        // Another person's Intake identity answers to this chat. The user's
        // own Intake rows move with their chat, so nothing else refuses.
        'intake_chat_in_use' => 409,
    ];

    public function __construct(
        private readonly TelegramLinkService $links,
        private readonly AccountScopeResolver $scope,
        private readonly AccountCapabilities $capabilities,
        private readonly PlatformPermissionService $permissions,
        private readonly LookupAudit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'only_linked' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::query()->notDeleted()->orderBy('name');
        if (($data['search'] ?? '') !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $data['search']);
            $query->where(function ($inner) use ($escaped): void {
                $inner->whereRaw("name LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
            });
        }
        if (($data['only_linked'] ?? false)) {
            $query->whereNotNull('telegram_chat_id');
        }

        $page = $query->paginate(
            perPage: (int) ($data['per_page'] ?? 25),
            page: (int) ($data['page'] ?? 1),
        );

        $lastLookups = $this->lastLookupTimes(
            collect($page->items())->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );

        return response()->json([
            'items' => collect($page->items())->map(
                fn (User $user): array => $this->row($user, $lastLookups[$user->id] ?? null),
            )->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function link(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'telegram_chat_id' => ['required', 'string', 'max:32'],
        ]);

        $target = User::query()->notDeleted()->find($id);
        if ($target === null) {
            return $this->fail('target_not_found');
        }

        try {
            $target = $this->links->link($request->user(), $target, (string) $data['telegram_chat_id']);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        // Recorded under this module too, so the lookup audit page shows the
        // identity change beside the lookups it enabled.
        $this->audit->success(LookupAudit::LINK_SET, $request->user(), [
            'target_user_id' => $target->id,
        ]);

        return response()->json(['user' => $this->row($target, null)]);
    }

    public function unlink(Request $request, int $id): JsonResponse
    {
        $target = User::query()->notDeleted()->find($id);
        if ($target === null) {
            return $this->fail('target_not_found');
        }

        try {
            $target = $this->links->unlink($request->user(), $target);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
        $this->audit->success(LookupAudit::LINK_REMOVED, $request->user(), [
            'target_user_id' => $target->id,
        ]);

        return response()->json(['user' => $this->row($target, null)]);
    }

    /** @return array<string,mixed> */
    private function row(User $user, ?string $lastLookupAt): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'is_disabled' => $user->isDisabled(),
            'telegram_chat_id' => $user->telegram_chat_id,
            'telegram_linked_at' => $user->telegram_linked_at?->toIso8601String(),
            // Server-computed. The client is never asked to evaluate a
            // permission string, and no permission name is sent to it.
            'can_use_lookup' => $this->permissions->allows($user, PlatformPermissionService::TELEGRAM_LOOKUP_USE),
            'can_view_accounts' => $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_VIEW),
            // What the BOT sends, not the raw field permission: the same
            // decision `AccountLookupBotService` makes, so a sender holding an
            // allow row is not badged «يرى البيانات المالية» for a card that
            // never carries money. The key keeps its name for the SPA.
            'can_view_sensitive' => $this->capabilities->canViewLookupFinancial($user),
            'scope' => $this->scopeSummary($user),
            'last_lookup_at' => $lastLookupAt,
        ];
    }

    /**
     * A readable summary of what the bot would show this user — the same
     * resolver the web list and the bot itself use, so the page cannot claim a
     * scope the bot would not honour.
     *
     * @return array<string,mixed>
     */
    private function scopeSummary(User $user): array
    {
        $resolved = $this->scope->resolve($user);

        if ($resolved->seesEverything) {
            return ['kind' => 'all', 'names' => []];
        }
        if ($resolved->isEmpty()) {
            return ['kind' => 'none', 'names' => []];
        }

        $names = [
            ...Classification::query()->whereKey($resolved->classificationIds)->pluck('name')->all(),
            ...Entity::query()->whereKey($resolved->entityIds)->pluck('name')->all(),
            ...DistributionPlace::query()->whereKey($resolved->placeIds)->pluck('name')->all(),
        ];

        return ['kind' => 'scoped', 'names' => array_values(array_map('strval', $names))];
    }

    /**
     * Newest successful lookup per user, from the shared audit trail rather
     * than a duplicate "last seen" column that could disagree with it.
     *
     * @param  list<int>  $userIds
     * @return array<int,string>
     */
    private function lastLookupTimes(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return AuditEvent::query()
            ->select('actor_user_id')
            ->selectRaw('MAX(occurred_at) as last_at')
            ->where('module', LookupAudit::MODULE)
            ->where('action', LookupAudit::SUCCEEDED)
            ->whereIn('actor_user_id', $userIds)
            ->groupBy('actor_user_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                (int) $row->actor_user_id => (string) $row->last_at,
            ])
            ->all();
    }

    private function fail(string $code): JsonResponse
    {
        return response()->json(['code' => $code], self::ERROR_STATUS[$code] ?? 422);
    }
}
