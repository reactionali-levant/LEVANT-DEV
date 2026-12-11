<?php

declare(strict_types=1);

namespace App\Platform\Auth\Support;

/**
 * Whether a person holds one permission, and WHY.
 *
 * The reason is not decoration. The access page shows an administrator the
 * effective result with its source beside it, so that nobody has to work out
 * inheritance in their head — and it can only do that honestly if the source
 * comes from the same decision `allows()` returns, not from a second
 * implementation that re-derives it for display.
 */
final readonly class PermissionDecision
{
    public const SOURCE_DISABLED = 'disabled';

    public const SOURCE_UNKNOWN = 'unknown';

    /** `billing` is an allow-list; this key is not on it. */
    public const SOURCE_BILLING_RESTRICTED = 'billing_restricted';

    /** EXPLICIT_ONLY, held by a named grant. */
    public const SOURCE_NAMED_GRANT = 'named_grant';

    /** EXPLICIT_ONLY, and this person has no named grant. Roles never count. */
    public const SOURCE_NAMED_ONLY = 'named_only';

    public const SOURCE_DENIED = 'denied';

    public const SOURCE_ALLOWED = 'allowed';

    public const SOURCE_ROLE = 'role';

    public const SOURCE_NONE = 'none';

    private function __construct(
        public bool $allowed,
        public string $source,
    ) {}

    public static function granted(string $source): self
    {
        return new self(true, $source);
    }

    public static function refused(string $source): self
    {
        return new self(false, $source);
    }
}
