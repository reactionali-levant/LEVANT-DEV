<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatchItem;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerationResult;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulationIncompleteException;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * A closed month is priced on the plan history recorded for it, or refused.
 *
 * The ruling (team lead, 2026-11-14): October on the $65 plan is billed at $65
 * even when October's invoice is issued after a November change to $130, and
 * an issued invoice never changes. History is evidence only from when it was
 * recorded: an account that existed before it, or the state a first recorded
 * change replaced, says nothing about an earlier month, so such a closed month
 * is refused by name (`plan_history_unknown`) instead of being priced on a
 * guess. The month still running — the only one the product issues — is priced
 * on the plan in force at issue, exactly as before.
 *
 * Two kinds of account: an EXISTING one, whose plan was set before anything
 * recorded it (every account in production at deploy), and a RECORDED one,
 * linked to its plan through a recorded change on 20 September, so history
 * covers October. These run the real generator against the database: the
 * ledger, the month lock, the batch and its frozen items. They call the
 * generator for a closed month directly, which the product's generate action
 * cannot do (it issues the current month only).
 *
 * Numbers used throughout: the $65 plan has a supplier baseline of $50, the
 * $130 plan one of $85. October's supplier payments are $50 (= B, owes S) and
 * $55 (over B, owes S + 1.25 × the excess). On the $65 plan that is 65 + 71 =
 * $136; priced on the $130 plan the same payments would be 76 + 84 = $160 —
 * what main produced for October issued after the upgrade.
 */
final class AccountPlanEffectiveBillingTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    /** @var array{0:CommercialPlan,1:CommercialPlanPrice} */
    private array $p65;

    /** @var array{0:CommercialPlan,1:CommercialPlanPrice} */
    private array $p130;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->at('2026-09-20 09:00');
        $this->p65 = $this->plan(6500, 5000);
        $this->p130 = $this->plan(13000, 8500);
    }

    // ---- the ruling ---------------------------------------------------------

    public function test_october_issued_after_a_november_upgrade_keeps_the_65_plan(): void
    {
        $account = $this->recordedOctoberAccount($this->p65);

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-10 10:00');
        $result = $this->generate('2026-10');

        $this->assertSame('136.00', (string) $result->batch->total_customer_due_usd);
        $this->assertSame([6500], $this->sellsOf($result), 'S must be the October price version');
        $this->assertSame([5000], $this->baselinesOf($result), 'B must be the October plan’s baseline');
    }

    public function test_october_issued_after_a_november_downgrade_keeps_the_130_plan(): void
    {
        $account = $this->recordedOctoberAccount($this->p130);

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p65, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-10 10:00');
        // 50/85 × 130 = 76.47 → 76; 55/85 × 130 = 84.12 → 84.
        $this->assertSame('160.00', (string) $this->generate('2026-10')->batch->total_customer_due_usd);
    }

    public function test_a_sync_rebinding_is_history_like_any_other_change(): void
    {
        $account = $this->recordedOctoberAccount($this->p65);

        $this->at('2026-11-03 08:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_PROVIDER_SYNC, 'sync-op-1');

        $this->at('2026-11-10 10:00');
        $this->assertSame('136.00', (string) $this->generate('2026-10')->batch->total_customer_due_usd);
        $this->assertSame(['prior_state', 'new_activation', 'provider_sync'], AccountCommercialPlanPeriod::query()->orderBy('id')->pluck('source')->all());
    }

    public function test_the_change_month_is_priced_on_the_plan_in_force_at_issue_as_before(): void
    {
        // The change month's calculation is not decided. Until it is, the
        // month still running keeps today's rule: every row it has not issued
        // is priced on the plan in force when it is issued — so the 2 November
        // payment, made before the upgrade, is priced on the $130 plan too.
        // An existing account on purpose: the running month reads no history,
        // so whether history covers it changes nothing.
        $account = $this->account($this->p65);
        $this->entry($account, '50.00', '2026-11-02');

        $this->at('2026-11-10 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $this->entry($account, '85.00', '2026-11-10');

        $this->at('2026-11-25 10:00');
        // 50/85 × 130 = 76; 85 = B → 130.
        $this->assertSame('206.00', (string) $this->generate('2026-11')->batch->total_customer_due_usd);
    }

    public function test_a_change_at_the_very_instant_a_month_closes_belongs_to_the_next_month(): void
    {
        $account = $this->recordedOctoberAccount($this->p65);

        // 1 November 00:00 in Istanbul is 31 October 21:00 UTC.
        $this->at('2026-10-31 21:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-10 10:00');
        $this->assertSame('136.00', (string) $this->generate('2026-10')->batch->total_customer_due_usd);
    }

    public function test_a_change_a_minute_before_a_month_closes_is_that_months_plan(): void
    {
        // An existing account: the change recorded at 23:59 has a known start,
        // so history covers the instant October closed even though nothing
        // knows what the account was on before it.
        $account = $this->existingOctoberAccount($this->p65);

        $this->at('2026-10-31 20:59');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-10 10:00');
        $this->assertSame('160.00', (string) $this->generate('2026-10')->batch->total_customer_due_usd);
    }

    // ---- issued invoices never move ----------------------------------------

    public function test_an_issued_october_is_untouched_by_a_later_change(): void
    {
        // An existing account, which history does not cover: an issued row
        // replays its snapshot and is never resolved through history at all.
        $account = $this->existingOctoberAccount($this->p65);
        $this->at('2026-10-31 12:00');
        $issued = $this->generate('2026-10');
        $this->assertSame('136.00', (string) $issued->batch->total_customer_due_usd);
        $bytes = Storage::disk('local')->get($issued->batch->zip_disk_path);

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-10 10:00');
        $again = $this->generate('2026-10');
        $this->assertFalse($again->created, 'a plan change alone mints no revision');
        $this->assertSame($issued->batch->id, $again->batch->id);
        $this->assertSame('136.00', (string) $again->batch->fresh()->total_customer_due_usd);
        $this->assertSame($bytes, Storage::disk('local')->get($issued->batch->zip_disk_path));
    }

    public function test_a_payment_captured_after_october_was_issued_and_upgraded_is_priced_on_octobers_plan(): void
    {
        $account = $this->recordedOctoberAccount($this->p65);
        $this->at('2026-10-31 12:00');
        $first = $this->generate('2026-10');

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $late = $this->entry($account, '50.00', '2026-10-28');

        $this->at('2026-11-10 10:00');
        $second = $this->generate('2026-10');
        $this->assertTrue($second->created);
        $this->assertSame(2, $second->batch->revision);
        // The two issued rows replay 65 + 71; the late one is October's: 65.
        $this->assertSame('201.00', (string) $second->batch->total_customer_due_usd);
        $this->assertSame('65.00', (string) $this->item($second, $late)->customer_due_usd);
        $this->assertSame('136.00', (string) $first->batch->fresh()->total_customer_due_usd, 'Rev 1 is never rewritten');
    }

    public function test_a_late_payment_of_a_month_history_does_not_cover_refuses_the_next_revision_and_rev_1_stands(): void
    {
        $account = $this->existingOctoberAccount($this->p65);
        $this->at('2026-10-31 12:00');
        $first = $this->generate('2026-10');

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $this->entry($account, '50.00', '2026-10-28');

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::UNKNOWN]], $this->refusalOf('2026-10'));
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
        $this->assertSame('136.00', (string) $first->batch->fresh()->total_customer_due_usd);
    }

    // ---- what history cannot know ------------------------------------------

    public function test_a_closed_month_of_an_account_history_never_recorded_is_refused_not_priced_on_its_current_plan(): void
    {
        // This used to price October on the account's CURRENT plan ($160 here,
        // what main produces) on the grounds that nothing had been recorded.
        // But no row is not evidence of no change: the account was moved
        // before anything could record it, and every account at deploy is in
        // this state. The month is refused by name instead (review of #140).
        $account = $this->existingOctoberAccount($this->p65);

        $this->at('2026-11-05 10:00');
        $account->forceFill(['commercial_plan_id' => $this->p130[0]->id, 'commercial_plan_price_id' => $this->p130[1]->id])->save();

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::UNKNOWN]], $this->refusalOf('2026-10'));
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->count());
        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count(), 'nothing is issued on a guess');

        // Control: the same account's running month is priced on its plan at issue.
        $this->entry($account, '85.00', '2026-11-08');
        $this->assertSame('130.00', (string) $this->generate('2026-11')->batch->total_customer_due_usd);
    }

    public function test_the_state_a_first_recorded_change_replaced_is_not_evidence_for_an_earlier_month(): void
    {
        // The reviewer's case. History holds "$65 until 5 November" — true at
        // 5 November, from a start nobody recorded. October may have been on
        // anything; it is billed on neither $65 nor $130.
        $account = $this->existingOctoberAccount($this->p65);

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $prior = AccountCommercialPlanPeriod::query()->orderBy('id')->first();
        $this->assertSame([AccountCommercialPlanHistory::SOURCE_PRIOR_STATE, null], [$prior->source, $prior->effective_from]);

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::UNKNOWN]], $this->refusalOf('2026-10'));
        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_a_month_before_history_began_for_an_account_is_refused_and_the_months_after_are_priced(): void
    {
        // History for this account begins on 20 September (its recorded link).
        // August closed before that: refused. September closed after it: priced.
        $account = $this->recordedOctoberAccount($this->p65);
        $this->entry($account, '50.00', '2026-08-15');
        $this->entry($account, '50.00', '2026-09-25');

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::UNKNOWN]], $this->refusalOf('2026-08'));
        $this->assertSame('65.00', (string) $this->generate('2026-09')->batch->total_customer_due_usd);
    }

    public function test_history_marks_what_it_answers_and_refuses_what_it_does_not_reach(): void
    {
        $history = app(AccountCommercialPlanHistory::class);
        $close = static fn (string $month): ?CarbonImmutable => AccountCommercialPlanHistory::closedAt(InvoicePeriod::month($month), CarbonImmutable::parse('2026-11-10 10:00', 'UTC'));
        $this->assertNull($close('2026-11'), 'a month still running has no close');
        $this->assertTrue(CarbonImmutable::parse('2026-10-31 21:00', 'UTC')->equalTo($close('2026-10')), 'October closes at 1 November 00:00 Istanbul');

        // No row at all: the running month answers by the current-month rule,
        // marked so; a closed month is unknown.
        $existing = $this->account($this->p65);
        $this->assertSame(['state' => AccountCommercialPlanHistory::stateOf($existing), 'coverage' => AccountCommercialPlanHistory::COVERAGE_IN_FORCE_AT_ISSUE],
            AccountCommercialPlanHistory::stateAt($existing, [], null));
        $this->assertSame(['reason' => AccountCommercialPlanHistory::UNKNOWN], AccountCommercialPlanHistory::stateAt($existing, [], $close('2026-10')));

        // A recorded start covers the months that closed after it, and no earlier.
        $recorded = $this->recordedOctoberAccount($this->p65);
        $periods = $history->periodsFor([$recorded->id])[$recorded->id];
        $this->assertSame(['state' => AccountCommercialPlanHistory::stateOf($recorded), 'coverage' => AccountCommercialPlanHistory::COVERAGE_RECORDED],
            AccountCommercialPlanHistory::stateAt($recorded, $periods, $close('2026-10')));
        $this->assertSame(['reason' => AccountCommercialPlanHistory::UNKNOWN], AccountCommercialPlanHistory::stateAt($recorded, $periods, $close('2026-08')));

        // A row with a known start and no replaced state before it — what a
        // reviewed baseline capture would write — leaves earlier months unknown
        // too, not out of step.
        $baselined = $this->account($this->p65);
        AccountCommercialPlanPeriod::query()->create(AccountCommercialPlanHistory::stateOf($baselined) + ['starlink_account_id' => $baselined->id,
            'effective_from' => CarbonImmutable::parse('2026-09-20 09:00', 'UTC'), 'open_slot' => 1, 'source' => 'baseline', 'recorded_at' => now()]);
        $periods = $history->periodsFor([$baselined->id])[$baselined->id];
        $this->assertSame(['reason' => AccountCommercialPlanHistory::UNKNOWN], AccountCommercialPlanHistory::stateAt($baselined, $periods, $close('2026-08')));
        $this->assertSame(AccountCommercialPlanHistory::COVERAGE_RECORDED, AccountCommercialPlanHistory::stateAt($baselined, $periods, $close('2026-10'))['coverage']);
    }

    public function test_a_change_history_did_not_record_refuses_the_closed_month_by_name(): void
    {
        $account = $this->existingOctoberAccount($this->p65);
        $this->at('2026-10-20 10:00');
        $this->changePlan($account, $this->p65alt(), AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        // Then someone moves it without recording the change.
        $this->at('2026-11-05 10:00');
        $account->forceFill(['commercial_plan_id' => $this->p130[0]->id, 'commercial_plan_price_id' => $this->p130[1]->id])->save();

        $this->at('2026-11-10 10:00');
        $refusal = $this->refusalOf('2026-10');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::OUT_OF_STEP]], $refusal);
        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count(), 'nothing is issued on a guess');
    }

    public function test_a_recorded_change_after_an_unrecorded_one_still_refuses_the_unknown_stretch(): void
    {
        $account = $this->existingOctoberAccount($this->p65);
        $this->at('2026-10-10 10:00');
        $this->changePlan($account, $this->p65alt(), AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-05 10:00');
        $account->forceFill(['commercial_plan_id' => $this->p130[0]->id, 'commercial_plan_price_id' => $this->p130[1]->id])->save();
        $this->at('2026-11-06 10:00');
        $this->changePlan($account, $this->p65, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $flagged = AccountCommercialPlanPeriod::query()->orderByDesc('id')->first();
        $this->assertTrue($flagged->after_unrecorded_change);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.commercial_plan_history_gap']);

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::OUT_OF_STEP]], $this->refusalOf('2026-10'));
    }

    public function test_a_month_before_a_first_plan_link_is_refused_never_billed_on_the_plan_linked_afterwards(): void
    {
        // No plan on 5 November; linked then. This used to answer October from
        // the replaced "no plan" state (`no_commercial_plan_resolved`); that
        // state is true at 5 November and silent about October, so October is
        // unknown. Either way it is never billed on the $130 plan.
        $account = $this->account(null);
        $this->entry($account, '50.00', '2026-10-15');

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_LEGACY_BACKFILL);

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::UNKNOWN]], $this->refusalOf('2026-10'));
    }

    // ---- the month the product issues ---------------------------------------

    public function test_the_generate_action_prices_the_month_it_chose_as_running_though_midnight_passed_during_the_issue(): void
    {
        // An existing account, which history does not cover. The action pins
        // October at 23:59:59 Istanbul; midnight passes while the month lock is
        // held. October was the month still running when it was chosen, so it
        // is priced on the plan in force at issue — not refused as a closed
        // month history cannot reach.
        $this->existingOctoberAccount($this->p65);
        $finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant($finance, PlatformPermissionService::PROVIDER_BILLING_VIEW, new GrantExplicitPermissionCommand);

        $this->at('2026-10-31 20:59:59');
        $this->signInVerified($finance->fresh());
        $moved = false;
        DB::listen(function (QueryExecuted $query) use (&$moved): void {
            if (! $moved && str_contains($query->sql, 'provider_billing_invoice_months')) {
                $moved = true;
                $this->at('2026-10-31 21:00:05');
            }
        });

        $batchId = $this->postJson('/api/accounts/provider-billing/invoices', [])->assertSuccessful()->json('batch_id');
        $this->assertTrue($moved, 'the clock never moved past midnight during the issue');
        $batch = ProviderBillingInvoiceBatch::query()->findOrFail($batchId);
        $this->assertSame(['2026-10', '136.00'], [$batch->billingMonth(), (string) $batch->total_customer_due_usd]);
    }

    public function test_a_month_chosen_after_it_closed_is_a_closed_month(): void
    {
        // The generator's own default — the instant it prices at — for a
        // caller that chose no instant: October after midnight is closed, and
        // history does not cover this account.
        $account = $this->existingOctoberAccount($this->p65);
        $this->at('2026-10-31 21:00:05');
        $this->assertSame([[$account->account_number, AccountCommercialPlanHistory::UNKNOWN]], $this->refusalOf('2026-10'));

        $chosen = CarbonImmutable::parse('2026-10-31 20:59:59', 'UTC');
        $result = app(InvoiceGenerator::class)->generate(InvoicePeriod::month('2026-10'), User::factory()->create(['is_admin' => true]), $chosen);
        $this->assertSame('136.00', (string) $result->batch->total_customer_due_usd);
    }

    // ---- controls -----------------------------------------------------------

    public function test_an_existing_account_prices_its_running_month_exactly_as_before(): void
    {
        // Every account at deploy is existing; its current month is what the
        // product issues, and it prices exactly as main does.
        $this->existingOctoberAccount($this->p65);

        $this->at('2026-10-31 12:00');
        $result = $this->generate('2026-10');
        $this->assertSame('136.00', (string) $result->batch->total_customer_due_usd);
        $this->assertSame(['supplier_ratio_v1'], ProviderBillingInvoiceBatchItem::query()->distinct()->pluck('pricing_policy')->all());
    }

    public function test_an_unchanged_recorded_account_prices_its_closed_month_on_its_plan(): void
    {
        $this->recordedOctoberAccount($this->p65);

        $this->at('2026-11-10 10:00');
        $this->assertSame('136.00', (string) $this->generate('2026-10')->batch->total_customer_due_usd);
    }

    public function test_a_free_account_stays_free_whatever_plan_history_says(): void
    {
        // Free is answered before any plan, so even a month history does not
        // cover is 0.00 rather than refused.
        $account = $this->existingOctoberAccount($this->p65);
        $account->forceFill(['financial_status' => 'مجاني'])->save();

        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $this->at('2026-11-10 10:00');
        $this->assertSame('0.00', (string) $this->generate('2026-10')->batch->total_customer_due_usd);
    }

    public function test_the_october_plan_is_billed_on_its_baseline_in_force_at_issue(): void
    {
        // B is the baseline of the plan the month was on, IN FORCE AT ISSUE
        // (2026-11-07) — unchanged by this ruling. S stays October's version.
        $account = $this->recordedOctoberAccount($this->p65);
        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $this->p65[1]->forceFill(['effective_to' => now()])->save();
        CommercialPlanPrice::create(['commercial_plan_id' => $this->p65[0]->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 7000, 'supplier_price_minor' => 5500, 'billing_cycle' => 'monthly', 'effective_from' => now()]);

        $this->at('2026-11-10 10:00');
        $result = $this->generate('2026-10');
        $this->assertSame([6500], $this->sellsOf($result));
        $this->assertSame([5500], $this->baselinesOf($result));
    }

    public function test_a_closed_month_on_a_plan_with_no_baseline_in_force_at_issue_is_refused_by_name(): void
    {
        // B is read in force AT ISSUE (2026-11-07). A plan the account left and
        // that has no price in force any more cannot supply one: the export is
        // refused naming the account, never billed on the newer plan's B.
        $account = $this->recordedOctoberAccount($this->p65);
        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $this->p65[1]->forceFill(['effective_to' => now()])->save();

        $this->at('2026-11-10 10:00');
        $this->assertSame([[$account->account_number, 'missing_supplier_baseline']], $this->refusalOf('2026-10'));
    }

    public function test_an_account_can_have_only_one_open_row(): void
    {
        $account = $this->account($this->p65);
        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);
        $this->assertSame(1, AccountCommercialPlanPeriod::query()->where('starlink_account_id', $account->id)->where('open_slot', 1)->count());

        // A second "current" row — two writers that both skipped the account
        // lock — is refused by the database, not resolved by whichever id won.
        $this->expectException(QueryException::class);
        AccountCommercialPlanPeriod::query()->create(['starlink_account_id' => $account->id, 'commercial_plan_id' => $this->p65[0]->id,
            'commercial_plan_price_id' => $this->p65[1]->id, 'effective_from' => now(), 'open_slot' => 1, 'source' => 'account_edit', 'recorded_at' => now()]);
    }

    public function test_history_rows_are_append_only(): void
    {
        $account = $this->existingOctoberAccount($this->p65);
        $this->at('2026-11-05 10:00');
        $this->changePlan($account, $this->p130, AccountCommercialPlanHistory::SOURCE_ACCOUNT_EDIT);

        $closed = AccountCommercialPlanPeriod::query()->orderBy('id')->first();
        $open = AccountCommercialPlanPeriod::query()->orderByDesc('id')->first();
        $this->assertNull($closed->effective_from);
        $this->assertTrue($closed->effective_to->equalTo($open->effective_from));

        foreach ([
            fn () => $closed->forceFill(['effective_to' => now()->addDay()])->save(),
            fn () => $open->forceFill(['commercial_plan_price_id' => $this->p65[1]->id])->save(),
            fn () => $closed->forceFill(['open_slot' => 1])->save(),
            fn () => $open->delete(),
        ] as $write) {
            try {
                $write();
                $this->fail('a history row was rewritten');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('account_commercial_plan_period_', $e->getMessage());
            }
        }
    }

    // ---- helpers ------------------------------------------------------------

    private function at(string $utc): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    }

    /** @param array{0:CommercialPlan,1:CommercialPlanPrice} $to */
    private function changePlan(StarlinkAccount $account, array $to, string $source, ?string $reference = null): void
    {
        DB::transaction(function () use ($account, $to, $source, $reference): void {
            $locked = StarlinkAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $before = AccountCommercialPlanHistory::stateOf($locked);
            $locked->forceFill(['commercial_plan_id' => $to[0]->id, 'commercial_plan_price_id' => $to[1]->id, 'commercial_price_quote_id' => null])->save();
            app(AccountCommercialPlanHistory::class)->record($locked, $before, $source, $reference);
        });
        $account->refresh();
    }

    /** A second $65 plan, so October's own history has a recorded change in it. */
    private function p65alt(): array
    {
        return $this->plan(6500, 5000);
    }

    /**
     * An account whose plan was set before anything recorded it — every
     * account in production when history began — with October's two payments.
     *
     * @param  array{0:CommercialPlan,1:CommercialPlanPrice}  $plan
     */
    private function existingOctoberAccount(array $plan): StarlinkAccount
    {
        $account = $this->account($plan);
        $this->entry($account, '50.00', '2026-10-15');
        $this->entry($account, '55.00', '2026-10-20');

        return $account;
    }

    /**
     * An account linked to `$plan` through a recorded change at setup time
     * (20 September), so history covers every month that closed after it.
     *
     * @param  array{0:CommercialPlan,1:CommercialPlanPrice}  $plan
     */
    private function recordedOctoberAccount(array $plan): StarlinkAccount
    {
        $account = $this->account(null);
        $this->changePlan($account, $plan, AccountCommercialPlanHistory::SOURCE_NEW_ACTIVATION, 'activation-1');
        $this->entry($account, '50.00', '2026-10-15');
        $this->entry($account, '55.00', '2026-10-20');

        return $account;
    }

    /** @return array{0:CommercialPlan,1:CommercialPlanPrice} */
    private function plan(int $sell, int $supplier): array
    {
        $plan = CommercialPlan::create(['key' => 'fx-'.Str::random(6), 'name_ar' => 'باقة '.($sell / 100), 'status' => 'active', 'visible_in_new_activation' => true]);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $sell, 'supplier_price_minor' => $supplier, 'billing_cycle' => 'monthly', 'effective_from' => now()]);

        return [$plan, $price];
    }

    /** @param array{0:CommercialPlan,1:CommercialPlanPrice}|null $plan */
    private function account(?array $plan): StarlinkAccount
    {
        $acc = 'ACC-'.Str::upper(Str::random(6));
        $account = StarlinkAccount::createWithNumber(['account_number' => (string) random_int(1000, 99999), 'acc_number' => $acc, 'device_type' => 'standard']);
        $account->forceFill(['financial_status' => 'مدفوع', 'commercial_plan_id' => $plan[0]->id ?? null, 'commercial_plan_price_id' => $plan[1]->id ?? null])->save();

        return $account->refresh();
    }

    private function entry(StarlinkAccount $account, string $amount, string $paidOn): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(), 'submission_uuid' => (string) Str::uuid(), 'starlink_account_id' => $account->id,
            'acc_snapshot' => $account->acc_number, 'billing_account' => 'bg.6', 'amount_usd' => $amount,
            'billing_month' => substr($paidOn, 0, 7), 'billing_period_month' => substr($paidOn, 0, 7), 'due_date' => $paidOn,
            'paid_on' => $paidOn, 'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id, 'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function generate(string $month): InvoiceGenerationResult
    {
        return app(InvoiceGenerator::class)->generate(InvoicePeriod::month($month), User::factory()->create(['is_admin' => true]));
    }

    /** @return list<array{0:?string,1:string}> */
    private function refusalOf(string $month): array
    {
        try {
            $this->generate($month);
        } catch (InvoicePopulationIncompleteException $e) {
            // One rejection per payment; the export names each account once here.
            return array_values(array_unique(array_map(static fn (array $r): array => [$r['accountNumber'], $r['reason']], $e->rejections), SORT_REGULAR));
        }
        $this->fail('the export was expected to be refused');
    }

    private function item(InvoiceGenerationResult $result, ProviderBillingEntry $entry): ProviderBillingInvoiceBatchItem
    {
        return ProviderBillingInvoiceBatchItem::query()->where('batch_id', $result->batch->id)->where('provider_billing_entry_id', $entry->id)->firstOrFail();
    }

    /** @return list<int> */
    private function sellsOf(InvoiceGenerationResult $result): array
    {
        return ProviderBillingInvoiceBatchItem::query()->where('batch_id', $result->batch->id)->distinct()->pluck('sell_price_minor')->map(fn ($v): int => (int) $v)->all();
    }

    /** @return list<int> */
    private function baselinesOf(InvoiceGenerationResult $result): array
    {
        return ProviderBillingInvoiceBatchItem::query()->where('batch_id', $result->batch->id)->distinct()->pluck('supplier_baseline_minor')->map(fn ($v): int => (int) $v)->all();
    }
}
