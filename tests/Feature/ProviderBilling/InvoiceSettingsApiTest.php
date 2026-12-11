<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingInvoiceSplitPolicy;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicy;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Changing where a billing period ends, from the product.
 *
 * ## Why this exists at all
 *
 * The settled requirement was that management can move the split from 15 to 10
 * WITHOUT a deploy. `InvoicePeriodPolicy::changeSplitDay()` could already do it
 * and nothing in the product could call it, which is not the same thing — a
 * domain method with no authorized surface is a capability nobody has.
 *
 * ## The authority is its own
 *
 * `provider-billing.invoice-settings`, EXPLICIT_ONLY, plus an unrestricted view
 * scope and fresh 2FA. Deliberately not `.view`, which is a READ — letting it
 * carry this would mean everybody who may look at the ledger may also redefine
 * what a billing period IS. And deliberately not `.correct-full`, which restates
 * ONE payment where this sets the boundary for every payment in a month.
 *
 * ## The timing is the thing operators get wrong
 *
 * A change made now governs NEXT month. October stays 1-15 / 16-31 whatever
 * happens on the 20th, because days 11-15 would otherwise appear in an invoice
 * that already went out and in the next one.
 */
final class InvoiceSettingsApiTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const URL = '/api/accounts/provider-billing/invoice-settings';

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->userWith([
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            PlatformPermissionService::PROVIDER_BILLING_INVOICE_SETTINGS,
        ]);
    }

    /** @param list<string> $keys */
    private function userWith(array $keys): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissions = app(PlatformPermissionService::class);
        foreach ($keys as $key) {
            $permissions->bootstrapGrant($user->fresh(), $key, new GrantExplicitPermissionCommand);
        }

        return $user->fresh();
    }

    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }

    // ---- authorization -------------------------------------------------------

    public function test_the_ledger_view_alone_cannot_change_the_policy(): void
    {
        /*
         * The boundary this key exists for. Reading a month of supplier cost and
         * redefining what a billing period IS are different acts, and the read
         * is held by everybody who reconciles.
         */
        $viewer = $this->userWith([PlatformPermissionService::PROVIDER_BILLING_VIEW]);

        $this->signedIn($viewer)->postJson(self::URL, ['split_day' => 10])->assertStatus(403);
        $this->signedIn($viewer)->getJson(self::URL)->assertStatus(403);

        $this->assertSame(0, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    public function test_the_settings_key_without_an_unrestricted_scope_cannot_change_the_policy(): void
    {
        /*
         * The policy governs every classification at once, so somebody who can
         * see one mailbox has no business setting it. Holding the key without
         * the scope is not enough, and the key alone is what an over-eager grant
         * would produce.
         */
        $limited = $this->userWith([PlatformPermissionService::PROVIDER_BILLING_INVOICE_SETTINGS]);

        $this->signedIn($limited)->postJson(self::URL, ['split_day' => 10])->assertStatus(403);
        $this->assertSame(0, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    public function test_an_admin_by_role_alone_cannot_change_the_policy(): void
    {
        // EXPLICIT_ONLY means no role confers it, `admin` included.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $this->signedIn($admin)->postJson(self::URL, ['split_day' => 10])->assertStatus(403);
    }

    public function test_a_stale_two_factor_session_cannot_change_the_policy(): void
    {
        /*
         * Fresh 2FA on the write. The read is the same sight the ledger already
         * grants; deciding the company's billing boundary is not.
         */
        $this->signedIn($this->operator);

        /*
         * The session marker is aged directly rather than by travelling the
         * clock. `RequiresFreshTwoFactor` compares against `time()`, the raw PHP
         * function, and Carbon's test clock does not move that — so `travelTo`
         * here would leave the session fresh and the test would pass while
         * proving the opposite of what it claims.
         */
        session(['2fa_verified_at' => time() - 3600]);

        $this->postJson(self::URL, ['split_day' => 10])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');

        $this->assertSame(0, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    // ---- reading -------------------------------------------------------------

    public function test_the_default_split_is_fifteen_and_next_month_is_named(): void
    {
        $response = $this->signedIn($this->operator)->getJson(self::URL)->assertOk();

        $response->assertJsonPath('current_split_day', 15);
        $response->assertJsonPath('next_split_day', 15);
        // Named explicitly, because WHEN a change applies is the thing an
        // operator gets wrong.
        $response->assertJsonPath('current_month', InvoicePeriodPolicy::currentMonth());
        $response->assertJsonPath('next_effective_month', InvoicePeriodPolicy::nextEffectiveMonth());
        $response->assertJsonPath('next_month_anchored', false);
    }

    // ---- changing ------------------------------------------------------------

    public function test_a_change_governs_next_month_and_leaves_this_one_alone(): void
    {
        $response = $this->signedIn($this->operator)
            ->postJson(self::URL, ['split_day' => 10])
            ->assertOk();

        // The owner's rule: October stays 1-15 / 16-31 whatever happens on the
        // 20th, or days 11-15 land in two invoices.
        $response->assertJsonPath('current_split_day', 15);
        $response->assertJsonPath('next_split_day', 10);

        $policy = ProviderBillingInvoiceSplitPolicy::query()->sole();
        $this->assertSame(InvoicePeriodPolicy::nextEffectiveMonth(), $policy->effective_from_month);
    }

    public function test_a_second_change_updates_the_same_pending_policy(): void
    {
        // Two policies governing one month is a contradiction, and row order
        // would decide which counted.
        $this->signedIn($this->operator)->postJson(self::URL, ['split_day' => 10])->assertOk();
        $this->signedIn($this->operator)->postJson(self::URL, ['split_day' => 12])->assertOk();

        $this->assertSame(1, ProviderBillingInvoiceSplitPolicy::query()->count());
        $this->assertSame(12, ProviderBillingInvoiceSplitPolicy::query()->sole()->split_day);
    }

    public function test_the_client_cannot_name_the_month_it_applies_from(): void
    {
        /*
         * There is no parameter for it and extra keys are ignored by validation,
         * which is the guard: a caller able to name the month could schedule an
         * arbitrary future policy, or redefine a month somebody is already
         * invoicing.
         */
        $this->signedIn($this->operator)
            ->postJson(self::URL, [
                'split_day' => 10,
                'effective_from_month' => '2027-05',
                'current_month' => '2020-01',
                'billing_month' => '2027-05',
            ])
            ->assertOk();

        $this->assertSame(
            InvoicePeriodPolicy::nextEffectiveMonth(),
            ProviderBillingInvoiceSplitPolicy::query()->sole()->effective_from_month,
            'the client chose the month the policy applies from',
        );
    }

    public function test_a_split_day_outside_the_usable_range_is_refused(): void
    {
        // 28 leaves February's second half with no days at all.
        $this->signedIn($this->operator)
            ->postJson(self::URL, ['split_day' => 28])
            ->assertStatus(422)
            ->assertJsonPath('code', InvoicePeriodPolicy::ERR_INVALID_SPLIT_DAY);

        $this->assertSame(0, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    public function test_a_zero_split_day_is_refused(): void
    {
        $this->signedIn($this->operator)
            ->postJson(self::URL, ['split_day' => 0])
            ->assertStatus(422);
    }

    public function test_an_already_anchored_month_refuses_as_a_business_decision(): void
    {
        /*
         * 409 and a named code, not a failure. The month has been generated, so
         * its boundary is fixed and an anchor outranks a policy forever —
         * writing the row would leave the table describing a boundary that month
         * will never use while the operator was told the change took effect.
         */
        $next = InvoicePeriodPolicy::nextEffectiveMonth();
        DB::transaction(fn () => app(InvoicePeriodPolicy::class)->lockMonth($next, $this->operator));

        $this->signedIn($this->operator)
            ->postJson(self::URL, ['split_day' => 10])
            ->assertStatus(409)
            ->assertJsonPath('code', InvoicePeriodPolicy::ERR_MONTH_ALREADY_ANCHORED);

        $this->assertSame(0, ProviderBillingInvoiceSplitPolicy::query()->count());
    }

    public function test_the_read_reports_that_next_month_can_no_longer_be_changed(): void
    {
        /*
         * The panel needs this to disable the control. Offering an edit the
         * server will refuse is worse than not offering it: the operator learns
         * the rule by being rejected.
         */
        $next = InvoicePeriodPolicy::nextEffectiveMonth();
        DB::transaction(fn () => app(InvoicePeriodPolicy::class)->lockMonth($next, $this->operator));

        $this->signedIn($this->operator)
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('next_month_anchored', true);
    }

    // ---- the capability ------------------------------------------------------

    public function test_the_capability_follows_the_authority(): void
    {
        // What the panel renders from. It keeps the control off a page where
        // pressing it would be refused; the route decides regardless.
        $this->signedIn($this->operator)
            ->getJson('/api/platform/workspace')
            ->assertOk()
            ->assertJsonPath('workspace.capabilities.can_configure_provider_billing_invoices', true);

        $viewer = $this->userWith([PlatformPermissionService::PROVIDER_BILLING_VIEW]);
        $this->signedIn($viewer)
            ->getJson('/api/platform/workspace')
            ->assertOk()
            ->assertJsonPath('workspace.capabilities.can_configure_provider_billing_invoices', false);
    }
}
