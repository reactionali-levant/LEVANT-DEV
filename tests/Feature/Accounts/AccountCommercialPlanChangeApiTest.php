<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanHistory;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulationIncompleteException;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;
use Tests\Support\Plans\DataBlockPlanFixture;

/**
 * The account edit form's plan change, over HTTP.
 *
 * `n1` (north) starts on the $65 plan (supplier baseline $50); the target is
 * the $130 plan (baseline $85). The owner holds the admin role and, by name,
 * `starlink-plans.manage`. `n1`'s plan is set before anything recorded it, as
 * every account's is at deploy, so history does not cover its past months
 * unless a test records a change first.
 */
final class AccountCommercialPlanChangeApiTest extends AccessControlTestCase
{
    use DataBlockPlanFixture;

    /** @var array{0:CommercialPlan,1:CommercialPlanPrice} */
    private array $p65;

    /** @var array{0:CommercialPlan,1:CommercialPlanPrice} */
    private array $p130;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-10-01 09:00', 'UTC'));
        $this->p65 = $this->plan('legacy-100gb', 'باقة 100 غيغا', 6500, 5000);
        $this->p130 = $this->plan('legacy-unlimited', 'باقة غير محدودة', 13000, 8500);
        $this->n1->forceFill(['acc_number' => 'ACC-N1', 'financial_status' => 'مدفوع',
            'commercial_plan_id' => $this->p65[0]->id, 'commercial_plan_price_id' => $this->p65[1]->id])->save();
        $this->owner = $this->user(User::ROLE_ADMIN);
        $this->grantNamed($this->owner, P::PLANS_MANAGE);
    }

    // ---- the change, end to end ----------------------------------------------

    public function test_the_owner_moves_an_account_to_another_plan_and_october_keeps_its_own(): void
    {
        // History for n1 begins on 1 October: it is linked to the $65 plan
        // through the edit form, so October is a month history covers.
        $this->n1->forceFill(['commercial_plan_id' => null, 'commercial_plan_price_id' => null])->save();
        $this->login($this->owner);
        $link = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p65[0]->id)->assertOk()->json('preview');
        $this->putJson($this->url(), $this->body($link))->assertOk();
        $this->entry($this->n1, '50.00', '2026-10-15');
        $this->entry($this->n1, '55.00', '2026-10-20');

        $this->travelTo(CarbonImmutable::parse('2026-11-05 10:00', 'UTC'));
        $this->login($this->owner);
        $options = $this->getJson($this->url('options'))->assertOk()->json('options');
        $this->assertContains(['plan_id' => $this->p130[0]->id, 'plan_name' => 'باقة غير محدودة', 'price_id' => $this->p130[1]->id,
            'sell_price' => '130.00', 'currency' => 'USD', 'supplier_baseline_set' => true], $options);

        $preview = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertOk()->json('preview');
        $this->assertSame(['plan_id' => $this->p65[0]->id, 'plan_name' => 'باقة 100 غيغا', 'price_id' => $this->p65[1]->id, 'sell_price' => '65.00', 'currency' => 'USD'], $preview['current']);
        $this->assertSame('130.00', $preview['target']['sell_price']);
        $this->assertSame('101', $preview['account']['account_number']);

        $this->putJson($this->url(), $this->body($preview))->assertOk()
            ->assertJsonPath('account.commercial_plan_id', $this->p130[0]->id);

        $account = $this->n1->fresh();
        $this->assertSame([$this->p130[0]->id, $this->p130[1]->id, null], [$account->commercial_plan_id, $account->commercial_plan_price_id, $account->commercial_price_quote_id]);
        $this->assertSame(['prior_state', 'account_edit', 'account_edit'], AccountCommercialPlanPeriod::query()->orderBy('id')->pluck('source')->all());
        $this->assertDatabaseHas('audit_events', ['action' => 'account.commercial_plan_set_from_edit', 'result' => 'success']);

        // October, issued after the change, is priced on the $65 plan: 65 + 71.
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'UTC'));
        $batch = app(InvoiceGenerator::class)->generate(InvoicePeriod::month('2026-10'), $this->owner)->batch;
        $this->assertSame('136.00', (string) $batch->total_customer_due_usd);
    }

    public function test_an_existing_accounts_history_begins_at_its_first_change_and_its_current_month_moves_to_the_new_plan(): void
    {
        $this->entry($this->n1, '50.00', '2026-10-15');

        $this->travelTo(CarbonImmutable::parse('2026-11-05 10:00', 'UTC'));
        $this->entry($this->n1, '85.00', '2026-11-02');
        $this->login($this->owner);
        $preview = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertOk()->json('preview');
        $this->putJson($this->url(), $this->body($preview))->assertOk();

        // What n1 was on before 5 November is not known: October is refused
        // by name, never priced on $65 (the replaced state) or $130.
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'UTC'));
        try {
            app(InvoiceGenerator::class)->generate(InvoicePeriod::month('2026-10'), $this->owner);
            $this->fail('October was priced from a state with no known start');
        } catch (InvoicePopulationIncompleteException $e) {
            $this->assertSame([AccountCommercialPlanHistory::UNKNOWN], array_values(array_unique(array_column($e->rejections, 'reason'))));
        }

        // November, the month the product issues, is priced on the plan in
        // force at issue — including the 2 November payment before the change.
        $batch = app(InvoiceGenerator::class)->generate(InvoicePeriod::month('2026-11'), $this->owner)->batch;
        $this->assertSame('130.00', (string) $batch->total_customer_due_usd);
    }

    public function test_the_warning_counts_this_months_payments_the_change_reaches_and_those_already_issued(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00', 'UTC'));
        $issued = $this->entry($this->n1, '50.00', '2026-11-02');
        app(InvoiceGenerator::class)->generate(InvoicePeriod::month('2026-11'), $this->owner);
        $this->entry($this->n1, '20.00', '2026-11-03');
        // Another account's payment is not this account's.
        $this->entry($this->s1, '50.00', '2026-11-03');
        $this->assertNotNull($issued->id);

        $this->rowOverride($this->owner, P::PROVIDER_BILLING_VIEW, 'allow');
        $this->login($this->owner);
        $billing = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertOk()->json('preview.billing');
        $this->assertSame(['business_month' => '2026-11', 'ledger_visible' => true, 'month_revision' => 1, 'issued_payments' => 1, 'unissued_payments' => 1,
            'unissued_paid_on' => ['2026-11-03']], $billing);
    }

    public function test_the_ledgers_facts_are_withheld_from_somebody_who_may_not_read_the_ledger(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00', 'UTC'));
        $this->entry($this->n1, '50.00', '2026-11-02');

        $this->login($this->owner);
        $billing = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertOk()->json('preview.billing');
        $this->assertSame(['business_month' => '2026-11', 'ledger_visible' => false], $billing);
    }

    public function test_the_warning_says_when_starlink_last_read_another_plan_and_the_sync_is_live(): void
    {
        config(['accounts.provider_fixed_plan_sync_mode' => 'live']);
        $this->readAs($this->n1, $this->p65);

        $this->login($this->owner);
        $sync = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertOk()->json('preview.sync');
        $this->assertSame('live', $sync['mode']);
        $this->assertSame('differs_from_target', $sync['outcome']);
        $this->assertSame('باقة 100 غيغا', $sync['read_plan_name']);
        $this->assertNotNull($sync['observed_at']);

        // Control: a reading of the target itself is no warning.
        $this->n1->forceFill(['commercial_plan_id' => $this->p130[0]->id, 'commercial_plan_price_id' => $this->p130[1]->id])->save();
        $sync = $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p65[0]->id)->assertOk()->json('preview.sync');
        $this->assertSame('matches_target', $sync['outcome']);
    }

    public function test_the_warning_says_when_there_is_no_reading_at_all(): void
    {
        $this->login($this->owner);
        $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertOk()
            ->assertJsonPath('preview.sync.outcome', 'no_reading')
            ->assertJsonPath('preview.sync.mode', 'off');
    }

    // ---- who may -------------------------------------------------------------

    public function test_without_plans_manage_every_route_is_refused_and_nothing_moves(): void
    {
        $admin = $this->login($this->user(User::ROLE_ADMIN));
        $this->getJson($this->url('options'))->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertForbidden();
        $this->putJson($this->url(), $this->confirmed())->assertForbidden()->assertJsonPath('code', 'permission_denied');

        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.commercial_plan_change_denied', 'actor_user_id' => $admin->id]);
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->count());
    }

    public function test_without_the_financial_fields_the_change_is_refused(): void
    {
        $this->rowOverride($this->owner, P::ACCOUNTS_SENSITIVE_VIEW, 'deny');
        $this->login($this->owner);
        $this->putJson($this->url(), $this->confirmed())->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
    }

    public function test_without_account_update_the_change_is_refused(): void
    {
        $this->rowOverride($this->owner, P::ACCOUNTS_UPDATE, 'deny');
        $this->login($this->owner);
        $this->putJson($this->url(), $this->confirmed())->assertForbidden();
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
    }

    public function test_an_account_outside_the_persons_scope_is_not_found_and_one_inside_changes(): void
    {
        $this->customRole('plan_keeper', [P::ACCOUNTS_VIEW, P::ACCOUNTS_UPDATE, P::ACCOUNTS_SENSITIVE_VIEW]);
        $keeper = $this->user('plan_keeper');
        $this->grantNamed($keeper, P::PLANS_MANAGE);
        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $keeper->id, 'classification_id' => $this->south->id, 'granted_at' => now()])->save();
        app(AccountScopeResolver::class)->forget($keeper);
        $this->login($keeper);

        $this->getJson($this->url('options'))->assertNotFound()->assertJsonPath('code', 'account_not_found');
        $this->getJson($this->url('preview').'?commercial_plan_id='.$this->p130[0]->id)->assertNotFound();
        $this->putJson($this->url(), $this->confirmed())->assertNotFound();
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
        $this->assertSame(['account_id' => $this->n1->id, 'reason' => 'account_not_found'], $this->lastDenial());

        // Control: the same person on an account they can see.
        $this->s1->forceFill(['commercial_plan_id' => $this->p65[0]->id, 'commercial_plan_price_id' => $this->p65[1]->id])->save();
        $this->putJson($this->url(account: $this->s1), $this->confirmed())->assertOk();
        $this->assertSame($this->p130[0]->id, $this->s1->fresh()->commercial_plan_id);
    }

    public function test_the_change_needs_a_fresh_second_factor_and_the_reads_do_not(): void
    {
        $this->login($this->owner);
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->getJson($this->url('options'))->assertOk();
        $this->putJson($this->url(), $this->confirmed())->assertForbidden()->assertJsonPath('code', '2fa_fresh_required');
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
    }

    // ---- what is refused, whole ----------------------------------------------

    public function test_a_plan_that_moved_since_the_warning_is_refused(): void
    {
        $this->login($this->owner);
        $body = $this->confirmed();
        // Someone else moved the account meanwhile.
        $other = $this->plan('other', 'باقة أخرى', 9000, 7000);
        $this->n1->forceFill(['commercial_plan_id' => $other[0]->id, 'commercial_plan_price_id' => $other[1]->id])->save();

        $this->putJson($this->url(), $body)->assertStatus(409)->assertJsonPath('code', 'account_plan_change_stale');
        $this->assertSame($other[0]->id, $this->n1->fresh()->commercial_plan_id);
        // The refusal is audited after the rollback, so it is not lost with it.
        $this->assertSame(['account_id' => $this->n1->id, 'reason' => 'account_plan_change_stale'], $this->lastDenial());
    }

    public function test_a_price_that_moved_since_the_warning_is_refused(): void
    {
        $this->login($this->owner);
        $body = $this->confirmed();
        $this->p130[1]->forceFill(['effective_to' => now()])->save();
        CommercialPlanPrice::create(['commercial_plan_id' => $this->p130[0]->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 14000, 'supplier_price_minor' => 8500, 'billing_cycle' => 'monthly', 'effective_from' => now()]);

        $this->putJson($this->url(), $body)->assertStatus(409)->assertJsonPath('code', 'account_plan_change_stale');
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
    }

    public function test_targets_that_are_not_an_active_fixed_plan_with_a_usd_price_are_refused(): void
    {
        $this->login($this->owner);
        $this->putJson($this->url(), $this->confirmed(['commercial_plan_id' => $this->p65[0]->id, 'commercial_plan_price_id' => $this->p65[1]->id]))
            ->assertStatus(422)->assertJsonPath('code', 'account_plan_unchanged');

        $disabled = $this->plan('disabled', 'معطّلة', 9000, 7000);
        $disabled[0]->forceFill(['status' => CommercialPlan::STATUS_DISABLED])->save();
        $blocks = $this->plan('blocks', 'بلوكات', 9000, 7000);
        $blocks[0]->forceFill(['configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS])->save();
        $unpriced = CommercialPlan::forceCreate(['key' => 'unpriced', 'name_ar' => 'بلا سعر', 'configuration_kind' => 'fixed', 'status' => 'active']);
        foreach ([[$disabled[0]->id, $disabled[1]->id], [$blocks[0]->id, $blocks[1]->id], [$unpriced->id, $this->p130[1]->id], [999999, $this->p130[1]->id]] as [$plan, $price]) {
            $this->putJson($this->url(), $this->confirmed(['commercial_plan_id' => $plan, 'commercial_plan_price_id' => $price]))
                ->assertStatus(422)->assertJsonPath('code', 'commercial_plan_unavailable');
        }
        $this->assertNotContains($disabled[0]->id, array_column($this->getJson($this->url('options'))->json('options'), 'plan_id'));
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
    }

    public function test_an_account_a_data_block_plan_or_quote_prices_is_left_to_that_flow(): void
    {
        $this->login($this->owner);
        ['quote' => $quote] = $this->frozenActivationSelection();
        // Each guard on its own: a data-block plan with its quote, then a quote
        // on an account that names no plan at all.
        foreach ([$quote->commercial_plan_id, null] as $planId) {
            $this->n1->forceFill(['commercial_plan_id' => $planId, 'commercial_plan_price_id' => null, 'commercial_price_quote_id' => $quote->id])->save();
            $this->putJson($this->url(), $this->confirmed(['expected_commercial_plan_id' => $planId, 'expected_commercial_plan_price_id' => null,
                'expected_commercial_price_quote_id' => $quote->id]))->assertStatus(422)->assertJsonPath('code', 'account_plan_configuration_owned');
            $this->assertSame($quote->id, $this->n1->fresh()->commercial_price_quote_id);
        }
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->count());
    }

    public function test_an_account_a_request_an_execution_or_an_activation_holds_is_left_to_that_flow(): void
    {
        $this->login($this->owner);
        $holds = [
            'a pending plan-change request' => function (): \Closure {
                $submission = IntakeSubmission::query()->create(['reference' => 'REQ-1', 'command' => 'plan_change', 'identifier_type' => 'account_number',
                    'identifier_value' => '101', 'sender_telegram_id' => '500', 'status' => 'pending', 'approval_status' => 'pending']);

                return fn () => $submission->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
            },
            // Each in-flight state holds the account; each is released the way
            // production finishes one — verified, which KEEPS active_slot = 1
            // (only a refusal clears it). The control at the end therefore also
            // proves a finished execution does not hold the account.
            'a granted plan-change execution' => fn (): \Closure => $this->execution('claimed', 'REQ-2'),
            'a scheduled plan-change execution' => fn (): \Closure => $this->execution('scheduled', 'REQ-4'),
            'a plan-change execution of unknown outcome' => fn (): \Closure => $this->execution('verification_unknown', 'REQ-5'),
            'an activation in progress' => function (): \Closure {
                $submission = IntakeSubmission::create(['reference' => 'REQ-3', 'command' => 'new_activation', 'identifier_type' => 'serial',
                    'identifier_value' => 'ut-101', 'holder_name' => 'عميل', 'entity' => 'جهة', 'distribution_place' => 'مكان', 'device_type' => 'standard',
                    'sender_telegram_id' => '500', 'classification_id' => $this->north->id, 'party_name_snapshot' => $this->north->name,
                    'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb']);
                $job = IntakeActivationJob::create(['submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $this->n1->id,
                    'classification_id' => $this->north->id, 'classification_name_snapshot' => $this->north->name, 'device_type' => 'standard',
                    'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => 'ut-101', 'customer_name' => 'عميل',
                    'entity' => 'جهة', 'distribution_place' => 'مكان', 'status' => ActivationStatus::Pending]);
                $this->assertNotNull($this->n1->activeActivationJob()->first(), 'the fixture holds the account');

                return fn () => $job->forceFill(['status' => ActivationStatus::Cancelled])->save();
            },
            'a reservation for an activation' => function (): \Closure {
                $this->n1->forceFill(['reserved_at' => now()])->save();

                return fn () => $this->n1->forceFill(['reserved_at' => null])->save();
            },
        ];
        foreach ($holds as $label => $hold) {
            $release = $hold();
            $this->putJson($this->url(), $this->confirmed())->assertStatus(409)->assertJsonPath('code', 'account_plan_change_busy');
            $this->assertSame($this->p65[1]->id, $this->n1->fresh()->commercial_plan_price_id, $label);
            $release();
        }

        // Control: released, the same change goes through.
        $this->putJson($this->url(), $this->confirmed())->assertOk();
    }

    public function test_the_client_may_not_name_when_the_change_takes_effect(): void
    {
        $this->login($this->owner);
        $this->putJson($this->url(), $this->confirmed() + ['effective_from' => '2026-09-01'])
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->assertSame($this->p65[0]->id, $this->n1->fresh()->commercial_plan_id);
    }

    // ---- helpers ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function lastDenial(): array
    {
        $row = DB::table('audit_events')->where('action', 'account.commercial_plan_change_denied')->orderByDesc('id')->first();
        $this->assertNotNull($row, 'no denial was audited');
        // MySQL's JSON column re-sorts keys; compare by key, not by order.
        $metadata = json_decode((string) $row->metadata, true);
        ksort($metadata);

        return $metadata;
    }

    /** An execution of n1 in `$state`; the closure finishes it as verified, the way production does. */
    private function execution(string $state, string $reference): \Closure
    {
        $submission = IntakeSubmission::query()->create(['reference' => $reference, 'command' => 'plan_change', 'identifier_type' => 'account_number',
            'identifier_value' => '999', 'sender_telegram_id' => '500', 'status' => 'done', 'approval_status' => 'approved']);
        $id = DB::table('intake_plan_change_executions')->insertGetId(['public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $submission->id, 'submission_reference' => $reference, 'command_revision' => 1, 'current_package' => '100gb',
            'target_package' => 'unlimited', 'starlink_account_id' => $this->n1->id, 'account_number' => '101', 'state' => $state,
            'active_slot' => 1, 'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);

        return fn () => DB::table('intake_plan_change_executions')->where('id', $id)->update(['state' => 'verified', 'verified_at' => now()]);
    }

    private function url(string $suffix = '', ?StarlinkAccount $account = null): string
    {
        $id = ($account ?? $this->n1)->id;

        return "/api/accounts/starlink-accounts/{$id}/commercial-plan".($suffix === '' ? '' : '/'.$suffix);
    }

    /** @param array<string,mixed> $preview */
    private function body(array $preview): array
    {
        return [
            'commercial_plan_id' => $preview['target']['plan_id'],
            'commercial_plan_price_id' => $preview['target']['price_id'],
            'expected_commercial_plan_id' => $preview['expected']['commercial_plan_id'],
            'expected_commercial_plan_price_id' => $preview['expected']['commercial_plan_price_id'],
            'expected_commercial_price_quote_id' => $preview['expected']['commercial_price_quote_id'],
        ];
    }

    /** The change to the $130 plan, confirmed against the account as it stands now. */
    private function confirmed(array $override = []): array
    {
        return $override + [
            'commercial_plan_id' => $this->p130[0]->id,
            'commercial_plan_price_id' => $this->p130[1]->id,
            'expected_commercial_plan_id' => $this->p65[0]->id,
            'expected_commercial_plan_price_id' => $this->p65[1]->id,
            'expected_commercial_price_quote_id' => null,
        ];
    }

    /** @return array{0:CommercialPlan,1:CommercialPlanPrice} */
    private function plan(string $key, string $name, int $sell, int $supplier): array
    {
        $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $name, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $sell, 'supplier_price_minor' => $supplier, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);

        return [$plan, $price];
    }

    /** A clean live read of the line as a plain subscription the reviewed catalogue names `$plan`. */
    private function readAs(StarlinkAccount $account, array $plan): void
    {
        $map = new ProviderFixedPlanReadMap;
        $map->forceFill(['base_product_id' => 'ROAM-'.$plan[0]->key, 'family' => 'subscription', 'recurring_blocks' => [],
            'commercial_plan_id' => $plan[0]->id, 'commercial_plan_price_id' => $plan[1]->id, 'approved_currency' => 'USD',
            'enabled' => true, 'reviewed_by_user_id' => $this->owner->id, 'reviewed_at' => now()->subDay(), 'valid_from' => now()->subDay()])->save();
        (new AccountProviderPlanReading)->forceFill(['starlink_account_id' => $account->id, 'product_id' => 'ROAM-'.$plan[0]->key,
            'service_line_id' => 'SL-1', 'subscription_reference_id' => 'SUB-1', 'observed_at' => now()->subHour()])->save();
        (new AccountProviderDataPoolReading)->forceFill(['starlink_account_id' => $account->id, 'service_line_id' => 'SL-1',
            'subscription_reference_id' => 'SUB-1', 'data_pool_id' => null, 'observed_at' => now()->subHour()])->save();
    }

    private function entry(StarlinkAccount $account, string $amount, string $paidOn): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(), 'submission_uuid' => (string) Str::uuid(), 'starlink_account_id' => $account->id,
            'acc_snapshot' => $account->acc_number ?? 'ACC-'.$account->id, 'billing_account' => 'bg.6', 'amount_usd' => $amount,
            'billing_month' => substr($paidOn, 0, 7), 'billing_period_month' => substr($paidOn, 0, 7), 'due_date' => $paidOn,
            'paid_on' => $paidOn, 'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id, 'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
