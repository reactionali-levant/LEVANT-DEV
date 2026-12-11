<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountBackfillService;
use App\Modules\Accounts\Services\Billing\BillingBackfillPlan;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The one-time reconciliation that makes the allocator trustworthy.
 *
 * Production `billing_account` values predate the current Excel Sync
 * capability, so the capacity numbers Task 1 computes are counts of what we
 * happen to know rather than of what exists. This command closes that gap from
 * a small derived `account_number,billing_account` file — and it is the only
 * thing in the codebase allowed to write that column from a file without going
 * through Smart Import.
 *
 * Which makes what it CANNOT do the point of this file. It updates one column
 * on accounts that already exist, and every real defect — an unknown number, a
 * duplicate, a malformed mailbox, an allocation in flight — stops the whole
 * batch rather than being interpreted. A partial apply would leave a mixed
 * truth state, and the entire purpose of the exercise is to be able to believe
 * the numbers afterwards.
 *
 * A blank billing cell is the one thing on that list that turned out NOT to be
 * a defect: the file names every account by design and many have no mailbox in
 * the workbook yet, so a blank row carries no mapping and is skipped whole. It
 * still never clears anything, which is the half of the original rule that was
 * always right. See `test_a_blank_billing_value_is_skipped_not_invalid`.
 */
final class BillingAccountBackfillTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'accounts:backfill-billing-accounts';

    /** @var list<string> */
    private array $paths = [];

    private static int $sequence = 0;

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        $this->paths = [];

        parent::tearDown();
    }

    // ---- parsing and structure ----------------------------------------------

    public function test_a_valid_file_is_read_and_planned(): void
    {
        $a = $this->account('1036');
        $b = $this->account('1037', 'bg.4');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n1037,bg.4\n");

        $this->assertSame(2, $plan->rowsRead);
        $this->assertFalse($plan->isBlocked());
        $this->assertSame(1, $plan->changed());
        $this->assertSame(1, $plan->unchanged);
        $this->assertSame($a->id, $plan->changes[0]['account_id']);
        $this->assertSame($b->account_number, '1037');
    }

    public function test_a_file_without_an_account_number_column_is_refused(): void
    {
        $this->expectExceptionMessage(BillingAccountBackfillService::ERR_MISSING_ACCOUNT_COLUMN);

        $this->plan("billing_account\nbg.2\n");
    }

    public function test_a_file_without_a_billing_account_column_is_refused(): void
    {
        $this->expectExceptionMessage(BillingAccountBackfillService::ERR_MISSING_BILLING_COLUMN);

        $this->plan("account_number\n1036\n");
    }

    public function test_a_duplicate_header_is_refused(): void
    {
        // Two columns claiming the same meaning: which one is authoritative is
        // not a question a reconciliation file gets to leave open.
        $this->expectExceptionMessage(BillingAccountBackfillService::ERR_DUPLICATE_HEADER);

        $this->plan("account_number,billing_account,billing_account\n1036,bg.2,bg.3\n");
    }

    public function test_an_empty_file_is_refused(): void
    {
        $this->expectExceptionMessage(BillingAccountBackfillService::ERR_EMPTY_FILE);

        $this->plan('');
    }

    public function test_blank_lines_are_skipped_and_not_counted(): void
    {
        $this->account('1036');

        $plan = $this->plan("account_number,billing_account\n\n1036,bg.2\n\n\n");

        $this->assertSame(1, $plan->rowsRead);
        $this->assertFalse($plan->isBlocked());
    }

    public function test_an_extra_column_is_refused_and_writes_nothing(): void
    {
        /*
         * Refused rather than ignored. A third column means the file is not the
         * two-column artifact that was agreed, and this reader shares nothing
         * with `AccountCsvReader` precisely so that a stray column can never
         * acquire Smart Import meaning — that reader would map an unrecognised
         * layout positionally onto `account_number, type, account_name, …`.
         */
        $account = $this->account('1036');

        $exit = $this->execute($this->file("account_number,billing_account,notes\n1036,bg.2,hello\n"), apply: true);

        $this->assertSame(1, $exit);
        $this->assertNull($account->fresh()->billing_account);
    }

    public function test_a_utf8_bom_does_not_break_the_header(): void
    {
        // Excel writes one. Unstripped it corrupts the first header name and
        // the file reads as though it had none.
        $this->account('1036');

        $plan = $this->plan("\u{FEFF}account_number,billing_account\n1036,bg.2\n");

        $this->assertFalse($plan->isBlocked());
        $this->assertSame(1, $plan->changed());
    }

    public function test_the_columns_may_be_in_either_order(): void
    {
        $this->account('1036');

        $plan = $this->plan("billing_account,account_number\nbg.2,1036\n");

        $this->assertSame('bg.2', $plan->changes[0]['to']);
    }

    // ---- account numbers -----------------------------------------------------

    public function test_a_standard_account_number_resolves(): void
    {
        $account = $this->account('1036');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n");

        $this->assertSame($account->id, $plan->changes[0]['account_id']);
    }

    public function test_a_mini_account_number_resolves(): void
    {
        $account = $this->account('M1514', null, DeviceType::Mini);

        $plan = $this->plan("account_number,billing_account\nM1514,bg.15.03\n");

        $this->assertFalse($plan->isBlocked());
        $this->assertSame($account->id, $plan->changes[0]['account_id']);
        $this->assertSame('bg.15.03', $plan->changes[0]['to']);
    }

    public function test_an_unknown_account_is_reported_and_never_created(): void
    {
        $before = StarlinkAccount::query()->count();

        $plan = $this->plan("account_number,billing_account\n999999,bg.2\n");

        $this->assertTrue($plan->isBlocked());
        $this->assertSame(1, $plan->unknown);
        $this->assertSame(BillingAccountBackfillService::ERR_ACCOUNT_NOT_FOUND, $plan->errors[0]['code']);
        $this->assertSame($before, StarlinkAccount::query()->count());
    }

    public function test_a_blank_account_number_is_invalid(): void
    {
        $plan = $this->plan("account_number,billing_account\n,bg.2\n");

        $this->assertTrue($plan->isBlocked());
        $this->assertSame(BillingAccountBackfillService::ERR_MISSING_ACCOUNT_NUMBER, $plan->errors[0]['code']);
    }

    public function test_a_malformed_account_number_is_invalid(): void
    {
        // Grammar before lookup, so a typo can never match a different account.
        $plan = $this->plan("account_number,billing_account\n10-36,bg.2\n");

        $this->assertTrue($plan->isBlocked());
        $this->assertSame(BillingAccountBackfillService::ERR_INVALID_ACCOUNT_NUMBER, $plan->errors[0]['code']);
    }

    public function test_a_leading_zero_account_number_is_not_the_same_account(): void
    {
        // Matched as a string, as the workbook boundary does: `000123` and
        // `123` are two accounts, and folding them would file one account's
        // billing mailbox onto another.
        $this->account('123');

        $plan = $this->plan("account_number,billing_account\n000123,bg.2\n");

        $this->assertTrue($plan->isBlocked());
        $this->assertSame(BillingAccountBackfillService::ERR_ACCOUNT_NOT_FOUND, $plan->errors[0]['code']);
    }

    // ---- billing values ------------------------------------------------------

    public function test_the_canonical_form_is_accepted(): void
    {
        $this->account('1036');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2.01\n");

        $this->assertSame('bg.2.01', $plan->changes[0]['to']);
    }

    public function test_the_mailbox_spelling_is_stored_canonically(): void
    {
        $account = $this->account('1036');

        $this->assertSame(0, $this->execute($this->file("account_number,billing_account\n1036,bg-2-01\n"), apply: true));

        $this->assertSame('bg.2.01', $account->fresh()->billing_account);
    }

    /**
     * Every one of these fails inside `BillingAccountKey`, which is the point:
     * the command has no grammar of its own to get wrong.
     *
     * @return list<array{0:string}>
     */
    public static function malformedBillingValues(): array
    {
        return [['bg:2:01'], ['bg.2.1'], ['bg.2.00'], ['bg.0'], ['bg.32'], ['bg.2.100'], ['حساب فوترة'], ['bg']];
    }

    /**
     * @dataProvider malformedBillingValues
     */
    #[DataProvider('malformedBillingValues')]
    public function test_a_malformed_billing_value_is_refused(string $raw): void
    {
        $account = $this->account('1036', 'bg.9');

        $plan = $this->plan("account_number,billing_account\n1036,{$raw}\n");

        $this->assertTrue($plan->isBlocked(), "accepted {$raw}");
        $this->assertSame(BillingAccountBackfillService::ERR_INVALID_BILLING_ACCOUNT, $plan->errors[0]['code']);
        $this->assertSame('bg.9', $account->fresh()->billing_account);
    }

    public function test_a_blank_billing_value_is_skipped_not_invalid(): void
    {
        /*
         * ## The rule this replaced, and why
         *
         * This originally read `test_a_blank_billing_value_is_refused`: a blank
         * cell was a blocking error. That was the safe reading in the absence
         * of evidence — Smart Import's `blank => clear` was plainly wrong here,
         * and between "refuse" and "erase" the file could not decide for us.
         *
         * The owner has since stated what the file actually is. It contains
         * EVERY account number by design, and many accounts simply have no
         * billing mailbox in the canonical workbook yet. So a blank cell is
         * neither an instruction nor a defect: it is a row that carries no
         * mapping. Treating 1,802 of those as errors blocked a 5,000-row file
         * that had nothing wrong with it.
         *
         * The safety half is unchanged and is asserted below: blank still never
         * clears, and never touches anything.
         */
        $account = $this->account('1036', 'bg.9');

        $plan = $this->plan("account_number,billing_account\n1036,\n");

        $this->assertFalse($plan->isBlocked());
        $this->assertSame([], $plan->errors, 'a blank source row was reported as an error');
        $this->assertSame(0, $plan->invalid);
        $this->assertSame(1, $plan->skippedBlank);
        $this->assertSame(0, $plan->changed());
        $this->assertSame(0, $plan->unchanged, 'a skipped row was counted as a matched account');
    }

    public function test_a_blank_billing_row_never_clears_an_existing_value(): void
    {
        // The property that survived the semantic change intact. `1002` holds a
        // mapping the workbook has not caught up with; the file saying nothing
        // about it must not be read as saying to delete it.
        $account = $this->account('1002', 'bg.9');

        $this->assertSame(0, $this->execute($this->file("account_number,billing_account\n1002,\n"), apply: true));

        $this->assertSame('bg.9', $account->fresh()->billing_account);
    }

    public function test_a_blank_billing_row_touches_no_field_at_all(): void
    {
        // Not the column, not `updated_at`, not anything. A skipped row is not
        // a row this command processed.
        $account = $this->fullyPopulatedAccount('1002');
        $before = (array) DB::table('starlink_accounts')->where('id', $account->id)->first();

        $this->execute($this->file("account_number,billing_account\n1002,\n"), apply: true);

        $this->assertSame($before, (array) DB::table('starlink_accounts')->where('id', $account->id)->first());
    }

    public function test_a_blank_billing_row_does_not_block_the_rest_of_the_apply(): void
    {
        /*
         * The owner's shape, in miniature: provided, blank, provided. The two
         * mappings land and the blank one is ignored completely.
         */
        $first = $this->account('1001');
        $skipped = $this->account('1002', 'bg.9');
        $third = $this->account('1003');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1001,bg.2\n1002,\n1003,bg.2.01\n"),
            apply: true,
        );

        $this->assertSame(0, $exit);
        $this->assertSame('bg.2', $first->fresh()->billing_account);
        $this->assertSame('bg.9', $skipped->fresh()->billing_account, 'the skipped row was written');
        $this->assertSame('bg.2.01', $third->fresh()->billing_account);
    }

    public function test_a_whitespace_only_billing_value_is_skipped_too(): void
    {
        // A cell holding spaces is a cell holding nothing. Reading it as a
        // value would send `"   "` to the grammar and turn a skip into an
        // error, which is the same defect wearing a different cell.
        $account = $this->account('1036', 'bg.9');

        $plan = $this->plan("account_number,billing_account\n1036,\"   \"\n");

        $this->assertFalse($plan->isBlocked());
        $this->assertSame(1, $plan->skippedBlank);

        $this->execute($this->file("account_number,billing_account\n1036,\"   \"\n"), apply: true);
        $this->assertSame('bg.9', $account->fresh()->billing_account);
    }

    public function test_a_mostly_blank_file_is_structurally_valid(): void
    {
        /*
         * The production shape the correction came from: 5,000 rows of which
         * 1,802 carry no mapping. Scaled down, and the assertion is the
         * identity the summary has to satisfy —
         *
         *     changed + unchanged == rows carrying a billing value
         *
         * which is what makes the report readable: every row is in exactly one
         * bucket, and the blank ones are named rather than hidden inside
         * "invalid".
         */
        $lines = "account_number,billing_account\n";
        for ($i = 0; $i < 30; $i++) {
            $number = '5'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            // Half of the provided rows already agree, so `unchanged` is
            // exercised as well as `changed`.
            $this->account($number, $i % 2 === 0 ? null : 'bg.2');
            $lines .= "{$number},bg.2\n";
        }
        for ($i = 0; $i < 20; $i++) {
            $number = '6'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $this->account($number, 'bg.7');
            $lines .= "{$number},\n";
        }

        $plan = $this->plan($lines);

        $this->assertFalse($plan->isBlocked());
        $this->assertSame(50, $plan->rowsRead);
        $this->assertSame(30, $plan->rowsWithBilling());
        $this->assertSame(20, $plan->skippedBlank);
        $this->assertSame(15, $plan->changed());
        $this->assertSame(15, $plan->unchanged);
        $this->assertSame(0, $plan->invalid);
        $this->assertSame(
            $plan->rowsWithBilling(),
            $plan->changed() + $plan->unchanged,
            'changed + unchanged must account for exactly the rows that carried a value',
        );
    }

    public function test_the_summary_names_the_skipped_rows(): void
    {
        $this->account('1001');
        $this->account('1002', 'bg.9');

        $exit = $this->withoutMockingConsoleOutput()->artisan(self::COMMAND, [
            'file' => $this->file("account_number,billing_account\n1001,bg.2\n1002,\n"),
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression('/Rows read:\s+2/', $output);
        $this->assertMatchesRegularExpression('/Rows with billing:\s+1/', $output);
        $this->assertMatchesRegularExpression('/Skipped blank billing:\s+1/', $output);
        $this->assertMatchesRegularExpression('/Invalid:\s+0/', $output);
        $this->assertStringNotContainsString('ERRORS:', $output);
    }

    public function test_a_malformed_non_blank_value_still_blocks_beside_blank_rows(): void
    {
        // The control for the whole change: relaxing BLANK must not relax
        // anything else. A cell that holds something the grammar cannot read is
        // still a defect, and it still stops the batch.
        $ok = $this->account('1001');
        $this->account('1002');
        $this->account('1003');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1001,bg.2\n1002,\n1003,bg:2:01\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertNull($ok->fresh()->billing_account);
    }

    public function test_an_unknown_account_with_a_value_still_blocks_beside_blank_rows(): void
    {
        $ok = $this->account('1001');
        $this->account('1002');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1001,bg.2\n1002,\n999999,bg.4\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertNull($ok->fresh()->billing_account);
    }

    public function test_a_duplicate_involving_a_blank_row_still_blocks(): void
    {
        /*
         * Duplicate detection deliberately still spans EVERY row, blank
         * included. A skipped row carries no mapping, but the file is still
         * claiming to name each account once — and `1002` appearing twice, once
         * empty and once with a value, is an ambiguity in the canonical export
         * rather than a mapping to apply.
         */
        $ok = $this->account('1001');
        $this->account('1002');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1001,bg.2\n1002,\n1002,bg.4\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertNull($ok->fresh()->billing_account);
    }

    public function test_day_and_sequence_boundaries_follow_the_key_object(): void
    {
        $this->account('1036');
        $this->account('1037');

        // `bg.28.99` is the grammar's own upper bound and must pass; `bg.29`
        // is not a billing day the key recognises as distinct — 29 clamps to
        // 28 only when a DAY is normalised, never when a stored key is parsed,
        // so `bg.29` is a legitimate key and `bg.32` is not.
        $plan = $this->plan("account_number,billing_account\n1036,bg.28.99\n1037,bg.29\n");

        $this->assertFalse($plan->isBlocked());
        $this->assertSame(['bg.28.99', 'bg.29'], array_column($plan->changes, 'to'));
    }

    // ---- duplicates ----------------------------------------------------------

    public function test_an_identical_duplicate_is_detected_and_blocks(): void
    {
        /*
         * Blocking even though the two rows agree. The file is meant to be
         * canonical operational truth, and a canonical source that lists one
         * account twice is a file to fix rather than one to interpret.
         */
        $this->account('1036');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n1036,bg.2\n");

        $this->assertTrue($plan->isBlocked());
        $this->assertSame(1, $plan->duplicates);
        $this->assertSame(BillingAccountBackfillService::ERR_DUPLICATE_ACCOUNT_NUMBER, $plan->errors[0]['code']);
    }

    public function test_a_conflicting_duplicate_hard_fails(): void
    {
        $this->account('1036');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n1036,bg.2.01\n");

        $this->assertTrue($plan->isBlocked());
        $this->assertSame(
            BillingAccountBackfillService::ERR_CONFLICTING_DUPLICATE,
            $plan->errors[0]['code'],
        );
    }

    public function test_there_is_no_last_row_wins(): void
    {
        /*
         * Asserted directly rather than through the error code. A last-row-wins
         * implementation would satisfy "the command completed" and quietly
         * write `bg.2.01`; the only assertion that catches it is the account
         * holding NEITHER value afterwards.
         */
        $account = $this->account('1036', 'bg.9');

        $exit = $this->execute($this->file("account_number,billing_account\n1036,bg.2\n1036,bg.2.01\n"), apply: true);

        $this->assertSame(1, $exit);
        $this->assertSame('bg.9', $account->fresh()->billing_account);
    }

    // ---- dry run -------------------------------------------------------------

    public function test_a_dry_run_writes_nothing(): void
    {
        $account = $this->account('1036', 'bg.9');
        $before = $this->snapshot();

        $exit = $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: false);

        $this->assertSame(0, $exit);
        $this->assertSame('bg.9', $account->fresh()->billing_account);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_dry_run_writes_no_audit_event(): void
    {
        // The rule `BackfillEntityPublicCodesCommand` states for itself:
        // without --apply, no row and no audit event.
        $this->account('1036');

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: false);

        $this->assertSame(0, $this->backfillEvents()->count());
    }

    public function test_the_dry_run_reports_the_four_outcomes(): void
    {
        $this->account('1036', 'bg.9');   // changed
        $this->account('1037', 'bg.4');   // unchanged

        $plan = $this->plan(
            "account_number,billing_account\n1036,bg.2\n1037,bg.4\n999999,bg.5\n1038,bg:bad\n"
        );

        $this->assertSame(4, $plan->rowsRead);
        $this->assertSame(1, $plan->changed());
        $this->assertSame(1, $plan->unchanged);
        $this->assertSame(1, $plan->unknown);
        $this->assertSame(1, $plan->invalid);
    }

    public function test_the_dry_run_reports_canonical_before_and_after(): void
    {
        $this->account('1036', 'bg-9');   // historic hyphen spelling, stored as-is
        $this->account('1037');

        $plan = $this->plan("account_number,billing_account\n1036,bg.9.01\n1037,bg.4\n");

        $this->assertSame(
            [['1036', 'bg-9', 'bg.9.01'], ['1037', null, 'bg.4']],
            array_map(
                static fn (array $c): array => [$c['account_number'], $c['from'], $c['to']],
                $plan->changes,
            ),
        );
    }

    public function test_a_historic_hyphen_spelling_of_the_same_mailbox_is_unchanged(): void
    {
        /*
         * `bg-2` and `bg.2` are one mailbox (Task 1). The row is `unchanged`,
         * not `changed` — rewriting the spelling would be a normalisation this
         * command is explicitly not, and would inflate the change count of a
         * reconciliation whose whole value is being reviewable.
         */
        $account = $this->account('1036', 'bg-2');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n");

        $this->assertSame(0, $plan->changed());
        $this->assertSame(1, $plan->unchanged);

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true);
        $this->assertSame('bg-2', $account->fresh()->billing_account);
    }

    // ---- apply ---------------------------------------------------------------

    public function test_a_valid_apply_writes_the_billing_account(): void
    {
        $account = $this->account('1036', 'bg.9');

        $this->assertSame(0, $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true));

        $this->assertSame('bg.2', $account->fresh()->billing_account);
    }

    public function test_no_other_column_of_the_account_changes(): void
    {
        /*
         * The field-integrity guard, and the reason this command does not use
         * `ProviderDetailsWriter`: that writer stamps `updated_by_user_id`,
         * which is a second column, and this command has no authenticated
         * actor to put in it.
         */
        $account = $this->fullyPopulatedAccount('1036');
        $before = (array) DB::table('starlink_accounts')->where('id', $account->id)->first();

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true);

        $after = (array) DB::table('starlink_accounts')->where('id', $account->id)->first();

        $this->assertSame('bg.9', $before['billing_account']);
        $this->assertSame('bg.2', $after['billing_account']);
        unset($before['billing_account'], $after['billing_account']);
        $this->assertSame($before, $after, 'the backfill moved a column other than billing_account');
    }

    public function test_one_unknown_row_stops_the_whole_apply(): void
    {
        $ok = $this->account('1036', 'bg.9');
        $alsoOk = $this->account('1037');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1036,bg.2\n1037,bg.3\n999999,bg.4\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertSame('bg.9', $ok->fresh()->billing_account);
        $this->assertNull($alsoOk->fresh()->billing_account);
    }

    public function test_one_invalid_row_stops_the_whole_apply(): void
    {
        $ok = $this->account('1036');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1036,bg.2\n1037,bg:2:01\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertNull($ok->fresh()->billing_account);
    }

    public function test_a_conflicting_duplicate_stops_the_whole_apply(): void
    {
        $other = $this->account('1040');
        $this->account('1036');

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1040,bg.7\n1036,bg.2\n1036,bg.2.01\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertNull($other->fresh()->billing_account);
    }

    public function test_a_second_run_of_the_same_file_changes_nothing(): void
    {
        $account = $this->account('1036');
        $path = $this->file("account_number,billing_account\n1036,bg.2\n");

        $this->assertSame(0, $this->execute($path, apply: true));
        $this->assertSame('bg.2', $account->fresh()->billing_account);

        $before = $this->snapshot();
        $this->assertSame(0, $this->execute($path, apply: true));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_apply_is_all_or_nothing_when_a_row_moves_underneath_it(): void
    {
        /*
         * The plan is computed, then the world changes, then the apply runs.
         * Two separate calls, so no race is needed to exercise the re-check the
         * transaction performs under `lockForUpdate()` — and the assertion is
         * that the OTHER row rolled back too, not merely that the moved one was
         * skipped.
         */
        $moved = $this->account('1036');
        $untouched = $this->account('1037');

        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n1037,bg.3\n");
        $this->assertSame(2, $plan->changed());

        $moved->forceFill(['billing_account' => 'bg.8'])->saveQuietly();

        try {
            app(BillingAccountBackfillService::class)->apply($plan);
            $this->fail('the apply proceeded over a row that had moved');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(BillingAccountBackfillService::ERR_CHANGED_DURING_APPLY, $e->getMessage());
        }

        $this->assertSame('bg.8', $moved->fresh()->billing_account);
        $this->assertNull($untouched->fresh()->billing_account, 'the batch was not atomic');
    }

    public function test_a_blocked_plan_cannot_be_applied_directly(): void
    {
        // The service refuses too, not only the command — otherwise the
        // all-or-nothing rule would be a property of the CLI rather than of
        // the operation.
        $this->account('1036');
        $plan = $this->plan("account_number,billing_account\n1036,bg.2\n999999,bg.4\n");

        $this->expectExceptionMessage(BillingAccountBackfillService::ERR_PLAN_BLOCKED);

        app(BillingAccountBackfillService::class)->apply($plan);
    }

    // ---- reservation safety --------------------------------------------------

    public function test_an_active_reservation_blocks_the_whole_batch(): void
    {
        /*
         * Rewriting `billing_account` underneath an allocation in flight would
         * invalidate exactly the assumption the allocator's commit re-checks.
         * The right answer is to wait ten minutes, not to guess — so the batch
         * refuses rather than skipping the row.
         */
        $held = $this->account('1036');
        $other = $this->account('1037');
        $this->reserve($held, lapsed: false);

        $exit = $this->execute(
            $this->file("account_number,billing_account\n1036,bg.2\n1037,bg.3\n"),
            apply: true,
        );

        $this->assertSame(1, $exit);
        $this->assertNull($held->fresh()->billing_account);
        $this->assertNull($other->fresh()->billing_account);
    }

    public function test_an_expired_reservation_does_not_block(): void
    {
        // The control. A blanket "any reservation row blocks" rule would also
        // satisfy the test above while being wrong: a lapsed reservation holds
        // nothing, which is exactly what `holding()` encodes.
        $account = $this->account('1036');
        $this->reserve($account, lapsed: true);

        $this->assertSame(0, $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true));

        $this->assertSame('bg.2', $account->fresh()->billing_account);
    }

    public function test_a_refused_batch_leaves_the_reservation_untouched(): void
    {
        $account = $this->account('1036');
        $reservation = $this->reserve($account, lapsed: false);
        $before = (array) DB::table('billing_account_reservations')->where('id', $reservation->id)->first();

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true);

        $after = (array) DB::table('billing_account_reservations')->where('id', $reservation->id)->first();
        $this->assertSame($before, $after, 'the backfill touched a reservation');
        $this->assertSame(1, BillingAccountReservation::query()->count());
    }

    // ---- scope ---------------------------------------------------------------

    public function test_the_apply_creates_no_account_and_no_hierarchy(): void
    {
        $this->account('1036');
        $before = [
            'accounts' => StarlinkAccount::query()->count(),
            'classifications' => Classification::query()->count(),
            'entities' => Entity::query()->count(),
            'places' => DistributionPlace::query()->count(),
        ];

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true);

        $this->assertSame($before, [
            'accounts' => StarlinkAccount::query()->count(),
            'classifications' => Classification::query()->count(),
            'entities' => Entity::query()->count(),
            'places' => DistributionPlace::query()->count(),
        ]);
    }

    public function test_the_hierarchy_of_a_touched_account_is_not_reassigned(): void
    {
        $account = $this->fullyPopulatedAccount('1036');

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n"), apply: true);

        $fresh = $account->fresh();
        $this->assertSame($account->classification_id, $fresh->classification_id);
        $this->assertSame($account->entity_id, $fresh->entity_id);
        $this->assertSame($account->distribution_place_id, $fresh->distribution_place_id);
    }

    // ---- audit ---------------------------------------------------------------

    public function test_a_successful_apply_writes_one_batch_audit_event(): void
    {
        $this->account('1036');
        $this->account('1037', 'bg.4');

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n1037,bg.4\n"), apply: true);

        // Scoped to this command's own actions: the test database already
        // carries an unrelated `accounts.import.replace_removed` event written
        // by a migration, so counting every row would measure the fixture.
        $events = $this->backfillEvents();
        $this->assertCount(1, $events, 'the backfill audited per row instead of per batch');

        $event = $events->first();
        $this->assertSame('billing_account.backfill_applied', $event->action);
        $this->assertNull($event->actor_user_id, 'the CLI invented an actor');

        $metadata = $event->metadata;
        $this->assertSame('cli', $metadata['source']);
        $this->assertSame(2, $metadata['rows_read']);
        $this->assertSame(1, $metadata['changed']);
        $this->assertSame(1, $metadata['unchanged']);
        $this->assertSame(64, strlen((string) $metadata['file_sha256']));
        $this->assertStringNotContainsString(DIRECTORY_SEPARATOR, (string) $metadata['file']);
    }

    public function test_a_refused_apply_is_audited_too(): void
    {
        $this->account('1036');

        $this->execute($this->file("account_number,billing_account\n1036,bg.2\n999999,bg.4\n"), apply: true);

        $event = $this->backfillEvents()->first();
        $this->assertNotNull($event);
        $this->assertSame('billing_account.backfill_refused', $event->action);
        $this->assertSame(1, $event->metadata['unknown']);
    }

    // ---- helpers -------------------------------------------------------------

    /** @return Collection<int,AuditEvent> */
    private function backfillEvents(): Collection
    {
        return AuditEvent::query()->where('action', 'like', 'billing_account.backfill%')->get();
    }

    private function plan(string $content): BillingBackfillPlan
    {
        return app(BillingAccountBackfillService::class)->plan($this->file($content));
    }

    private function file(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'billing-backfill-');
        file_put_contents($path, $content);
        $this->paths[] = $path;

        return $path;
    }

    private function execute(string $path, bool $apply): int
    {
        $options = ['file' => $path];
        if ($apply) {
            $options['--apply'] = true;
        }

        return $this->withoutMockingConsoleOutput()->artisan(self::COMMAND, $options);
    }

    private function snapshot(): string
    {
        return (string) json_encode([
            'accounts' => DB::table('starlink_accounts')->orderBy('id')->get()->toArray(),
            'reservations' => DB::table('billing_account_reservations')->orderBy('id')->get()->toArray(),
        ], JSON_THROW_ON_ERROR);
    }

    private function account(string $number, ?string $billing = null, DeviceType $type = DeviceType::Standard): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => $type->value,
            'billing_account' => $billing,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** An account with every column this command must not touch already set. */
    private function fullyPopulatedAccount(string $number): StarlinkAccount
    {
        $classification = Classification::create(['name' => 'شركة الشام '.(++self::$sequence)]);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع '.self::$sequence])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مركز '.self::$sequence])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'account_name' => 'اسم الحساب',
            'serial_number' => '4PBA1000000'.self::$sequence,
            'kit_number' => 'KIT-'.self::$sequence,
            'ut_number' => 'UT-'.self::$sequence,
            'notes' => 'ملاحظة تشغيلية',
            'billing_account' => 'bg.9',
            'financial_status' => 'مسدد',
            'row_color' => '#FF0000',
            'service_status' => 'فعال',
        ])->saveQuietly();

        return $account->fresh();
    }

    private function reserve(StarlinkAccount $account, bool $lapsed): BillingAccountReservation
    {
        return BillingAccountReservation::query()->create([
            'public_id' => (string) Str::ulid(),
            'billing_account' => 'bg.2',
            'billing_day' => 2,
            'starlink_account_id' => $account->id,
            'user_id' => null,
            'status' => BillingAccountReservation::STATUS_ACTIVE,
            'active_slot' => 1,
            'expires_at' => $lapsed ? now()->subMinute() : now()->addMinutes(10),
        ]);
    }
}
