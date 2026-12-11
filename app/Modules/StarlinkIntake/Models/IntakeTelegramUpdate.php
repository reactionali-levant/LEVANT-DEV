<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $update_id
 * @property Carbon $processed_at
 */
final class IntakeTelegramUpdate extends Model
{
    public $timestamps = false;

    protected $fillable = ['update_id', 'processed_at'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
