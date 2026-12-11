<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Grants and revokes account visibility, and sets a person's scope mode.
 * Mirrors the discipline already used by PlatformPermissionService for
 * explicit permission grants: both parties locked, self-grant refused,
 * disabled users refused, every outcome audited.
 *
 * Four grant levels. Classification, Entity and Distribution Place inherit
 * downward; `account` names one exact account and nothing else.
 *
 * ## Never an intake identity
 *
 * A sender's or classification supervisor's `user_scope_grants` rows are not
 * visibility settings — they ARE the intake assignment: a sender's Entities
 * (one or several, all in one Classification) and a supervisor's exactly one
 * Classification. The Sender and Supervisor management flows own those rows
 * (`SenderIdentityService`, `SupervisorIdentityService`) and write them
 * directly, with the rules this service knows nothing about — one
 * Classification per sender, never the last Entity of an active sender, the
 * compatibility row kept in step.
 *
 * So every write here — a mode, a grant or a revoke, at any level — refuses
 * such a person with `assignment_role_scope`. This service backs the generic
 * surfaces (the access page and the master-data users tab); it once refused
 * only the `account` level, which left both of them able to add a
 * Classification to a sender or delete a supervisor's assignment outright. The
 * check lives in `lockContext()`, which every write passes through, so a new
 * write cannot be added without it.
 */
final class ScopeGrantService
{
    private const LEVELS = ['classification', 'entity', 'distribution_place', 'account'];

    /** `null` stores as NULL: follow the role's default. */
    public const MODE_INHERIT = 'inherit';

    private const MODES = [self::MODE_INHERIT, AccountScopeModeResolver::MODE_ALL, AccountScopeModeResolver::MODE_RESTRICTED];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformPermissionService $permissions,
        private readonly AccountScopeResolver $resolver,
        private readonly UserAssignmentService $assignments,
    ) {}

    /**
     * `inherit`, `all` or `restricted` for one person.
     *
     * Same authority, locking and intake-identity refusal as a grant. Setting
     * the current value writes nothing and audits nothing.
     */
    public function setMode(User $actor, User $target, string $mode): string
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('invalid_scope_mode');
        }

        try {
            return DB::transaction(function () use ($actor, $target, $mode): string {
                [$lockedActor, $lockedTarget] = $this->lockContext($actor, $target);

                $from = $lockedTarget->account_scope_mode ?? self::MODE_INHERIT;
                if ($from === $mode) {
                    return $mode;
                }

                $lockedTarget->forceFill([
                    'account_scope_mode' => $mode === self::MODE_INHERIT ? null : $mode,
                ])->save();

                $this->resolver->forget($lockedTarget);
                $this->audit->success('accounts', 'scope-mode.changed', $lockedActor, [
                    'target_user_id' => $lockedTarget->id,
                    'from' => $from,
                    'to' => $mode,
                ]);

                return $mode;
            }, 3);
        } catch (InvalidArgumentException $e) {
            if (in_array($e->getMessage(), ['permission_denied', 'assignment_role_scope'], true)) {
                $this->audit->denied('accounts', 'scope-mode.change_denied', User::query()->find($actor->id), [
                    'target_user_id' => $target->id,
                    'reason' => $e->getMessage(),
                ]);
            }
            throw $e;
        }
    }

    public function grant(User $actor, User $target, string $level, int $targetId): UserScopeGrant
    {
        $this->assertLevel($level);

        try {
            return DB::transaction(function () use ($actor, $target, $level, $targetId): UserScopeGrant {
                [$lockedActor, $lockedTarget] = $this->lockContext($actor, $target);
                $this->assertReferenceExists($level, $targetId);

                $columns = [
                    'classification_id' => $level === 'classification' ? $targetId : null,
                    'entity_id' => $level === 'entity' ? $targetId : null,
                    'distribution_place_id' => $level === 'distribution_place' ? $targetId : null,
                    'starlink_account_id' => $level === 'account' ? $targetId : null,
                ];

                $existing = UserScopeGrant::query()
                    ->where('user_id', $lockedTarget->id)
                    ->where($columns)->first();
                if ($existing !== null) {
                    return $existing;
                }

                $grant = new UserScopeGrant;
                $grant->forceFill($columns + [
                    'user_id' => $lockedTarget->id,
                    'granted_by_user_id' => $lockedActor->id,
                    'granted_at' => now(),
                ])->save();

                $this->resolver->forget($lockedTarget);
                $this->audit->success('accounts', 'scope-grant.granted', $lockedActor, [
                    'target_user_id' => $lockedTarget->id,
                    'level' => $level,
                    'reference_id' => $targetId,
                ]);

                return $grant;
            }, 3);
        } catch (InvalidArgumentException $e) {
            $this->auditDenial($actor, $target, $level, 'grant', $e->getMessage());
            throw $e;
        }
    }

    public function revoke(User $actor, User $target, string $level, int $targetId): bool
    {
        $this->assertLevel($level);

        try {
            return DB::transaction(function () use ($actor, $target, $level, $targetId): bool {
                [$lockedActor, $lockedTarget] = $this->lockContext($actor, $target);

                $column = match ($level) {
                    'classification' => 'classification_id',
                    'entity' => 'entity_id',
                    'account' => 'starlink_account_id',
                    default => 'distribution_place_id',
                };

                $deleted = UserScopeGrant::query()
                    ->where('user_id', $lockedTarget->id)
                    ->where($column, $targetId)
                    ->delete() > 0;

                $this->resolver->forget($lockedTarget);
                $this->audit->success('accounts', 'scope-grant.revoked', $lockedActor, [
                    'target_user_id' => $lockedTarget->id,
                    'level' => $level,
                    'reference_id' => $targetId,
                    'was_granted' => $deleted,
                ]);

                return $deleted;
            }, 3);
        } catch (InvalidArgumentException $e) {
            $this->auditDenial($actor, $target, $level, 'revoke', $e->getMessage());
            throw $e;
        }
    }

    /**
     * Both parties, locked, after every check a write needs — the one gate
     * `setMode()`, `grant()` and `revoke()` all pass through.
     *
     * The intake-identity refusal is read from the LOCKED target's role, after
     * the authority check: somebody who may not manage scope learns nothing
     * about who is a sender, and a role changed in the meantime is seen as it
     * now is.
     *
     * @return array{User,User}
     */
    private function lockContext(User $actor, User $target): array
    {
        $lockedActor = User::query()->lockForUpdate()->find($actor->id);
        $lockedTarget = User::query()->lockForUpdate()->find($target->id);

        $allowed = $lockedActor !== null
            && $lockedTarget !== null
            && ! $lockedActor->isDisabled()
            && ! $lockedTarget->isDisabled()
            && $lockedActor->id !== $lockedTarget->id
            && $this->permissions->allows($lockedActor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);

        if (! $allowed) {
            throw new InvalidArgumentException('permission_denied');
        }
        if ($this->assignments->requiresAssignment($lockedTarget)) {
            throw new InvalidArgumentException('assignment_role_scope');
        }

        return [$lockedActor, $lockedTarget];
    }

    private function assertLevel(string $level): void
    {
        if (! in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('invalid_level');
        }
    }

    private function assertReferenceExists(string $level, int $id): void
    {
        $exists = match ($level) {
            'classification' => Classification::query()->whereKey($id)->exists(),
            'entity' => Entity::query()->whereKey($id)->exists(),
            'account' => StarlinkAccount::query()->whereKey($id)->exists(),
            default => DistributionPlace::query()->whereKey($id)->exists(),
        };
        if (! $exists) {
            throw new InvalidArgumentException('reference_not_found');
        }
    }

    private function auditDenial(User $actor, User $target, string $level, string $operation, string $reason): void
    {
        $canonical = User::query()->find($actor->id);
        $this->audit->denied('accounts', "scope-grant.{$operation}_denied", $canonical, [
            'target_user_id' => $target->id,
            'level' => in_array($level, self::LEVELS, true) ? $level : 'unknown',
            'reason' => $reason,
        ]);
    }
}
