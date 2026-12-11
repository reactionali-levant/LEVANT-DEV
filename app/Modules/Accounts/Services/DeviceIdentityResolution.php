<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * The answer `DeviceIdentityResolver` gives: one account, or a named refusal.
 *
 * A refusal never carries an account. That is the whole safety property of the
 * conflict case — a caller that reads `account` without checking `isMatched()`
 * gets null rather than one of two disputed rows, so the mistake is a crash in
 * a test rather than a billing mailbox on the wrong account.
 */
final readonly class DeviceIdentityResolution
{
    /**
     * @param  list<string>  $conflictingColumns  which columns disagreed, for diagnostics
     * @param  array<string,int>  $ownersByColumn  column => the account id that holds it, for every
     *                                             identifier that resolved — the evidence behind the
     *                                             answer, which a reconciliation must be able to show
     */
    private function __construct(
        public ?StarlinkAccount $account,
        public ?string $matchedBy,
        public ?string $reason,
        public array $conflictingColumns = [],
        public array $ownersByColumn = [],
    ) {}

    /** @param array<string,int> $ownersByColumn */
    public static function matched(StarlinkAccount $account, string $matchedBy, array $ownersByColumn = []): self
    {
        return new self($account, $matchedBy, null, [], $ownersByColumn);
    }

    public static function notFound(): self
    {
        return new self(null, null, DeviceIdentityResolver::NOT_FOUND);
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string,int>  $ownersByColumn
     */
    public static function conflict(array $columns, array $ownersByColumn = []): self
    {
        return new self(null, null, DeviceIdentityResolver::CONFLICT, $columns, $ownersByColumn);
    }

    public function isMatched(): bool
    {
        return $this->account !== null;
    }
}
