<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeModeResolver;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * One person's access, summarised for the central access page — every
 * answer taken from the authority that makes it, none re-derived.
 *
 * The page asks four questions, and each has exactly one owner:
 *
 *  - WHAT may they do?  `PlatformPermissionService` (the per-permission list
 *    `AccessController::user()` already returns beside this).
 *  - WHICH accounts, generically?  `AccountScopeModeResolver` — one canonical
 *    scope for the website and the lookup bot alike; there is no per-surface
 *    scope to report.
 *  - Is the scope theirs to change, or a dedicated Intake assignment's?
 *    `UserAssignmentService` — a Sender's Entities and a Classification
 *    Supervisor's one Classification are owned by their own pages.
 *  - What may the Extension reach?  `OperationsAuthorizer` — every account for
 *    a holder of `starlink-operations.use`, whatever the generic scope says.
 *    Shown as its own line, so "restricted to Classification A" is never read
 *    as covering the Extension too.
 *
 * Reads only. The scope block is returned only to a viewer holding
 * `starlink-accounts.scope-grants.manage`, the same gate the scope endpoints
 * keep — who sees which accounts is itself access-control data. Nothing here
 * lists account ids: grants are summarised by level, so the page never costs
 * a scan of the estate.
 */
final readonly class UserAccessSummary
{
    public const SURFACE_WEBSITE = 'website_accounts';

    public const SURFACE_LOOKUP = 'telegram_lookup';

    public const SURFACE_EXTENSION = 'extension_operations';

    public const SURFACE_INTAKE_BOT = 'intake_bot';

    /** The surface follows the one canonical generic account scope. */
    public const ACCOUNTS_GENERIC_SCOPE = 'generic_scope';

    /** The surface follows the person's dedicated Intake identity. */
    public const ACCOUNTS_INTAKE = 'intake_identity';

    public const ACCOUNTS_NONE = 'none';

    public function __construct(
        private PlatformPermissionService $permissions,
        private AccountScopeModeResolver $modes,
        private UserAssignmentService $assignments,
        private OperationsAuthorizer $operations,
    ) {}

    /** @return array<string,mixed> */
    public function for(User $viewer, User $target): array
    {
        $canViewScope = ! $viewer->isDisabled()
            && $this->permissions->allows($viewer, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
        $dedicated = $this->assignments->requiresAssignment($target);
        $identities = $this->identities($target);

        return [
            'dedicated_assignment' => $dedicated ? $this->dedicatedAssignment($target) : null,
            'intake_identities' => $identities,
            'scope' => $canViewScope ? $this->scope($target, $dedicated) : null,
            'surfaces' => $this->surfaces($target, $identities),
            'exceptions_count' => count($this->permissions->overrideEffects($target)),
            'can_view_scope' => $canViewScope,
            // A hint for the page; ScopeGrantService decides again under lock.
            'can_manage_scope' => $canViewScope && ! $dedicated && (int) $viewer->id !== (int) $target->id,
        ];
    }

    /**
     * The generic scope, as a result and a reason — never a list of accounts.
     *
     * @return array<string,mixed>
     */
    private function scope(User $target, bool $dedicated): array
    {
        $counts = UserScopeGrant::query()
            ->where('user_id', $target->id)
            ->selectRaw('COUNT(classification_id) as classifications, COUNT(entity_id) as entities, COUNT(distribution_place_id) as places, COUNT(starlink_account_id) as accounts')
            ->first();

        return [
            'mode' => $this->modes->effectiveMode($target),
            'source' => $this->modes->source($target),
            'role_default' => $this->modes->roleDefault((string) $target->role),
            'setting' => $target->account_scope_mode,
            'locked_by_assignment' => $dedicated,
            'grants' => [
                'classification' => (int) ($counts->classifications ?? 0),
                'entity' => (int) ($counts->entities ?? 0),
                'distribution_place' => (int) ($counts->places ?? 0),
                'account' => (int) ($counts->accounts ?? 0),
            ],
        ];
    }

    /**
     * The Sender's or Classification Supervisor's assignment: what it resolves
     * to, and whether it is usable at all. An unusable one is zero accounts.
     *
     * @return array<string,mixed>
     */
    private function dedicatedAssignment(User $target): array
    {
        $rows = UserScopeGrant::query()->where('user_id', $target->id)->get(['classification_id', 'entity_id']);
        $classificationIds = $rows->pluck('classification_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $entityIds = $rows->pluck('entity_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();

        return [
            'role' => (string) $target->role,
            'classifications' => Classification::query()->whereIn('id', $classificationIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Classification $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all(),
            'entities' => Entity::query()->whereIn('id', $entityIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Entity $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all(),
            'problems' => $this->assignments->problemsFor($target),
            'manage_path' => $target->role === User::ROLE_SENDER
                ? '/senders'
                : '/admin/intake/supervisor-identities',
        ];
    }

    /**
     * The Intake rows linked to this user. Their authority is the Intake bot's
     * and stays there; this only says they exist and where they are managed.
     *
     * @return list<array<string,mixed>>
     */
    private function identities(User $target): array
    {
        $out = [];

        $sender = IntakeSender::query()->where('user_id', $target->id)->first(['id', 'is_active']);
        if ($sender !== null) {
            $out[] = ['kind' => 'sender', 'active' => (bool) $sender->is_active, 'manage_path' => '/senders'];
        }

        $supervisor = IntakePartySupervisor::query()->where('user_id', $target->id)->first(['id', 'is_active']);
        if ($supervisor !== null) {
            $out[] = ['kind' => 'classification_supervisor', 'active' => (bool) $supervisor->is_active, 'manage_path' => '/admin/intake/supervisor-identities'];
        }

        // Operators alone may serve several Classifications.
        $operator = IntakeOperator::query()->with('assignedClassifications:id,name')->where('user_id', $target->id)->first();
        if ($operator !== null) {
            $out[] = [
                'kind' => 'operator',
                'active' => (bool) $operator->is_active,
                'manage_path' => '/admin/intake/operators',
                // The org-wide (Hermes) operator holds no pivot rows, so without
                // this flag an access reviewer would see it as serving zero
                // classifications while it actually works the whole estate.
                'operates_all_classifications' => (bool) $operator->operates_all_classifications,
                'classifications' => $operator->assignedClassifications
                    ->map(fn (Classification $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])
                    ->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * Every channel that reaches accounts, with the permission that gates it
     * and whose account list it follows. Only channels that exist.
     *
     * @param  list<array<string,mixed>>  $identities
     * @return list<array<string,mixed>>
     */
    private function surfaces(User $target, array $identities): array
    {
        $view = $this->permissions->allows($target, PlatformPermissionService::ACCOUNTS_VIEW);
        $lookup = $this->permissions->allows($target, PlatformPermissionService::TELEGRAM_LOOKUP_USE);
        $intake = array_filter($identities, static fn (array $identity): bool => $identity['active'] === true) !== [];
        $reach = $this->operations->accountReach($target);

        return [
            [
                'key' => self::SURFACE_WEBSITE,
                'permission' => PlatformPermissionService::ACCOUNTS_VIEW,
                'allowed' => $view,
                'accounts' => $view ? self::ACCOUNTS_GENERIC_SCOPE : self::ACCOUNTS_NONE,
            ],
            [
                // The lookup bot needs both keys and a linked chat
                // (`LookupIdentityResolver`); its accounts are the same
                // canonical scope as the website's.
                'key' => self::SURFACE_LOOKUP,
                'permission' => PlatformPermissionService::TELEGRAM_LOOKUP_USE,
                'allowed' => $lookup && $view,
                'accounts' => $lookup && $view ? self::ACCOUNTS_GENERIC_SCOPE : self::ACCOUNTS_NONE,
                'telegram_linked' => $target->telegram_chat_id !== null && $target->telegram_chat_id !== '',
            ],
            [
                // The Extension rule — OperationsAuthorizer, not the scope.
                'key' => self::SURFACE_EXTENSION,
                'permission' => PlatformPermissionService::STARLINK_OPERATIONS_USE,
                'allowed' => $reach === OperationsAuthorizer::REACH_ALL,
                'accounts' => $reach === OperationsAuthorizer::REACH_ALL ? 'all' : self::ACCOUNTS_NONE,
            ],
            [
                // No permission key exists for the Intake bot, and none is
                // invented: its authority is the dedicated identity.
                'key' => self::SURFACE_INTAKE_BOT,
                'permission' => null,
                'allowed' => $intake,
                'accounts' => $intake ? self::ACCOUNTS_INTAKE : self::ACCOUNTS_NONE,
            ],
        ];
    }
}
