<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\OperationEvents;

use Carbon\CarbonImmutable;

/**
 * When a reported Starlink operation happened — and whether LEVANT may
 * believe it.
 *
 * The Extension keeps an event in a durable outbox until LEVANT has it, for
 * up to seven days, so the time LEVANT RECEIVES an event is not the time the
 * operation happened. The Extension stamps the operation once, when Starlink's
 * answer is in (`client_occurred_at`), and stamps every delivery attempt with
 * its own clock (`client_sent_at`, outside the event's fingerprint).
 *
 * A client clock is evidence, not authority. The operation time is TRUSTED
 * only when all of these hold:
 *
 *  - both stamps are present and are real instants;
 *  - the Extension's clock agreed with LEVANT's, within MAX_CLOCK_SKEW, at the
 *    moment it delivered — measured, not assumed. A clock that is hours behind
 *    would otherwise put an operation hours earlier than it was, and reorder
 *    it against another employee's;
 *  - the operation is not later than its own delivery (one clock, so it
 *    cannot be);
 *  - it is at most MAX_AGE older than its delivery: the outbox's seven days
 *    plus one day for the last attempt and a drifting clock.
 *
 * Trusted, it is the event's `occurred_at`. Anything else — missing, a wrong
 * clock, an impossible order, too old — is NOT refused: the operation is still
 * recorded, at the time LEVANT received it, marked `received`, with what the
 * client said kept beside it for diagnosis. Such an event can explain nothing
 * (ExternalChangeObserver): a time LEVANT cannot vouch for must never hide a
 * change a sync found.
 */
final readonly class ClientOperationTime
{
    /**
     * How far the Extension's clock may disagree with LEVANT's and still be
     * believed. A synchronised laptop is within a second; two minutes is
     * generous, and it bounds how closely two browsers' operations can be
     * ordered (ExternalChangeObserver::ORDERING_TOLERANCE_SECONDS, twice this).
     */
    public const MAX_CLOCK_SKEW_SECONDS = 120;

    /** The outbox keeps an event seven days; one more for the last attempt and clock drift. */
    public const MAX_AGE_DAYS = 8;

    public const UNTRUSTED_MISSING = 'missing';

    public const UNTRUSTED_NO_CLOCK = 'no_clock_reading';

    public const UNTRUSTED_CLOCK_SKEW = 'clock_skew';

    public const UNTRUSTED_AFTER_DELIVERY = 'after_delivery';

    public const UNTRUSTED_TOO_OLD = 'too_old';

    /** One spelling of an instant: UTC, milliseconds, 24 characters for years 0001–9999. */
    public const CANONICAL_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    /** Strict ISO-8601 with seconds and a zone — what `Date.prototype.toISOString()` writes. */
    public const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    private function __construct(
        public ?CarbonImmutable $reported,
        public bool $trusted,
        public ?string $reason,
    ) {}

    /** An event LEVANT did not receive from a client: no client time at all. */
    public static function none(): self
    {
        return new self(null, false, self::UNTRUSTED_MISSING);
    }

    public static function assess(?string $occurredAt, ?string $sentAt, CarbonImmutable $receivedAt): self
    {
        $occurred = self::parse($occurredAt);
        if ($occurred === null) {
            return self::none();
        }

        $sent = self::parse($sentAt);
        $reason = match (true) {
            $sent === null => self::UNTRUSTED_NO_CLOCK,
            abs($sent->diffInSeconds($receivedAt, false)) > self::MAX_CLOCK_SKEW_SECONDS => self::UNTRUSTED_CLOCK_SKEW,
            $occurred->greaterThan($sent) => self::UNTRUSTED_AFTER_DELIVERY,
            $occurred->lessThan($sent->subDays(self::MAX_AGE_DAYS)) => self::UNTRUSTED_TOO_OLD,
            default => null,
        };

        return new self($occurred, $reason === null, $reason);
    }

    /** The instant in UTC, or null for anything that is not a real, strict ISO-8601 instant. */
    public static function parse(?string $value): ?CarbonImmutable
    {
        if ($value === null || preg_match(self::PATTERN, $value, $m) !== 1) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute, $second] = $m;
        // Round-tripped, never rolled over: 2026-02-31 is refused, not 3 March.
        if (! checkdate((int) $month, (int) $day, (int) $year) || (int) $hour > 23 || (int) $minute > 59 || (int) $second > 59) {
            return null;
        }

        return CarbonImmutable::parse($value)->utc();
    }

    /** The canonical spelling a fingerprint compares: UTC, milliseconds. */
    public static function canonical(?string $value): ?string
    {
        return self::parse($value)?->format(self::CANONICAL_FORMAT);
    }

    /**
     * What the client claimed, as stored for diagnosis — trusted or not, and
     * in any year the claim could name: text, never a database TIMESTAMP.
     */
    public function claim(): ?string
    {
        return $this->reported?->format(self::CANONICAL_FORMAT);
    }
}
