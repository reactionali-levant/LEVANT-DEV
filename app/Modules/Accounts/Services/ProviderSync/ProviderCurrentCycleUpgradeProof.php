<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Whether a Priority line that reads as a monthly change in progress WITH
 * one-off blocks bought this cycle was in fact upgraded NOW — the case
 * Starlink's data alone cannot tell from a one-off top-up beside a change
 * scheduled for the next cycle (ProviderDataBlockCycle::UNCONFIRMED).
 *
 * The owner's ruling (2026-11-11): a confirmed current-cycle upgrade binds the
 * new plan and its price immediately; one Starlink's words cannot confirm is
 * never guessed. What confirms it is the operation itself, recorded when the
 * employee made it on Starlink's own page (the page observer, extension
 * 0.21.0): a SUCCESSFUL `data_block_change` on this account and service line,
 * by the «add to current cycle» path (`recurring-data`,
 * `apply_to_current_month = true`), whose target blocks ARE the reservation —
 * AND a read that shows exactly that operation's effect: what renews this
 * cycle unchanged, and one-off blocks equal to the difference. Anything less
 * proves nothing, and the line stays held for a person.
 *
 * ## Tied to that operation, in this cycle, and still standing
 *
 * A 2026-11-11 review found the first version matched an OLD operation to a
 * NEW, unrelated top-up: 50→100 «add to current» on 30 Oct, reverted before
 * the 5 Nov renewal, 100 reserved for the next cycle alone on 10 Nov, then a
 * separate 50 one-off on 11 Nov. The read (50 renewing, 50 one-off, 100
 * reserved) has the upgrade's shape; the newer next-cycle operation was
 * skipped, the 30 Oct one was within reach, and "no one-off older than the
 * operation" was only a lower bound. Three rules now close it, each alone:
 *
 *   - the operation is the LATEST recorded one that can reconfigure the
 *     line's blocks — any path, plan change, unclassified subscription update
 *     or reactivation; a newer one (or one on an unnamed line of the account)
 *     cancelled or changed it. Only a FAILED operation is passed over:
 *     Starlink refused it, nothing moved;
 *   - every one-off STARTED at the moment of the operation that bought it,
 *     within the clocks' skew on either side: Starlink stamps a block's
 *     `startDate` when it creates it, and an add-to-current one-off is
 *     created by its operation. A one-off bought at any other moment is
 *     somebody else's purchase, never an operation's effect;
 *   - the operations are in THIS cycle: none before the newest of the
 *     cycle's recurring blocks started. A renewal, or any reconfiguration
 *     Starlink made since, came after it.
 *
 * ## Two upgrades in one cycle
 *
 * A second review found 50→100 then 100→150 «add to current» in the same
 * cycle held for review: the read (50 renewing, two 50 one-offs, 150
 * reserved) carries the FIRST upgrade's one-off, which the latest operation
 * did not buy. So the proof is the CHAIN of «add to current» operations
 * standing now — the latest, back to the first anything else (or the
 * cycle's start) — and each one must have bought exactly what it raised
 * over the one before it (the first, over what renews), in one-offs started
 * at its own moment. Every one-off must belong to one of them: an earlier
 * one-off no recorded upgrade bought, or one from before this cycle, leaves
 * a remainder, and the line is held. A second save of the same target
 * raises nothing and buys nothing.
 *
 * A recorded operation names only what went through an observed page; a
 * change made elsewhere leaves no event, which is why the time and cycle
 * rules stand on Starlink's own read and not on the event log.
 *
 * The event is the employee's own recorded word — performer named, kept
 * append-only — the same standing the owner gave a documented employee
 * confirmation. Its time must be one LEVANT trusted (`occurred_at_source =
 * client`, ClientOperationTime): a receipt time is only an upper bound, and
 * "the one-off started at the operation" cannot be judged against one.
 */
final readonly class ProviderCurrentCycleUpgradeProof
{
    /** Two clocks — the employee's and Starlink's — may disagree by this much. */
    private const SKEW_SECONDS = 300;

    /** A billing cycle is never longer: an older operation is not this cycle's. */
    private const CYCLE_DAYS = 35;

    /**
     * What can reconfigure a line's data blocks — the extension's
     * `CANCELS.data_blocks` twin: a newer block change names its own target,
     * a plan switch or a reactivation moves the pool.
     */
    private const RECONFIGURING = [
        StarlinkOperationEvent::OP_DATA_BLOCK_CHANGE,
        StarlinkOperationEvent::OP_SERVICE_PLAN_CHANGE,
        StarlinkOperationEvent::OP_SUBSCRIPTION_UPDATE,
        StarlinkOperationEvent::OP_SERVICE_REACTIVATE,
    ];

    /**
     * The operation that proves the upgrade, or null.
     *
     * @param  array<string,int>  $reserved  the reservation, units per product (zero units ignored)
     */
    public function eventFor(StarlinkAccount $account, ?string $serviceLineId, ProviderDataBlockCycle $cycle, array $reserved, CarbonInterface $observedAt): ?StarlinkOperationEvent
    {
        if ($cycle->undecidable !== null || $cycle->oneTime === [] || $cycle->recurringSince === null
            || $serviceLineId === null || $serviceLineId === '') {
            return null;
        }
        $reserved = array_filter($reserved, static fn (int $n): bool => $n > 0);
        ksort($reserved);
        if ($reserved === $cycle->recurring) {
            return null;
        }
        // The difference bought this cycle — by one operation or a chain of
        // them: an increase in every product, and exactly what the one-off
        // blocks hold.
        $delta = [];
        foreach (array_unique([...array_keys($reserved), ...array_keys($cycle->recurring)]) as $id) {
            $difference = ($reserved[$id] ?? 0) - ($cycle->recurring[$id] ?? 0);
            if ($difference < 0) {
                return null;
            }
            if ($difference > 0) {
                $delta[$id] = $difference;
            }
        }
        ksort($delta);
        if ($delta !== $cycle->oneTime) {
            return null;
        }

        $read = CarbonImmutable::instance($observedAt);
        $events = StarlinkOperationEvent::query()
            ->where('starlink_account_id', $account->getKey())
            ->whereIn('operation', self::RECONFIGURING)
            ->where('result', '!=', StarlinkOperationEvent::RESULT_FAILURE)
            // The line's own, and any the account recorded without naming a
            // line: which line that one moved is unknown, so it may be this.
            ->where(static fn ($q) => $q->where('service_line_id', $serviceLineId)->orWhereNull('service_line_id'))
            ->where('occurred_at', '<=', $read->addSeconds(self::SKEW_SECONDS))
            ->where('occurred_at', '>=', $read->subDays(self::CYCLE_DAYS))
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->limit(20)
            ->get();
        // Newest first: the «add to current» operations standing now, back
        // to the first anything else or one from before this cycle.
        $chain = [];
        foreach ($events as $event) {
            $target = $this->currentCycleTarget($event, $serviceLineId);
            if ($target === null || CarbonImmutable::instance($event->occurred_at)->lessThan($cycle->recurringSince->subSeconds(self::SKEW_SECONDS))) {
                break;
            }
            $chain[] = [$event, $target];
        }
        // The operation standing now is for this reservation — a later change
        // that went through no observed page leaves it short.
        if ($chain === [] || $chain[0][1] !== $reserved) {
            return null;
        }

        return $this->everyOneOffBoughtByTheChain($cycle, array_reverse($chain)) ? $chain[0][0] : null;
    }

    /**
     * Oldest first, each operation bought what it raised over the one before
     * it — the first, over what renews — in one-offs that started at its own
     * moment. Nothing can be left over: the one-offs hold exactly the
     * reservation over what renews (checked first), and the chain then
     * claimed exactly its newest target — the reservation — over what renews.
     * A lowering claims nothing and fails the same way as a purchase missing.
     *
     * @param  list<array{0: StarlinkOperationEvent, 1: array<string,int>}>  $chain
     */
    private function everyOneOffBoughtByTheChain(ProviderDataBlockCycle $cycle, array $chain): bool
    {
        $unclaimed = $cycle->oneTimeBlocks;
        usort($unclaimed, static fn (array $a, array $b): int => ($a['starts_at']?->getTimestampMs() ?? 0) <=> ($b['starts_at']?->getTimestampMs() ?? 0));
        $before = $cycle->recurring;
        foreach ($chain as [$event, $target]) {
            $at = CarbonImmutable::instance($event->occurred_at);
            foreach (array_unique([...array_keys($target), ...array_keys($before)]) as $id) {
                $raise = ($target[$id] ?? 0) - ($before[$id] ?? 0);
                foreach ($unclaimed as $i => $block) {
                    if ($raise > 0 && $block['product_id'] === $id && $block['count'] <= $raise && $this->startedAt($block, $at)) {
                        $raise -= $block['count'];
                        unset($unclaimed[$i]);
                    }
                }
                if ($raise !== 0) {
                    return false;
                }
            }
            $before = $target;
        }

        return true;
    }

    /**
     * The target of a recorded «add to current cycle» on this line — success,
     * at a time LEVANT trusted — in units per product; null for anything else.
     *
     * @return array<string,int>|null
     */
    private function currentCycleTarget(StarlinkOperationEvent $event, string $serviceLineId): ?array
    {
        $details = is_array($event->details) ? $event->details : [];
        if ($event->operation !== StarlinkOperationEvent::OP_DATA_BLOCK_CHANGE
            || $event->result !== StarlinkOperationEvent::RESULT_SUCCESS
            || $event->service_line_id !== $serviceLineId
            || $event->occurred_at_source !== StarlinkOperationEvent::TIME_CLIENT
            || ($details['change_path'] ?? null) !== StarlinkOperationEvent::CHANGE_PATH_RECURRING_DATA
            || ($details['apply_to_current_month'] ?? null) !== true) {
            return null;
        }
        $target = [];
        foreach ((array) ($details['data_blocks'] ?? []) as $block) {
            if (is_array($block) && is_string($block['product_id'] ?? null) && is_int($block['count'] ?? null) && $block['count'] > 0) {
                $target[$block['product_id']] = ($target[$block['product_id']] ?? 0) + $block['count'];
            }
        }
        ksort($target);

        return $target;
    }

    /**
     * A one-off started at the operation's moment: what it bought, not a purchase before or after it.
     *
     * @param  array{starts_at: ?CarbonImmutable}  $block
     */
    private function startedAt(array $block, CarbonImmutable $at): bool
    {
        return $block['starts_at'] !== null
            && ! $block['starts_at']->lessThan($at->subSeconds(self::SKEW_SECONDS))
            && ! $block['starts_at']->greaterThan($at->addSeconds(self::SKEW_SECONDS));
    }
}
