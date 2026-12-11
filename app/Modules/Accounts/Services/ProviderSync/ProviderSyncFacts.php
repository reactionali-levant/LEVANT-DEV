<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\Accounts\ValueObjects\ProviderSuspension;

/**
 * What the server concluded from one snapshot, before it looked at LEVANT.
 *
 * `fields` are provider-owned columns in `ProviderDetailsWriter` terms, and
 * only the ones the evidence actually supports: a value the provider did not
 * report, or reported from a read that failed, is ABSENT — never null — so it
 * cannot clear what LEVANT already holds.
 */
final readonly class ProviderSyncFacts
{
    /**
     * @param  array<string,mixed>  $fields
     * @param  list<string>  $warnings  stable codes: what was left unwritten, and why
     */
    public function __construct(
        public CompanyAliasResolution $alias,
        /** An outcome that stops the sync before LEVANT is consulted, or null. */
        public ?string $blockingOutcome,
        /** Which read or evidence caused the block, for diagnosis. */
        public ?string $blockingReason,
        public ProviderDeviceIdentity $device,
        public ?string $accountReference,
        public ?DeviceType $detectedDeviceType,
        public array $fields,
        public array $warnings,
        /**
         * What the «إيقاف مؤقت» in `fields` was read as — paused, or ended
         * (`Event::STOP_CAUSE_*`) — and null when no stop is written. Decided
         * with the status, so no second reading of the flags can disagree.
         */
        public ?string $stopCause = null,
        /** The suspension this read wrote no status for, or null. */
        public ?ProviderSuspension $suspension = null,
    ) {}
}
