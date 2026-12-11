<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * One decision about who may reach the account hierarchy, and how much of it.
 *
 * ## Why this exists
 *
 * Master data — classifications, entities, distribution places — was reachable
 * three different ways, each deciding for itself. A supervisor got `/hierarchy`
 * from a navigation entry, and `RequireWorkspaceEntry` gated the page on *the
 * presence of that menu item*: the menu was the authorization. An administrator
 * got the same records through a card inside a page named after a Telegram bot,
 * gated by the per-operation permissions. And the APIs behind both checked their
 * own permissions again.
 *
 * Adding the hierarchy entry to the admin menu would have "granted" the admin
 * the page, which is the clearest possible statement of what was wrong: a menu
 * is a description of what somebody can do, never the reason they can do it.
 *
 * So the route, the navigation entry and the API all ask this class instead.
 *
 * ## The rule
 *
 * Reaching master data at all requires holding a master-data permission, global
 * or scoped. Holding a *global* one means the whole estate; holding only a
 * *scoped* one means exactly the classification the actor is assigned to, and
 * nothing if that assignment is missing, duplicated, at the wrong level or
 * pointing at a deactivated record.
 *
 * Expressed in permissions rather than role names on purpose. `role === 'admin'`
 * would be a second authorization system beside the one the platform already
 * has, and it would need editing every time a role is added — which is how a
 * deny-list rots. In practice this resolves to: admin everything, classification
 * supervisor its own branch, everybody else nothing.
 *
 * ## Fail-closed
 *
 * A disabled user, an unauthenticated one, and a supervisor whose assignment
 * cannot be resolved all get `false`. Empty is never treated as unrestricted —
 * the same rule as `AccountScopeResolver`, and for the same reason: the
 * dangerous version of this bug is not an error, it is somebody quietly seeing
 * everything.
 */
final readonly class MasterDataAccessGate
{
    public function __construct(
        private PlatformPermissionService $permissions,
        private UserAssignmentService $assignments,
    ) {}

    /** May this actor reach the hierarchy at all? */
    public function allows(?User $user): bool
    {
        if ($user === null || $user->isDisabled()) {
            return false;
        }

        if ($this->managesEverything($user)) {
            return true;
        }

        // A scoped permission is only usable with a scope to apply it to.
        return $this->managesOwnClassification($user)
            && $this->assignments->classificationIdFor($user) !== null;
    }

    /**
     * Which classification they are confined to, or null for the whole estate.
     *
     * Callers must check `allows()` first: this returns null both for "every
     * classification" and for "no access", and telling those apart is the
     * difference between showing an administrator everything and showing it to
     * somebody who should see nothing. Two questions, two calls, on purpose —
     * a single method returning null for both is exactly the ambiguity that
     * makes a fail-open easy to write.
     */
    public function classificationIdFor(User $user): ?int
    {
        if ($this->managesEverything($user)) {
            return null;
        }

        return $this->assignments->classificationIdFor($user);
    }

    /**
     * The whole estate, by permission.
     *
     * Classification administration is deliberately part of this: a supervisor
     * that could administer its own classification could widen its own scope,
     * so the global classification key is never granted to a scoped role.
     */
    private function managesEverything(User $user): bool
    {
        foreach ([
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
        ] as $permission) {
            if ($this->permissions->allows($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    private function managesOwnClassification(User $user): bool
    {
        return $this->permissions->allows($user, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN)
            || $this->permissions->allows($user, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN);
    }
}
