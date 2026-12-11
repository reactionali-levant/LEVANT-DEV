<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;
use Throwable;

final class IncompleteActivationData extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('incomplete_activation_data', previous: $previous);
    }
}
