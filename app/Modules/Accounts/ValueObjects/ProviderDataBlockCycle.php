<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * A Priority line's CURRENT billing cycle, read from the pool's `dataBlocks`
 * (`current_cycle`), told apart by Starlink's own `dataBlockType` — never by
 * product id or size — at the moment the line was READ. The one server rule:
 * the fixed-plan binding, the binding report, a data-block claim and a
 * data-block execution's sync proof all ask it, and the extension's
 * `OPS_PROVIDER_SNAPSHOT.cycleOf()` is its twin.
 *
 * ## Why the type, and not the SKU (2026-11-10, observed)
 *
 * «Add to current cycle» from 50 GB to 100 GB left this cycle holding ONE
 * `cy-consumer-local-priority-50gb-data-block` as `RecurringPerBillingCycle`
 * and ANOTHER of the same id as `OneTimePurchase`, while the pool's
 * `reservedDataBlocks` already reserved two for the next cycle and
 * `usageLimit` read 100 GB. The same SKU is a monthly block and a one-off
 * purchase; only the type says which.
 *
 * ## Why the read's time
 *
 * A previous cycle's block Starlink left unarchived would otherwise be
 * counted as renewing now: two "recurring" 50 GB blocks where one renews,
 * which proves a change that never happened. So the cycle is judged AT the
 * read: a block whose expiry had passed is no part of it. With no read time,
 * or a block whose expiry nobody stated, which blocks belong to this cycle
 * cannot be known — the cycle decides nothing, exactly as an unknown type
 * decides nothing. Starlink states every block's `expirationDate`; a read
 * without one is not evidence.
 *
 * ## What it answers
 *
 * Whether this cycle's RECURRING blocks are the reserved configuration —
 * the steady state, where a reviewed signature names the plan the line is on
 * — or differ from it, which means a monthly change is in progress:
 *
 *   - `monthly_change_pending` — reserved differs and nothing one-off was
 *     bought: the new configuration starts with the next cycle, so binding it
 *     now would apply a scheduled change early;
 *   - `current_cycle_change_unconfirmed` — reserved differs AND one-off blocks
 *     were bought: possibly an upgrade applied to this cycle, possibly an
 *     unrelated top-up beside a scheduled change. Equal capacity is not
 *     proof (owner, 2026-11-10), so it is held for a person.
 *
 * One-off blocks beside an unchanged reserved configuration are top-ups and
 * change no plan. The financial rule for the cycle in between is not decided
 * here — this only says what the read proves.
 */
final readonly class ProviderDataBlockCycle
{
    public const TYPE_RECURRING = 'RecurringPerBillingCycle';

    public const TYPE_ONE_TIME = 'OneTimePurchase';

    public const PENDING = 'monthly_change_pending';

    public const UNCONFIRMED = 'current_cycle_change_unconfirmed';

    public const UNREADABLE = 'current_cycle_unreadable';

    public const TYPE_UNKNOWN = 'current_cycle_block_type_unknown';

    /** The read carried no time, so which blocks were current cannot be said. */
    public const TIME_UNKNOWN = 'current_cycle_read_time_unknown';

    /** A block with no parseable expiry: whether it is this cycle's cannot be said. */
    public const UNDATED = 'current_cycle_block_undated';

    /**
     * Nothing renews this cycle — a paused or suspended line, or a cycle
     * not yet issued. That says nothing about a change, so it is unknown,
     * never "pending".
     */
    public const EMPTY = 'current_cycle_empty';

    /**
     * @param  array<string,int>  $recurring  units per product this cycle renews
     * @param  array<string,int>  $oneTime  units per product bought for this cycle only
     * @param  list<array{product_id: string, count: int, starts_at: ?CarbonImmutable}>  $oneTimeBlocks  each one-off as bought, with when it started
     * @param  ?CarbonImmutable  $recurringSince  when the newest of this cycle's recurring blocks started; null when one states no start
     */
    private function __construct(
        public ?string $undecidable,
        public array $recurring,
        public array $oneTime,
        public array $oneTimeBlocks = [],
        public ?CarbonImmutable $recurringSince = null,
    ) {}

    /**
     * From a parsed `current_cycle` list (`[{product_id, count, bytes, type,
     * starts_at, expires_at}]`) as the line was read at `$at` — the read's own
     * observation time, never "now".
     */
    public static function fromCurrentCycle(mixed $blocks, ?CarbonInterface $at): self
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return new self(self::UNREADABLE, [], []);
        }
        $recurring = [];
        $oneTime = [];
        $oneTimeBlocks = [];
        // A block's `startDate` is when Starlink created it, to the
        // microsecond (2026-11-01 reads: `13:27:50.091109+00:00` on a block
        // expiring at the cycle's midnight) — so the newest recurring start
        // is the earliest moment this cycle's renewing configuration held.
        $recurringSince = null;
        $recurringUndated = false;
        $unknownType = false;
        $undated = false;
        foreach ($blocks as $block) {
            if (! is_array($block) || ! is_string($block['product_id'] ?? null) || $block['product_id'] === ''
                || ! is_int($block['count'] ?? null) || $block['count'] < 0) {
                return new self(self::UNREADABLE, [], []);
            }
            if ($block['count'] === 0) {
                continue;
            }
            $expires = self::time($block['expires_at'] ?? null);
            if ($expires === null) {
                $undated = true;

                continue;
            }
            if ($at !== null && $expires->lessThanOrEqualTo($at)) {
                continue;
            }
            $id = $block['product_id'];
            match ($block['type'] ?? null) {
                self::TYPE_RECURRING => $recurring[$id] = ($recurring[$id] ?? 0) + $block['count'],
                self::TYPE_ONE_TIME => $oneTime[$id] = ($oneTime[$id] ?? 0) + $block['count'],
                default => $unknownType = true,
            };
            if (($block['type'] ?? null) === self::TYPE_ONE_TIME) {
                $oneTimeBlocks[] = ['product_id' => $id, 'count' => $block['count'], 'starts_at' => self::time($block['starts_at'] ?? null)];
            }
            if (($block['type'] ?? null) === self::TYPE_RECURRING) {
                $starts = self::time($block['starts_at'] ?? null);
                $recurringUndated = $recurringUndated || $starts === null;
                $recurringSince = $starts !== null && ($recurringSince === null || $starts->greaterThan($recurringSince)) ? $starts : $recurringSince;
            }
        }
        ksort($recurring);
        ksort($oneTime);
        $undecidable = match (true) {
            $at === null => self::TIME_UNKNOWN,
            $unknownType => self::TYPE_UNKNOWN,
            $undated => self::UNDATED,
            $recurring === [] => self::EMPTY,
            default => null,
        };

        return new self($undecidable, $recurring, $oneTime, $oneTimeBlocks, $recurringUndated ? null : $recurringSince);
    }

    /**
     * Null when this cycle's recurring blocks ARE the reserved configuration;
     * otherwise why the reserved configuration is not yet the line's plan.
     *
     * @param  list<array{product_id: string, units: int, unit_bytes?: int}>  $reserved  canonical, zero units dropped
     * @return array{0: 'held'|'unknown', 1: string}|null
     */
    public function refusalAgainst(array $reserved): ?array
    {
        $units = [];
        foreach ($reserved as $block) {
            if ($block['units'] > 0) {
                $units[$block['product_id']] = ($units[$block['product_id']] ?? 0) + $block['units'];
            }
        }

        return $this->refusalAgainstUnits($units);
    }

    /**
     * The same answer against reserved units per product
     * (`AccountProviderDataPoolReading::recurringUnits()`).
     *
     * @param  array<string,int>  $reserved
     * @return array{0: 'held'|'unknown', 1: string}|null
     */
    public function refusalAgainstUnits(array $reserved): ?array
    {
        if ($this->undecidable !== null) {
            return ['unknown', $this->undecidable];
        }
        $units = array_filter($reserved, static fn (int $n): bool => $n > 0);
        ksort($units);
        if ($units === $this->recurring) {
            return null;
        }

        return ['held', $this->oneTime === [] ? self::PENDING : self::UNCONFIRMED];
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
