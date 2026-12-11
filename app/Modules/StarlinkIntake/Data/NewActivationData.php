<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use InvalidArgumentException;

final readonly class NewActivationData
{
    private function __construct(
        public string $identifierType,
        public string $identifierValue,
        public string $customerName,
        public string $entity,
        // Optional metadata (owner, 2026-10-20): a New Activation for a branch
        // with no «الجهة الفرعية» is complete without one. Null, never a
        // stand-in name.
        public ?string $distributionPlace,
        public DeviceType $deviceType,
        public string $priority,
        public ?int $classificationId = null,
        public ?string $classificationName = null,
        // Kept as a separate field only because the wizard fills it before the
        // sender's classification is applied. Both end up as the same id: the
        // classification a request is filed under IS the one that routes it.
        public ?int $hierarchyClassificationId = null,
        public ?int $hierarchyEntityId = null,
        public ?int $hierarchyPlaceId = null,
        // «رقم الكتاب»; null reads as `not_asked` (see bookNumber()).
        private ?BookNumber $book = null,
    ) {}

    public function bookNumber(): BookNumber
    {
        return $this->book ?? BookNumber::notAsked();
    }

    /** @param array<string,mixed> $input */
    public static function fromArray(array $input, IntakeValidator $validator): self
    {
        $identifier = $validator->validateIdentifier((string) ($input['identifier_value'] ?? ''));
        if ($identifier['type'] !== ($input['identifier_type'] ?? null)) {
            throw new InvalidArgumentException('identifier_type_mismatch');
        }
        $priority = trim((string) ($input['priority'] ?? ''));
        if (! in_array($priority, ['critical', 'urgent', 'high', 'normal', 'low'], true)) {
            throw new InvalidArgumentException('invalid_priority');
        }

        return new self(
            $identifier['type'],
            $identifier['value'],
            $validator->validateName((string) ($input['holder_name'] ?? '')),
            $validator->validateEntity((string) ($input['entity'] ?? $input['customer_party'] ?? '')),
            self::optionalPlace($input['distribution_place'] ?? null, $validator),
            // Exact supported serial families derive their type. Any stale
            // client-side choice is ignored, including for M1FV (Mini).
            DeviceType::from($identifier['device_type']),
            $priority,
            hierarchyClassificationId: isset($input['classification_id']) ? (int) $input['classification_id'] : null,
            hierarchyEntityId: isset($input['entity_id']) ? (int) $input['entity_id'] : null,
            hierarchyPlaceId: isset($input['distribution_place_id']) ? (int) $input['distribution_place_id'] : null,
            // Held to its three-state invariant on the way in, whatever
            // stored the answers.
            book: BookNumber::fromStored(
                isset($input['book_number_status']) ? (string) $input['book_number_status'] : null,
                isset($input['book_number']) ? (string) $input['book_number'] : null,
            ),
        );
    }

    /**
     * The Place name when one was recorded — held to the same rule as ever —
     * and null when none was. Blank is none: the wizard writes null for a
     * branch with no Place, and a stored request carries whatever it was
     * filed with.
     */
    private static function optionalPlace(mixed $raw, IntakeValidator $validator): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        return $validator->validateDistributionPlace((string) $raw);
    }

    /**
     * Stamps the classification the sender files under.
     *
     * It fills the hierarchy id as well: a sender has exactly one classification,
     * so a request routed by it and a request filed under it cannot differ.
     */
    public function withClassification(Classification $classification): self
    {
        return new self(
            $this->identifierType, $this->identifierValue, $this->customerName,
            $this->entity, $this->distributionPlace, $this->deviceType, $this->priority,
            $classification->id, trim($classification->name),
            $classification->id, $this->hierarchyEntityId, $this->hierarchyPlaceId,
            $this->book,
        );
    }

    /** @return array<string,mixed> */
    public function toWizardAttributes(): array
    {
        return [
            'command' => 'new_activation',
            'identifier_type' => $this->identifierType,
            'identifier_value' => $this->identifierValue,
            'holder_name' => $this->customerName,
            'entity' => $this->entity,
            'distribution_place' => $this->distributionPlace,
            'device_type' => $this->deviceType->value,
            'priority' => $this->priority,
            ...$this->bookNumber()->columns(),
            'payload' => [],
            // Carried through the review boundary so finalize() persists the
            // structured hierarchy alongside the text snapshots.
            'classification_id' => $this->hierarchyClassificationId,
            'entity_id' => $this->hierarchyEntityId,
            'distribution_place_id' => $this->hierarchyPlaceId,
        ];
    }
}
