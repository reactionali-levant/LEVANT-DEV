<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\ProviderTimestamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Starlink's timestamps are read one explicit way: a stated zone is respected
 * exactly, and no zone means UTC — whatever the process timezone happens to be.
 *
 * Every case runs with the process default set to New York, the zone that
 * would move an offset-less 19:30 onto the next Istanbul day if the old bare
 * `CarbonImmutable::parse()` were still reading it.
 */
final class ProviderTimestampTest extends TestCase
{
    private string $previousZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        parent::tearDown();
    }

    /** @return iterable<string,array{0:string,1:string}> raw, the UTC instant it names */
    public static function stated(): iterable
    {
        yield 'offset-less, as Starlink sends paymentDate' => ['2026-09-30T19:30:00.534925', '2026-09-30 19:30:00'];
        yield 'offset-less, no fraction' => ['2026-09-30T19:30:00', '2026-09-30 19:30:00'];
        yield 'Z' => ['2026-09-30T19:30:00Z', '2026-09-30 19:30:00'];
        yield '+00:00' => ['2026-09-30T19:30:00+00:00', '2026-09-30 19:30:00'];
        yield '+03:00 is three hours earlier in UTC' => ['2026-09-30T19:30:00+03:00', '2026-09-30 16:30:00'];
        yield '-0200 is two hours later in UTC' => ['2026-09-30T19:30:00-0200', '2026-09-30 21:30:00'];
        yield 'a bare date is midnight UTC' => ['2026-09-30', '2026-09-30 00:00:00'];
    }

    #[DataProvider('stated')]
    public function test_a_stated_zone_is_respected_and_none_means_utc(string $raw, string $utc): void
    {
        $parsed = ProviderTimestamp::parse($raw);

        self::assertNotNull($parsed);
        self::assertSame($utc, $parsed->utc()->format('Y-m-d H:i:s'));
    }

    public function test_the_process_timezone_really_was_somewhere_else(): void
    {
        // The control: without the explicit rule, the default would have
        // read the offset-less string in New York.
        self::assertSame('2026-09-30 23:30:00', (new \DateTimeImmutable('2026-09-30T19:30:00'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function test_absent_or_unreadable_is_null_never_a_guess(): void
    {
        foreach ([null, '', '   ', 'not a date', 42, ['2026-09-30']] as $raw) {
            self::assertNull(ProviderTimestamp::parse($raw));
        }
    }
}
