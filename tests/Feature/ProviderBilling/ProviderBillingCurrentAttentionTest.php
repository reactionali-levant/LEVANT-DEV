<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAttention;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * «مشاكل تحتاج متابعة» describes what a payment needs NOW, and the count, the
 * drilldown and every row give one answer.
 *
 * The owner's report: a payment captured with a mailbox mismatch stayed «اختلاف
 * حساب الفوترة» after Finance moved the account to the payment's mailbox, and a
 * payment captured before Data Entry created its account stayed «غير مطابق»
 * while الرقم beside it showed the account it now matched. Both came from
 * reading the capture-time `match_state` as if it were current. These cases
 * hold `ProviderBillingAttention` to the account as it stands, and hold the
 * figure, the list and the row to each other.
 */
final class ProviderBillingCurrentAttentionTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const ENTRIES = '/api/accounts/provider-billing/entries';

    private const SUMMARY = '/api/accounts/provider-billing/summary';

    private const REVIEW = '/api/starlink/provider-billing/review';

    private const MONTH = '2026-09';

    private const MINE = 'bg.13';

    private const FOREIGN = 'bg.19';

    private User $finance;

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);

        $this->supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $this->supplier->id, 'billing_account' => self::MINE, 'is_active' => true,
        ]);
    }

    // ---- 1. unmatched, then the account is created --------------------------------

    public function test_a_payment_captured_before_its_account_existed_stops_needing_attention_once_it_does(): void
    {
        $entry = $this->entry(['acc_snapshot' => 'ACC-LATE', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->assertSame([ProviderBillingAttention::ACCOUNT_NOT_MATCHED], $this->row($entry)['review_reasons']);
        $this->assertSame(1, $this->summary()['needs_review_count']);

        // Data Entry creates the account, on the mailbox the payment came from.
        $this->account('ACC-LATE', self::MINE, '453');

        $row = $this->row($entry);
        $this->assertSame([], $row['review_reasons'], 'a resolved ACC is still called unmatched');
        $this->assertSame([], $row['review_reason_texts']);
        $this->assertSame('453', $row['account_number']);
        $this->assertSame(0, $this->summary()['needs_review_count']);
        $this->assertSame([], $this->attentionRows());
    }

    // ---- 2. mismatch, then the account's mailbox is corrected ---------------------

    public function test_a_mismatch_clears_itself_when_the_accounts_mailbox_is_corrected(): void
    {
        $account = $this->account('ACC-MOVED', 'bg.7', '600');
        $entry = $this->entry([
            'acc_snapshot' => 'ACC-MOVED', 'starlink_account_id' => $account->id,
            'match_state' => ProviderBillingEntry::MISMATCH, 'account_billing_account_snapshot' => 'bg.7',
        ]);
        $this->assertSame([ProviderBillingAttention::BILLING_ACCOUNT_MISMATCH], $this->row($entry)['review_reasons']);

        // Finance moves the account to the mailbox the payment was made on —
        // spelled the other way, which the parser treats as the same mailbox.
        $account->forceFill(['billing_account' => 'bg-13'])->save();

        $this->assertSame([], $this->row($entry)['review_reasons'], 'a corrected mailbox still reads as a mismatch');
        $this->assertSame(0, $this->summary()['needs_review_count']);
        $this->assertSame([], $this->attentionRows());
    }

    // ---- 3. the capture's evidence is kept ----------------------------------------

    public function test_reading_the_current_answer_never_rewrites_the_captured_evidence(): void
    {
        $entry = $this->entry([
            'acc_snapshot' => 'ACC-LATE', 'match_state' => ProviderBillingEntry::UNMATCHED,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);
        $this->account('ACC-LATE', self::MINE, '453');

        $this->row($entry);
        $this->summary();
        $this->attentionRows();

        // What the capture saw stays on the row: the workspace answers from the
        // account now, and no read writes to financial history. The provider
        // login is still there as evidence, and still reaches the payload.
        $stored = $entry->fresh();
        $this->assertSame(ProviderBillingEntry::UNMATCHED, $stored->match_state);
        $this->assertNull($stored->starlink_account_id);
        $this->assertSame('ahmadsham204@shamstar.site', $stored->provider_login_snapshot);
        $this->assertSame('ahmadsham204@shamstar.site', $this->row($entry)['provider_login']);
    }

    // ---- 4. an unresolved cycle is still current ----------------------------------

    public function test_an_unresolved_cycle_still_needs_attention_on_a_matched_row(): void
    {
        $account = $this->account('ACC-CYCLE', self::MINE, '700');
        $entry = $this->entry([
            'acc_snapshot' => 'ACC-CYCLE', 'starlink_account_id' => $account->id,
            'billing_period_state' => 'unresolved', 'billing_period_reason' => 'cycle_absent',
        ]);

        $row = $this->row($entry);
        $this->assertSame([ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED], $row['review_reasons']);
        $this->assertStringContainsString('تعذّر تحديد دورة الفوترة', $row['review_reason_texts'][0]);
        $this->assertSame([$entry->public_id], array_column($this->attentionRows(), 'entry_id'));
    }

    // ---- 5 + 6. one answer for the figure, the list and the row -------------------

    public function test_the_count_the_drilldown_and_every_row_give_one_answer(): void
    {
        $clean = $this->account('ACC-CLEAN', self::MINE, '1');
        $resolved = $this->account('ACC-RESOLVED', self::MINE, '2');
        $corrected = $this->account('ACC-CORRECTED', self::MINE, '3');
        $stillWrong = $this->account('ACC-WRONG', 'bg.7', '4');
        $movedLater = $this->account('ACC-MOVED-LATER', 'bg.7', '5');
        $this->account('ACC-NEW-ELSEWHERE', 'bg.7', '6');

        $expected = [
            // Needs attention now.
            $this->entry(['acc_snapshot' => 'ACC-NOBODY', 'match_state' => ProviderBillingEntry::UNMATCHED])->public_id,
            $this->entry(['acc_snapshot' => 'ACC-WRONG', 'starlink_account_id' => $stillWrong->id, 'match_state' => ProviderBillingEntry::MISMATCH])->public_id,
            // Captured with no account; the account that appeared sits on
            // another mailbox — the first time the server could check.
            $this->entry(['acc_snapshot' => 'ACC-NEW-ELSEWHERE', 'match_state' => ProviderBillingEntry::UNMATCHED])->public_id,
            $this->entry(['acc_snapshot' => 'ACC-CLEAN', 'starlink_account_id' => $clean->id, 'billing_period_state' => 'unresolved'])->public_id,
        ];
        // Needs nothing now.
        $this->entry(['acc_snapshot' => 'ACC-CLEAN', 'starlink_account_id' => $clean->id]);
        $this->entry(['acc_snapshot' => 'ACC-RESOLVED', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-CORRECTED', 'starlink_account_id' => $corrected->id, 'match_state' => ProviderBillingEntry::MISMATCH]);
        // Confirmed at capture; the account moved mailbox afterwards. A later
        // reallocation does not make the payment wrong.
        $this->entry(['acc_snapshot' => 'ACC-MOVED-LATER', 'starlink_account_id' => $movedLater->id]);
        // A direct capture has no mailbox to disagree with — even one captured
        // before its account existed, now that the account sits on a mailbox.
        $this->entry(['acc_snapshot' => 'ACC-RESOLVED', 'billing_account' => null, 'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION]);
        $this->account('ACC-DIRECT-LATE', 'bg.7', '7');
        $this->entry([
            'acc_snapshot' => 'ACC-DIRECT-LATE', 'billing_account' => null,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION, 'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);
        unset($resolved);

        $listed = array_column($this->attentionRows(), 'entry_id');
        sort($listed);
        sort($expected);

        $this->assertSame($expected, $listed, 'the drilldown opened other rows than the rule names');
        $this->assertSame(count($expected), $this->summary()['needs_review_count'], 'the figure disagrees with its own list');

        // Every row of the month, read as the page reads it: a row has reasons
        // exactly when the drilldown lists it, each reason has its sentence,
        // and no row with a LEVANT account is called unmatched.
        foreach ($this->rows() as $row) {
            $this->assertSame(
                in_array($row['entry_id'], $expected, true),
                $row['review_reasons'] !== [],
                "row {$row['acc']} reads differently from the list",
            );
            $this->assertCount(count($row['review_reasons']), $row['review_reason_texts']);
            if (in_array(ProviderBillingAttention::ACCOUNT_NOT_MATCHED, $row['review_reasons'], true)) {
                $this->assertContains($row['acc'], ['ACC-NOBODY'], "{$row['acc']} has an account and is called unmatched");
            }
            $this->assertArrayNotHasKey('match_state', $row, 'the capture-time state is back beside the current one');
        }
    }

    public function test_a_payment_whose_account_went_away_needs_attention_again(): void
    {
        // Captured MATCHED and linked; the account is then deleted, and the
        // foreign key nulls the link (`nullOnDelete`). No account carries the
        // ACC any more, so the payment is about nobody LEVANT knows.
        $entry = $this->entry(['acc_snapshot' => 'ACC-GONE', 'match_state' => ProviderBillingEntry::MATCHED]);

        $this->assertSame([ProviderBillingAttention::ACCOUNT_NOT_MATCHED], $this->row($entry)['review_reasons']);
        $this->assertSame([$entry->public_id], array_column($this->attentionRows(), 'entry_id'));
    }

    public function test_the_count_holds_past_one_pass_of_the_rule(): void
    {
        // The rule runs in passes of 500 by id. The ledger's own order is
        // `recorded_at` descending; paging by id under that order would skip
        // and repeat rows, so the count must still be every row exactly once.
        // Newer ids carry later times, the order that exposes it.
        for ($i = 0; $i < 620; $i++) {
            $this->entry([
                'acc_snapshot' => 'ACC-BULK-'.$i, 'match_state' => ProviderBillingEntry::UNMATCHED,
                'recorded_at' => now()->subDays(10)->addMinutes($i),
            ]);
        }

        $this->assertSame(620, $this->summary()['needs_review_count']);
    }

    public function test_a_row_with_two_current_problems_shows_both_and_counts_once(): void
    {
        $this->entry([
            'acc_snapshot' => 'ACC-NOBODY', 'match_state' => ProviderBillingEntry::UNMATCHED,
            'billing_period_state' => 'unresolved',
        ]);

        $rows = $this->attentionRows();
        $this->assertCount(1, $rows);
        $this->assertSame([
            ProviderBillingAttention::ACCOUNT_NOT_MATCHED, ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED,
        ], $rows[0]['review_reasons']);
        $this->assertCount(2, $rows[0]['review_reason_texts']);
        $this->assertSame(1, $this->summary()['needs_review_count']);
    }

    public function test_the_retired_counters_and_filters_are_gone(): void
    {
        // Removed rather than redefined: a client still reading them finds
        // them missing instead of quietly counting something else.
        $this->entry(['match_state' => ProviderBillingEntry::UNMATCHED]);
        $summary = $this->summary();

        $this->assertArrayNotHasKey('unmatched_count', $summary);
        $this->assertArrayNotHasKey('review_count', $summary);
        $this->assertSame(1, $summary['needs_review_count']);
    }

    // ---- 7 + 8. the rule narrows inside the caller's scope ------------------------

    public function test_the_attention_list_never_leaves_the_suppliers_mailboxes(): void
    {
        $mine = $this->entry(['acc_snapshot' => 'ACC-MINE', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-THEIRS', 'billing_account' => self::FOREIGN, 'match_state' => ProviderBillingEntry::UNMATCHED]);

        $this->signInVerified($this->supplier);
        $listed = $this->getJson(self::ENTRIES.'?month='.self::MONTH.'&needs_review=1')->assertOk()->json('data');
        $summary = $this->getJson(self::SUMMARY.'?month='.self::MONTH)->assertOk()->json();

        $this->assertSame([$mine->public_id], array_column($listed, 'entry_id'));
        $this->assertSame(1, $summary['needs_review_count']);
        // The control: Finance, whose scope holds both, sees both.
        $this->assertSame(2, $this->summary()['needs_review_count']);
    }

    public function test_the_attention_list_stays_inside_the_month_and_the_workspace_filters(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-SEPT', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-AUG', 'billing_month' => '2026-08', 'paid_on' => '2026-08-06', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $this->entry(['acc_snapshot' => 'ACC-OTHER-BOX', 'billing_account' => self::FOREIGN, 'match_state' => ProviderBillingEntry::UNMATCHED]);

        $this->assertEqualsCanonicalizing(['ACC-SEPT', 'ACC-OTHER-BOX'], array_column($this->attentionRows(), 'acc'));
        $this->signInVerified($this->finance);
        $mailbox = $this->getJson(self::ENTRIES.'?month='.self::MONTH.'&needs_review=1&billing_account='.self::MINE)->assertOk()->json('data');
        $this->assertSame(['ACC-SEPT'], array_column($mailbox, 'acc'));
        $this->assertSame(1, $this->getJson(self::SUMMARY.'?month='.self::MONTH.'&billing_account='.self::MINE)->json('needs_review_count'));
    }

    // ---- a New Activation paid before Data Entry ----------------------------------

    /**
     * A New Activation is paid before Data Entry gives its device an ACC — the
     * order of work, not a problem (owner, 2026-10-16). It was counted in
     * «مشاكل تحتاج متابعة» as «لم يتم العثور على حساب LEVANT لهذا الـ ACC».
     */
    public function test_a_new_activation_waiting_for_data_entry_needs_no_follow_up(): void
    {
        // The login names a pool account Data Entry has not given an ACC yet,
        // and a second one names no account LEVANT holds.
        StarlinkAccount::createWithNumber(['account_number' => 'M204', 'device_type' => 'mini']);
        $waiting = $this->entry([
            'acc_snapshot' => 'ACC-NEW-1', 'billing_account' => null, 'match_state' => ProviderBillingEntry::UNMATCHED,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION, 'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);
        $unnamed = $this->entry([
            'acc_snapshot' => 'ACC-NEW-2', 'billing_account' => null, 'match_state' => ProviderBillingEntry::UNMATCHED,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION, 'provider_login_snapshot' => 'someone@example.test',
        ]);
        // The controls: a payment for an account that must already exist.
        $transfer = $this->entry([
            'acc_snapshot' => 'ACC-TRANSFER', 'billing_account' => null, 'match_state' => ProviderBillingEntry::UNMATCHED,
            'operation_type' => ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL, 'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);
        $mailbox = $this->entry(['acc_snapshot' => 'ACC-MAILBOX', 'match_state' => ProviderBillingEntry::UNMATCHED]);

        $this->assertSame([], $this->row($waiting)['review_reasons']);
        $this->assertSame([], $this->row($waiting)['review_reason_texts']);
        $this->assertSame([], $this->row($unnamed)['review_reasons']);
        $this->assertSame([ProviderBillingAttention::ACCOUNT_NOT_MATCHED], $this->row($transfer)['review_reasons']);
        $this->assertSame([ProviderBillingAttention::ACCOUNT_NOT_MATCHED], $this->row($mailbox)['review_reasons']);

        $listed = array_column($this->attentionRows(), 'entry_id');
        sort($listed);
        $expected = [$transfer->public_id, $mailbox->public_id];
        sort($expected);
        $this->assertSame($expected, $listed);
        $this->assertSame(2, $this->summary()['needs_review_count']);
    }

    /** Once the device has its account, the row is judged like any other. */
    public function test_a_new_activation_is_judged_normally_once_its_account_exists(): void
    {
        $named = StarlinkAccount::createWithNumber(['account_number' => 'M205', 'device_type' => 'mini']);
        $entry = $this->entry([
            'acc_snapshot' => 'ACC-NEW-3', 'billing_account' => null, 'match_state' => ProviderBillingEntry::UNMATCHED,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION, 'provider_login_snapshot' => 'ahmadsham205@shamstar.site',
            'billing_period_state' => 'unresolved',
        ]);
        // A real problem of its own is never hidden with the missing ACC.
        $this->assertSame([ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED], $this->row($entry)['review_reasons']);

        // Data Entry records the device under a different ACC: the payment's
        // ACC is not that device's, and that is a problem to follow up.
        $named->forceFill(['acc_number' => 'ACC-OTHER'])->save();
        $this->assertSame([
            ProviderBillingAttention::ACCOUNT_NOT_MATCHED, ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED,
        ], $this->row($entry)['review_reasons']);

        // Recorded under the payment's own ACC, it resolves.
        $named->forceFill(['acc_number' => 'ACC-NEW-3'])->save();
        $row = $this->row($entry);
        $this->assertSame([ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED], $row['review_reasons']);
        $this->assertSame('M205', $row['account_number']);
    }

    // ---- the supplier's extension queue ---------------------------------------------

    public function test_the_suppliers_queue_offers_only_what_its_recheck_can_resolve(): void
    {
        $this->entry(['acc_snapshot' => 'ACC-NOBODY', 'match_state' => ProviderBillingEntry::UNMATCHED]);
        $both = $this->entry([
            'acc_snapshot' => 'ACC-BOTH', 'match_state' => ProviderBillingEntry::UNMATCHED,
            'billing_period_state' => 'unresolved',
        ]);

        $entries = $this->supplierQueue();

        // The unmatched-only row is LEVANT's to resolve and stays off the queue;
        // the row with a cycle problem is there, and says which half is not
        // the supplier's to do.
        $this->assertSame([$both->public_id], array_column($entries, 'entry_id'));
        $this->assertSame([
            ProviderBillingAttention::ACCOUNT_NOT_MATCHED, ProviderBillingAttention::BILLING_CYCLE_UNRESOLVED,
        ], $entries[0]['review_reasons']);
        $this->assertStringContainsString('تتابعه إدارة LEVANT، ولا يلزمك إجراء', $entries[0]['review_reason_texts'][0]);
        $this->assertStringNotContainsString('ولا يلزمك', $entries[0]['review_reason_texts'][1]);
    }

    public function test_the_suppliers_queue_never_names_a_reason_by_its_code(): void
    {
        $this->entry([
            'acc_snapshot' => 'ACC-BOTH', 'match_state' => ProviderBillingEntry::UNMATCHED,
            'billing_period_state' => 'unresolved', 'billing_period_reason' => 'raw_provider_error: 500 <html>',
        ]);

        foreach ($this->supplierQueue()[0]['review_reason_texts'] as $text) {
            $this->assertDoesNotMatchRegularExpression('/account_not_matched|billing_cycle_unresolved|raw_provider_error|<html>/', $text);
        }
    }

    // ---- helpers ------------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-'.Str::random(6),
            'billing_account' => self::MINE,
            'amount_usd' => '10.00',
            'billing_month' => self::MONTH,
            'due_date' => '2026-09-06',
            'paid_on' => '2026-09-06',
            'match_state' => ProviderBillingEntry::MATCHED,
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'recorded_by_user_id' => $this->supplier->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function account(string $acc, string $mailbox, string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => $number, 'device_type' => 'standard', 'acc_number' => $acc,
        ]);
        // Not fillable: the allocator owns it.
        $account->forceFill(['billing_account' => $mailbox])->save();

        return $account;
    }

    /** @return array<string,mixed> */
    private function row(ProviderBillingEntry $entry): array
    {
        foreach ($this->rows() as $row) {
            if ($row['entry_id'] === $entry->public_id) {
                return $row;
            }
        }
        $this->fail('the row is missing from the month');
    }

    /** @return list<array<string,mixed>> */
    private function rows(): array
    {
        $this->signInVerified($this->finance);

        return $this->getJson(self::ENTRIES.'?month='.self::MONTH.'&per_page=100')->assertOk()->json('data');
    }

    /** @return list<array<string,mixed>> */
    private function attentionRows(): array
    {
        $this->signInVerified($this->finance);

        return $this->getJson(self::ENTRIES.'?month='.self::MONTH.'&per_page=100&needs_review=1')->assertOk()->json('data');
    }

    /** @return array<string,mixed> */
    private function summary(): array
    {
        $this->signInVerified($this->finance);

        return $this->getJson(self::SUMMARY.'?month='.self::MONTH)->assertOk()->json();
    }

    /** @return list<array<string,mixed>> */
    private function supplierQueue(): array
    {
        RateLimiter::clear('starlink-ops:'.$this->supplier->id);
        $token = $this->supplier->createToken('supplier', [
            PairingService::TOKEN_ABILITY, PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addYear())->plainTextToken;

        return $this->withToken($token)->postJson(self::REVIEW, [])->assertOk()->json('entries');
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }
}
