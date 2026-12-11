<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Enums;

/**
 * Whether employees consider the unified account usable for normal operational
 * work. Deliberately distinct from AllocationStatus (inventory queue state),
 * service_status (field condition) and financial_status (billing state).
 */
enum AvailabilityStatus: string
{
    case Available = 'available';
    case Unavailable = 'unavailable';
}
