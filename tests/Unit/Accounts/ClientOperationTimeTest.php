<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The edges of the window in which LEVANT believes a client's operation time.
 * Each boundary is asserted from both sides, so a moved limit fails here.
 */
final class ClientOperationTimeTest extends TestCase
{
    private const RECEIVED = '2026-09-27T22:00:00Z';

    public function test_the_clock_may_be_off_by_the_allowed_skew_and_no_more(): void
    {
        $received = CarbonImmutable::parse(self::RECEIVED);
        $at = static fn (int $seconds): string => $received->addSeconds($seconds)->format('Y-m-d\TH:i:s.v\Z');

        $this->assertTrue(ClientOperationTime::assess($at(-600), $at(ClientOperationTime::MAX_CLOCK_SKEW_SECONDS), $received)->trusted);
        $this->assertTrue(ClientOperationTime::assess($at(-600), $at(-ClientOperationTime::MAX_CLOCK_SKEW_SECONDS), $received)->trusted);

        $fast = ClientOperationTime::assess($at(-600), $at(ClientOperationTime::MAX_CLOCK_SKEW_SECONDS + 1), $received);
        $this->assertFalse($fast->trusted);
        $this->assertSame(ClientOperationTime::UNTRUSTED_CLOCK_SKEW, $fast->reason);
        $this->assertFalse(ClientOperationTime::assess($at(-600), $at(-ClientOperationTime::MAX_CLOCK_SKEW_SECONDS - 1), $received)->trusted);
    }

    public function test_the_operation_may_be_as_old_as_the_outbox_keeps_it_and_no_older(): void
    {
        $received = CarbonImmutable::parse(self::RECEIVED);
        $sent = $received->format('Y-m-d\TH:i:s.v\Z');
        $old = static fn (int $extraSeconds): string => $received->subDays(ClientOperationTime::MAX_AGE_DAYS)->subSeconds($extraSeconds)->format('Y-m-d\TH:i:s.v\Z');

        $this->assertTrue(ClientOperationTime::assess($old(0), $sent, $received)->trusted);
        $tooOld = ClientOperationTime::assess($old(1), $sent, $received);
        $this->assertFalse($tooOld->trusted);
        $this->assertSame(ClientOperationTime::UNTRUSTED_TOO_OLD, $tooOld->reason);
    }

    public function test_an_operation_is_never_later_than_its_own_delivery(): void
    {
        $received = CarbonImmutable::parse(self::RECEIVED);

        $this->assertTrue(ClientOperationTime::assess('2026-09-27T22:00:00.000Z', '2026-09-27T22:00:00.000Z', $received)->trusted);
        $after = ClientOperationTime::assess('2026-09-27T22:00:00.001Z', '2026-09-27T22:00:00.000Z', $received);
        $this->assertFalse($after->trusted);
        $this->assertSame(ClientOperationTime::UNTRUSTED_AFTER_DELIVERY, $after->reason);
    }

    public function test_what_is_missing_or_unreal_is_untrusted_but_kept_when_readable(): void
    {
        $received = CarbonImmutable::parse(self::RECEIVED);

        $this->assertSame(ClientOperationTime::UNTRUSTED_MISSING, ClientOperationTime::assess(null, self::RECEIVED, $received)->reason);
        $this->assertSame(ClientOperationTime::UNTRUSTED_MISSING, ClientOperationTime::assess('2026-02-31T20:00:00Z', self::RECEIVED, $received)->reason);

        $noClock = ClientOperationTime::assess('2026-09-27T20:00:00Z', null, $received);
        $this->assertSame(ClientOperationTime::UNTRUSTED_NO_CLOCK, $noClock->reason);
        $this->assertSame('2026-09-27 20:00:00', $noClock->reported?->format('Y-m-d H:i:s'), 'kept for diagnosis');
    }

    public function test_the_claim_is_kept_as_text_in_any_year(): void
    {
        $received = CarbonImmutable::parse(self::RECEIVED);
        foreach (['1960-01-01T12:00:00Z' => '1960-01-01T12:00:00.000Z', '9999-12-31T23:59:59.999999Z' => '9999-12-31T23:59:59.999Z', '0001-01-01T00:00:00+00:00' => '0001-01-01T00:00:00.000Z'] as $claim => $kept) {
            $time = ClientOperationTime::assess($claim, self::RECEIVED, $received);
            $this->assertFalse($time->trusted, $claim);
            $this->assertSame($kept, $time->claim());
            $this->assertSame(24, strlen((string) $time->claim()));
        }
        $this->assertNull(ClientOperationTime::none()->claim());
    }

    public function test_one_instant_has_one_canonical_spelling(): void
    {
        $this->assertSame('2026-09-27T20:00:00.000Z', ClientOperationTime::canonical('2026-09-27T23:00:00+03:00'));
        $this->assertSame('2026-09-27T20:00:00.000Z', ClientOperationTime::canonical('2026-09-27T20:00:00Z'));
        $this->assertSame('2026-09-27T20:00:00.123Z', ClientOperationTime::canonical('2026-09-27T20:00:00.123456Z'));
        $this->assertNull(ClientOperationTime::canonical('2026-09-27 20:00:00'));
        $this->assertNull(ClientOperationTime::canonical(null));
    }
}
