<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum ForwardingOutcome: string
{
    case Forwarded = 'forwarded';
    case AlreadyForwarded = 'already_forwarded';
    /** The Classification has no configured, active, well-formed group. */
    case NoGroup = 'classification_group_missing';
}
