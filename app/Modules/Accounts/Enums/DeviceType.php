<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Enums;

enum DeviceType: string
{
    case Standard = 'standard';
    case Mini = 'mini';
}
