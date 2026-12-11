<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountBulkApplication;
use App\Modules\Accounts\Models\AccountCommercialPlanPeriod;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;

/**
 * The due date, the billing account and the plan in bulk — the owner's
 * decisions of 2026-11-15, over HTTP.
 *
 * Fixtures from AccessControlTestCase: north (n1, n2) and south (s1, s2).
 * The clock starts at 15 November 2026, 10:00 UTC (the application
 * timezone in tests).
 */
final class AccountBulkDueBillingPlanTest extends AccessControlTestCase
{
    private const PREVIEW = '/api/accounts/starlink-accounts/bulk/preview';

    private const APPLY = '/api/accounts/starlink-accounts/bulk/apply';

    private const FILTERS = '/api/accounts/starlink-accounts/filters';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-11-15 10:00', 'UTC'));
        $this->admin = $this->user(User::ROLE_ADMIN);
        $this->login($this->admin);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    // ---- the due date ----------------------------------------------------------

    /** The date and its day together; the billing account is left, and its review asked for. */
    public function test_a_due_date_sets_the_billing_day_with_it_and_leaves_the_billing_account(): void
    {
        $this->n1->forceFill(['payment_date' => '15', 'payment_due_date' => '2026-11-15', 'billing_account' => 'bg.15'])->save();
        $this->n2->forceFill(['payment_date' => null, 'payment_due_date' => null, 'billing_account' => 'bg-3.02'])->save();
        $this->s1->forceFill(['payment_date' => '25', 'payment_due_date' => '2026-11-25', 'billing_account' => 'bg.25'])->save();
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];

        $this->postJson(self::PREVIEW, $this->body($ids, 'due_date', '2026-11-25'))->assertOk()
            ->assertJsonPath('changes', 2)->assertJsonPath('unchanged', 1)
            ->assertJsonPath('target', ['due_date' => '2026-11-25', 'payment_day' => 25])
            ->assertJsonPath('due_date.payment_day', 25)
            ->assertJsonPath('due_date.this_month', '2026-11-25')
            ->assertJsonPath('due_date.moves_at_refresh', false)
            ->assertJsonPath('due_date.billing_day_changes', 2)
            ->assertJsonPath('due_date.billing_review', ['other_day_mailbox' => 2, 'no_mailbox' => 0]);

        $this->postJson(self::APPLY, $this->body($ids, 'due_date', '2026-11-25'))->assertOk()->assertJsonPath('changed', 2);
        foreach ([$this->n1, $this->n2, $this->s1] as $row) {
            $row = $row->fresh();
            $this->assertSame(['2026-11-25', '25'], [$row->payment_due_date->toDateString(), $row->payment_date]);
        }
        $this->assertSame(['bg.15', 'bg-3.02', 'bg.25'], StarlinkAccount::query()->whereIn('id', $ids)->orderBy('id')->pluck('billing_account')->all());
        $audit = AuditEvent::where('action', 'account.updated')->orderBy('id')->first();
        $this->assertEqualsCanonicalizing(['payment_due_date', 'payment_date'], $audit->metadata['changed']);
    }

    /*
     * The review counts are read from the billing account, a sensitive
     * column; the due date asks only the edit key. Counted for an ordinary
     * employee (edit key, no sensitive key by default), a one-row preview per
     * day answered whether that account has a mailbox and which billing day
     * it belongs to — unaudited, and refused to them everywhere else. So the
     * counts are omitted for them; the rest of the preview is unchanged, and
     * granting the sensitive key is the control that brings them back.
     */
    public function test_due_date_billing_review_is_counted_only_for_a_sensitive_field_reader(): void
    {
        $this->n1->forceFill(['payment_date' => '15', 'payment_due_date' => '2026-11-15', 'billing_account' => 'bg.15'])->save();
        $this->n2->forceFill(['payment_date' => null, 'payment_due_date' => null, 'billing_account' => null])->save();
        $ids = [$this->n1->id, $this->n2->id];
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->assertTrue($this->allows($employee, P::ACCOUNTS_UPDATE), 'the control lost the edit key');
        $this->assertFalse($this->allows($employee, P::ACCOUNTS_SENSITIVE_VIEW), 'an employee holds the sensitive key by default');
        $this->login($employee);

        $hidden = $this->postJson(self::PREVIEW, $this->body($ids, 'due_date', '2026-11-25'))->assertOk()
            ->assertJsonPath('changes', 2)
            ->assertJsonPath('due_date.payment_day', 25)
            ->assertJsonPath('due_date.billing_day_changes', 2);
        $this->assertArrayNotHasKey('billing_review', $hidden->json('due_date'));
        $this->assertStringNotContainsString('bg.15', $hidden->getContent());

        $this->rowOverride($employee, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->postJson(self::PREVIEW, $this->body($ids, 'due_date', '2026-11-25'))->assertOk()
            ->assertJsonPath('due_date.billing_review', ['other_day_mailbox' => 1, 'no_mailbox' => 1]);
    }

    /** A row already on the date but on another billing day is not "unchanged": the two must agree. */
    public function test_a_row_with_the_date_but_another_day_is_made_to_agree(): void
    {
        $this->n1->forceFill(['payment_date' => '20', 'payment_due_date' => '2026-11-25'])->save();

        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'due_date', '2026-11-25'))->assertOk()
            ->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 0);
        $this->assertSame(['2026-11-25', '25'], [$this->n1->fresh()->payment_due_date->toDateString(), $this->n1->fresh()->payment_date]);
    }

    /*
     * What the chosen date does afterwards. The daily refresh projects the
     * billing day into the CURRENT month, so a date in another month holds
     * until the next refresh and the day holds for good; a day past a short
     * month's end reads as its last day. (Provider Sync writes both again
     * from Starlink's billing day when the line is next synced.)
     */
    public function test_a_due_date_in_another_month_keeps_its_day_through_the_daily_refresh(): void
    {
        $ids = [$this->n1->id];
        $this->postJson(self::PREVIEW, $this->body($ids, 'due_date', '2026-12-10'))->assertOk()
            ->assertJsonPath('due_date.this_month', '2026-11-10')
            ->assertJsonPath('due_date.moves_at_refresh', true)
            ->assertJsonPath('due_date.short_months', false);
        $this->postJson(self::APPLY, $this->body($ids, 'due_date', '2026-12-10'))->assertOk();
        $this->assertSame('2026-12-10', $this->n1->fresh()->payment_due_date->toDateString());

        $refresher = app(CurrentMonthDueDateRefresher::class);
        $refresher->refresh(CarbonImmutable::parse('2026-11-16 00:10', 'UTC'));
        $this->assertSame(['2026-11-10', '10'], [$this->n1->fresh()->payment_due_date->toDateString(), $this->n1->fresh()->payment_date]);
        $refresher->refresh(CarbonImmutable::parse('2026-12-01 00:10', 'UTC'));
        $this->assertSame('2026-12-10', $this->n1->fresh()->payment_due_date->toDateString());

        // Day 31: said in the preview, and February reads as its last day.
        $this->postJson(self::PREVIEW, $this->body($ids, 'due_date', '2026-12-31'))->assertOk()->assertJsonPath('due_date.short_months', true);
        $this->postJson(self::APPLY, $this->body($ids, 'due_date', '2026-12-31'))->assertOk();
        $refresher->refresh(CarbonImmutable::parse('2027-02-01 00:10', 'UTC'));
        $this->assertSame(['2027-02-28', '31'], [$this->n1->fresh()->payment_due_date->toDateString(), $this->n1->fresh()->payment_date]);
    }

    public function test_a_due_date_that_does_not_exist_is_refused_by_name_and_writes_nothing(): void
    {
        $ids = [$this->n1->id];
        foreach (['2026-02-30', '2026-13-01', '15', '25/11/2026'] as $value) {
            $this->postJson(self::APPLY, $this->body($ids, 'due_date', $value))->assertStatus(422)->assertJsonPath('code', 'invalid_due_date');
        }
        $this->postJson(self::APPLY, $this->body($ids, 'due_date', ''))->assertStatus(422)->assertJsonValidationErrors('value');
        $this->assertNull($this->n1->fresh()->payment_due_date);
        // The control: a real date applies.
        $this->postJson(self::APPLY, $this->body($ids, 'due_date', '2028-02-29'))->assertOk()->assertJsonPath('changed', 1);
    }

    // ---- the billing account ----------------------------------------------------

    public function test_a_billing_account_is_written_in_one_spelling_and_nothing_else_moves(): void
    {
        $this->n1->forceFill(['payment_date' => '7', 'payment_due_date' => '2026-11-07'])->save();
        $this->s1->forceFill(['billing_account' => 'bg-20.03'])->save();
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];

        $this->postJson(self::APPLY, $this->body($ids, 'billing_account', ' BG-20-03 '))->assertOk()
            ->assertJsonPath('changed', 2)->assertJsonPath('unchanged', 1);
        $this->assertSame('bg.20.03', $this->n1->fresh()->billing_account);
        $this->assertSame('bg.20.03', $this->n2->fresh()->billing_account);
        // The same mailbox in its other spelling was left exactly as stored.
        $this->assertSame('bg-20.03', $this->s1->fresh()->billing_account);
        $this->assertSame(['7', '2026-11-07'], [$this->n1->fresh()->payment_date, $this->n1->fresh()->payment_due_date->toDateString()]);
    }

    /** Past the 75: said with the mailbox, its day and the count — and applied (owner). */
    public function test_past_the_ceiling_is_said_with_the_count_and_not_refused(): void
    {
        for ($i = 0; $i < 74; $i++) {
            StarlinkAccount::createWithNumber(['account_number' => (string) (900000 + $i)])->forceFill(['billing_account' => 'bg.20'])->saveQuietly();
        }
        $this->n1->forceFill(['payment_date' => '20'])->save();
        $ids = [$this->n1->id, $this->n2->id];

        // The boundary: reaching exactly 75 is the ceiling, not past it.
        $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'billing_account', 'bg.20'))->assertOk()
            ->assertJsonPath('billing_account.resulting', 75)->assertJsonPath('billing_account.over_capacity', false);

        $this->postJson(self::PREVIEW, $this->body($ids, 'billing_account', 'bg.20'))->assertOk()
            ->assertJsonPath('can_apply', true)
            ->assertJsonPath('billing_account', [
                'mailbox' => 'bg.20', 'mailbox_day' => 20, 'joining' => 2, 'capacity' => 75, 'other_day' => 1,
                'count_visible' => true, 'current' => 74, 'resulting' => 76, 'over_capacity' => true,
            ]);
        $this->postJson(self::APPLY, $this->body($ids, 'billing_account', 'bg.20'))->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame(76, StarlinkAccount::query()->where('billing_account', 'bg.20')->count());

        // The control: within the ceiling it is not "over".
        $this->postJson(self::PREVIEW, $this->body([$this->s1->id], 'billing_account', 'bg.21'))->assertOk()
            ->assertJsonPath('billing_account.resulting', 1)->assertJsonPath('billing_account.over_capacity', false);
    }

    /** The mailbox's count is the whole estate's, so a scoped editor is told the rule without it. */
    public function test_a_scoped_editor_is_not_told_the_estate_wide_count(): void
    {
        $editor = $this->user(User::ROLE_EMPLOYEE);
        $editor->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $editor->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();
        $this->rowOverride($editor, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->login($editor);

        $effect = $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'billing_account', 'bg.20'))->assertOk()->json('billing_account');
        $this->assertFalse($effect['count_visible']);
        $this->assertArrayNotHasKey('current', $effect);
        $this->assertArrayNotHasKey('resulting', $effect);
    }

    public function test_an_account_the_extension_is_giving_a_mailbox_is_named_and_refuses_the_change(): void
    {
        BillingAccountReservation::query()->create([
            'public_id' => (string) Str::ulid(), 'billing_account' => 'bg.2.01', 'billing_day' => 2,
            'starlink_account_id' => $this->n2->id, 'user_id' => $this->admin->id,
            'status' => BillingAccountReservation::STATUS_ACTIVE, 'active_slot' => 1, 'expires_at' => now()->addMinutes(10),
        ]);
        $ids = [$this->n1->id, $this->n2->id];

        $this->postJson(self::PREVIEW, $this->body($ids, 'billing_account', 'bg.20'))->assertOk()->assertJsonPath('can_apply', false)
            ->assertJsonPath('blocked', [['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'billing_account_reservation_holding']]);
        $this->postJson(self::APPLY, $this->body($ids, 'billing_account', 'bg.20'))->assertStatus(422)->assertJsonPath('code', 'bulk_rows_refused');
        $this->assertNull($this->n1->fresh()->billing_account, 'the free row was written alone');
    }

    public function test_a_billing_account_the_grammar_cannot_read_is_refused_and_one_is_never_cleared(): void
    {
        foreach (['mailbox-1', 'bg:20', 'bg.32', 'bg.20.00'] as $value) {
            $this->postJson(self::APPLY, $this->body([$this->n1->id], 'billing_account', $value))->assertStatus(422)->assertJsonPath('code', 'invalid_billing_account');
        }
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'billing_account', null))->assertStatus(422)->assertJsonValidationErrors('value');
        $this->assertNull($this->n1->fresh()->billing_account);
    }

    /** The billing account is a financial field: the sensitive key beside the edit key. */
    public function test_the_billing_account_needs_the_sensitive_key_and_the_due_date_does_not(): void
    {
        $this->login($this->user(User::ROLE_EMPLOYEE));
        $offered = $this->getJson(self::FILTERS)->assertOk()->json('bulk_operations');
        $this->assertContains('due_date', $offered);
        $this->assertNotContains('billing_account', $offered);
        $this->assertNotContains('plan', $offered);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'billing_account', 'bg.20'))->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertNull($this->n1->fresh()->billing_account);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'due_date', '2026-11-20'))->assertOk();
    }

    // ---- the plan ---------------------------------------------------------------

    /*
     * Whatever Starlink last read — another plan, nothing, a product the
     * catalogue does not name, or the target itself — the change goes ahead
     * (owner): the preview says what was read, and the later sync may bind
     * the line back. Each row through the one-row change: price, history,
     * audit.
     */
    public function test_a_plan_change_goes_ahead_whatever_starlink_last_read_and_says_what_it_read(): void
    {
        [$p65, $p130] = $this->plans();
        foreach ([$this->n1, $this->n2, $this->s1] as $row) {
            $row->forceFill(['commercial_plan_id' => $p65[0]->id, 'commercial_plan_price_id' => $p65[1]->id])->save();
        }
        $this->readAs($this->n1, $p65);
        $this->readAs($this->s1, $p130);
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];

        $preview = $this->postJson(self::PREVIEW, $this->body($ids, 'plan', $p130[0]->id))->assertOk()
            ->assertJsonPath('can_apply', true)->assertJsonPath('changes', 3)
            ->assertJsonPath('plan.target.sell_price', '130.00')
            ->assertJsonPath('plan.outcomes.differs_from_target', 1)
            ->assertJsonPath('plan.outcomes.no_reading', 1)
            ->assertJsonPath('plan.outcomes.matches_target', 1)
            ->json();
        $rows = collect($preview['plan']['rows'])->keyBy('account_id');
        $this->assertSame(['differs_from_target', 'باقة 100 غيغا'], [$rows[$this->n1->id]['outcome'], $rows[$this->n1->id]['read_plan_name']]);
        $this->assertSame('no_reading', $rows[$this->n2->id]['outcome']);

        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id) + ['preview_token' => $preview['preview_token']])->assertOk()->assertJsonPath('changed', 3);
        foreach ($ids as $id) {
            $row = StarlinkAccount::query()->find($id);
            $this->assertSame([$p130[0]->id, $p130[1]->id, null], [$row->commercial_plan_id, $row->commercial_plan_price_id, $row->commercial_price_quote_id]);
        }
        $this->assertSame(3, AccountCommercialPlanPeriod::query()->where('source', 'account_bulk_edit')->count());
        $audits = AuditEvent::where('action', 'account.commercial_plan_set_from_edit')->get();
        $this->assertCount(3, $audits);
        $this->assertSame(['account_bulk_edit'], $audits->pluck('metadata.channel')->unique()->values()->all());
        $this->assertSame(1, AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
    }

    /** A month already invoiced keeps the plan it was on; the change is effective now, never earlier. */
    public function test_an_issued_month_keeps_its_plan_and_history_is_not_backdated(): void
    {
        // The plans exist from the day before October; their prices start then.
        $this->travelTo(CarbonImmutable::parse('2026-10-01 09:00', 'UTC'));
        [$p65, $p130] = $this->plans();
        $this->n1->forceFill(['acc_number' => 'ACC-N1', 'financial_status' => 'مدفوع'])->save();
        $link = $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'plan', $p65[0]->id))->assertOk()->json('preview_token');
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'plan', $p65[0]->id) + ['preview_token' => $link])->assertOk();
        $this->entry($this->n1, '50.00', '2026-10-15');
        $this->entry($this->n1, '55.00', '2026-10-20');

        $this->travelTo(CarbonImmutable::parse('2026-11-05 10:00', 'UTC'));
        $this->login($this->admin);
        $token = $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'plan', $p130[0]->id))->assertOk()->json('preview_token');
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'plan', $p130[0]->id) + ['preview_token' => $token])->assertOk();

        $latest = AccountCommercialPlanPeriod::query()->where('starlink_account_id', $this->n1->id)->orderByDesc('id')->first();
        $this->assertSame('account_bulk_edit', $latest->source);
        $this->assertSame('2026-11-05 10:00:00', CarbonImmutable::parse($latest->effective_from)->utc()->format('Y-m-d H:i:s'));

        // October, issued after the change, is priced on the $65 plan: 65 + 71.
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'UTC'));
        $batch = app(InvoiceGenerator::class)->generate(InvoicePeriod::month('2026-10'), $this->admin)->batch;
        $this->assertSame('136.00', (string) $batch->total_customer_due_usd);
    }

    public function test_a_row_whose_plan_moved_since_the_preview_is_named_and_nothing_is_written(): void
    {
        [$p65, $p130, $p200] = $this->plans();
        $ids = [$this->n1->id, $this->n2->id];
        $token = $this->postJson(self::PREVIEW, $this->body($ids, 'plan', $p130[0]->id))->assertOk()->json('preview_token');
        $this->n2->forceFill(['commercial_plan_id' => $p200[0]->id, 'commercial_plan_price_id' => $p200[1]->id])->save();

        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id) + ['preview_token' => $token])->assertStatus(422)
            ->assertJsonPath('code', 'bulk_rows_refused')
            ->assertJsonPath('rows', [['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'account_plan_change_stale']]);
        $this->assertNull($this->n1->fresh()->commercial_plan_id, 'the unmoved row was changed alone');
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->where('source', 'account_bulk_edit')->count());
    }

    public function test_a_price_that_moved_since_the_preview_refuses_the_whole_change(): void
    {
        [, $p130] = $this->plans();
        $ids = [$this->n1->id, $this->n2->id];
        $token = $this->postJson(self::PREVIEW, $this->body($ids, 'plan', $p130[0]->id))->assertOk()->json('preview_token');
        $this->travel(1)->minutes();
        $p130[1]->forceFill(['effective_to' => now()->subSeconds(2)])->save();
        CommercialPlanPrice::create(['commercial_plan_id' => $p130[0]->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 14000, 'supplier_price_minor' => 8500, 'billing_cycle' => 'monthly', 'effective_from' => now()->subSecond()]);

        // The one-row change's code, with its status (ERROR_CODES.md).
        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id) + ['preview_token' => $token])->assertStatus(409)
            ->assertJsonPath('code', 'account_plan_change_stale');
        $this->assertNull($this->n1->fresh()->commercial_plan_id);
        $this->assertNull($this->n2->fresh()->commercial_plan_id);
    }

    /*
     * A lost answer, then a later edit that put a row's plan back as the
     * preview read it: the retry is the same operation, already applied, and
     * undoes nothing.
     */
    public function test_a_lost_answer_retried_writes_nothing_and_a_restored_plan_is_not_undone(): void
    {
        [$p65, $p130] = $this->plans();
        foreach ([$this->n1, $this->n2] as $row) {
            $row->forceFill(['commercial_plan_id' => $p65[0]->id, 'commercial_plan_price_id' => $p65[1]->id])->save();
        }
        $ids = [$this->n1->id, $this->n2->id];
        $body = $this->body($ids, 'plan', $p130[0]->id);
        $body['preview_token'] = $this->postJson(self::PREVIEW, $body)->assertOk()->json('preview_token');

        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 2);
        $periods = AccountCommercialPlanPeriod::query()->count();
        StarlinkAccount::query()->whereKey($this->n1->id)->update(['commercial_plan_id' => $p65[0]->id, 'commercial_plan_price_id' => $p65[1]->id]);

        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 0)->assertJsonPath('already_applied', 2);
        $this->assertSame($p65[0]->id, (int) $this->n1->fresh()->commercial_plan_id, 'the retry undid the later edit');
        $this->assertSame($periods, AccountCommercialPlanPeriod::query()->count());
        $this->assertSame('plan', AccountBulkApplication::query()->sole()->operation);
    }

    /** A row another flow holds is named; the rest wait for it. */
    public function test_a_row_another_flow_holds_is_named_and_refuses_the_change(): void
    {
        [, $p130] = $this->plans();
        $this->n2->forceFill(['reserved_at' => now()])->save();
        $ids = [$this->n1->id, $this->n2->id];

        $token = $this->postJson(self::PREVIEW, $this->body($ids, 'plan', $p130[0]->id))->assertOk()->assertJsonPath('can_apply', false)
            ->assertJsonPath('blocked', [['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'account_plan_change_busy']])
            ->json('preview_token');
        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id) + ['preview_token' => $token])->assertStatus(422)->assertJsonPath('code', 'bulk_rows_refused');
        $this->assertNull($this->n1->fresh()->commercial_plan_id);
    }

    /** The plan follows the one-row change's own gate, `starlink-plans.manage` named to the person. */
    public function test_the_plan_needs_its_named_permission(): void
    {
        [, $p130] = $this->plans(named: false);
        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_plan_options', []);
        $this->assertNotContains('plan', $this->getJson(self::FILTERS)->json('bulk_operations'));
        $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'plan', $p130[0]->id))->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'plan', $p130[0]->id) + ['preview_token' => 'not.a-token'])->assertStatus(403);

        // The control: named, it is offered, with the plans and their prices.
        $this->grantNamed($this->admin, P::PLANS_MANAGE);
        $this->login($this->admin);
        $filters = $this->getJson(self::FILTERS)->assertOk();
        $this->assertContains('plan', $filters->json('bulk_operations'));
        $this->assertContains($p130[0]->id, array_column($filters->json('bulk_plan_options'), 'plan_id'));
        $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'plan', $p130[0]->id))->assertOk();
    }

    public function test_a_plan_token_answers_only_its_own_preview(): void
    {
        [$p65, $p130] = $this->plans();
        $ids = [$this->n1->id, $this->n2->id];
        $token = $this->postJson(self::PREVIEW, $this->body($ids, 'plan', $p130[0]->id))->assertOk()->json('preview_token');

        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id))->assertStatus(422)->assertJsonValidationErrors('preview_token');
        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p65[0]->id) + ['preview_token' => $token])->assertStatus(422)->assertJsonPath('code', 'bulk_preview_invalid');
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'plan', $p130[0]->id) + ['preview_token' => $token])->assertStatus(422)->assertJsonPath('code', 'bulk_preview_invalid');
        $this->postJson(self::APPLY, $this->body($ids, 'due_date', '2026-11-20') + ['preview_token' => $token])->assertStatus(422)->assertJsonValidationErrors('preview_token');
        $this->assertNull($this->n1->fresh()->commercial_plan_id);
        $this->postJson(self::APPLY, $this->body($ids, 'plan', 999999) + ['preview_token' => $token])->assertStatus(422)->assertJsonPath('code', 'commercial_plan_unavailable');

        // The control: its own preview applies.
        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id) + ['preview_token' => $token])->assertOk()->assertJsonPath('changed', 2);
    }

    // ---- all of it or none of it ------------------------------------------------

    /** A late failure takes every earlier row's due date, and plan, back with it. */
    public function test_a_late_failure_writes_no_earlier_due_date_or_plan(): void
    {
        [, $p130] = $this->plans();
        $last = $this->s2;
        StarlinkAccount::updating(function (StarlinkAccount $account) use ($last): void {
            if ((int) $account->id === (int) $last->id) {
                throw new InvalidArgumentException('simulated_write_failure');
            }
        });
        $ids = [$this->n1->id, $this->n2->id, $last->id];

        $this->postJson(self::APPLY, $this->body($ids, 'due_date', '2026-11-20'))->assertStatus(422)->assertJsonPath('code', 'simulated_write_failure');
        $this->assertSame(0, StarlinkAccount::query()->whereNotNull('payment_due_date')->count());

        $token = $this->postJson(self::PREVIEW, $this->body($ids, 'plan', $p130[0]->id))->assertOk()->json('preview_token');
        $this->postJson(self::APPLY, $this->body($ids, 'plan', $p130[0]->id) + ['preview_token' => $token])->assertStatus(422);
        $this->assertSame(0, StarlinkAccount::query()->whereNotNull('commercial_plan_id')->count());
        $this->assertSame(0, AccountCommercialPlanPeriod::query()->where('source', 'account_bulk_edit')->count());
        $this->assertSame(0, AccountBulkApplication::query()->count());
    }

    // ---- helpers ----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function body(array $ids, string $operation, mixed $value): array
    {
        return ['ids' => $ids, 'operation' => $operation, 'value' => $value];
    }

    /**
     * Three fixed plans at their current USD price ($65, $130, $200), and
     * (unless told not to) the admin named for `starlink-plans.manage`.
     *
     * @return list<array{0:CommercialPlan,1:CommercialPlanPrice}>
     */
    private function plans(bool $named = true): array
    {
        if ($named) {
            $this->grantNamed($this->admin, P::PLANS_MANAGE);
            $this->login($this->admin);
        }
        $plans = [];
        foreach ([['legacy-100gb', 'باقة 100 غيغا', 6500, 5000], ['legacy-unlimited', 'باقة غير محدودة', 13000, 8500], ['legacy-priority', 'باقة الأولوية', 20000, 15000]] as [$key, $name, $sell, $supplier]) {
            $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $name, 'configuration_kind' => 'fixed', 'status' => 'active']);
            $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
                'sell_price_minor' => $sell, 'supplier_price_minor' => $supplier, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);
            $plans[] = [$plan, $price];
        }

        return $plans;
    }

    /** A clean live read of the line as a plain subscription the reviewed catalogue names `$plan`. */
    private function readAs(StarlinkAccount $account, array $plan): void
    {
        $map = new ProviderFixedPlanReadMap;
        $map->forceFill(['base_product_id' => 'ROAM-'.$plan[0]->key, 'family' => 'subscription', 'recurring_blocks' => [],
            'commercial_plan_id' => $plan[0]->id, 'commercial_plan_price_id' => $plan[1]->id, 'approved_currency' => 'USD',
            'enabled' => true, 'reviewed_by_user_id' => $this->admin->id, 'reviewed_at' => now()->subDay(), 'valid_from' => now()->subDay()])->save();
        (new AccountProviderPlanReading)->forceFill(['starlink_account_id' => $account->id, 'product_id' => 'ROAM-'.$plan[0]->key,
            'service_line_id' => 'SL-'.$account->id, 'subscription_reference_id' => 'SUB-'.$account->id, 'observed_at' => now()->subHour()])->save();
        (new AccountProviderDataPoolReading)->forceFill(['starlink_account_id' => $account->id, 'service_line_id' => 'SL-'.$account->id,
            'subscription_reference_id' => 'SUB-'.$account->id, 'data_pool_id' => null, 'observed_at' => now()->subHour()])->save();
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
