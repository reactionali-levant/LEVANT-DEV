<?php

declare(strict_types=1);

namespace App\Platform\Auth\Models;

use Illuminate\Database\Eloquent\Model;

final class PlatformPermission extends Model
{
    protected $fillable = ['key'];
}
