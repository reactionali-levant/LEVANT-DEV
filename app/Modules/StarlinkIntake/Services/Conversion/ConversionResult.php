<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;

/**
 * What one conversion attempt did: proposed (and now waiting for the
 * Classification Supervisor — every conversion does), or refused with a
 * reason code.
 */
final readonly class ConversionResult
{
    private function __construct(
        public ?string $refusal,
        public ?IntakeSubmission $submission = null,
        public ?IntakeSubmissionConversion $conversion = null,
    ) {}

    public static function refused(string $code): self
    {
        return new self($code);
    }

    public static function converted(IntakeSubmission $submission, IntakeSubmissionConversion $conversion): self
    {
        return new self(null, $submission, $conversion);
    }

    public function ok(): bool
    {
        return $this->refusal === null;
    }
}
