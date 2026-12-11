<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresh;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `payment_due_date` follows the calendar month, from the billing day alone.
 *
 * The rule is `CurrentMonthDueDate`'s; these pin what the refresher does with
 * it across the estate: which rows move, from what source, what else it
 * touches (nothing), and how often it writes (once per stale row, never on a
 * second run).
 */
final class CurrentMonthDueDateRefresherTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 100;

    // ---- the calendar ---------------------------------------------------------------

    /** @return array<string,array{string,string,string}> billing day, now, due date */
    public static function calendar(): array
    {
        return [
            'day 15 in October' => ['15', '2026-10-20 12:00', '2026-10-15'],
            'day 15 in November' => ['15', '2026-11-02 12:00', '2026-11-15'],
            'day 1' => ['1', '2026-11-30 12:00', '2026-11-01'],
            'day 31 in a 31-day month' => ['31', '2026-12-01 12:00', '2026-12-31'],
            'day 31 in November, clamped' => ['31', '2026-11-01 12:00', '2026-11-30'],
            'day 31 in a non-leap February' => ['31', '2027-02-10 12:00', '2027-02-28'],
            'day 31 in a leap February' => ['31', '2028-02-10 12:00', '2028-02-29'],
            'day 30 in a leap February' => ['30', '2028-02-10 12:00', '2028-02-29'],
            'a zero-padded day' => ['05', '2026-11-20 12:00', '2026-11-05'],
            // A passed day stays in this month: not the next occurrence.
            'a day already passed' => ['3', '2026-11-28 12:00', '2026-11-03'],
        ];
    }

    #[DataProvider('calendar')]
    public function test_the_due_date_is_the_billing_day_in_the_current_month(string $day, string $now, string $due): void
    {
        $account = $this->account(['payment_date' => $day, 'payment_due_date' => '2026-01-09']);

        $this->refresh($now);

        $this->assertSame($due, $this->due($account));
    }

    public function test_a_stale_october_date_becomes_november(): void
    {
        $account = $this->account(['payment_date' => '15', 'payment_due_date' => '2026-10-15']);

        $result = $this->refresh('2026-11-01 00:10');

        $this->assertSame('2026-11-15', $this->due($account));
        $this->assertSame([1, 0], [$result->changed, $result->current]);
    }

    /**
     * Day 31 through November and on: always from the billing day, never from
     * last month's date — or the 30 November gave would stick for ever.
     */
    public function test_a_day_31_account_returns_to_the_31st_after_a_short_month(): void
    {
        $account = $this->account(['payment_date' => '31', 'payment_due_date' => '2026-10-31']);

        $this->refresh('2026-11-01 00:10');
        $this->assertSame('2026-11-30', $this->due($account));

        $this->refresh('2026-12-01 00:10');
        $this->assertSame('2026-12-31', $this->due($account));

        $this->refresh('2027-02-01 00:10');
        $this->assertSame('2027-02-28', $this->due($account));

        $this->refresh('2027-03-01 00:10');
        $this->assertSame('2027-03-31', $this->due($account));
    }

    public function test_a_valid_day_with_no_due_date_gets_one(): void
    {
        $account = $this->account(['payment_date' => '18', 'payment_due_date' => null]);

        $this->refresh('2026-11-05 09:00');

        $this->assertSame('2026-11-18', $this->due($account));
    }

    /**
     * The month is the APPLICATION's. 22:30 UTC on 31 October is already 01:30
     * on 1 November in Damascus, and the date is November's.
     */
    public function test_the_month_boundary_is_the_application_timezone(): void
    {
        config()->set('app.timezone', 'Asia/Damascus');
        $account = $this->account(['payment_date' => '15', 'payment_due_date' => '2026-10-15']);

        $result = $this->refresher()->refresh(CarbonImmutable::parse('2026-10-31 22:30:00', 'UTC'));

        $this->assertSame('2026-11', $result->month);
        $this->assertSame('2026-11-15', $this->due($account));

        // Control: under UTC the same instant is still October.
        config()->set('app.timezone', 'UTC');
        $this->refresher()->refresh(CarbonImmutable::parse('2026-10-31 22:30:00', 'UTC'));
        $this->assertSame('2026-10-15', $this->due($account));
    }

    // ---- what is not a billing day ------------------------------------------------------

    /** @return array<string,array{?string}> */
    public static function notABillingDay(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'blank' => ['   '],
            'zero' => ['0'],
            'thirty-two' => ['32'],
            'a whole date' => ['2026-10-15'],
            'text' => ['منتصف الشهر'],
            'a day with words' => ['15 of month'],
            'a negative day' => ['-5'],
            'a decimal' => ['15.0'],
            'three digits' => ['015'],
        ];
    }

    /**
     * Left exactly as it is — and the existing due date is not mined for a
     * day: a value nobody can read is not evidence of anything.
     */
    #[DataProvider('notABillingDay')]
    public function test_a_row_without_a_readable_billing_day_is_left_alone(?string $day): void
    {
        $account = $this->account(['payment_date' => $day, 'payment_due_date' => '2026-10-15']);
        $empty = $this->account(['payment_date' => $day, 'payment_due_date' => null]);
        // A valid row beside it still moves: one bad row never blocks the run.
        $valid = $this->account(['payment_date' => '20', 'payment_due_date' => '2026-10-20']);

        $result = $this->refresh('2026-11-03 09:00');

        $this->assertSame('2026-10-15', $this->due($account), 'derived from the old due date');
        $this->assertNull($this->due($empty));
        $this->assertSame('2026-11-20', $this->due($valid));
        $this->assertSame(2, $result->missing + $result->invalid);
        $this->assertSame(1, $result->changed);
    }

    public function test_missing_and_unreadable_days_are_counted_apart_and_sampled(): void
    {
        $this->account(['payment_date' => null]);
        $this->account(['payment_date' => '']);
        $bad = $this->account(['payment_date' => '2026-10-15']);
        $this->account(['payment_date' => '32']);

        $result = $this->refresh('2026-11-03 09:00');

        $this->assertSame([2, 2], [$result->missing, $result->invalid]);
        $this->assertCount(2, $result->invalidSample);
        $this->assertSame(['id' => $bad->id, 'account_number' => $bad->account_number, 'payment_date' => '2026-10-15'], $result->invalidSample[0]);
    }

    // ---- which rows -------------------------------------------------------------------

    /** Archived, any status, no hierarchy, never synced: all calendar maintenance. */
    public function test_every_account_with_a_valid_day_moves(): void
    {
        $rows = [
            $this->account(['payment_date' => '9', 'is_active' => false]),
            $this->account(['payment_date' => '9', 'service_status' => 'إيقاف مؤقت']),
            $this->account(['payment_date' => '9', 'classification_id' => null]),
            $this->account(['payment_date' => '9', 'service_status' => 'جاهز للتفعيل']),
        ];

        $this->refresh('2026-11-03 09:00');

        foreach ($rows as $row) {
            $this->assertSame('2026-11-09', $this->due($row));
        }
    }

    // ---- nothing else moves ---------------------------------------------------------------

    /**
     * Only `payment_due_date`: not `updated_at`, not `updated_by_user_id`, not
     * the billing day, status, money or hierarchy — and no model event fires
     * that could write any of them.
     */
    public function test_a_rollover_writes_the_due_date_and_nothing_else(): void
    {
        $editor = User::factory()->create();
        $account = $this->account([
            'payment_date' => '15',
            'payment_due_date' => '2026-10-15',
            'service_status' => 'فعال',
            'financial_status' => 'مسدد',
            'financial_value_amount' => '65.00',
            'billing_account' => 'billing@example.test',
            'ameen_code' => 'A-1',
            'updated_by_user_id' => $editor->id,
            'row_color' => '#1e8449',
        ]);
        DB::table('starlink_accounts')->where('id', $account->id)->update(['updated_at' => '2026-09-01 08:00:00']);
        $before = (array) DB::table('starlink_accounts')->where('id', $account->id)->first();
        $events = 0;
        foreach (['saving', 'updating', 'saved', 'updated'] as $event) {
            StarlinkAccount::{$event}(function () use (&$events): void {
                $events++;
            });
        }

        $this->refresh('2026-11-02 09:00');

        $after = (array) DB::table('starlink_accounts')->where('id', $account->id)->first();
        $this->assertSame('2026-11-15', substr((string) $after['payment_due_date'], 0, 10));
        unset($before['payment_due_date'], $after['payment_due_date']);
        $this->assertSame($before, $after, 'a column other than payment_due_date moved');
        $this->assertSame(0, $events, 'a model event fired for a calendar rollover');
    }

    // ---- once, and as few statements as the spellings ------------------------------------

    public function test_a_second_run_in_the_same_month_writes_nothing(): void
    {
        foreach (['5', '5', '17', '31', '31', '31'] as $day) {
            $this->account(['payment_date' => $day, 'payment_due_date' => '2026-10-01']);
        }
        $this->account(['payment_date' => '17', 'payment_due_date' => '2026-11-17']);

        $first = $this->refresh('2026-11-02 09:00');
        $second = null;
        $updates = $this->updatesDuring(function () use (&$second): void {
            $second = $this->refresh('2026-11-20 09:00');
        });

        $this->assertSame([6, 1], [$first->changed, $first->current]);
        $this->assertSame([0, 7], [$second->changed, $second->current]);
        // A statement may still be sent per spelling; it finds no row.
        $this->assertLessThanOrEqual(3, $updates);
    }

    /** Set-based: one UPDATE per distinct billing-day spelling, not one per account. */
    public function test_the_estate_is_written_in_a_statement_per_spelling(): void
    {
        foreach (range(1, 60) as $n) {
            $this->account(['payment_date' => (string) ($n % 3 === 0 ? 31 : ($n % 3 === 1 ? 15 : 1)), 'payment_due_date' => '2026-10-01']);
        }

        $updates = $this->updatesDuring(fn () => $this->refresh('2026-11-02 09:00'));

        $this->assertSame(3, $updates);
        $this->assertSame(
            ['2026-11-01' => 20, '2026-11-15' => 20, '2026-11-30' => 20],
            StarlinkAccount::query()->get()->countBy(fn (StarlinkAccount $a): string => $this->due($a))->sortKeys()->all(),
        );
    }

    // ---- dry run and audit ---------------------------------------------------------------------

    public function test_a_dry_run_counts_the_same_plan_and_writes_nothing(): void
    {
        $stale = $this->account(['payment_date' => '15', 'payment_due_date' => '2026-10-15']);
        $this->account(['payment_date' => '20', 'payment_due_date' => '2026-11-20']);
        $this->account(['payment_date' => 'abc', 'payment_due_date' => '2026-10-10']);
        $this->account(['payment_date' => null]);

        $dry = $this->refresher()->refresh(CarbonImmutable::parse('2026-11-03 09:00'), dryRun: true);

        $this->assertSame(
            ['month' => '2026-11', 'dry_run' => true, 'examined' => 4, 'valid' => 2, 'changed' => 1, 'current' => 1, 'skipped_missing' => 1, 'skipped_invalid' => 1],
            array_diff_key($dry->toArray(), ['invalid_sample' => 1]),
        );
        $this->assertSame('2026-10-15', $this->due($stale));
        $this->assertSame(0, AuditEvent::query()->where('action', CurrentMonthDueDateRefresher::AUDIT_ACTION)->count());

        // The real run then does exactly what the dry run counted.
        $real = $this->refresh('2026-11-03 09:00');
        $this->assertSame([1, 1, 1, 1], [$real->changed, $real->current, $real->missing, $real->invalid]);
    }

    public function test_a_run_is_audited_once_by_nobody_with_counts_only(): void
    {
        foreach (['15', '15', '20'] as $day) {
            $this->account(['payment_date' => $day, 'payment_due_date' => '2026-10-01']);
        }
        $this->account(['payment_date' => '99']);

        $this->refresh('2026-11-03 09:00');

        // One for the run, none per row.
        $audit = AuditEvent::query()->where('action', CurrentMonthDueDateRefresher::AUDIT_ACTION)->sole();
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'account.%')->where('action', '!=', CurrentMonthDueDateRefresher::AUDIT_ACTION)->count());
        $this->assertSame('success', $audit->result);
        $this->assertNull($audit->actor_user_id);
        $this->assertSame(
            ['month' => '2026-11', 'changed' => 3, 'unchanged' => 0, 'skipped_missing' => 0, 'skipped_invalid' => 1],
            array_intersect_key($audit->metadata, array_flip(['month', 'changed', 'unchanged', 'skipped_missing', 'skipped_invalid'])),
        );
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function refresher(): CurrentMonthDueDateRefresher
    {
        return app(CurrentMonthDueDateRefresher::class);
    }

    private function refresh(string $now): CurrentMonthDueDateRefresh
    {
        return $this->refresher()->refresh(CarbonImmutable::parse($now, (string) config('app.timezone')));
    }

    /** @param array<string,mixed> $attributes */
    private function account(array $attributes = []): StarlinkAccount
    {
        $this->sequence++;
        $account = StarlinkAccount::createWithNumber(['account_number' => (string) $this->sequence]);
        $account->forceFill($attributes + [
            'device_type' => 'standard',
            'classification_id' => $this->classification()->id,
            'service_status' => 'فعال',
        ])->saveQuietly();

        return $account;
    }

    private function classification(): Classification
    {
        return Classification::query()->firstOrCreate(['name' => 'شركة الشام']);
    }

    private function due(StarlinkAccount $account): ?string
    {
        $value = DB::table('starlink_accounts')->where('id', $account->id)->value('payment_due_date');

        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /** How many UPDATE statements reached `starlink_accounts` while `$run` ran. */
    private function updatesDuring(callable $run): int
    {
        $updates = 0;
        DB::listen(function ($query) use (&$updates): void {
            if (preg_match('/^\s*update\s+["`]?starlink_accounts/i', $query->sql) === 1) {
                $updates++;
            }
        });
        $run();

        return $updates;
    }
}
