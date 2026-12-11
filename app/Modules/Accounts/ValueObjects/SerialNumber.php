<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Enums\DeviceType;
use InvalidArgumentException;
use LogicException;

/**
 * A device serial number, as the current LEVANT estate defines one.
 *
 * The owner's confirmed formats: a family prefix, eight digits, then a
 * three-character alphanumeric suffix — optional for `4PBA` and `M1HT`,
 * always present for `M1FV` (`GRAMMAR`). The confirmed families map to
 * Standard (`4PBA`) or Mini (`M1HT`, `M1FV`). Unknown prefixes are never
 * inferred by first letter.
 *
 * This is the one place the families and their formats are written. Every
 * message that names them is built from `FAMILIES` and `EXAMPLES`
 * (`SerialFamiliesCopyTest` fails on a copy anywhere else): the M1FV family
 * once reached the grammar while the bot still told people a serial starts
 * with `4PBA` or `M1HT`.
 *
 * Activation identity is the serial and nothing else. KIT and UT identifiers
 * fail here by construction, which is what enforces "serial only" at the type
 * level rather than by every caller remembering it.
 */
final readonly class SerialNumber
{
    public const ERR = 'invalid_serial_number';

    /** The device families the current estate contains. */
    public const FAMILIES = ['4PBA', 'M1HT', 'M1FV'];

    /**
     * What follows each family's prefix and its eight digits.
     *
     * `M1FV` was first read off one label, `M1FV01061750TRK`, and written as
     * three LETTERS; the next label ended in `D9D` and a real New Activation
     * was refused as an invalid serial (2026-11-14). Its suffix is the same
     * three letters-or-digits as the other families'. It stays required: both
     * M1FV labels seen carry one.
     *
     * @var array<string,string>
     */
    private const GRAMMAR = [
        '4PBA' => '(?:[A-Z0-9]{3})?',
        'M1HT' => '(?:[A-Z0-9]{3})?',
        'M1FV' => '[A-Z0-9]{3}',
    ];

    /** One made-up valid serial per family, for the examples people are shown. */
    public const EXAMPLES = [
        '4PBA' => '4PBA00012345',
        'M1HT' => 'M1HT00012345',
        'M1FV' => 'M1FV00012345A1B',
    ];

    /**
     * Which device each family is, by its EXACT prefix.
     *
     * Never by a first letter. `ProviderDeviceType::fromDishSerial()` reads
     * Starlink's dish serials and calls anything starting with `M` a Mini; a
     * New Activation is decided from a serial that has already passed the
     * grammar above, so only the mapped exact families can name a type.
     *
     * @var array<string,DeviceType>
     */
    private const DEVICE_TYPES = [
        '4PBA' => DeviceType::Standard,
        'M1HT' => DeviceType::Mini,
        'M1FV' => DeviceType::Mini,
    ];

    /**
     * Trimmed on both ends before validation: ordinary whitespace plus the
     * characters a copy-paste from a phone actually drags along — no-break
     * space, the LRM/RLM directional marks an RTL chat inserts, and a BOM.
     */
    private const SURROUNDING = '/^[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+|[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+$/u';

    private function __construct(public string $value) {}

    public static function from(string $raw): self
    {
        $value = self::normalize($raw);
        foreach (self::GRAMMAR as $family => $suffix) {
            if (preg_match('/^'.preg_quote($family, '/').'\d{8}'.$suffix.'$/', $value) === 1) {
                return new self($value);
            }
        }

        throw new InvalidArgumentException(self::ERR);
    }

    /**
     * The device this serial is (owner, 2026-10-14: the New Activation wizard
     * no longer asks). Only a validated serial exists, so the family is one of
     * the exact families the grammar accepts and each has a mapping.
     */
    public function deviceType(): DeviceType
    {
        foreach (self::DEVICE_TYPES as $family => $type) {
            if (str_starts_with($this->value, $family)) {
                return $type;
            }
        }

        throw new LogicException('a validated serial family has no device type');
    }

    public static function tryFrom(?string $raw): ?self
    {
        if ($raw === null) {
            return null;
        }

        try {
            return self::from($raw);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Whether a family's three-character suffix is required (else optional). */
    public static function suffixRequired(string $family): bool
    {
        return ! str_ends_with(self::GRAMMAR[$family], ')?');
    }

    /** Whether `$token` merely starts like a serial family — a shape, not a validation. */
    public static function looksLikeFamily(string $token): bool
    {
        foreach (self::FAMILIES as $family) {
            if (str_starts_with($token, $family) && preg_match('/^[A-Z0-9]*$/', $token) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The lookup form: same trim and case rules, no shape veto.
     *
     * Database lookups and imports need to find serials that predate the
     * grammar, so they normalise without validating — a stored historic value
     * and a typed one must meet on the same string even when neither would
     * pass `from()`.
     */
    public static function normalize(string $raw): string
    {
        return strtoupper((string) preg_replace(self::SURROUNDING, '', $raw));
    }
}
