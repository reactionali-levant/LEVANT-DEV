<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * What the provider says a physical terminal IS, as evidence rather than as a
 * decision.
 *
 * ## The provider's field names are not ours
 *
 * Starlink's service-line response and LEVANT's columns disagree about the word
 * "serial", and the disagreement is the kind that silently swaps two values:
 *
 *     dishSerialNumber   -> serial_number   (the DEVICE serial, `4PBA…`)
 *     serialNumber       -> kit_number      (the KIT, `KIT…`)
 *     userTerminalId     -> ut_number       (the terminal id)
 *     accountReferenceId -> acc_number      (metadata; NOT identity)
 *
 * The constructor names are the provider's, because this object is the boundary
 * where a provider payload becomes ours; everything below it speaks in column
 * names. Naming them anything else here would move the translation somewhere
 * less visible.
 *
 * The database columns are NOT renamed to match the provider. `serial_number`
 * has meant the dish serial across the estate, the activation contract and the
 * workbook since before this endpoint was read, and renaming a column to settle
 * a vocabulary argument would rewrite that history.
 *
 * ## ACC rides along, and is never identity
 *
 * `accountReferenceId` is carried as provider context for recording and
 * diagnosis. It is never passed to matching: a transferred device keeps its
 * dish and gets a new ACC, so identifying by ACC loses the device exactly when
 * it moves.
 */
final readonly class ProviderDeviceIdentity
{
    public function __construct(
        /** Starlink `dishSerialNumber` -> `serial_number`. */
        public ?string $dishSerialNumber = null,
        /** Starlink `serialNumber` -> `kit_number`. */
        public ?string $kitNumber = null,
        /** Starlink `userTerminalId` -> `ut_number`. */
        public ?string $userTerminalId = null,
        /** Starlink `accountReferenceId` -> `acc_number`. Metadata only. */
        public ?string $accountReferenceId = null,
    ) {}

    /**
     * From the wire shape the operations API accepts.
     *
     * Snake_case keys, because that is the API contract; unknown keys are
     * ignored rather than trusted, and every value is taken as a string or
     * dropped. A client cannot smuggle an array or an object into a lookup.
     *
     * @param  array<string,mixed>  $payload
     */
    public static function fromRequest(array $payload): self
    {
        $text = static fn (string $key): ?string => is_string($payload[$key] ?? null)
            ? $payload[$key]
            : null;

        return new self(
            dishSerialNumber: $text('dish_serial_number'),
            kitNumber: $text('kit_number'),
            userTerminalId: $text('user_terminal_id'),
            accountReferenceId: $text('account_reference_id'),
        );
    }

    /** Does this carry any identity evidence at all? ACC is not evidence. */
    public function hasEvidence(): bool
    {
        foreach ([$this->dishSerialNumber, $this->kitNumber, $this->userTerminalId] as $value) {
            if ($value !== null && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }
}
