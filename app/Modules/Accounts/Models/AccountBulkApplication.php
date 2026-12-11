<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A bulk edit applied under a preview token — a notes append or a plan —
 * by that preview's operation id.
 *
 * Kept only as long as that preview's token can be presented: a token lives
 * a day (AccountBulkSeal::TTL_SECONDS), and rows older than two days are
 * pruned by the scheduled `model:prune`.
 *
 * @property int $id
 * @property string $operation_id
 * @property string $operation
 * @property int $user_id
 * @property int $selected
 * @property int $changed
 */
final class AccountBulkApplication extends Model
{
    use MassPrunable;

    public const KEEP_DAYS = 2;

    public $timestamps = false;

    protected $table = 'account_bulk_applications';

    protected $guarded = ['*'];

    protected $casts = ['applied_at' => 'immutable_datetime'];

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('applied_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
