<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum ActivationDeliveryStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Uncertain = 'uncertain';
}
