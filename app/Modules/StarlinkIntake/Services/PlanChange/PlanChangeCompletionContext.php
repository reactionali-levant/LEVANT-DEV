<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;

/**
 * The account read-locked before a manual completion takes the request lock.
 *
 * The request used as a lock hint grants no authority. After the normal authorization
 * checks, the locked request must still name this identity and revision; a
 * conversion in between is refused rather than locking another account in
 * the opposite order to provider verification.
 */
final readonly class PlanChangeCompletionContext
{
    public function __construct(
        public int $submissionId,
        public int $commandRevision,
        public string $identifierType,
        public string $identifierValue,
        public ?StarlinkAccount $account,
    ) {}

    public function matches(IntakeSubmission $submission): bool
    {
        return (int) $submission->getKey() === $this->submissionId
            && $submission->command === 'plan_change'
            && (int) $submission->command_revision === $this->commandRevision
            && $submission->identifier_type === $this->identifierType
            && trim((string) $submission->identifier_value) === $this->identifierValue;
    }
}
