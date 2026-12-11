<?php

declare(strict_types=1);

namespace App\Platform\Telegram;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One bot's runtime settings — see the migration. Written only by
 * `BotRuntimeMaintenance`, through `forceFill`; nothing is mass assignable.
 *
 * @property int $id
 * @property string $bot
 * @property bool $maintenance_enabled
 * @property Carbon|null $maintenance_changed_at
 * @property int|null $maintenance_changed_by_user_id
 */
final class TelegramBotRuntimeSetting extends Model
{
    protected $table = 'telegram_bot_runtime_settings';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'maintenance_enabled' => 'boolean',
            'maintenance_changed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function maintenanceChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maintenance_changed_by_user_id');
    }
}
