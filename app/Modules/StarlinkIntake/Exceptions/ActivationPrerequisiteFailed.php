<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

final class ActivationPrerequisiteFailed extends RuntimeException
{
    public function __construct(string $code = 'activation_prerequisite_failed')
    {
        parent::__construct($code);
    }
}
