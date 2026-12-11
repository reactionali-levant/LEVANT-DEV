<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum ActivationActionType: string
{
    case Activate = 'activate';
    case Fail = 'fail';
}
