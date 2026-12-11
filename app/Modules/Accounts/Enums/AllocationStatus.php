<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Enums;

enum AllocationStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Activated = 'activated';
    case Disabled = 'disabled';
}
