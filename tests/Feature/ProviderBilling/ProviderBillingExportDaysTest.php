<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Exporting only the payment days somebody picked.
 *
 * Management reconciles against the supplier's DAILY invoice — one paper per
 * day listing what the supplier actually paid that day — so the useful export
 * is rarely a whole month. Before this, the only way to get one day was to
 * export September and delete thirty days of rows by hand.
 *
 * ## The dimension is `paid_on`, and only `paid_on`
 *
 * The same column the day cards are built from
 * (`ProviderBillingDailyBreakdown::daysInMonth()`). Every other date on the row
 * is a different fact and none of them may stand in for it: `due_date` says
 * which INVOICE was settled and is often months earlier, and `recorded_at` says
 * when an employee typed it in. A file scoped by either would not match the
 * paper it exists to be checked against.
 *
 * ## Absent means the whole month
 *
 * The parameter is optional and its absence is not a narrow selection — it is
 * the behaviour every existing caller already has. That regression is the first
 * test here rather than an afterthought, because a financial export that
 * quietly started returning fewer rows would be believed.
 */
final class ProviderBillingExportDaysTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const EXPORT = '/api/accounts/provider-billing/export';

    private const MONTH = '2026-09';

    private static int $stamp = 0;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        self::$stamp = 0;

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    // ---- 1. the existing behaviour, unchanged --------------------------------

    public function test_an_export_with_no_selected_days_still_carries_the_whole_month(): void
    {
        $this->entry('ACC-A', '2026-09-08');
        $this->entry('ACC-B', '2026-09-09');
        $this->entry('ACC-C', '2026-09-20');

        $this->assertSame(['ACC-A', 'ACC-B', 'ACC-C'], $this->exportedAccs(''));
    }

    /** An empty selection is an absent one, not a request for nothing. */
    public function test_an_empty_selected_day_list_still_carries_the_whole_month(): void
    {
        $this->entry('ACC-A', '2026-09-08');
        $this->entry('ACC-B', '2026-09-20');

        $this->assertSame(['ACC-A', 'ACC-B'], $this->exportedAccs('&paid_on_dates='));
    }

    // ---- 2-3. one day, then several ------------------------------------------

    public function test_one_selected_day_exports_only_that_day(): void
    {
        $this->entry('ACC-A', '2026-09-08');
        $this->entry('ACC-B', '2026-09-09');
        $this->entry('ACC-C', '2026-09-20');

        $this->assertSame(['ACC-A'], $this->exportedAccs('&paid_on_dates[]=2026-09-08'));
    }

    public function test_several_selected_days_export_their_union_and_nothing_else(): void
    {
        $this->entry('ACC-A', '2026-09-02');
        $this->entry('ACC-B', '2026-09-03');
        $this->entry('ACC-C', '2026-09-05');
        $this->entry('ACC-D', '2026-09-10');
        $this->entry('ACC-E', '2026-09-20');
        $this->entry('ACC-F', '2026-09-21');

        $this->assertSame(
            ['ACC-A', 'ACC-B', 'ACC-C', 'ACC-D', 'ACC-E'],
            $this->exportedAccs(
                '&paid_on_dates[]=2026-09-02&paid_on_dates[]=2026-09-03'
                .'&paid_on_dates[]=2026-09-05&paid_on_dates[]=2026-09-10'
                .'&paid_on_dates[]=2026-09-20',
            ),
        );
    }

    /**
     * The day is `paid_on`, and `due_date` does not get a vote.
     *
     * Both rows were paid on 9 September; one settles an April invoice. A file
     * scoped by the invoice date would drop it, and the 9 September total would
     * stop matching the supplier's own invoice for that day.
     */
    public function test_the_invoice_due_date_never_decides_which_day_a_row_is_in(): void
    {
        $this->entry('ACC-PAID-9', '2026-09-09', due: '2026-04-01');
        $this->entry('ACC-DUE-9', '2026-09-20', due: '2026-09-09');

        $this->assertSame(['ACC-PAID-9'], $this->exportedAccs('&paid_on_dates[]=2026-09-09'));
    }

    /**
     * A row with no known payment day is not in any day.
     *
     * Legacy rows the refile migration could not date keep `paid_on` null. They
     * have no day card either, so the file and the strip describe the same set —
     * which is the property that makes a day export checkable.
     */
    public function test_a_row_with_no_payment_day_is_absent_from_a_day_scoped_export(): void
    {
        $this->entry('ACC-DATED', '2026-09-08');
        $this->entry('ACC-UNDATED', null);

        $this->assertSame(['ACC-DATED', 'ACC-UNDATED'], $this->exportedAccs(''));
        $this->assertSame(['ACC-DATED'], $this->exportedAccs('&paid_on_dates[]=2026-09-08'));
    }

    /**
     * The encoding a browser actually produces.
     *
     * `URLSearchParams` percent-encodes the brackets, so the SPA sends
     * `paid_on_dates%5B%5D=…` rather than the literal `[]` every other test
     * here writes by hand. PHP decodes the key before it parses the brackets,
     * so it still arrives as an array — this asserts that rather than assuming
     * it, because if it did not the parameter would be read as a scalar and the
     * whole feature would be a 422 in the browser and green in CI.
     */
    public function test_the_percent_encoded_bracket_form_the_spa_sends_is_read_as_a_list(): void
    {
        $this->entry('ACC-A', '2026-09-08');
        $this->entry('ACC-B', '2026-09-09');
        $this->entry('ACC-C', '2026-09-20');

        $this->assertSame(['ACC-A', 'ACC-B'], $this->exportedAccs(
            '&paid_on_dates%5B%5D=2026-09-08&paid_on_dates%5B%5D=2026-09-09',
        ));
    }

    // ---- 4. composing with the filters already there -------------------------

    public function test_selected_days_narrow_the_other_filters_rather_than_replacing_them(): void
    {
        // Three workspace filters and the days. The third was `match_state`
        // until that filter was retired (2026-10-14); `acc` stands in for it.
        $this->entry('ACC-KEEP', '2026-09-08', mailbox: 'bg.6');
        // Same day, wrong mailbox.
        $this->entry('ACC-KEEP-BOX', '2026-09-08', mailbox: 'bg.9');
        // Same day, same mailbox, wrong ACC.
        $this->entry('ACC-OTHER', '2026-09-08', mailbox: 'bg.6');
        // Right mailbox and ACC, wrong day.
        $this->entry('ACC-KEEP-LATER', '2026-09-10', mailbox: 'bg.6');

        $this->assertSame(['ACC-KEEP'], $this->exportedAccs(
            '&billing_account=bg.6&acc=KEEP&paid_on_dates[]=2026-09-08',
        ));
    }

    public function test_selected_days_compose_with_the_acc_search(): void
    {
        $this->entry('ACC-DF-111', '2026-09-08');
        $this->entry('ACC-DF-222', '2026-09-08');
        $this->entry('ACC-DF-111-LATER', '2026-09-20');

        $this->assertSame(['ACC-DF-111'], $this->exportedAccs('&acc=DF-111&paid_on_dates[]=2026-09-08'));
    }

    // ---- 5. duplicates -------------------------------------------------------

    public function test_a_repeated_date_does_not_repeat_the_rows_it_selects(): void
    {
        $this->entry('ACC-A', '2026-09-08');
        $this->entry('ACC-B', '2026-09-09');

        $this->assertSame(['ACC-A'], $this->exportedAccs(
            '&paid_on_dates[]=2026-09-08&paid_on_dates[]=2026-09-08&paid_on_dates[]=2026-09-08',
        ));
    }

    // ---- 6-7. what is refused ------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     *
     * A financial scope is never guessed at. Every one of these is refused
     * rather than dropped, because a silently ignored date narrows or widens
     * the money in a file somebody reconciles against.
     */
    public static function refusedDates(): array
    {
        return [
            'not a date' => ['yesterday'],
            'day only' => ['8'],
            'a month' => ['2026-09'],
            'no calendar day' => ['2026-02-31'],
            'slashes' => ['2026/09/08'],
            'unpadded' => ['2026-9-8'],
            'trailing time' => ['2026-09-08T00:00:00'],
            'sql fragment' => ['2026-09-08 OR 1=1'],
            'empty beside a real one' => [''],
        ];
    }

    #[DataProvider('refusedDates')]
    public function test_a_malformed_selected_date_is_refused(string $bad): void
    {
        $this->entry('ACC-A', '2026-09-08');

        $this->signedIn($this->finance)
            ->get(self::EXPORT.'?month='.self::MONTH
                .'&paid_on_dates[]=2026-09-08&paid_on_dates[]='.urlencode($bad))
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_export_dates');
    }

    /**
     * A day outside the month being exported is refused, not silently dropped.
     *
     * `billing_month` is `Y-m` of `paid_on` by construction, so an out-of-month
     * day can never select a row in this file — it would be a selection that
     * looks applied and does nothing.
     */
    public function test_a_date_outside_the_exported_month_is_refused(): void
    {
        $this->entry('ACC-A', '2026-09-08');

        foreach (['2026-08-31', '2026-10-01', '2025-09-08'] as $outside) {
            $this->signedIn($this->finance)
                ->get(self::EXPORT.'?month='.self::MONTH.'&paid_on_dates[]='.$outside)
                ->assertStatus(422)
                ->assertJsonPath('code', 'invalid_export_dates');
        }
    }

    /**
     * An impossible day that rolls INTO the month being exported.
     *
     * This case exists because the obvious one does not test what it looks
     * like it tests. `2026-02-31` in a September export is refused by the
     * out-of-month rule — `createFromFormat` turns it into 3 March — so
     * deleting the round-trip guard entirely leaves the suite green.
     *
     * Exported against MARCH it lands on 3 March, passes the month rule, and
     * only the round-trip refuses it. Without that guard a client asking for
     * the 31st of February would silently be given the 3rd.
     */
    public function test_an_impossible_day_that_rolls_into_the_exported_month_is_still_refused(): void
    {
        $this->signedIn($this->finance)
            ->get(self::EXPORT.'?month=2026-03&paid_on_dates[]=2026-02-31')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_export_dates');
    }

    /**
     * More dates than a month can hold, refused before any of them is parsed.
     *
     * Deliberately counted on the RAW list rather than after deduplication: the
     * bound exists so an arbitrarily long array cannot be walked on the way to
     * being told no, and a bound applied after the walk is not a bound.
     */
    public function test_more_dates_than_a_month_can_hold_are_refused(): void
    {
        $query = str_repeat('&paid_on_dates[]=2026-09-08', 40);

        $this->signedIn($this->finance)
            ->get(self::EXPORT.'?month='.self::MONTH.$query)
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_export_dates');
    }

    /** The control: the same request with an in-month day succeeds. */
    public function test_an_in_month_date_is_accepted(): void
    {
        $this->entry('ACC-A', '2026-09-08');

        $this->signedIn($this->finance)
            ->get(self::EXPORT.'?month='.self::MONTH.'&paid_on_dates[]=2026-09-08')
            ->assertOk();
    }

    /** A bad month is a bad month; the days do not get to relabel the error. */
    public function test_an_invalid_month_still_reports_the_month(): void
    {
        $this->signedIn($this->finance)
            ->get(self::EXPORT.'?month=nonsense&paid_on_dates[]=2026-09-08')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_billing_month');
    }

    /** A scalar where the contract says a list. Refused, never half-read. */
    public function test_a_non_list_selection_is_refused(): void
    {
        $this->signedIn($this->finance)
            ->get(self::EXPORT.'?month='.self::MONTH.'&paid_on_dates=2026-09-08')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_export_dates');
    }

    // ---- 8. the scope is untouched -------------------------------------------

    /**
     * A supplier cannot reach another supplier's mailbox by naming a day.
     *
     * The day list is a FILTER and filters only narrow. If it were applied
     * instead of `ProviderBillingViewScope`, picking a day that another
     * supplier also billed on would hand over their rows.
     */
    public function test_a_selected_day_cannot_widen_a_suppliers_scope(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => 'bg.6', 'is_active' => true,
        ]);

        $this->entry('ACC-MINE', '2026-09-08', mailbox: 'bg.6');
        $this->entry('ACC-THEIRS', '2026-09-08', mailbox: 'bg.9');

        $response = $this->signedIn($supplier)
            ->get(self::EXPORT.'?month='.self::MONTH.'&paid_on_dates[]=2026-09-08');
        $response->assertOk();

        $this->assertSame(['ACC-MINE'], $this->accsFrom($response->streamedContent()));
    }

    /** And the permission is still the gate before any of this is parsed. */
    public function test_selected_days_do_not_open_the_export_to_someone_without_the_permission(): void
    {
        $plain = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->signedIn($plain)
            ->get(self::EXPORT.'?month='.self::MONTH.'&paid_on_dates[]=2026-09-08')
            ->assertStatus(403);
    }

    // ---- 9. the file says which days it holds --------------------------------

    /**
     * Two different day selections must not produce the same filename.
     *
     * The name already carries the month, so a reconciler downloading the 8th
     * and then the 9th would otherwise get `provider-billing-2026-09.xlsx`
     * twice and have to guess which file held which day.
     */
    public function test_the_filename_names_the_selected_days(): void
    {
        $this->entry('ACC-A', '2026-09-08');
        $this->entry('ACC-B', '2026-09-09');

        $this->assertSame('provider-billing-2026-09.xlsx', $this->filenameFor(''));
        $this->assertSame(
            'provider-billing-2026-09-days-08.xlsx',
            $this->filenameFor('&paid_on_dates[]=2026-09-08'),
        );
        // Sorted and deduplicated, so the same selection always names the same
        // file however the page happened to order the clicks.
        $this->assertSame(
            'provider-billing-2026-09-days-08-09.xlsx',
            $this->filenameFor('&paid_on_dates[]=2026-09-09&paid_on_dates[]=2026-09-08&paid_on_dates[]=2026-09-09'),
        );
    }

    /** The columns are the contract and a day selection is not allowed to move them. */
    public function test_the_sheet_keeps_its_header_row_exactly(): void
    {
        $this->entry('ACC-A', '2026-09-08');

        $whole = $this->exportRows('');
        $oneDay = $this->exportRows('&paid_on_dates[]=2026-09-08');

        $this->assertSame($whole[0], $oneDay[0]);
        $this->assertSame('ACC', $whole[0][0]);
    }

    // ---- helpers ------------------------------------------------------------

    /**
     * The ACC column, in sheet order.
     *
     * @return list<string>
     */
    private function exportedAccs(string $query): array
    {
        return $this->accsFrom($this->download($query));
    }

    /** @return list<list<string>> */
    private function exportRows(string $query): array
    {
        return $this->rowsFrom($this->download($query));
    }

    /** @return list<string> */
    private function accsFrom(string $body): array
    {
        $rows = $this->rowsFrom($body);
        array_shift($rows);

        $accs = [];
        foreach ($rows as $row) {
            $acc = (string) ($row[0] ?? '');
            if ($acc !== '') {
                $accs[] = $acc;
            }
        }

        return $accs;
    }

    /** @return list<list<string>> */
    private function rowsFrom(string $body): array
    {
        $path = tempnam(sys_get_temp_dir(), 'pbd').'.xlsx';
        file_put_contents($path, $body);
        $sheet = IOFactory::load($path)->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);
        @unlink($path);

        return array_map(
            static fn (array $r): array => array_map(static fn ($c): string => (string) $c, $r),
            $rows,
        );
    }

    private function download(string $query): string
    {
        $response = $this->signedIn($this->finance)->get(self::EXPORT.'?month='.self::MONTH.$query);
        $response->assertOk();

        return $response->streamedContent();
    }

    private function filenameFor(string $query): string
    {
        $response = $this->signedIn($this->finance)->get(self::EXPORT.'?month='.self::MONTH.$query);
        $response->assertOk();

        $disposition = (string) $response->headers->get('content-disposition');
        preg_match('/filename="?([^";]+)"?/', $disposition, $m);

        return $m[1] ?? $disposition;
    }

    private function entry(
        string $acc,
        ?string $paidOn,
        string $due = '2026-09-13',
        string $mailbox = 'bg.6',
        string $state = ProviderBillingEntry::MATCHED,
    ): ProviderBillingEntry {
        $entry = new ProviderBillingEntry;
        $entry->public_id = (string) Str::ulid();
        $entry->submission_uuid = (string) Str::uuid();
        $entry->acc_snapshot = $acc;
        $entry->billing_account = $mailbox;
        $entry->amount_usd = '100.00';
        $entry->billing_month = self::MONTH;
        $entry->due_date = $due;
        $entry->paid_on = $paidOn;
        $entry->match_state = $state;
        $entry->recorded_by_user_id = $this->finance->id;
        /*
         * Distinct, descending stamps.
         *
         * The ledger orders by `recorded_at` descending, and fixtures written in
         * the same second would come back in an order the database chose — every
         * ordered assertion here would then be flaky rather than wrong, which is
         * the worse of the two.
         */
        $entry->recorded_at = now()->subMinutes(self::$stamp++);
        $entry->save();

        return $entry;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }

    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }
}
