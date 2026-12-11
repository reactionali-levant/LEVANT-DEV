<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * LEVANT's grant to send one «تغيير الباقة» write on Starlink for one approved
 * request, and its result — see the migration for the one-active rule.
 *
 * Every column is service-written through `forceFill`; nothing is mass
 * assignable.
 *
 * @property int $id
 * @property string $public_id
 * @property string $correlation_id
 * @property int $submission_id
 * @property string $submission_reference
 * @property int $command_revision
 * @property string $current_package
 * @property string $target_package
 * @property string|null $target_product_id
 * @property string $service_line_id
 * @property string $subscription_reference_id
 * @property int|null $starlink_account_id
 * @property string $account_number
 * @property int|null $executed_by_user_id
 * @property string $state
 * @property int|null $active_slot
 * @property Carbon $claimed_at
 * @property Carbon $lease_expires_at
 * @property Carbon|null $reported_at
 * @property Carbon|null $verified_at
 * @property string|null $verified_via
 * @property int|null $provider_http_status
 * @property list<string>|null $provider_error_codes
 */
final class IntakePlanChangeExecution extends Model
{
    /** Granted; a provider write may be in flight. */
    public const STATE_CLAIMED = 'claimed';

    /** Starlink read back the target with nothing pending. Final. */
    public const STATE_VERIFIED = 'verified';

    /** A write may have landed; only a later READ may prove it. Never released. */
    public const STATE_VERIFICATION_UNKNOWN = 'verification_unknown';

    /** Starlink accepted a requested next-cycle schedule; the request stays held until the target is current. */
    public const STATE_SCHEDULED = 'scheduled';

    /** Starlink definitely refused; nothing changed. Releases the request. */
    public const STATE_REFUSED = 'refused';

    public const VERIFIED_BY_CLIENT = 'client';

    public const VERIFIED_BY_PROVIDER_SYNC = 'provider_sync';

    /** How long a fresh claim reads as "in progress" rather than unresolved. */
    public const LEASE_SECONDS = 120;

    /**
     * A data-block (Priority) execution (owner, 2026-10-31), granted only
     * while `PLANS_DATA_BLOCK_WRITES_ENABLED`: a line switched to a Priority
     * configuration, or a Priority line's monthly blocks changed from the
     * next cycle. Null `execution_kind` is a product change.
     */
    public const KIND_DATA_BLOCK_SWITCH = 'data_block_switch';

    public const KIND_DATA_BLOCK_RECURRING = 'data_block_recurring';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'command_revision' => 'integer',
            'current_plan_id' => 'integer',
            'target_plan_id' => 'integer',
            'commercial_selection' => 'array',
            'intent_snapshot' => 'array',
            'provider_eligibility' => 'array',
            'active_slot' => 'integer',
            'claimed_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'reported_at' => 'datetime',
            'verified_at' => 'datetime',
            'provider_http_status' => 'integer',
            'provider_error_codes' => 'array',
            'target_blocks' => 'array',
            'commercial_price_quote_id' => 'integer',
        ];
    }

    public function isDataBlock(): bool
    {
        return in_array($this->execution_kind, [self::KIND_DATA_BLOCK_SWITCH, self::KIND_DATA_BLOCK_RECURRING], true);
    }

    /**
     * What this execution means for the request, in the words the Extension
     * and its refusals use: `in_progress` (granted, within its lease),
     * `unresolved` (a write may have landed and nothing proved it either way),
     * `verified`, or null for a refusal, which holds nothing.
     */
    public function hold(?Carbon $now = null): ?string
    {
        return match ($this->state) {
            self::STATE_VERIFIED => 'verified',
            self::STATE_VERIFICATION_UNKNOWN => 'unresolved',
            self::STATE_SCHEDULED => 'scheduled',
            self::STATE_CLAIMED => ($now ?? now())->lessThan($this->lease_expires_at) ? 'in_progress' : 'unresolved',
            default => null,
        };
    }
}
