<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

use App\Modules\StarlinkIntake\Models\IntakeActivationJob;

/**
 * What «الايميل مستخدم» / «خذ التالي» did.
 *
 * Three committed outcomes. `replaced` and `waiting_for_account`: the previous
 * attempt ended with the used email, its account is blocked, and the same
 * request continues on `$next` — bound to a new account, or waiting for one.
 * `held`: the serial is the account's own, so nothing moved and `$previous`
 * is still the live attempt, held for internal handling. Every other status
 * committed nothing.
 */
final readonly class ActivationRolloverResult
{
    public const REPLACED = 'replaced';

    public const WAITING_FOR_ACCOUNT = 'waiting_for_account';

    public const HELD = 'held';

    private function __construct(
        public string $status,
        public ?IntakeActivationJob $previous = null,
        public ?IntakeActivationJob $next = null,
        public ?string $blockedAccountNumber = null,
    ) {}

    public static function committed(string $status, IntakeActivationJob $previous, IntakeActivationJob $next, string $blockedAccountNumber): self
    {
        return new self($status, $previous, $next, $blockedAccountNumber);
    }

    public static function held(IntakeActivationJob $attempt): self
    {
        return new self(self::HELD, $attempt);
    }

    public static function refused(string $status, ?IntakeActivationJob $previous = null): self
    {
        return new self($status, $previous);
    }

    public function isCommitted(): bool
    {
        return in_array($this->status, [self::REPLACED, self::WAITING_FOR_ACCOUNT, self::HELD], true);
    }
}
