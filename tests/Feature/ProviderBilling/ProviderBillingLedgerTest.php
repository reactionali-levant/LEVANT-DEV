<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The finance workspace: one month of supplier cost, and the file it exports.
 *
 * The assertions that matter are about what the ledger REMEMBERS. An account's
 * ACC changes when Starlink transfers the device and its mailbox changes when
 * the allocator moves it; September's numbers must not move with them.
 */
final class ProviderBillingLedgerTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const LEDGER = '/api/accounts/provider-billing/entries';

    private const SUMMARY = '/api/accounts/provider-billing/summary';

    private const EXPORT = '/api/accounts/provider-billing/export';

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    // ---- authorization -----------------------------------------------------

    public function test_the_workspace_is_refused_without_the_explicit_permission(): void
    {
        $plain = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->signedIn($plain)->getJson(self::LEDGER.'?month=2026-09')->assertStatus(403);
        $this->signedIn($plain)->getJson(self::SUMMARY.'?month=2026-09')->assertStatus(403);
        $this->signedIn($plain)->get(self::EXPORT.'?month=2026-09')->assertStatus(403);
    }

    /**
     * An administrator DOES get it by role now, and that reversed deliberately.
     *
     * The ledger was `provider-billing.view` only, EXPLICIT_ONLY, and an admin
     * held nothing by virtue of being an admin. Correction and deletion then
     * became ordinary workspace actions that resolve an entry inside the
     * caller's view scope — and an administrator with no scope would have been
     * refused every row in the table while holding both permissions.
     *
     * So `admin` WAS seeded the global view. `billing` deliberately never was:
     * that key is what the estate-wide ledger rests on, and a supplier holding
     * it would read every other supplier's payments.
     *
     * ## And the admin default has now been withdrawn
     *
     * Replaces `test_an_admin_now_gets_the_ledger_by_role`, which asserted the
     * opposite and was correct when it was written. The ledger is what the
     * company pays its supplier across every classification at once; being an
     * administrator is not the same as being the person who reconciles it, and
     * an access everybody receives on the day their account is created is not an
     * access anybody decided to give.
     *
     * Nobody is stranded by this: `allows()` reads a per-user grant BEFORE the
     * role table, so a named administrator keeps the workspace and keeps the
     * scope that `.correct` and `.delete` resolve inside. Both cases are
     * asserted, because the refusal alone would also pass if the key had simply
     * stopped working for everyone.
     */
    public function test_an_admin_does_not_get_the_ledger_by_role_alone(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $this->signedIn($admin)->getJson(self::LEDGER.'?month=2026-09')->assertStatus(403);
    }

    public function test_a_named_admin_with_the_grant_still_gets_the_ledger(): void
    {
        // The control, and the whole reason the rollout is grant-then-deploy.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );

        $this->signedIn($admin->fresh())->getJson(self::LEDGER.'?month=2026-09')->assertOk();
    }

    /**
     * Two layers, asserted separately because one hides the other.
     *
     * `EnsureTwoFactorVerified` logs a disabled user out and answers 401 before
     * the controller runs, so an HTTP-only test would never reach the
     * authorizer — and would keep passing if that check were deleted. The
     * service assertion is the one that actually covers the code.
     */
    public function test_a_disabled_holder_is_logged_out_by_the_session_layer(): void
    {
        $this->signedIn($this->finance);
        $this->finance->forceFill(['disabled_at' => now()])->saveQuietly();

        // `actingAs` pins the User INSTANCE, so disabling the row afterwards is
        // invisible to the middleware until the instance is re-bound. A real
        // request re-resolves the user from the session every time; this line is
        // what makes the test exercise the middleware instead of the harness.
        $this->actingAs($this->finance->fresh());

        $this->getJson(self::LEDGER.'?month=2026-09')
            ->assertStatus(401)
            ->assertJsonPath('code', 'account_disabled');
    }

    public function test_the_authorizer_refuses_a_disabled_holder_on_its_own(): void
    {
        $authorizer = app(ProviderBillingAuthorizer::class);

        $this->assertTrue($authorizer->mayViewLedger($this->finance->fresh()));

        $this->finance->forceFill(['disabled_at' => now()])->saveQuietly();

        $this->assertFalse($authorizer->mayViewLedger($this->finance->fresh()));
    }

    // ---- filtering and totals ----------------------------------------------

    public function test_the_ledger_is_scoped_to_one_month(): void
    {
        $this->entry(['billing_month' => '2026-09', 'amount_usd' => '10.00']);
        $this->entry(['billing_month' => '2026-08', 'amount_usd' => '99.00']);

        $body = $this->signedIn($this->finance)->getJson(self::LEDGER.'?month=2026-09')->assertOk()->json();

        $this->assertCount(1, $body['data']);
        $this->assertSame('10.00', $body['data'][0]['amount_usd']);
    }

    public function test_a_month_that_is_not_a_month_is_refused(): void
    {
        foreach (['2026-13', 'september', '2026', "2026-09'--", ''] as $bad) {
            $this->signedIn($this->finance)
                ->getJson(self::LEDGER.'?month='.urlencode($bad))
                ->assertStatus(422);
        }
    }

    /**
     * The mailbox filter, and the attention drilldown inside it.
     *
     * The second half used `match_state=unmatched`, a filter over the state the
     * capture recorded. It was retired (2026-10-14) with the figures it fed:
     * that state never cleared when the account was created, so the filter
     * kept listing rows the page called matched. `needs_review=1` is the
     * drilldown now, decided against the account as it stands.
     */
    public function test_filters_by_billing_account_and_by_what_needs_attention(): void
    {
        $this->accountFor('ACC-DF-10000001-20002-31', 'bg.6');
        $this->entry(['billing_account' => 'bg.6', 'match_state' => ProviderBillingEntry::MATCHED]);
        $this->entry([
            'acc_snapshot' => 'ACC-DF-90000009-20002-31',
            'billing_account' => 'bg.7', 'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $byMailbox = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&billing_account=bg.7')->assertOk()->json();
        $this->assertCount(1, $byMailbox['data']);
        $this->assertSame('bg.7', $byMailbox['data'][0]['billing_account']);

        $needing = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&needs_review=1')->assertOk()->json();
        $this->assertSame(['ACC-DF-90000009-20002-31'], array_column($needing['data'], 'acc'));
    }

    public function test_searches_by_acc(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-DF-11111111-11111-11']);
        $this->entry(['acc_snapshot' => 'ACC-DF-22222222-22222-22']);

        $body = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&acc=22222222')->assertOk()->json();

        $this->assertCount(1, $body['data']);
    }

    /**
     * The month's money, its rows, and the ONE figure for what needs a person.
     *
     * This asserted `unmatched_count` and `review_count`, two counts of the
     * capture-time `match_state`. They were removed (2026-10-14): neither
     * cleared when the world was put right, and with `needs_review_count`
     * beside them the page carried three overlapping figures. The one that
     * stays counts the rows needing attention now.
     */
    public function test_the_summary_counts_what_the_month_holds(): void
    {
        $this->accountFor('ACC-A', 'bg.6');
        $this->accountFor('ACC-C', 'bg.9');
        $this->entry(['acc_snapshot' => 'ACC-A', 'amount_usd' => '10.50', 'match_state' => ProviderBillingEntry::MATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-B', 'amount_usd' => '20.25', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-C', 'amount_usd' => '5.00', 'match_state' => ProviderBillingEntry::MISMATCH]);

        $this->signedIn($this->finance)->getJson(self::SUMMARY.'?month=2026-09')
            ->assertOk()
            ->assertJsonPath('total_amount_usd', '35.75')
            ->assertJsonPath('entry_count', 3)
            ->assertJsonPath('needs_review_count', 2)
            ->assertJsonMissingPath('unmatched_count')
            ->assertJsonMissingPath('review_count');
    }

    public function test_a_superseded_entry_is_in_neither_the_list_nor_the_total(): void
    {
        $original = $this->entry(['amount_usd' => '99.00']);
        $original->forceFill(['superseded_at' => now()])->save();
        $this->entry(['amount_usd' => '10.00']);

        $this->signedIn($this->finance)->getJson(self::SUMMARY.'?month=2026-09')
            ->assertOk()
            ->assertJsonPath('total_amount_usd', '10.00')
            ->assertJsonPath('entry_count', 1);
    }

    /**
     * A wildcard typed into the search box is a search term, not a pattern.
     *
     * `%` and `_` are LIKE wildcards, so an unescaped `%` matched the whole
     * month. The escaping needs an explicit `ESCAPE` clause to mean the same
     * thing on both drivers: MySQL defaults to backslash, SQLite has NO default
     * escape character at all — so a helper that produced `\%` was correct in
     * production and inert in the test database, which is the worst of the two.
     */
    public function test_a_wildcard_in_the_search_term_is_matched_literally(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-DF-11111111-11111-11']);
        $this->entry(['acc_snapshot' => 'ACC-100%-SPECIAL']);

        // A bare `%` is a search for the CHARACTER, so it finds the one row that
        // literally contains it — and not the other row, which is what it would
        // return if the term were still acting as a wildcard.
        $wildcard = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&acc='.urlencode('%'))->assertOk()->json();
        $this->assertCount(1, $wildcard['data'], 'a bare % must not match every row');
        $this->assertSame('ACC-100%-SPECIAL', $wildcard['data'][0]['acc']);

        $literal = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&acc='.urlencode('100%'))->assertOk()->json();
        $this->assertCount(1, $literal['data']);
        $this->assertSame('ACC-100%-SPECIAL', $literal['data'][0]['acc']);

        $underscore = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&acc='.urlencode('_'))->assertOk()->json();
        $this->assertCount(0, $underscore['data'], 'nor may _ match any single character');
    }

    // ---- page size ---------------------------------------------------------

    /**
     * `per_page` is an allow-list, not a clamp.
     *
     * The redesigned pager offers 20 / 50 / 100, and the server accepts exactly
     * those. Anything else falls back to the configured default rather than
     * being clamped into range — a clamp still lets a caller name a number, and
     * an unbounded page size on a financial table is a one-parameter way to
     * make the server assemble the entire ledger for one request.
     */
    public function test_the_page_size_comes_from_a_short_allow_list(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->entry([
                'public_id' => (string) Str::ulid(),
                'submission_uuid' => (string) Str::uuid(),
                'acc_snapshot' => sprintf('ACC-DF-%08d-20002-31', 20000000 + $i),
            ]);
        }

        $this->signedIn($this->finance);

        // An offered size is honoured.
        $this->getJson(self::LEDGER.'?month=2026-09&per_page=20')
            ->assertOk()->assertJsonCount(20, 'data');

        // Everything else is the default, which is larger than this fixture.
        foreach (['5000', '0', '-1', '21', 'all', '', '1e3'] as $refused) {
            $this->getJson(self::LEDGER.'?month=2026-09&per_page='.urlencode($refused))
                ->assertOk()->assertJsonCount(25, 'data', "per_page={$refused} was honoured");
        }
    }

    /** With no `per_page` at all, nothing about the old behaviour changed. */
    public function test_omitting_the_page_size_keeps_the_configured_default(): void
    {
        $this->entry();

        $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    // ---- snapshots survive the estate moving under them --------------------

    public function test_the_export_keeps_the_acc_that_was_captured(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '600001', 'device_type' => 'standard',
            'acc_number' => 'ACC-DF-30000001-30000-31',
        ]);
        $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-30000001-30000-31',
            'billing_account' => 'bg.6',
        ]);

        // Starlink transfers the device: a new ACC, and the allocator moves the
        // account to another mailbox.
        $account->forceFill([
            'acc_number' => 'ACC-DF-99999999-99999-99',
            'billing_account' => 'bg.28.02',
        ])->save();

        $rows = $this->exportRows('2026-09');

        $this->assertSame('ACC-DF-30000001-30000-31', $rows[1][0], 'September must still show September ACC');
        // Index 4 since the manager's template put رمز الأمين second; the
        // assertion is about the SNAPSHOT surviving, not about the position.
        $this->assertSame('bg.6', $rows[1][4], 'and the mailbox it was captured under');
    }

    // ---- the file ----------------------------------------------------------

    /**
     * The leading columns are now the manager's eleven.
     *
     * This asserted the owner's ORIGINAL four — ACC / المبلغ / تاريخ الاستحقاق /
     * حساب الفوترة — and is updated rather than deleted because the rule it
     * protects is unchanged: the leading columns are a contract and a
     * reordering has to fail here.
     *
     * What replaced it: the manager supplied an eleven-column template. رمز
     * الأمين is inserted second, so المبلغ and تاريخ الاستحقاق shift by one, and
     * تاريخ الاستحقاق now carries the billing CYCLE's due date rather than the
     * legacy invoice scalar — which is why this no longer asserts the
     * `due_date` the fixture sent. `ProviderBillingManagerColumnsTest` holds the
     * full contract.
     */
    public function test_the_export_carries_the_manager_columns_first(): void
    {
        $this->entry([
            'amount_usd' => '52.75',
            'due_date' => '2026-09-06',
            'billing_account' => 'bg.6',
            'billing_due_date' => '2026-08-06',
        ]);

        $rows = $this->exportRows('2026-09');

        $this->assertSame(['ACC', 'رمز الأمين', 'المبلغ بالدولار', 'تاريخ الاستحقاق', 'حساب الفوترة'],
            array_slice($rows[0], 0, 5));
        $this->assertSame('52.75', $rows[1][2]);
        $this->assertSame('2026-08-06', $rows[1][3], 'the CYCLE due date, not the invoice scalar');
    }

    /**
     * The supplier's note has its own manager column, and the leading ones hold.
     *
     * It was appended LAST when it arrived, and the manager's template has since
     * given it a named position as «ملاحظات». Looked up by HEADER rather than by
     * index, which is what let this survive both moves: a test that hard-coded
     * the position would have had to be rewritten each time and would have
     * proved less.
     */
    public function test_the_export_carries_the_supplier_note_after_the_mandatory_columns(): void
    {
        $this->entry([
            'amount_usd' => '115.00',
            'due_date' => '2026-09-06',
            'billing_account' => 'bg.6',
            'supplier_note' => 'باقة نادرة',
        ]);

        $rows = $this->exportRows('2026-09');

        $this->assertSame(['ACC', 'رمز الأمين', 'المبلغ بالدولار', 'تاريخ الاستحقاق', 'حساب الفوترة'],
            array_slice($rows[0], 0, 5),
            'the manager contract columns did not move');

        // Found by HEADER, not by "the last column".
        //
        // It was written as `count($rows[0]) - 1` when the note WAS last, and
        // stopped meaning the note the moment الرقم was appended after it —
        // while still passing structurally, because there is always a last
        // column. The assertion has to name the column it is about.
        $note = (int) array_search('ملاحظات', $rows[0], true);
        $this->assertSame('باقة نادرة', $rows[1][$note]);
    }

    public function test_an_entry_without_a_note_exports_an_empty_cell(): void
    {
        // Not the string "null", and not a shifted row: every other column has
        // to land in the same place whether the note is there or not.
        $this->entry(['amount_usd' => '115.00', 'supplier_note' => null]);

        $rows = $this->exportRows('2026-09');
        $note = (int) array_search('ملاحظات', $rows[0], true);

        $this->assertSame('', $rows[1][$note]);
        $this->assertSame('115.00', $rows[1][2], 'the amount stayed in its manager column');
    }

    /**
     * A note is free text the supplier types, so it is a formula vector.
     *
     * `SpreadsheetSafeCell` already covers the ACC; this asserts the newest
     * writable column went through it too, because the guard is applied per
     * column and a new one added straight to the sheet would look identical in
     * every structural check.
     */
    public function test_the_export_neutralises_a_formula_in_the_supplier_note(): void
    {
        $this->entry(['supplier_note' => '=HYPERLINK("http://evil","note")']);

        $path = $this->downloadExport('2026-09');
        $sheet = IOFactory::load($path)->getActiveSheet();

        // By header again, for the same reason: `getHighestColumn()` used to be
        // the note and is now مصدر الرقم, which would have kept this test green
        // while it checked the wrong cell.
        $header = $sheet->toArray(null, true, false, false)[0];
        $column = (int) array_search('ملاحظات', $header, true) + 1;
        $cell = $sheet->getCell([$column, 2]);

        $this->assertSame('=HYPERLINK("http://evil","note")', (string) $cell->getValue(),
            'the text is preserved exactly...');
        $this->assertNotSame('f', $cell->getDataType(),
            '...but never as a formula cell');

        @unlink($path);
    }

    public function test_the_export_neutralises_a_formula_cell(): void
    {
        // A provider-controlled value that a spreadsheet would execute.
        $this->entry(['acc_snapshot' => '=HYPERLINK("http://x","a")']);

        $rows = $this->exportRows('2026-09');

        $this->assertSame('=HYPERLINK("http://x","a")', $rows[1][0],
            'the text is preserved exactly...');
        $this->assertNotSame('f', $this->cellType('2026-09'), '...but never as a formula cell');
    }

    /**
     * The ceiling is config, not a query parameter.
     *
     * An earlier draft of this test passed `?test_force_over_limit=1`, which
     * would have put a test-only branch in a production controller — a backdoor
     * that ships. Lowering the real limit exercises the real code path.
     */
    public function test_the_export_refuses_past_the_row_limit(): void
    {
        config()->set('accounts.provider_billing.export_row_limit', 1);

        $this->entry();
        $this->entry();

        $this->signedIn($this->finance)->get(self::EXPORT.'?month=2026-09')
            ->assertStatus(422)
            ->assertJsonPath('code', 'row_limit_exceeded');
    }

    // ---- helpers -----------------------------------------------------------

    // ---- Needs Review narrows the table, and nothing else ------------------

    /**
     * A figure has to keep describing what it names.
     *
     * The toggle lived in the shared filter set, so the four KPIs and the day
     * strip were computed over review rows only while `/daily` — which never
     * carried the parameter — opened the whole day. A chip read «$15 · 1» and
     * opened to «$115 · 2», with nothing on screen saying why.
     */
    public function test_needs_review_narrows_the_table_and_leaves_the_months_figures_whole(): void
    {
        // The clean row has its account — without one it would need attention
        // too, since attention is judged against the account as it stands.
        $this->accountFor('ACC-DF-10000001-20002-31', 'bg.6');
        $this->entry(['amount_usd' => '100.00', 'paid_on' => '2026-09-06']);
        $this->entry([
            'acc_snapshot' => 'ACC-DF-10000002-20002-31',
            'amount_usd' => '15.00',
            'paid_on' => '2026-09-06',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $table = $this->signedIn($this->finance)
            ->getJson(self::LEDGER.'?month=2026-09&needs_review=1')->assertOk();

        $this->assertSame(1, $table->json('meta.total'));
        $this->assertSame('ACC-DF-10000002-20002-31', $table->json('data.0.acc'));

        $summary = $this->signedIn($this->finance)
            ->getJson(self::SUMMARY.'?month=2026-09&needs_review=1')->assertOk();

        $this->assertSame('115.00', $summary->json('total_amount_usd'));
        $this->assertSame(2, $summary->json('entry_count'));
        $this->assertSame(1, $summary->json('needs_review_count'));

        // The day strip is the half a person actually clicks.
        $this->assertSame('115.00', $summary->json('days.0.total_usd'));
        $this->assertSame(2, $summary->json('days.0.entry_count'));
    }

    /**
     * The manager's file is not a view of the page.
     *
     * It is reconciled against the supplier's own invoice, so a toggle nobody
     * remembers leaving on must not silently remove rows from it. The export
     * cannot read the parameter at all.
     */
    public function test_the_export_is_never_narrowed_by_the_review_toggle(): void
    {
        $this->entry(['amount_usd' => '100.00', 'paid_on' => '2026-09-06']);
        $this->entry([
            'acc_snapshot' => 'ACC-DF-10000002-20002-31',
            'amount_usd' => '15.00',
            'paid_on' => '2026-09-06',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $flat = implode('|', array_map(static fn (array $r): string => implode('|', $r),
            $this->exportRows('2026-09', '&needs_review=1')));

        $this->assertStringContainsString('ACC-DF-10000001-20002-31', $flat);
        $this->assertStringContainsString('ACC-DF-10000002-20002-31', $flat, 'the review toggle removed a row from the manager file');
    }

    /** @param  array<string,mixed>  $overrides */
    private function accountFor(string $acc, string $mailbox): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => (string) (100000 + crc32($acc) % 800000), 'device_type' => 'standard', 'acc_number' => $acc,
        ]);
        // Not fillable: the allocator owns it.
        $account->forceFill(['billing_account' => $mailbox])->save();

        return $account;
    }

    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
            'billing_account' => 'bg.6',
            'account_billing_account_snapshot' => null,
            'amount_usd' => '10.00',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-06',
            'provider_currency' => 'PHP',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    /** @return list<list<string>> */
    private function exportRows(string $month, string $extraQuery = ''): array
    {
        $path = $this->downloadExport($month, $extraQuery);
        $sheet = IOFactory::load($path)->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);
        @unlink($path);

        return array_map(static fn (array $r): array => array_map(static fn ($c): string => (string) $c, $r), $rows);
    }

    private function cellType(string $month): string
    {
        $path = $this->downloadExport($month);
        $type = IOFactory::load($path)->getActiveSheet()->getCell('A2')->getDataType();
        @unlink($path);

        return $type;
    }

    private function downloadExport(string $month, string $extraQuery = ''): string
    {
        $response = $this->signedIn($this->finance)->get(self::EXPORT.'?month='.$month.$extraQuery);
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbe').'.xlsx';
        file_put_contents($path, $response->streamedContent());

        return $path;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }

    /** The verified session, plus a fluent handle so the call sites read as one line. */
    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }
}
