<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountNumberTest extends TestCase
{
    #[DataProvider('validNumbers')]
    public function test_normalizes_and_validates_account_numbers(string $raw, DeviceType $type, string $expected, int $numeric): void
    {
        $number = AccountNumber::from($raw, $type);
        self::assertSame($expected, $number->value);
        self::assertSame($numeric, $number->numericPart);
    }

    public static function validNumbers(): array
    {
        return [
            ['500', DeviceType::Standard, '500', 500],
            ['00123', DeviceType::Standard, '00123', 123],
            ['1427', DeviceType::Standard, '1427', 1427],
            ['m500', DeviceType::Mini, 'M500', 500],
            ['m00123', DeviceType::Mini, 'M00123', 123],
        ];
    }

    #[DataProvider('invalidNumbers')]
    public function test_rejects_number_for_wrong_device_type(string $raw, DeviceType $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        AccountNumber::from($raw, $type);
    }

    public static function invalidNumbers(): array
    {
        return [
            ['M500', DeviceType::Standard],
            ['500', DeviceType::Mini],
            ['mABC', DeviceType::Mini],
            ['50A', DeviceType::Standard],
        ];
    }
}
