<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Modules\Accounts\Models\ProviderBillingDaySettlement;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDaySettlementService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The outstanding-money predicate, against the engine production actually uses.
 *
 * ## Why this file exists at all
 *
 * «المبلغ المتبقي للدفع» and the `unpaid` / `paid` filter both rest on one
 * question: does this entry's `paid_on` day carry a live settlement? That is a
 * comparison between two DATE columns, and this module has already shipped a
 * date comparison that was correct on one engine and wrong on the other.
 *
 * `whereIn('paid_on', $days)` was the first shape. The column is DATE and
 * Laravel writes a date-cast attribute through `getDateFormat()`, so SQLite
 * stores `2026-09-08 00:00:00` where MySQL truncates to `2026-09-08` — the
 * comparison matched every row in production and none in the test database.
 * Green CI over a broken page.
 *
 * The current shape is a correlated `NOT EXISTS` with `whereColumn`, which
 * compares two columns the same framework path wrote. That SHOULD be immune to
 * the formatting difference. "Should" is the word this suite exists to remove:
 * the default suite proves the behaviour on SQLite, and only running it here
 * proves the same rows come back from MySQL.
 *
 * ## Running it
 *
 * `composer test:mysql`. It SKIPS rather than fails elsewhere, and the driver
 * assertion below exists so that skipping can never be mistaken for passing.
 */
final class MySqlProviderBillingSettlementFilterTest extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        DB::table('provider_billing_entries')->delete();
        DB::table('provider_billing_day_settlements')->delete();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('provider_billing_day_settlements'));
    }

    /**
     * The date columns compare correctly on MySQL.
     *
     * This is the assertion the file is for. If the two sides were stored in
     * shapes that do not compare — the defect the old `whereIn` had — this
     * would return either every row or none, and both are silently plausible.
     */
    public function test_a_settled_day_splits_the_rows_on_mysql(): void
    {
        $this->entry('ACC-SETTLED', '2026-09-08');
        $this->entry('ACC-OWED', '2026-09-09');

        $this->settle('2026-09-08');

        $this->assertSame(['ACC-SETTLED'], $this->rows(ProviderBillingLedger::SETTLEMENT_PAID));
        $this->assertSame(['ACC-OWED'], $this->rows(ProviderBillingLedger::SETTLEMENT_UNPAID));
    }

    /** The money behind the card agrees with the rows the card opens. */
    public function test_the_remaining_amount_matches_the_unpaid_rows_on_mysql(): void
    {
        $this->entry('ACC-A', '2026-09-08', '115.00');
        $this->entry('ACC-B', '2026-09-08', '55.00');
        $this->entry('ACC-C', '2026-09-09', '80.00');

        $this->settle('2026-09-08');

        $summary = app(ProviderBillingLedger::class)->summary(['month' => '2026-09']);

        $this->assertSame('250.00', $summary['total_amount_usd']);
        $this->assertSame('80.00', $summary['remaining_amount_usd']);
        $this->assertSame(['ACC-C'], $this->rows(ProviderBillingLedger::SETTLEMENT_UNPAID));
    }

    /** A reverted settlement stops covering its day, on this engine too. */
    public function test_a_reverted_settlement_returns_its_day_on_mysql(): void
    {
        $this->entry('ACC-BACK', '2026-09-08', '115.00');
        $settlement = $this->settle('2026-09-08');

        $this->assertSame('0.00', app(ProviderBillingLedger::class)->summary(['month' => '2026-09'])['remaining_amount_usd']);

        $settlement->forceFill(['reverted_at' => now()])->save();

        $this->assertSame('115.00', app(ProviderBillingLedger::class)->summary(['month' => '2026-09'])['remaining_amount_usd']);
        $this->assertSame(['ACC-BACK'], $this->rows(ProviderBillingLedger::SETTLEMENT_UNPAID));
    }

    /** No day settlement can cover a row that belongs to no day. */
    public function test_a_null_payment_day_stays_outstanding_on_mysql(): void
    {
        $this->entry('ACC-NO-DAY', null, '42.00');
        $this->settle('2026-09-08');

        $this->assertSame(['ACC-NO-DAY'], $this->rows(ProviderBillingLedger::SETTLEMENT_UNPAID));
        $this->assertSame([], $this->rows(ProviderBillingLedger::SETTLEMENT_PAID));
    }

    /** @return list<string> */
    private function rows(string $status): array
    {
        $rows = app(ProviderBillingLedger::class)
            ->query(['month' => '2026-09', 'settlement_status' => $status])
            ->pluck('acc_snapshot')
            ->all();

        sort($rows);

        return $rows;
    }

    private function entry(string $acc, ?string $paidOn, string $amount = '10.00'): void
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => $acc,
            'billing_account' => 'bg.18',
            'amount_usd' => $amount,
            'billing_month' => '2026-09',
            'due_date' => '2026-09-18',
            'paid_on' => $paidOn,
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();
    }

    private function settle(string $day): ProviderBillingDaySettlement
    {
        $settlement = new ProviderBillingDaySettlement;
        $settlement->forceFill([
            'settlement_scope' => ProviderBillingDaySettlementService::SCOPE,
            'paid_on' => $day,
            'paid_at' => now(),
            'paid_by_user_id' => DB::table('users')->insertGetId([
                'name' => 'Settler',
                'email' => 'settler-'.Str::random(8).'@example.test',
                'password' => bcrypt('x'),
                'created_at' => now(),
                'updated_at' => now(),
            ]),
        ])->save();

        return $settlement;
    }
}
