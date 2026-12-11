<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $update_id
 * @property Carbon $processed_at
 */
final class MailBotTelegramUpdate extends Model
{
    public $timestamps = false;

    protected $table = 'starlink_helper_telegram_updates';

    protected $fillable = ['update_id', 'processed_at'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
