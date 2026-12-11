<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Services\Identity\BotSenderProvisioningService;
use App\Platform\Auth\Models\UserInvite;
use InvalidArgumentException;

/**
 * One email address is one person. This is where that is enforced.
 *
 * ## The incident this exists for
 *
 * An administrator typed the same address for two different people while adding
 * senders. Nothing refused it, and the second acceptance did not create a second
 * account, it took over the first one: the name was overwritten, the password
 * was replaced by whatever the second person typed, and the grant sync deleted
 * every entity the first person had before inserting the second person s. One
 * account, two people s data, and the first person s access silently gone.
 *
 * The address IS the identity here, so the system genuinely could not tell the
 * two humans apart. What it could do, and did not, was refuse.
 *
 * ## The two cases that must never be confused
 *
 * A different person reusing an existing address is a mistake, and is refused.
 *
 * The same person needing another branch is ordinary, and does not go through an
 * invitation at all: POST /senders/{id}/entities adds a scope while preserving
 * the others, and PUT replaces them deliberately. Both already existed. The
 * defect was that a new-user invitation was ALSO, accidentally, an access change
 * and a password reset. This refuses that use, leaving the explicit operations
 * as the only way to widen access.
 *
 * ## What "established" means
 *
 * password_set_at !== null. The domain s own marker: the same one the sender
 * payload reports as has_password, and the one an administrative password reset
 * clears on purpose so somebody can be onboarded again. An account that has
 * never had a password set is still mid-onboarding, and its pending invitation
 * may legitimately be reissued or corrected.
 */
final readonly class InviteCollisionGuard
{
    /** The address already belongs to somebody who finished onboarding. */
    public const ERR_ESTABLISHED = 'email_belongs_to_existing_account';

    /** A materially different invitation is already pending for this address. */
    public const ERR_PENDING = 'pending_invite_exists';

    /** The address belongs to somebody whose role this invitation would change. */
    public const ERR_ROLE = 'user_role_conflict';

    /** The address is a synthetic bot-only one, which nobody can receive mail at. */
    public const ERR_SYNTHETIC = 'synthetic_bot_address';

    /**
     * The one canonical form of an address, for every writer and every reader.
     *
     * Trim and lower together, always. They were applied inconsistently before:
     * the intake services did both, the platform admin endpoint and the console
     * command lowered without trimming. A comparison that decides whether an
     * address is already taken is only as good as the normalisation on both
     * sides of it, and on MySQL a case-insensitive collation hid half of that
     * while SQLite did not.
     */
    public static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /**
     * May this address be invited at all?
     *
     * @param  string  $role  the role acceptance would apply
     *
     * @throws InvalidArgumentException
     */
    public function assertInvitable(string $email, string $role): void
    {
        /*
         * A bot-only sender's address is derived from their Telegram id and is
         * undeliverable by construction. Inviting one would mail a link into a
         * void and, worse, would treat a synthetic string as an address
         * somebody controls, which is the whole reason the domain is separate.
         *
         * Web access for one of these people is a real address and an ordinary
         * invitation, not this one.
         */
        if (BotSenderProvisioningService::isSyntheticAddress($email)) {
            throw new InvalidArgumentException(self::ERR_SYNTHETIC);
        }

        $existing = User::query()->where('email', self::normalizeEmail($email))->first();
        if ($existing === null) {
            return;
        }

        /*
         * Checked BEFORE the role, deliberately.
         *
         * A matching role used to be read as "this is a resend", which is
         * exactly how a second person walked into the first person s account:
         * both were senders, so the old guard saw nothing wrong. Whether two
         * roles agree says nothing about whether it is the same human.
         */
        if ($existing->password_set_at !== null) {
            throw new InvalidArgumentException(self::ERR_ESTABLISHED);
        }

        // Still onboarding. Reissuing their own invitation is fine; changing
        // the role it would apply is a different act.
        if ($existing->role !== $role) {
            throw new InvalidArgumentException(self::ERR_ROLE);
        }
    }

    /**
     * May this address s pending invitation be rewritten with a new intent?
     *
     * updateOrCreate keyed on the address silently rewrote whatever was pending:
     * name, role, chat id, and through the provisioning row the caller then
     * deleted, the branch the invitee was meant to land in. Person A s pending
     * invitation became Person B s the moment the addresses matched, and A s
     * link stopped working with no record it had existed.
     *
     * Reissuing the SAME invitation stays idempotent: the token rotates, the
     * expiry extends, the intent does not move. A materially different one is
     * refused unless the caller states, explicitly, that it is replacing.
     *
     * Only the platform-level fields are compared here. A module whose
     * invitation carries more, such as the branch on an intake provisioning
     * row, compares that itself: those columns belong to the module, not here.
     *
     * @param  array<string,mixed>  $intent  keys to compare, caller-declared
     *
     * @throws InvalidArgumentException
     */
    public function assertPendingInviteReplaceable(
        string $email,
        array $intent,
        bool $allowReplace = false,
    ): void {
        $pending = $this->usablePendingInvite($email);
        if ($allowReplace || $pending === null) {
            return;
        }

        $current = [
            'name' => (string) $pending->name,
            'role' => (string) $pending->role,
            'telegram_chat_id' => $pending->telegram_chat_id === null
                ? null
                : (string) $pending->telegram_chat_id,
        ];

        // Only what the caller declared. A caller that does not manage a field
        // cannot be told that field changed.
        foreach (array_keys($intent) as $key) {
            if (! array_key_exists($key, $current)) {
                continue;
            }
            if ($current[$key] !== $intent[$key]) {
                throw new InvalidArgumentException(self::ERR_PENDING);
            }
        }
    }

    /** The live pending invitation for this address, if there is one. */
    public function usablePendingInvite(string $email): ?UserInvite
    {
        $pending = UserInvite::query()
            ->where('email', self::normalizeEmail($email))
            ->whereNull('accepted_at')
            ->first();

        return $pending !== null && $pending->isUsable() ? $pending : null;
    }
}
