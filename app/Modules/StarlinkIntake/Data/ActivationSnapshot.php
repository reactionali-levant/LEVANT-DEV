<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Exceptions\IncompleteActivationData;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeValidator;

final readonly class ActivationSnapshot
{
    public function __construct(
        public int $submissionId,
        public int $classificationId,
        public string $classificationName,
        public DeviceType $deviceType,
        public ActivationPackage $package,
        public string $identifierType,
        public string $identifierValue,
        public string $customerName,
        public string $entity,
        // Null when the request named no «الجهة الفرعية» — optional metadata.
        public ?string $distributionPlace,
    ) {}

    public static function fromSubmission(IntakeSubmission $submission, ActivationPackage $package, IntakeValidator $validator): self
    {
        try {
            /*
             * Preserve the filed snapshot except for M1FV. That family was
             * accepted while the bot temporarily asked the sender to guess;
             * its confirmed Mini type now wins for an approval-pending request
             * too. All other already-filed requests keep their saved type.
             */
            $draft = NewActivationData::fromArray([
                'identifier_type' => $submission->identifier_type,
                'identifier_value' => $submission->identifier_value,
                'holder_name' => $submission->holder_name,
                'entity' => $submission->entity ?? $submission->customer_party,
                'distribution_place' => $submission->distribution_place,
                'priority' => $submission->priority,
            ], $validator);
            $deviceType = str_starts_with($draft->identifierValue, 'M1FV')
                ? $draft->deviceType
                : DeviceType::from($validator->normalizeType((string) $submission->device_type));
        } catch (\InvalidArgumentException $e) {
            throw new IncompleteActivationData(previous: $e);
        }

        // A request that is not filed under a classification cannot be activated:
        // there is no inventory bucket to draw from and no group to answer in.
        if ($submission->classification_id === null || trim((string) $submission->party_name_snapshot) === '') {
            throw new IncompleteActivationData;
        }

        return new self(
            $submission->id,
            $submission->classification_id,
            trim((string) $submission->party_name_snapshot),
            $deviceType,
            $package,
            $draft->identifierType,
            $draft->identifierValue,
            $draft->customerName,
            $draft->entity,
            $draft->distributionPlace,
        );
    }
}
