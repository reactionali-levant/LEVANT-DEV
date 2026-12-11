<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One direct-sync operation: the idempotency record and its outcome.
 *
 * Everything is written through `ProviderSyncRunStore` with `forceFill`; there
 * is nothing a request may mass-assign.
 *
 * @property int $id
 * @property string $client_operation_id
 * @property int|null $actor_user_id
 * @property string $snapshot_digest
 * @property string $mode
 * @property string $status
 * @property string|null $outcome
 * @property int|null $starlink_account_id
 * @property string|null $provider_account_number
 * @property array<int,string>|null $changed_fields
 * @property array<int,string>|null $warnings
 * @property array<string,mixed>|null $result
 * @property string|null $extension_version
 * @property Carbon|null $observed_at
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 */
final class ProviderSyncRun extends Model
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    /** The operation threw before it finished; nothing it did survived, and it may run again. */
    public const STATUS_FAILED = 'failed';

    protected $table = 'provider_sync_runs';

    protected $guarded = ['*'];

    /**
     * When the last LIVE sync that wrote this account cleanly finished. A
     * shadow run changed nothing, and a refused, conflicting or failed one did
     * not bring LEVANT up to date, so none of them is "last synced". One
     * definition for the Extension's panel and the plan-change request.
     */
    public static function lastCleanLiveSyncAt(int $starlinkAccountId): ?Carbon
    {
        $run = self::query()
            ->where('starlink_account_id', $starlinkAccountId)
            ->where('mode', ProviderSyncMode::LIVE)
            ->where('status', self::STATUS_COMPLETED)
            ->whereIn('outcome', [ProviderSyncOutcome::EXACT_MATCH, ProviderSyncOutcome::SAFE_PROVIDER_UPDATE])
            ->whereNotNull('completed_at')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->first(['completed_at']);

        return $run?->completed_at;
    }

    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'warnings' => 'array',
            'result' => 'array',
            'observed_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
