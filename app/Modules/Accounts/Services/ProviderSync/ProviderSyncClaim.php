<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\ProviderSyncRun;

/** What claiming an operation id produced: run it, replay it, or refuse it. */
final readonly class ProviderSyncClaim
{
    public const FRESH = 'fresh';

    public const REPLAY = 'replay';

    /** The id is in use for different evidence. */
    public const DIGEST_MISMATCH = 'digest_mismatch';

    /** The id belongs to another person's operation. */
    public const ACTOR_MISMATCH = 'actor_mismatch';

    /** The same operation is running right now. */
    public const IN_PROGRESS = 'in_progress';

    private function __construct(
        public string $state,
        public ?ProviderSyncRun $run,
    ) {}

    public static function fresh(ProviderSyncRun $run): self
    {
        return new self(self::FRESH, $run);
    }

    public static function replay(ProviderSyncRun $run): self
    {
        return new self(self::REPLAY, $run);
    }

    public static function refused(string $state): self
    {
        return new self($state, null);
    }
}
