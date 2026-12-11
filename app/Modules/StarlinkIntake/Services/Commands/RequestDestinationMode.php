<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

enum RequestDestinationMode: string
{
    case NewDestination = 'new_destination';

    case ExistingAccount = 'existing_account';
}
