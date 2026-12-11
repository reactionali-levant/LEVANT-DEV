<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingDaySettlement;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDaySettlementService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The operator's filters, and the outstanding money behind the new KPI card.
 *
 * ## What «المبلغ المتبقي للدفع» actually means
 *
 * There is no per-entry settlement in this system and this feature does not
 * invent one. The supplier sends LEVANT one invoice per DAY, so a day settles
 * whole: `provider_billing_day_settlements` is `UNIQUE(settlement_scope,
 * paid_on)` and a row with a null `reverted_at` IS the settlement. An entry is
 * therefore outstanding exactly when its own `paid_on` day carries no live
 * settlement — which is what the card sums and what the `unpaid` filter
 * selects, from ONE predicate, so a card can never open a list that disagrees
 * with it.
 *
 * ## Why the settlement cases are worth this much test
 *
 * The predicate compares two DATE columns, and this module has already been
 * burned there: `whereIn('paid_on', $days)` matched every row on MySQL and
 * none on SQLite, which is green CI over a broken production. These cases pin
 * the behaviour; `tests/Feature/MySql` pins that the same behaviour survives
 * the other engine.
 */
final class ProviderBillingOperatorFiltersTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const LEDGER = '/api/accounts/provider-billing/entries';

    private const SUMMARY = '/api/accounts/provider-billing/summary';

    private const MONTH = '2026-09';

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->finance->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
    }

    // ---- the remaining amount ------------------------------------------------

    /** Nothing settled yet: every dollar recorded is still a dollar owed. */
    public function test_with_no_settlements_the_remaining_amount_equals_the_total(): void
    {
        $this->entry(['amount_usd' => '115.00', 'paid_on' => '2026-09-08']);
        $this->entry(['amount_usd' => '80.00', 'paid_on' => '2026-09-09']);

        $summary = $this->summary();

        $this->assertSame('195.00', $summary['total_amount_usd']);
        $this->assertSame('195.00', $summary['remaining_amount_usd']);
    }

    /**
     * Settling ONE day removes every row on it, and only those.
     *
     * The unit is the day, so this is not "the rows somebody ticked" — it is
     * all of them, which is what makes the figure reconcilable against the
     * supplier's own daily invoice.
     */
    public function test_settling_a_day_removes_all_of_that_days_rows_from_the_remaining_amount(): void
    {
        $this->entry(['amount_usd' => '115.00', 'paid_on' => '2026-09-08']);
        $this->entry(['amount_usd' => '55.00', 'paid_on' => '2026-09-08']);
        $this->entry(['amount_usd' => '80.00', 'paid_on' => '2026-09-09']);

        $this->settle('2026-09-08');

        $summary = $this->summary();

        // The total does not move: the money was still recorded.
        $this->assertSame('250.00', $summary['total_amount_usd']);
        $this->assertSame('80.00', $summary['remaining_amount_usd']);
    }

    /** A reverted settlement is not a settlement, and the money comes back. */
    public function test_reverting_a_settlement_returns_that_days_rows_to_the_remaining_amount(): void
    {
        $this->entry(['amount_usd' => '115.00', 'paid_on' => '2026-09-08']);

        $settlement = $this->settle('2026-09-08');
        $this->assertSame('0.00', $this->summary()['remaining_amount_usd']);

        $settlement->forceFill(['reverted_at' => now()])->save();

        $this->assertSame('115.00', $this->summary()['remaining_amount_usd']);
    }

    /**
     * A row with no payment day is outstanding, and cannot become paid.
     *
     * No day settlement can cover a row that belongs to no day. Getting this
     * backwards would quietly report money as paid that nobody has paid.
     */
    public function test_a_row_with_no_payment_day_is_outstanding_and_never_falsely_paid(): void
    {
        $this->entry(['amount_usd' => '42.00', 'paid_on' => null]);
        $this->settle('2026-09-08');

        $this->assertSame('42.00', $this->summary()['remaining_amount_usd']);

        $this->assertCount(1, $this->ledger('settlement_status=unpaid'));
        $this->assertCount(0, $this->ledger('settlement_status=paid'));
    }

    /** A settlement in another scope is another pool's and settles nothing here. */
    public function test_a_settlement_in_a_different_scope_does_not_settle_these_rows(): void
    {
        $this->entry(['amount_usd' => '115.00', 'paid_on' => '2026-09-08']);
        $this->settle('2026-09-08', 'some-other-supplier');

        $this->assertSame('115.00', $this->summary()['remaining_amount_usd']);
        $this->assertCount(1, $this->ledger('settlement_status=unpaid'));
    }

    // ---- the settlement filter -----------------------------------------------

    public function test_the_settlement_filter_splits_the_table_exactly(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-PAID', 'paid_on' => '2026-09-08']);
        $this->entry(['acc_snapshot' => 'ACC-OWED', 'paid_on' => '2026-09-09']);

        $this->settle('2026-09-08');

        $this->assertSame(['ACC-PAID'], array_column($this->ledger('settlement_status=paid'), 'acc'));
        $this->assertSame(['ACC-OWED'], array_column($this->ledger('settlement_status=unpaid'), 'acc'));
        // `all` is the absence of a constraint, not a third predicate.
        $this->assertCount(2, $this->ledger('settlement_status=all'));
        $this->assertCount(2, $this->ledger());
    }

    /**
     * The KPI strip does NOT follow the queue drilldowns.
     *
     * This page has scar tissue here: when the review toggle reached the shared
     * filters, a day chip read «$230 · 2» and opened to «$690 · 6», and the
     * manager's XLSX silently became a review-only file. The card is a shortcut
     * INTO the rows, never a lens over the month's own figures.
     */
    public function test_the_queue_drilldowns_never_move_the_summary(): void
    {
        $this->entry(['amount_usd' => '115.00', 'paid_on' => '2026-09-08']);
        $this->entry(['amount_usd' => '80.00', 'paid_on' => '2026-09-09']);
        $this->settle('2026-09-08');

        $unfiltered = $this->summary();

        // `review_reason` was the third drilldown until it was retired with the
        // per-reason filter (2026-10-14); `needs_review=1` is the one left.
        foreach (['settlement_status=paid', 'settlement_status=unpaid', 'needs_review=1'] as $drilldown) {
            $this->assertSame(
                $unfiltered,
                $this->summary($drilldown),
                "the summary followed the table-only filter {$drilldown}",
            );
        }
    }

    /** A WORKSPACE filter, by contrast, is supposed to move both. */
    public function test_a_workspace_filter_moves_the_summary_and_the_table_together(): void
    {
        $this->entry(['amount_usd' => '115.00', 'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION]);
        $this->entry(['amount_usd' => '80.00', 'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT]);

        $summary = $this->summary('operation_type=new_activation');

        $this->assertSame('115.00', $summary['total_amount_usd']);
        $this->assertSame(1, $summary['entry_count']);
        $this->assertCount(1, $this->ledger('operation_type=new_activation'));
    }

    // ---- the attention drilldown ----------------------------------------------

    /**
     * Each reason's row is in the ONE drilldown, labelled with its own reason.
     *
     * This selected each reason through its own `review_reason` filter. The
     * owner asked for one attention concept on the page (2026-10-14), so the
     * per-reason filter was retired; what stays is that every reason reaches
     * the list and every row says which one it is.
     */
    public function test_each_review_reason_reaches_the_one_drilldown_under_its_own_name(): void
    {
        $mismatched = $this->account('ACC-MISMATCH', 'bg.7');
        $clean = $this->account('ACC-CLEAN', 'bg.6');
        $this->account('ACC-CYCLE', 'bg.6');
        $this->entry(['acc_snapshot' => 'ACC-UNMATCHED', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-MISMATCH', 'starlink_account_id' => $mismatched->id, 'match_state' => ProviderBillingEntry::MISMATCH]);
        $this->entry(['acc_snapshot' => 'ACC-CYCLE', 'billing_period_state' => 'unresolved']);
        $this->entry(['acc_snapshot' => 'ACC-CLEAN', 'starlink_account_id' => $clean->id]);

        $reasons = array_column($this->ledger('needs_review=1'), 'review_reasons', 'acc');
        ksort($reasons);

        $this->assertSame([
            'ACC-CYCLE' => ['billing_cycle_unresolved'],
            'ACC-MISMATCH' => ['billing_account_mismatch'],
            'ACC-UNMATCHED' => ['account_not_matched'],
        ], $reasons);
    }

    /**
     * Only `needs_review=1` turns the drilldown on.
     *
     * This proved an unknown `review_reason` narrowed to nothing: a mistyped
     * filter must not pass for a working one. That filter is gone; the toggle
     * left has no value to mistype, and a stray one cannot half-enable it —
     * the table stays the whole month rather than a list that looks like the
     * queue and is not.
     */
    public function test_only_needs_review_1_turns_the_drilldown_on(): void
    {
        $this->entry(['match_state' => ProviderBillingEntry::UNMATCHED]);
        $clean = $this->account('ACC-CLEAN', 'bg.6');
        $this->entry(['acc_snapshot' => 'ACC-CLEAN', 'starlink_account_id' => $clean->id]);

        $this->assertCount(1, $this->ledger('needs_review=1'));
        foreach (['needs_review=true', 'needs_review=yes', 'needs_review=0'] as $stray) {
            $this->assertCount(2, $this->ledger($stray), "{$stray} half-enabled the drilldown");
        }
    }

    // ---- the search -----------------------------------------------------------

    public function test_the_search_covers_the_acc_the_mailbox_and_the_login(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-AAA-1', 'billing_account' => 'bg.6']);
        $this->entry(['acc_snapshot' => 'ACC-BBB-2', 'billing_account' => 'bg.18']);
        $this->entry(['acc_snapshot' => 'ACC-CCC-3', 'provider_login_snapshot' => 'someone@shamstar.site']);

        $this->assertSame(['ACC-AAA-1'], array_column($this->ledger('search=AAA'), 'acc'));
        $this->assertSame(['ACC-BBB-2'], array_column($this->ledger('search=bg.18'), 'acc'));
        $this->assertSame(['ACC-CCC-3'], array_column($this->ledger('search=someone'), 'acc'));
    }

    /**
     * الرقم has TWO approved sources and the search has to reach both.
     *
     * A search that found only the linked account would answer "no rows" for a
     * number printed on the operator's own screen — the direct-capture rows are
     * precisely the ones with no LEVANT account yet, which is why the number is
     * derived from the login there at all.
     */
    public function test_the_search_finds_the_business_number_from_either_approved_source(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '453',
            'acc_number' => 'ACC-LINKED',
            'device_type' => 'standard',
        ]);

        $linked = $this->entry(['acc_snapshot' => 'ACC-LINKED', 'starlink_account_id' => $account->id]);
        $derived = $this->entry([
            'acc_snapshot' => 'ACC-NO-ACCOUNT',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);

        $this->assertSame([$linked->acc_snapshot], array_column($this->ledger('search=453'), 'acc'));
        $this->assertSame([$derived->acc_snapshot], array_column($this->ledger('search=M204'), 'acc'));
    }

    /**
     * A TRANSFER moved the ACC, and the search must follow the screen.
     *
     * The row is linked to account 453. Its `acc_snapshot` is an ACC that
     * Starlink has since reassigned, so that ACC now matches account 900. The
     * resolver displays 453 — the stored link wins outright — so 900 must not
     * find this row. OR-ing the sources did find it, which on the page people
     * reconcile invoices against hands somebody a row that is not the one they
     * searched for.
     */
    public function test_the_stored_link_outranks_a_reassigned_acc(): void
    {
        $linked = StarlinkAccount::createWithNumber([
            'account_number' => '453',
            'acc_number' => 'ACC-OLD-HOME',
            'device_type' => 'standard',
        ]);

        // The ACC the row carries now belongs to somebody else entirely.
        StarlinkAccount::createWithNumber([
            'account_number' => '900',
            'acc_number' => 'ACC-MOVED',
            'device_type' => 'standard',
        ]);

        $entry = $this->entry([
            'acc_snapshot' => 'ACC-MOVED',
            'starlink_account_id' => $linked->id,
        ]);

        $this->assertSame([$entry->acc_snapshot], array_column($this->ledger('search=453'), 'acc'));
        $this->assertSame([], array_column($this->ledger('search=900'), 'acc'));

        // And the number the API presents is the one the search agrees with.
        $this->assertSame('453', $this->ledger('search=453')[0]['account_number']);
    }

    /**
     * Before Data Entry exists, the login is the only thing naming the device.
     */
    public function test_a_direct_row_with_no_levent_account_is_found_by_its_derived_number(): void
    {
        $entry = $this->entry([
            'acc_snapshot' => 'ACC-NOT-IN-LEVANT',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);

        $rows = $this->ledger('search=M204');

        $this->assertSame([$entry->acc_snapshot], array_column($rows, 'acc'));
        $this->assertSame('M204', $rows[0]['account_number']);
    }

    /**
     * Once the account exists, LEVANT outranks the derivation — in the search too.
     *
     * A direct capture is SPECIFICALLY expected to gain an account later, so
     * this is the ordinary end state of the row above rather than an edge case.
     * The screen stops saying M204 the moment the link lands, and the search
     * has to stop saying it at the same moment.
     */
    public function test_a_levent_account_overrides_the_derived_number_after_data_entry(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '453',
            'acc_number' => 'ACC-NOW-KNOWN',
            'device_type' => 'standard',
        ]);

        $entry = $this->entry([
            'acc_snapshot' => 'ACC-NOW-KNOWN',
            'starlink_account_id' => $account->id,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);

        $rows = $this->ledger('search=453');

        $this->assertSame([$entry->acc_snapshot], array_column($rows, 'acc'));
        $this->assertSame('453', $rows[0]['account_number']);

        // The number it used to display no longer answers for it.
        $this->assertSame([], array_column($this->ledger('search=M204'), 'acc'));
    }

    /**
     * The same override, reached WITHOUT a stored link — by the ACC alone.
     *
     * This is the second of the resolver's two `levent_match` routes and the
     * one a direct capture actually arrives through: nothing linked the entry,
     * Data Entry simply created the account afterwards carrying the ACC the
     * supplier had already captured. The live `acc_number` match then names the
     * row, so the derivation must fall silent exactly as it does behind a link
     * — a tier that only yields to tier ONE would leave M204 answering for a
     * row the screen has been calling 700 since the account appeared.
     */
    public function test_an_acc_match_alone_overrides_the_derived_number(): void
    {
        StarlinkAccount::createWithNumber([
            'account_number' => '700',
            'acc_number' => 'ACC-MATCHED-LATE',
            'device_type' => 'standard',
        ]);

        $entry = $this->entry([
            'acc_snapshot' => 'ACC-MATCHED-LATE',
            'starlink_account_id' => null,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);

        $rows = $this->ledger('search=700');

        $this->assertSame([$entry->acc_snapshot], array_column($rows, 'acc'));
        $this->assertSame('700', $rows[0]['account_number'], 'the ACC match must outrank the login');

        $this->assertSame([], array_column($this->ledger('search=M204'), 'acc'));
    }

    /**
     * A mailbox login names no device, so it derives no number.
     *
     * `billing_account` captures are many accounts under one login; deriving a
     * number there would put a mailbox where a device belongs, on the screen
     * people check invoices against.
     */
    public function test_a_mailbox_row_never_answers_a_derived_number_search(): void
    {
        $this->entry([
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);

        $this->assertCount(0, $this->ledger('search=M204'));
    }

    /** `M204` and `204` are different devices and must never match each other. */
    public function test_the_derived_number_search_does_not_confuse_the_two_fleets(): void
    {
        $this->entry([
            'acc_snapshot' => 'ACC-MINI',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);
        $this->entry([
            'acc_snapshot' => 'ACC-STANDARD',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsyria204@shamstar.site',
        ]);

        $this->assertSame(['ACC-MINI'], array_column($this->ledger('search=M204'), 'acc'));
        $this->assertSame(['ACC-STANDARD'], array_column($this->ledger('search=204'), 'acc'));
    }

    /**
     * A LIKE metacharacter is a literal, on both engines.
     *
     * The escape character is BOUND rather than written into the SQL because
     * the two drivers disagree about the default — a literal backslash is a
     * correct search on one and a syntax error on the other.
     */
    public function test_a_wildcard_in_the_search_term_is_matched_literally(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-100%-BONUS']);
        $this->entry(['acc_snapshot' => 'ACC-ANYTHING']);

        $this->assertSame(['ACC-100%-BONUS'], array_column($this->ledger('search=100%25'), 'acc'));
        $this->assertCount(0, $this->ledger('search=%5C'));
    }

    /** The old parameter still means what it meant. */
    public function test_the_existing_acc_filter_is_unchanged(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-KEEP-ME']);
        $this->entry(['acc_snapshot' => 'ACC-OTHER']);

        $this->assertSame(['ACC-KEEP-ME'], array_column($this->ledger('acc=KEEP'), 'acc'));
    }

    /**
     * One figure for what needs a person, counted once per row.
     *
     * This held `unmatched_count` and `review_count` to their old, narrower
     * meanings beside `needs_review_count`. Both counted the capture-time
     * `match_state` and never cleared when the account was created or its
     * mailbox corrected, and three overlapping figures were the page's
     * confusion, so they were removed (2026-10-14) rather than quietly
     * redefined. The one left counts current attention, each row once.
     */
    public function test_one_figure_counts_what_needs_a_person_once_per_row(): void
    {
        $mismatched = $this->account('ACC-MISMATCH', 'bg.7');
        $this->entry(['match_state' => ProviderBillingEntry::UNMATCHED, 'billing_period_state' => 'unresolved']);
        $this->entry(['acc_snapshot' => 'ACC-MISMATCH', 'starlink_account_id' => $mismatched->id, 'match_state' => ProviderBillingEntry::MISMATCH]);

        $summary = $this->summary();

        $this->assertArrayNotHasKey('unmatched_count', $summary);
        $this->assertArrayNotHasKey('review_count', $summary);
        $this->assertSame(2, $summary['needs_review_count'], 'a row with two reasons was counted twice');
    }

    // ---- the day strip is on the same side of the line as the KPIs ------------

    /**
     * The day breakdown narrows with a WORKSPACE filter and ignores a drilldown.
     *
     * This is the boundary stated from the other end. The operator's search
     * says which slice of the month they are looking at, so the day chips have
     * to describe that slice or a chip reads «$230 · 2» and opens six rows —
     * the defect this page already carries scar tissue from. A queue drilldown
     * is the opposite: it narrows the TABLE, and a day chip that followed it
     * would stop being the day.
     *
     * It is asserted here rather than trusted because the page began sending
     * both kinds of parameter to `/daily` in the same change.
     */
    public function test_the_day_breakdown_follows_the_workspace_and_not_the_drilldown(): void
    {
        $this->entry([
            'acc_snapshot' => 'ACC-DIRECT',
            'amount_usd' => '115.00',
            'paid_on' => '2026-09-08',
            'billing_account' => null,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);
        $this->entry([
            'acc_snapshot' => 'ACC-MAILBOX',
            'amount_usd' => '80.00',
            'paid_on' => '2026-09-08',
        ]);

        $whole = $this->daily('2026-09-08');
        $this->assertSame(2, $whole['entry_count']);
        $this->assertSame('195.00', $whole['grand_total_usd']);

        // Workspace: the day now describes the searched slice.
        $searched = $this->daily('2026-09-08', 'search=M204');
        $this->assertSame(1, $searched['entry_count']);
        $this->assertSame('115.00', $searched['grand_total_usd']);

        /*
         * Table-only: nothing is settled, so `paid` selects no rows in the
         * table — and the day is unmoved, because `daily()` never reads the
         * parameter at all. Structurally, not by remembering to ignore it.
         */
        $drilled = $this->daily('2026-09-08', 'settlement_status=paid&needs_review=1');
        $this->assertSame(2, $drilled['entry_count']);
        $this->assertSame('195.00', $drilled['grand_total_usd']);
    }

    // ---- helpers --------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-'.Str::random(6),
            'billing_account' => 'bg.6',
            'amount_usd' => '10.00',
            'billing_month' => self::MONTH,
            'due_date' => '2026-09-06',
            'paid_on' => '2026-09-06',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function account(string $acc, string $mailbox): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => (string) (100000 + crc32($acc) % 800000), 'device_type' => 'standard', 'acc_number' => $acc,
        ]);
        // Not fillable: the allocator owns it.
        $account->forceFill(['billing_account' => $mailbox])->save();

        return $account;
    }

    private function settle(string $day, ?string $scope = null): ProviderBillingDaySettlement
    {
        $settlement = new ProviderBillingDaySettlement;
        $settlement->forceFill([
            'settlement_scope' => $scope ?? ProviderBillingDaySettlementService::SCOPE,
            'paid_on' => $day,
            'paid_at' => now(),
            'paid_by_user_id' => $this->finance->id,
        ])->save();

        return $settlement;
    }

    /** @return list<array<string,mixed>> */
    private function ledger(string $query = ''): array
    {
        $url = self::LEDGER.'?month='.self::MONTH.($query === '' ? '' : '&'.$query);

        return $this->signedIn()->getJson($url)->assertOk()->json('data');
    }

    /** @return array<string,mixed> */
    private function daily(string $date, string $query = ''): array
    {
        $url = '/api/accounts/provider-billing/daily?date='.$date.($query === '' ? '' : '&'.$query);

        return $this->signedIn()->getJson($url)->assertOk()->json();
    }

    /** @return array<string,mixed> */
    private function summary(string $query = ''): array
    {
        $url = self::SUMMARY.'?month='.self::MONTH.($query === '' ? '' : '&'.$query);
        $body = $this->signedIn()->getJson($url)->assertOk()->json();

        // The day strip travels with the totals and is not what these cases are
        // about; dropping it keeps the whole-payload comparisons readable.
        unset($body['days']);

        return $body;
    }

    private function signedIn(): self
    {
        $this->signInVerified($this->finance);

        return $this;
    }

    private function assertOkResponse(TestResponse $response): void
    {
        $response->assertOk();
    }
}
