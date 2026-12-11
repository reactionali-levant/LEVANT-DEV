<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Provider termination schedule, never proof of a stopped or paused service.
 * `status_applied_at`: LEVANT wrote «إيقاف مؤقت» itself when the date passed
 * (owner, 2026-11-20) — its own record, still not a stop anybody read.
 */
final class ProviderServiceSchedule extends Model
{
    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    // Database values are UTC regardless of the application's display timezone.
    protected function asDateTime($value)
    {
        if (is_string($value)) {
            return Carbon::parse($value, 'UTC');
        }

        return parent::asDateTime($value);
    }

    protected function casts(): array
    {
        return [
            'effective_at' => 'immutable_datetime',
            'observed_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'status_applied_at' => 'immutable_datetime',
            'can_resume_service' => 'boolean',
        ];
    }
}
