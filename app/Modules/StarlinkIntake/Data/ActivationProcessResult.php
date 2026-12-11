<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;

final readonly class ActivationProcessResult
{
    public function __construct(
        public string $status,
        public ?IntakeActivationJob $job = null,
        public ?IntakeActivationFailurePrompt $prompt = null,
        public bool $newlyProcessed = false,
    ) {}
}
