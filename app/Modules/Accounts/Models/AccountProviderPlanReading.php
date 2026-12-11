<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;

/** Latest clean live provider read; separate from customer and supplier money. */
final class AccountProviderPlanReading extends Model
{
    protected $guarded = ['*'];

    protected $primaryKey = 'starlink_account_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['observed_at' => 'datetime'];
}
