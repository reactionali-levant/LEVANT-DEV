<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use InvalidArgumentException;

/**
 * Who may manage which part of an Intake identity — the one answer for
 * Operators, Classification Supervisors and Senders.
 *
 * Every identity type splits into the same three authorities, each its own
 * permission, asked of `PlatformPermissionService` and of nothing else:
 *
 *  - LIFECYCLE   the record itself: create / invite, link the user, resend,
 *                disable / reactivate, delete;
 *  - ASSIGNMENT  where it acts: an Operator's Classifications, a Supervisor's
 *                one Classification, a Sender's Entities;
 *  - TELEGRAM    which chat is theirs — one key PER TYPE, so authority over
 *                one type's chats is never authority over another's. For a
 *                Sender or Supervisor that is linking the user's chat through
 *                `TelegramLinkService`; for an Operator, putting the chat the
 *                user already holds on duty (it never names one).
 *
 * ## A compound act needs every authority it uses
 *
 * An invitation names a branch, and may name a chat. Creating an Operator puts
 * their user's chat on duty as an Operator. Each is checked as the sum of what
 * it does, so no key is a back door to another: lifecycle alone cannot choose a
 * branch by inviting somebody into it, and cannot put a chat on duty by
 * creating a record that answers to it.
 *
 * ## Telegram never stands alone
 *
 * Each type's chat key also requires that type's LIFECYCLE key, so holding it
 * without the record's key does nothing. There used to be ONE chat key across
 * all three types, and the Sender managers it was carried onto would have
 * silently held the chat half of Operator and Supervisor management the day
 * they were given the record half; the keys were split before it shipped.
 *
 * ## Reading
 *
 * Any authority over a type reads that type's page — a person who may only
 * assign branches still has to see whom they are assigning. Writes ask again,
 * each for its own key.
 *
 * There is no role check here and none may be added: a role is a default
 * bundle of these keys, and a per-person deny on one of them must win over it.
 */
final readonly class IntakeIdentityManagementAuthorizer
{
    public const OPERATOR = 'operator';

    public const SUPERVISOR = 'supervisor';

    public const SENDER = 'sender';

    private const LIFECYCLE = [
        self::OPERATOR => P::INTAKE_OPERATORS_MANAGE,
        self::SUPERVISOR => P::INTAKE_SUPERVISORS_MANAGE,
        self::SENDER => P::SENDERS_MANAGE,
    ];

    private const ASSIGNMENT = [
        self::OPERATOR => P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE,
        self::SUPERVISOR => P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE,
        self::SENDER => P::SENDERS_ENTITIES_MANAGE,
    ];

    private const TELEGRAM = [
        self::OPERATOR => P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
        self::SUPERVISOR => P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
        self::SENDER => P::SENDERS_TELEGRAM_MANAGE,
    ];

    public function __construct(private P $permissions) {}

    /**
     * Refuse unless the actor holds every authority named.
     *
     * Naming none is refused too: a call that asks for nothing would otherwise
     * grant everything, and there is no Intake management act that needs no
     * authority.
     *
     * @throws InvalidArgumentException permission_denied
     */
    public function authorize(
        User $actor,
        string $type,
        bool $lifecycle = false,
        bool $assignment = false,
        bool $telegram = false,
    ): void {
        if (! $this->allows($actor, $type, $lifecycle, $assignment, $telegram)) {
            throw new InvalidArgumentException('permission_denied');
        }
    }

    /** `authorize()` as an answer, for a caller that refuses in its own shape. */
    public function allows(
        User $actor,
        string $type,
        bool $lifecycle = false,
        bool $assignment = false,
        bool $telegram = false,
    ): bool {
        return ($lifecycle || $assignment || $telegram)
            && (! $lifecycle || $this->mayManageLifecycle($actor, $type))
            && (! $assignment || $this->mayManageAssignment($actor, $type))
            && (! $telegram || $this->mayManageTelegram($actor, $type));
    }

    /** @throws InvalidArgumentException permission_denied */
    public function authorizeView(User $actor, string $type): void
    {
        if (! $this->mayView($actor, $type)) {
            throw new InvalidArgumentException('permission_denied');
        }
    }

    public function mayView(User $actor, string $type): bool
    {
        return $this->mayManageLifecycle($actor, $type) || $this->mayManageAssignment($actor, $type);
    }

    public function mayManageLifecycle(User $actor, string $type): bool
    {
        return $this->permissions->allows($actor, self::LIFECYCLE[$type]);
    }

    public function mayManageAssignment(User $actor, string $type): bool
    {
        return $this->permissions->allows($actor, self::ASSIGNMENT[$type]);
    }

    public function mayManageTelegram(User $actor, string $type): bool
    {
        return $this->permissions->allows($actor, self::TELEGRAM[$type])
            && $this->mayManageLifecycle($actor, $type);
    }

    /**
     * The three answers at once, for the capabilities a page renders from.
     *
     * @return array{lifecycle:bool,assignment:bool,telegram:bool}
     */
    public function capabilities(User $actor, string $type): array
    {
        return [
            'lifecycle' => $this->mayManageLifecycle($actor, $type),
            'assignment' => $this->mayManageAssignment($actor, $type),
            'telegram' => $this->mayManageTelegram($actor, $type),
        ];
    }
}
