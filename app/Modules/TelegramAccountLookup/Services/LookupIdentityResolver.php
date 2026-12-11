<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

use App\Models\User;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * Turns a Telegram chat id into an authorised platform user, or refuses.
 *
 * The only accepted link is `users.telegram_chat_id`, which is unique and set
 * by an administrator through the admin page. Nothing here creates a user,
 * links a chat by name or username, or infers identity from the Telegram
 * profile — a display name is chosen by its owner and is not evidence.
 *
 * Account-lookup senders are platform users. Intake senders (`intake_senders`)
 * are a separate identity model for a separate bot and confer nothing here.
 *
 * Every check reads live state, so revoking a permission, removing a scope
 * grant or disabling the user takes effect on the sender's next message —
 * there is no cached authorisation to go stale.
 */
final readonly class LookupIdentityResolver
{
    public const DENY_UNKNOWN_CHAT = 'unknown_chat';

    public const DENY_DISABLED = 'user_disabled';

    public const DENY_NO_LOOKUP_PERMISSION = 'missing_lookup_permission';

    public const DENY_NO_ACCOUNT_VIEW = 'missing_account_view';

    /**
     * A scoped role whose assignment is missing, at the wrong level, pointing
     * at a deactivated record, or — for a supervisor — more than one
     * Classification.
     *
     * Such a user would already see nothing — `AccountScopeResolver` fails
     * closed to an empty scope — so this changes no outcome. What it changes is
     * the *reason* in the audit trail: "your account is misconfigured" instead
     * of an indistinguishable run of empty searches that reads like a person
     * hunting for accounts that do not exist.
     */
    public const DENY_ASSIGNMENT_UNUSABLE = 'assignment_unusable';

    public function __construct(
        private PlatformPermissionService $permissions,
        private UserAssignmentService $assignments,
    ) {}

    /**
     * @return array{user:?User,reason:?string}
     *                                          `user` is set only when every check passed. `reason` is one of the
     *                                          DENY_* constants and is for audit and logs — never for the reply,
     *                                          which stays deliberately uninformative.
     */
    public function resolve(string $chatId): array
    {
        $user = User::query()->where('telegram_chat_id', $chatId)->first();

        if ($user === null) {
            return ['user' => null, 'reason' => self::DENY_UNKNOWN_CHAT];
        }
        if ($user->isDisabled()) {
            return ['user' => null, 'reason' => self::DENY_DISABLED];
        }
        if (! $this->permissions->allows($user, PlatformPermissionService::TELEGRAM_LOOKUP_USE)) {
            return ['user' => null, 'reason' => self::DENY_NO_LOOKUP_PERMISSION];
        }
        // Holding the bot permission is not permission to read accounts. Both
        // are required, so a user whose account access is withdrawn loses the
        // bot too without anyone remembering to revoke a second key.
        if (! $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_VIEW)) {
            return ['user' => null, 'reason' => self::DENY_NO_ACCOUNT_VIEW];
        }
        // A supervisor or a sender is scoped by its assignment. A role that
        // needs none — admin, employee — returns no problems here and passes
        // straight through, which is what makes an employee with zero grant
        // rows work: its visibility comes from its effective account scope
        // mode (`AccountScopeModeResolver` — the person's own setting, else
        // the role's default), not from a row somebody has to remember to
        // issue.
        if ($this->assignments->problemsFor($user) !== []) {
            return ['user' => null, 'reason' => self::DENY_ASSIGNMENT_UNUSABLE];
        }

        return ['user' => $user, 'reason' => null];
    }
}
