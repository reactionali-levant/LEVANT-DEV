<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

/**
 * A user's resolved row visibility. `seesEverything` comes from the person's
 * effective account scope mode (`AccountScopeModeResolver`), never from a
 * grant row. The four id lists are a UNION: a Classification grant plus one
 * account from another Classification sees both.
 */
final readonly class ResolvedScope
{
    /**
     * @param  list<int>  $classificationIds
     * @param  list<int>  $entityIds
     * @param  list<int>  $placeIds
     * @param  list<int>  $accountIds  exact accounts; they cover nothing but themselves
     */
    public function __construct(
        public bool $seesEverything,
        public array $classificationIds,
        public array $entityIds,
        public array $placeIds,
        /**
         * Hide accounts still waiting to be allocated.
         *
         * A classification supervisor and a sender must never see the
         * activation-ready pool: it is raw allocation inventory, and knowing
         * what is queued invites out-of-band pressure on the FIFO order the
         * whole allocation design exists to protect. Carried on the scope
         * rather than applied per controller so list, detail, search, export
         * and the lookup bot all inherit it from one place.
         */
        public bool $excludesAvailableInventory = false,
        public array $accountIds = [],
    ) {}

    public static function empty(): self
    {
        return new self(false, [], [], []);
    }

    public static function everything(): self
    {
        return new self(true, [], [], []);
    }

    public function isEmpty(): bool
    {
        return ! $this->seesEverything
            && $this->classificationIds === []
            && $this->entityIds === []
            && $this->placeIds === []
            && $this->accountIds === [];
    }
}
