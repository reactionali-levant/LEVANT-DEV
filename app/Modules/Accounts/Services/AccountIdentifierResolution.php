<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * The answer `AccountIdentifierResolver` gives, and nothing more.
 *
 * Three outcomes on purpose. `NOT_MATCHED` deliberately covers "no such
 * identifier", "outside the caller's base query" and "not a plausible
 * identifier at all" — the resolver cannot tell them apart because the scope
 * arrives already applied, and a caller that could tell them apart would be
 * holding an existence oracle. `AMBIGUOUS` means more than one DISTINCT
 * account matched across columns; it exists to fail closed, never to pick.
 */
final readonly class AccountIdentifierResolution
{
    public const MATCHED = 'matched';

    public const NOT_MATCHED = 'not_matched';

    public const AMBIGUOUS = 'ambiguous';

    private function __construct(
        public string $outcome,
        public ?StarlinkAccount $account = null,
        /** one of AccountIdentifierResolver::COLUMNS, in priority order */
        public ?string $matchedBy = null,
    ) {}

    public static function matched(StarlinkAccount $account, string $matchedBy): self
    {
        return new self(self::MATCHED, $account, $matchedBy);
    }

    public static function notMatched(): self
    {
        return new self(self::NOT_MATCHED);
    }

    public static function ambiguous(): self
    {
        return new self(self::AMBIGUOUS);
    }

    public function isMatched(): bool
    {
        return $this->outcome === self::MATCHED;
    }
}
