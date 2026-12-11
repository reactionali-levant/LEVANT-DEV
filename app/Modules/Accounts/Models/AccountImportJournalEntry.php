<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one import did to one account, and what that account looked like first.
 *
 * `previous_state` holds only the columns the import actually changed, so a
 * rollback restores those and leaves any concurrent edit to other columns
 * alone.
 *
 * @property string $operation
 * @property array<string,mixed>|null $previous_state
 */
final class AccountImportJournalEntry extends Model
{
    public const OP_INSERTED = 'inserted';

    public const OP_UPDATED = 'updated';

    public const OP_ARCHIVED = 'archived';

    public const OP_DELETED = 'deleted';

    protected $table = 'account_import_journal';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['previous_state' => 'array'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AccountImportBatch::class, 'batch_id');
    }
}
