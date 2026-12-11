<?php

declare(strict_types=1);

namespace App\Models;

use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Modules\StarlinkHelper\Models\TelegramUser;
use App\Modules\StarlinkHelper\Services\StarlinkAccountAccessService;
use App\Platform\Auth\Models\RecoveryCode;
use App\Platform\Auth\Models\UserTwoFactor;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Platform user.
 *
 * The two-role model is admin / employee. We keep the legacy `is_admin`
 * column for the Starlink helper's existing checks, and a new `role`
 * column drives platform-level authorization. `billing` is a non-admin role
 * with narrow activation permissions; `is_admin` remains false for it.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property bool $is_admin
 * @property string $role a `platform_roles.key` — one of the six shipped roles or an administrator-created one
 * @property string|null $account_scope_mode NULL = the role's default; 'all' / 'restricted' — written only by ScopeGrantService
 * @property int|null $invited_by_user_id
 * @property Carbon|null $invited_at
 * @property Carbon|null $password_set_at
 * @property Carbon|null $disabled_at
 * @property Carbon|null $deleted_at set by UserDeletionService only — the row is a tombstone kept for history
 * @property Carbon|null $last_login_at
 * @property array<int,string>|null $allowed_aliases
 */
class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_EMPLOYEE = 'employee';

    /**
     * The SUPPLIER side of provider billing — the external party with a
     * Starlink Billing-role login. Named before there was an internal
     * counterpart, and deliberately not renamed: production rows, audit history
     * and `BILLING_ALLOWED` all say `billing`.
     */
    public const ROLE_BILLING = 'billing';

    /**
     * Internal financial staff. Reconciles what the supplier billed us.
     *
     * A different actor from `billing` in every way that matters: internal
     * rather than external, reads the whole estate's cost rather than writing
     * one mailbox's, and never captures. The role is a default workspace and
     * permission BUNDLE — every authorization decision still goes through
     * PlatformPermissionService, and `provider-billing.view` remains grantable
     * to a named person who is not Finance.
     */
    public const ROLE_FINANCE = 'finance';

    /** Belongs to exactly one Classification and sees only that branch. */
    public const ROLE_CLASSIFICATION_SUPERVISOR = 'classification_supervisor';

    /**
     * Assigned to one or more Entities, all in one Classification, which is
     * derived from them. The Sender management flow owns those assignments.
     */
    public const ROLE_SENDER = 'sender';

    public const ROLES = [
        self::ROLE_ADMIN,
        self::ROLE_EMPLOYEE,
        self::ROLE_BILLING,
        self::ROLE_FINANCE,
        self::ROLE_CLASSIFICATION_SUPERVISOR,
        self::ROLE_SENDER,
    ];

    /**
     * Roles whose account visibility comes from their intake assignment rows
     * in `user_scope_grants`, never from a scope mode or a generic grant.
     *
     * A classification supervisor holds exactly one `classification_id` row; a
     * sender holds one or more `entity_id` rows. For these two the grant *is*
     * the assignment — written only by the Sender / Supervisor management
     * flows, refused by `ScopeGrantService` — so a missing, wrong-level,
     * inactive or (for a supervisor) duplicated one means no access rather
     * than some access — see UserAssignmentService.
     *
     * @var array<string,string> role => the grant column it must hold
     */
    public const ROLE_ASSIGNMENT_COLUMN = [
        self::ROLE_CLASSIFICATION_SUPERVISOR => 'classification_id',
        self::ROLE_SENDER => 'entity_id',
    ];

    /**
     * Only non-sensitive columns are mass-assignable. Trust-bearing columns
     * (is_admin, role, account_scope_mode, telegram binding, disabled_at,
     * password_set_at, last_login_at, allowed_aliases) are set exclusively via
     * forceFill in the
     * owning service — see .claude/rules/laravel-api.md § 7. Keeping them out of
     * $fillable closes the mass-assignment privilege-escalation hole.
     * Pinned by tests/Feature/Security/UserMassAssignmentTest.php.
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'invited_by_user_id',
        'invited_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'role' => 'string',
            'invited_at' => 'datetime',
            'password_set_at' => 'datetime',
            'disabled_at' => 'datetime',
            'deleted_at' => 'datetime',
            'last_login_at' => 'datetime',
            'allowed_aliases' => 'array',
            'telegram_linked_at' => 'datetime',
        ];
    }

    // -- Relations ------------------------------------------------------------

    public function telegramUser(): HasOne
    {
        return $this->hasOne(TelegramUser::class);
    }

    public function codeRequestLogs(): HasMany
    {
        return $this->hasMany(CodeRequestLog::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invited_by_user_id');
    }

    public function twoFactor(): HasOne
    {
        return $this->hasOne(UserTwoFactor::class);
    }

    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(RecoveryCode::class);
    }

    public function hasTwoFactorEnrolled(): bool
    {
        $tf = $this->twoFactor;

        return $tf !== null && $tf->confirmed_at !== null;
    }

    // -- Role helpers --------------------------------------------------------

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN || (bool) $this->is_admin;
    }

    /**
     * Disabled, or deleted. A deleted user stays disabled as well, and every
     * check that refuses a disabled person — sign-in, each request, tokens,
     * every permission — refuses them through this one answer.
     */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null || $this->deleted_at !== null;
    }

    /**
     * A tombstone (`UserDeletionService`): kept so the history that names this
     * person still names them, and never again somebody who can act.
     */
    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /**
     * Everybody who has not been deleted — what every list of people, every
     * picker and every page that acts on one person reads. A deleted user is
     * reached only through the history that references them.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    /**
     * True if this user is permitted to request a code for the given mailbox.
     *
     * Resolution order:
     *   1. Admin bypass — always allowed.
     *   2. `user_starlink_accounts` table (managed via the admin UI).
     *
     *      Either an exact-email row OR a `prefix*@domain` wildcard row
     *      that matches.
     *   3. Legacy `users.allowed_aliases` JSON column — substring match,
     *      kept for backward compatibility with installs whose grants
     *      were applied via env-driven seeders before this table existed.
     *      The admin UI no longer writes here.
     */
    public function canAccessAccount(string $email): bool
    {
        // A disabled person reaches no mailbox, whatever grants survive them.
        if ($this->isDisabled()) {
            return false;
        }

        if ($this->isAdmin()) {
            return true;
        }

        // 2. New per-user grants (exact + wildcard). Resolved via the
        // service so the matching rules live in one place.
        try {
            /** @var StarlinkAccountAccessService $svc */
            $svc = app(StarlinkAccountAccessService::class);
            if ($svc->userCanAccess($this, $email)) {
                return true;
            }
        } catch (\Throwable) {
            // Service container not booted (very early code paths in some
            // tests) — fall through to the legacy allow-list.
        }

        // 3. Legacy substring allow-list (kept for backwards compatibility).
        $allowed = $this->allowed_aliases ?? [];
        if (empty($allowed)) {
            return false;
        }

        $needle = mb_strtolower($email);
        foreach ($allowed as $pattern) {
            $pattern = mb_strtolower(trim((string) $pattern));
            if ($pattern !== '' && str_contains($needle, $pattern)) {
                return true;
            }
        }

        return false;
    }

    protected function isStarlinkOperator(): Attribute
    {
        return Attribute::get(fn (): bool => $this->isAdmin() || ! empty($this->allowed_aliases));
    }
}
