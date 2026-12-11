<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\InventoryDrift\InventoryFieldDiff;
use App\Modules\Accounts\Services\InventoryDrift\InventoryTrace;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * When a trace proves the value standing in the end export, on the edges the
 * real write paths reach only rarely: two acts in one second, one act whose
 * records disagree, and the value a write replaced. Each rule is asserted
 * from both sides, so a loosened one fails here.
 *
 * Account 7 is scanned at 09:30; the exports are at 08:30 and 10:00. Its
 * service status was `A` at the start and is `C` at the end.
 */
final class InventoryFieldDiffTest extends TestCase
{
    public function test_two_acts_in_one_second_prove_the_value_only_when_both_recorded_it(): void
    {
        $both = $this->statusDiff([
            $this->trace(1, '09:00', act: 'sync:x', written: ['to' => 'C']),
            $this->trace(2, '09:00', written: ['to' => 'C']),
        ]);
        $this->assertSame(['hermes_sync', null], [$both['class'], $both['reason'] ?? null]);

        // Which of the two came last is not known, and one of them recorded nothing.
        $one = $this->statusDiff([
            $this->trace(1, '09:00', act: 'sync:x', written: ['to' => 'C']),
            $this->trace(2, '09:00'),
        ]);
        $this->assertSame(['hermes_sync_unproven', 'same_second_writes'], [$one['class'], $one['reason']]);

        $neither = $this->statusDiff([
            $this->trace(1, '09:00', act: 'sync:x', written: ['to' => 'B']),
            $this->trace(2, '09:00', written: ['to' => 'B']),
        ]);
        $this->assertSame(['unattributed', 'value_differs_from_last_write'], [$neither['class'], $neither['reason']]);
    }

    public function test_records_of_one_act_are_read_together_and_must_agree(): void
    {
        // One act, two records: the run names the column, its audit row the value.
        $together = $this->statusDiff([
            $this->trace(1, '09:00', act: 'sync:x'),
            $this->trace(2, '09:00', act: 'sync:x', written: ['to' => 'C']),
        ]);
        $this->assertSame('hermes_sync', $together['class']);

        $disagree = $this->statusDiff([
            $this->trace(1, '09:00', act: 'sync:x', written: ['to' => 'B']),
            $this->trace(2, '09:00', act: 'sync:x', written: ['to' => 'C']),
        ]);
        $this->assertSame(['hermes_sync_unproven', 'no_recorded_value'], [$disagree['class'], $disagree['reason']]);
    }

    public function test_what_a_write_replaced_must_be_what_stood_before_it(): void
    {
        $fromBegin = $this->statusDiff([$this->trace(1, '09:00', written: ['from' => 'A', 'to' => 'C'])]);
        $this->assertSame('hermes_sync', $fromBegin['class']);

        $notBegin = $this->statusDiff([$this->trace(1, '09:00', written: ['from' => 'B', 'to' => 'C'])]);
        $this->assertSame(['hermes_sync_unproven', 'value_chain_broken'], [$notBegin['class'], $notBegin['reason']]);

        // After an earlier write, the value it recorded writing is what stood.
        $afterEarlier = $this->statusDiff([
            $this->trace(1, '08:50', written: ['from' => 'A', 'to' => 'B']),
            $this->trace(2, '09:00', written: ['from' => 'B', 'to' => 'C']),
        ]);
        $this->assertSame('hermes_sync', $afterEarlier['class']);

        $brokenAfterEarlier = $this->statusDiff([
            $this->trace(1, '08:50', written: ['from' => 'A', 'to' => 'B']),
            $this->trace(2, '09:00', written: ['from' => 'A', 'to' => 'C']),
        ]);
        $this->assertSame(['hermes_sync_unproven', 'value_chain_broken'], [$brokenAfterEarlier['class'], $brokenAfterEarlier['reason']]);
    }

    /**
     * @param  list<InventoryTrace>  $traces
     * @return array<string,mixed>
     */
    private function statusDiff(array $traces): array
    {
        $diff = InventoryFieldDiff::of(7, CarbonImmutable::parse('2026-11-20 09:30:00', 'UTC'), $traces, [],
            ['exported_at' => CarbonImmutable::parse('2026-11-20 08:30:00', 'UTC'), 'rows' => [7 => ['service_status' => 'A']]],
            ['exported_at' => CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'), 'rows' => [7 => ['service_status' => 'C']]],
        );
        $this->assertCount(1, $diff['fields']);

        return $diff['fields'][0];
    }

    /** @param array{from?:string,to?:string} $written the worker's record, touching the status */
    private function trace(int $id, string $at, ?string $act = null, array $written = []): InventoryTrace
    {
        return new InventoryTrace(
            'audit_events', $id, CarbonImmutable::parse("2026-11-20 {$at}:00", 'UTC'), 'provider_sync', 'action', 1,
            true, true, ['service_status'], true, [], null, $act, $written === [] ? [] : ['service_status' => $written],
        );
    }
}
