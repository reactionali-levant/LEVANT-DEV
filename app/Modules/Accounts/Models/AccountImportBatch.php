<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $reference
 * @property string $mode
 * @property string $status
 * @property array<string,mixed> $summary
 * @property array<string,mixed>|null $result_summary
 * @property list<int>|null $source_row_sequence
 */
final class AccountImportBatch extends Model
{
    public const MODE_INSERT_ONLY = 'insert_only';

    public const MODE_UPSERT = 'upsert';

    /**
     * Replace All is gone, and the constant stays only so historical batch rows
     * can still be read.
     *
     * It was accepted by the Smart Import preview, guarded by the most tightly
     * held permission in the platform, and did nothing: `MODE_REPLACE_ALL`
     * appeared nowhere in the apply service, so a row absent from the file
     * survived. Demonstrated on a fixture of two accounts and a file naming one —
     * the other was still there afterwards. An operator choosing it believed
     * they had replaced the estate and had performed an upsert.
     *
     * Removed rather than implemented. Doing it properly needs a verified backup,
     * an explicit diff of what would be deleted, a second confirmation, a
     * rollback path and tests for wide deletion — that is a feature with a
     * design of its own, not a third option in a dropdown. Anyone who needs it
     * builds it deliberately.
     *
     * Not in MODES, so it cannot be selected, validated or dispatched.
     */
    public const MODE_REPLACE_ALL = 'replace_all';

    /** The modes an import may actually run in. */
    public const MODES = [self::MODE_INSERT_ONLY, self::MODE_UPSERT];

    protected $table = 'account_import_batches';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'result_summary' => 'array',
            'source_row_sequence' => 'array',
            'expires_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'rollback_expires_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function journal(): HasMany
    {
        return $this->hasMany(AccountImportJournalEntry::class, 'batch_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function isRollbackAvailable(): bool
    {
        return $this->status === 'completed'
            && $this->rolled_back_at === null
            && $this->rollback_expires_at !== null
            && $this->rollback_expires_at->isFuture();
    }
}
