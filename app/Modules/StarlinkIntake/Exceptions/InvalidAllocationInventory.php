<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

final class InvalidAllocationInventory extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('invalid_allocation_inventory');
    }
}
