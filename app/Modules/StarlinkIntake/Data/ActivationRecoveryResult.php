<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

final readonly class ActivationRecoveryResult
{
    public function __construct(
        public string $status,
        public ?int $jobId = null,
        public bool $changed = false,
        public bool $externalAttempted = false,
    ) {}
}
