<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Enums\DeviceType;
use InvalidArgumentException;

final readonly class AccountNumber
{
    private function __construct(
        public string $value,
        public DeviceType $deviceType,
        public int $numericPart,
    ) {}

    public static function from(string $raw, DeviceType $deviceType): self
    {
        $value = strtoupper(trim($raw));
        $pattern = $deviceType === DeviceType::Standard ? '/^\d+$/' : '/^M\d+$/';
        if ($value === '' || strlen($value) > 32 || preg_match($pattern, $value) !== 1) {
            throw new InvalidArgumentException('invalid_account_number');
        }

        $digits = $deviceType === DeviceType::Mini ? substr($value, 1) : $value;
        // FILTER_VALIDATE_INT rejects otherwise valid decimal strings with a
        // leading zero. The account number is an immutable string identity, so
        // those zeroes stay in `value`; only the derived ordering component is
        // stripped before its integer range check.
        $integerDigits = ltrim($digits, '0');
        $integerDigits = $integerDigits === '' ? '0' : $integerDigits;
        $numeric = filter_var($integerDigits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($numeric === false) {
            throw new InvalidArgumentException('invalid_account_number');
        }

        return new self($value, $deviceType, $numeric);
    }
}
