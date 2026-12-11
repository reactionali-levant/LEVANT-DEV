<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A direct sync that could not safely write, kept for review.
 *
 * Written only by `ReconciliationCaseRecorder`. Nothing resolves a case
 * automatically; `resolved_at` exists for the admin workspace that will.
 *
 * @property int $id
 * @property string $outcome
 * @property string $status
 * @property string|null $open_key
 * @property string|null $provider_account_number
 * @property int|null $target_account_id
 * @property array<int,int> $related_account_ids
 * @property array<string,mixed> $evidence
 * @property int $occurrences
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property int|null $last_sync_run_id
 * @property int|null $last_actor_user_id
 * @property Carbon|null $resolved_at
 */
final class ProviderReconciliationCase extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    /**
     * Not a sync outcome — the sync that finds it succeeds — but a finding
     * all the same: Starlink's billing contact and LEVANT's mailbox differ.
     * Kept in `outcome` beside the reconciliation outcomes it is reviewed with.
     */
    public const BILLING_MAILBOX_MISMATCH = 'billing_mailbox_mismatch';

    protected $table = 'provider_reconciliation_cases';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'related_account_ids' => 'array',
            'evidence' => 'array',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
