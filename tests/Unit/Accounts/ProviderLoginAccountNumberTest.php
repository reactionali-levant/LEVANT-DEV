<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\Accounts\ValueObjects\ProviderLoginAccountNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The one parser that turns a Starlink login into a business number.
 *
 * It exists because a standalone account often has no LEVANT row yet — Data
 * Entry has not created it — and the login the supplier paid from is the only
 * identifier that names the device anywhere. The estate's own convention
 * encodes the number in the local part, so the number can be read back out.
 *
 * That is also exactly why it has to be strict. This is a rule that infers a
 * DEVICE from an EMAIL ADDRESS, and every loosening of it invents a number for
 * a row that has none — which then gets compared against an invoice.
 */
final class ProviderLoginAccountNumberTest extends TestCase
{
    /** @return list<array{0:string,1:string}> */
    public static function derivable(): array
    {
        return [
            // `sham` is the mini estate and carries the M.
            ['ahmadsham204@shamstar.site', 'M204'],
            ['ahmadsham26@shamstar.site', 'M26'],
            ['ahmadsham1407@shamstar.site', 'M1407'],
            // `syria` is the standard estate and never does.
            ['ahmadsyria453@shamstar.site', '453'],
            ['ahmadsyria62@shamstar.site', '62'],
            // Normalisation: the address is compared after trim + lowercase,
            // because a login is case-insensitive and a copied cell carries
            // whitespace.
            ['  ahmadsham204@shamstar.site  ', 'M204'],
            ['AhmadSham204@ShamStar.Site', 'M204'],
            ['AHMADSYRIA453@SHAMSTAR.SITE', '453'],
        ];
    }

    #[DataProvider('derivable')]
    public function test_it_derives_the_business_number(string $email, string $expected): void
    {
        $this->assertSame($expected, ProviderLoginAccountNumber::derive($email));
    }

    /** @return list<array{0:mixed}> */
    public static function refused(): array
    {
        return [
            // The attack this parser is written against: a domain that merely
            // STARTS with the real one. Anchoring is the whole defence.
            ['ahmadsham204@shamstar.site.example.com'],
            ['ahmadsyria453@shamstar.site.evil.net'],
            ['ahmadsham204@shamstar.siteX'],
            // ...and one that merely ends with it.
            ['ahmadsham204@evil.shamstar.site'],
            ['ahmadsham204@notshamstar.site'],
            // A prefix that merely contains the real one.
            ['notahmadsham204@shamstar.site'],
            ['xahmadsyria453@shamstar.site'],
            // The `.` in the domain is a literal, not "any character".
            ['ahmadsham204@shamstarXsite'],
            // No digits, or digits somewhere else.
            ['ahmadsham@shamstar.site'],
            ['ahmad204sham@shamstar.site'],
            ['ahmadsham204x@shamstar.site'],
            ['ahmadsham+204@shamstar.site'],
            // A BILLING mailbox. Refused by the parser as well as by the
            // operation-type guard above it — two independent layers, because
            // rendering `bg-13` as a device number is the worst outcome this
            // feature has.
            ['bg-13@shamstar.site'],
            ['bg.13@shamstar.site'],
            ['billing13@shamstar.site'],
            // Nothing at all.
            [''],
            ['   '],
            [null],
            // Past the estate's own 32-character bound, so it could never be a
            // real account number however well-formed the address looks.
            ['ahmadsyria'.str_repeat('9', 40).'@shamstar.site'],
            // Not a string.
            [12345],
            [['ahmadsham204@shamstar.site']],
        ];
    }

    #[DataProvider('refused')]
    public function test_it_derives_nothing_from_anything_else(mixed $email): void
    {
        $this->assertNull(ProviderLoginAccountNumber::derive($email));
    }

    /**
     * Whatever it produces is a number the estate could actually hold.
     *
     * The derived value goes on screen beside numbers that came out of
     * `starlink_accounts`, so it has to be the same kind of thing. Asserted
     * against `AccountNumber` rather than restated, so the day the estate's
     * grammar changes this test fails instead of quietly disagreeing with it.
     */
    #[DataProvider('derivable')]
    public function test_every_derived_number_satisfies_the_estate_grammar(string $email, string $expected): void
    {
        $type = str_starts_with($expected, 'M') ? DeviceType::Mini : DeviceType::Standard;

        $this->assertSame($expected, AccountNumber::from($expected, $type)->value);
    }
}
