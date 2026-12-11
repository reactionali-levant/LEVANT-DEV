<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

final class ActivationWorkflowDisabled extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('activation_workflow_disabled');
    }
}
