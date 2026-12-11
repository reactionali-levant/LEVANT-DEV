<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The read-only census that has to run before the allocator is ever wired up.
 *
 * Production `billing_account` data is not yet synchronised from the owner's
 * workbook, so a capacity count today is a count of what we happen to know.
 * This command is how that gap is measured — and how the 29-entry
 * `BLOCKED_BILLING_EMAILS` list in the extension is finally answered: if every
 * blocked mailbox counts 75 or more, the deny-list was a capacity statement all
 * along and capacity replaces it. If one counts less, "manually closed" is
 * proven to be a different concept and gets designed on that evidence.
 *
 * Read-only is the load-bearing property. It will be run against production
 * before anything else in this workstream is, so a test that only checked the
 * output would be checking the wrong half.
 */
final class BillingCapacityCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'accounts:billing-capacity';

    private static int $sequence = 0;

    /** @var list<string> */
    private array $listPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->listPaths as $path) {
            @unlink($path);
        }
        $this->listPaths = [];

        parent::tearDown();
    }

    public function test_it_reports_full_and_available_per_mailbox(): void
    {
        $this->fill('bg.2', BillingAccountAllocator::CAPACITY);
        $this->fill('bg.2.01', BillingAccountAllocator::CAPACITY);
        $this->fill('bg.2.02', 64);

        $report = $this->census(2);
        $family = $report['families']['2'];

        $this->assertSame(['accounts' => 75, 'reservations' => 0, 'effective' => 75, 'state' => 'FULL'], $family['bg.2']);
        $this->assertSame(['accounts' => 75, 'reservations' => 0, 'effective' => 75, 'state' => 'FULL'], $family['bg.2.01']);
        $this->assertSame(['accounts' => 64, 'reservations' => 0, 'effective' => 64, 'state' => 'AVAILABLE'], $family['bg.2.02']);
    }

    public function test_a_held_reservation_shows_in_the_effective_count(): void
    {
        // The owner's example row: 64 stored, 1 held, 65 effective, still open.
        $this->fill('bg.2.02', 64);
        $this->hold('bg.2.02', 2);

        $row = $this->census(2)['families']['2']['bg.2.02'];

        $this->assertSame(['accounts' => 64, 'reservations' => 1, 'effective' => 65, 'state' => 'AVAILABLE'], $row);
    }

    public function test_a_lapsed_reservation_is_not_counted(): void
    {
        $this->fill('bg.2', 10);
        $this->hold('bg.2', 2, lapsed: true);

        $row = $this->census(2)['families']['2']['bg.2'];

        $this->assertSame(0, $row['reservations']);
        $this->assertSame(10, $row['effective']);
    }

    public function test_a_mailbox_past_the_ceiling_is_named_as_such(): void
    {
        /*
         * Legacy data holds these. Reporting 90 as merely FULL would hide the
         * fact that something already put fifteen accounts somewhere they do
         * not fit — and FULL is a state the allocator produces normally, so it
         * would read as business as usual.
         */
        $this->fill('bg.2', 90);

        $report = $this->census(2);

        $this->assertSame('OVER_CAPACITY', $report['families']['2']['bg.2']['state']);
        $this->assertSame(90, $report['over_capacity']['bg.2']);
    }

    public function test_the_two_spellings_of_one_mailbox_are_reported_as_one(): void
    {
        $this->fill('bg.2', 40);
        $this->fill('bg-2', 36);

        $report = $this->census(2);

        $this->assertSame(76, $report['families']['2']['bg.2']['accounts']);
        $this->assertSame('OVER_CAPACITY', $report['families']['2']['bg.2']['state']);
        $this->assertArrayNotHasKey('bg-2', $report['families']['2']);
    }

    public function test_unreadable_values_are_reported_and_left_alone(): void
    {
        /*
         * `bg:28:03` is storable today (ActivationDataEntryTest.php:231) and
         * `مؤجل` is what a hand-edited workbook cell can hold. Neither names a
         * mailbox, so neither is counted as capacity — and neither is rewritten
         * into something that parses. Silently normalising here would destroy
         * the only evidence that the column needs cleaning.
         */
        $this->account('bg:28:03');
        $this->account('bg:28:03');
        $this->account('مؤجل');
        $this->fill('bg.2', 3);

        $report = $this->census();

        $this->assertSame(2, $report['non_canonical']['bg:28:03']);
        $this->assertSame(1, $report['non_canonical']['مؤجل']);
        $this->assertSame(3, $report['families']['2']['bg.2']['accounts']);

        $this->assertSame(
            ['bg:28:03', 'bg:28:03', 'مؤجل'],
            StarlinkAccount::query()
                ->whereIn('billing_account', ['bg:28:03', 'مؤجل'])
                ->orderBy('billing_account')
                ->pluck('billing_account')
                ->all(),
        );
    }

    public function test_it_counts_accounts_with_no_billing_account_at_all(): void
    {
        // The number the backfill has to move, and the reason this command
        // exists before the allocator is switched on.
        $this->fill('bg.2', 4);
        $this->account(null);
        $this->account(null);
        $this->account('   ');

        $report = $this->census();

        $this->assertSame(3, $report['unassigned']);
        $this->assertSame(4, $report['assigned']);
    }

    public function test_it_reports_every_family_when_no_day_is_given(): void
    {
        $this->fill('bg.2', 3);
        $this->fill('bg.28.01', 5);

        $report = $this->census();

        $this->assertSame(3, $report['families']['2']['bg.2']['accounts']);
        $this->assertSame(5, $report['families']['28']['bg.28.01']['accounts']);
    }

    public function test_a_day_filter_shows_only_that_family(): void
    {
        $this->fill('bg.2', 3);
        $this->fill('bg.20', 5);

        $report = $this->census(2);

        // And day 2 is not day 20 — the collision a prefix match would make.
        $this->assertArrayHasKey('2', $report['families']);
        $this->assertArrayNotHasKey('20', $report['families']);
        $this->assertSame(3, $report['families']['2']['bg.2']['accounts']);
    }

    public function test_an_unusable_day_is_refused_rather_than_reported_empty(): void
    {
        $this->artisan(self::COMMAND, ['--day' => '0'])->assertExitCode(1);
        $this->artisan(self::COMMAND, ['--day' => 'abc'])->assertExitCode(1);
    }

    public function test_the_table_output_names_the_mailboxes_and_their_state(): void
    {
        $this->fill('bg.2', 75);
        $this->fill('bg.2.01', 64);

        // Read through the real console buffer rather than `expectsOutput*`:
        // `$this->table()` renders through its own writer, so the assertion
        // helpers see the plain lines and none of the rows — a test that would
        // have passed with an empty table.
        $exit = $this->withoutMockingConsoleOutput()->artisan(self::COMMAND, ['--day' => '2']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('bg.2.01', $output);
        $this->assertStringContainsString('FULL', $output);
        $this->assertStringContainsString('AVAILABLE', $output);
        $this->assertStringContainsString('Billing day 2', $output);
    }

    // ---- the legacy blocked-list comparison ----------------------------------

    public function test_the_comparison_reports_occupancy_for_a_named_list(): void
    {
        /*
         * The question this whole workstream exists to answer: what was
         * `BLOCKED_BILLING_EMAILS` ever saying? The 29 values are NOT
         * hard-coded here — they live in the extension, and the backend takes
         * them as input.
         */
        $this->fill('bg.2', 75);
        $this->fill('bg.9', 12);

        $report = $this->census(compare: "bg-2@shamstar.site\nbg-9@shamstar.site\n");
        $rows = collect($report['comparison'])->keyBy('billing_account');

        $this->assertSame(75, $rows['bg.2']['accounts']);
        $this->assertSame('capacity-full', $rows['bg.2']['state']);
        $this->assertSame(12, $rows['bg.9']['accounts']);
        $this->assertSame('below-capacity', $rows['bg.9']['state']);
    }

    public function test_below_capacity_is_never_reported_as_manually_closed(): void
    {
        /*
         * The backend states a count. It does NOT conclude that a blocked
         * mailbox holding fewer than 75 was manually closed — that is a second
         * domain concept, and inventing it from a number would be the backend
         * deciding a product question on the owner behalf. Below-capacity is
         * evidence for review, and the output says so.
         */
        $this->fill('bg.9', 12);

        $exit = $this->withoutMockingConsoleOutput()->artisan(self::COMMAND, [
            '--compare' => $this->listFile("bg-9@shamstar.site\n"),
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('below-capacity', $output);
        $this->assertStringNotContainsStringIgnoringCase('manually closed', $output);
        $this->assertStringNotContainsStringIgnoringCase('manually-closed', $output);
        $this->assertStringContainsString('evidence', $output);
    }

    public function test_an_unused_blocked_mailbox_reports_zero_not_absence(): void
    {
        // Zero is the most interesting answer in the list: a mailbox blocked in
        // the extension that no account uses. Dropping it from the output would
        // hide exactly the case worth looking at.
        $report = $this->census(compare: "bg.2.07\n");

        $this->assertSame(0, $report['comparison'][0]['accounts']);
        $this->assertSame('below-capacity', $report['comparison'][0]['state']);
    }

    public function test_the_two_spellings_are_folded_in_the_comparison_too(): void
    {
        $this->fill('bg.2', 40);
        $this->fill('bg-2', 35);

        $report = $this->census(compare: "bg-2@shamstar.site\n");

        $this->assertSame(75, $report['comparison'][0]['accounts']);
        $this->assertSame('capacity-full', $report['comparison'][0]['state']);
    }

    public function test_an_unreadable_comparison_entry_is_reported_not_guessed(): void
    {
        $report = $this->census(compare: "bg:2:01\nnot a mailbox\n");

        $this->assertSame(['unreadable', 'unreadable'], array_column($report['comparison'], 'state'));
        $this->assertNull($report['comparison'][0]['accounts']);
        $this->assertSame('bg:2:01', $report['comparison'][0]['input']);
    }

    public function test_comments_and_blank_lines_in_the_list_are_skipped(): void
    {
        $this->fill('bg.2', 3);

        $report = $this->census(compare: "# pasted from the extension\n\nbg.2\n\n");

        $this->assertCount(1, $report['comparison']);
        $this->assertSame('bg.2', $report['comparison'][0]['billing_account']);
    }

    public function test_a_missing_comparison_file_is_refused(): void
    {
        $this->artisan(self::COMMAND, ['--compare' => 'no-such-file.txt'])->assertExitCode(1);
    }

    public function test_the_comparison_writes_nothing(): void
    {
        $this->fill('bg.2', 75);
        $before = $this->snapshot();

        $this->withoutMockingConsoleOutput()->artisan(self::COMMAND, [
            '--compare' => $this->listFile("bg-2@shamstar.site\nbg:2:01\n"),
        ]);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_command_writes_nothing(): void
    {
        /*
         * The property that matters most, because this runs against production
         * before anything else does. A lapsed reservation is present on
         * purpose: settling one is exactly the write a census would be tempted
         * into, and the count is already correct without it.
         */
        $this->fill('bg.2', 74);
        $this->hold('bg.2', 2, lapsed: true);
        $this->account('bg:28:03');

        $before = $this->snapshot();

        $this->artisan(self::COMMAND)->assertExitCode(0);
        $this->artisan(self::COMMAND, ['--day' => '2'])->assertExitCode(0);
        $this->artisan(self::COMMAND, ['--json' => true])->assertExitCode(0);

        $this->assertSame($before, $this->snapshot());
    }

    // ---- helpers -------------------------------------------------------------

    /** @return array<string,mixed> */
    private function census(?int $day = null, ?string $compare = null): array
    {
        $options = ['--json' => true];
        if ($day !== null) {
            $options['--day'] = (string) $day;
        }
        if ($compare !== null) {
            $options['--compare'] = $this->listFile($compare);
        }

        $exit = $this->withoutMockingConsoleOutput()->artisan(self::COMMAND, $options);
        $this->assertSame(0, $exit);

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function listFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'billing-compare-');
        file_put_contents($path, $content);
        $this->listPaths[] = $path;

        return $path;
    }

    /** Every row that could be written by a census that misbehaved. */
    private function snapshot(): string
    {
        return json_encode([
            'accounts' => DB::table('starlink_accounts')
                ->orderBy('id')
                ->get(['id', 'billing_account', 'updated_at', 'updated_by_user_id'])
                ->toArray(),
            'reservations' => DB::table('billing_account_reservations')
                ->orderBy('id')
                ->get()
                ->toArray(),
            'locks' => DB::table('billing_allocation_locks')->orderBy('billing_day')->get()->toArray(),
        ], JSON_THROW_ON_ERROR);
    }

    private function account(?string $billing): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => (string) (200000 + (++self::$sequence))]);
        if ($billing !== null) {
            $account->forceFill(['billing_account' => $billing])->saveQuietly();
        }

        return $account->fresh();
    }

    private function fill(string $billing, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->account($billing);
        }
    }

    private function hold(string $billing, int $day, bool $lapsed = false): BillingAccountReservation
    {
        $reservation = BillingAccountReservation::query()->create([
            'public_id' => (string) Str::ulid(),
            'billing_account' => $billing,
            'billing_day' => $day,
            'starlink_account_id' => $this->account(null)->id,
            'user_id' => User::factory()->create()->id,
            'status' => BillingAccountReservation::STATUS_ACTIVE,
            'active_slot' => 1,
            'expires_at' => $lapsed ? now()->subMinute() : now()->addMinutes(10),
        ]);

        return $reservation;
    }
}
