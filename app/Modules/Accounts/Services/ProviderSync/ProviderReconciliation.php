<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * The reconciler's verdict: proceed to write on one account, or a named reason not to.
 *
 * `target` is the account the company alias names, when LEVANT has it. The
 * accounts in `relatedAccountIds` are the OTHER rows the evidence pointed at —
 * the device's registered owner in a mismatch, the holder of a conflicting
 * identifier. Whether an actor may be told who they are is decided later,
 * by whoever renders the answer; this carries the whole estate's truth.
 */
final readonly class ProviderReconciliation
{
    /** Internal only: the evidence agrees and the plan decides EXACT_MATCH or SAFE_PROVIDER_UPDATE. */
    public const PROCEED = 'proceed';

    /**
     * @param  list<int>  $relatedAccountIds
     * @param  array<string,mixed>  $evidence  identifier owners and device types, for review
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $outcome,
        public ?StarlinkAccount $target,
        public array $relatedAccountIds = [],
        public array $evidence = [],
        public array $warnings = [],
    ) {}

    public function mayWrite(): bool
    {
        return $this->outcome === self::PROCEED && $this->target !== null;
    }

    /** @return list<int> every account id the verdict rests on, target first */
    public function accountIds(): array
    {
        $ids = $this->target === null ? [] : [(int) $this->target->getKey()];

        return array_values(array_unique([...$ids, ...$this->relatedAccountIds]));
    }
}
