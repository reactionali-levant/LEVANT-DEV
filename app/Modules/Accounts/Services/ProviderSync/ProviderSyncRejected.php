<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use RuntimeException;

/**
 * A sync that was not run at all — not a reconciliation outcome.
 *
 * Not permitted, disabled, or an operation id that cannot be honoured. Nothing was read from
 * LEVANT's accounts and nothing was written.
 */
final class ProviderSyncRejected extends RuntimeException
{
    /** The person may not drive operations at all. */
    public const FORBIDDEN = 'forbidden';

    /** `PROVIDER_SYNC_MODE` is off. */
    public const DISABLED = 'provider_sync_disabled';

    /** The operation id is already in use for different evidence or by another person. */
    public const OPERATION_REUSED = 'provider_sync_operation_reused';

    /** The same operation is being processed right now. */
    public const IN_PROGRESS = 'provider_sync_in_progress';

    public function __construct(string $code)
    {
        parent::__construct($code);
    }

    public function code(): string
    {
        return $this->getMessage();
    }
}
