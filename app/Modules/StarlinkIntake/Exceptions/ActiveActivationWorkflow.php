<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

final class ActiveActivationWorkflow extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('active_activation_workflow');
    }
}
