<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * A company-controlled Starlink login, and the LEVANT operational number it names.
 *
 *     ahmadsyria271@…   ->   271
 *     ahmadsham271@…    ->   M271
 *
 * ## Two number FAMILIES, not two device types
 *
 * The prefix decides which family the number belongs to, and nothing else.
 * `271` and `M271` are different LEVANT accounts that can exist side by side,
 * so the two are never collapsed, never converted into each other, and never
 * zero-padded — the digits are carried exactly as the login spells them.
 *
 * What kind of DEVICE the account holds is a separate question, answered by
 * the physical serial (`ProviderDeviceType`). The configuration names the two
 * prefixes `mini_prefix` and `standard_prefix` for historical reasons; here
 * they are read as the M-family and the numeric family, because that is all a
 * login can prove. An `ahmadsham` login with a `4PBA…` dish is an M-numbered
 * account holding a standard device, and that is not a contradiction.
 */
final readonly class CompanyAlias
{
    /** `ahmadsyria…` — a plain numeric account number. */
    public const FAMILY_NUMERIC = 'numeric';

    /** `ahmadsham…` — an `M`-prefixed account number. */
    public const FAMILY_M = 'm_prefixed';

    public function __construct(
        /** The login's local part, lowercase: `ahmadsham271`. */
        public string $localPart,
        public string $family,
        /** The number's digits exactly as written — never trimmed of zeros, never padded. */
        public string $digits,
    ) {}

    /** The LEVANT `account_number` this login names: `271` or `M271`. */
    public function accountNumber(): string
    {
        return $this->family === self::FAMILY_M ? 'M'.$this->digits : $this->digits;
    }
}
