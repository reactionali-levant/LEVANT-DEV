<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceArtifactBuilder;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The generation, status and download endpoints, after the whole-month switch.
 *
 * ## The action has no inputs
 *
 * The export is the CURRENT business month, whole-month, pinned on the server at
 * request start. The action takes no `billing_month` and no `period_index`: a
 * stale browser tab carrying the ledger's month, an old half-month picker or a
 * direct caller is refused by name, so it can never generate an old month or a
 * new half-month invoice. The clock is frozen to mid-September here so
 * "current month" is a known value.
 *
 * ## What the workflow still says out loud
 *
 * Whether this request CREATED a revision or reused the one that already said
 * the same thing; the four kinds of change since the last revision; and whether
 * there was a previous revision at all.
 *
 * ## Historical reads
 *
 * Already-issued batches — including the retired a/b halves — stay readable and
 * downloadable through the status endpoint and the download route by explicit
 * month + period. They are never regenerated.
 */
final class InvoiceGenerationApiTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const URL = '/api/accounts/provider-billing/invoices';

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        // "Current business month" is 2026-09 for every test here.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-20 12:00:00'));

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->finance,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
        $this->finance = $this->finance->fresh();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- authorization -------------------------------------------------------

    public function test_a_caller_without_the_ledger_view_cannot_generate(): void
    {
        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->signedIn($stranger)->postJson(self::URL, [])->assertStatus(403);

        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_an_admin_without_the_named_grant_cannot_generate(): void
    {
        // `admin` no longer receives `provider-billing.view` as a role default.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $this->signedIn($admin)->postJson(self::URL, [])->assertStatus(403);
    }

    // ---- the action has no inputs (finding 1) --------------------------------

    public function test_the_action_refuses_a_client_supplied_month(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);

        // A stale tab carrying the ledger's month, or a direct caller, must not
        // be able to generate an old month. Refused by name, nothing written.
        $this->signedIn($this->finance)
            ->postJson(self::URL, ['billing_month' => '2026-08'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_the_action_refuses_a_client_supplied_period(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);

        // The half-month picker is gone; a client may not ask for a/b.
        $this->signedIn($this->finance)
            ->postJson(self::URL, ['period_index' => 'a'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_the_action_invoices_the_current_month_as_a_whole(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        // A payment in another month is not in the current month's export.
        $this->freeEntry(['paid_on' => '2026-08-30', 'billing_month' => '2026-08', 'billing_period_month' => '2026-08']);

        $response = $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();

        $response->assertJsonPath('created', true);
        $response->assertJsonPath('has_previous_revision', false);
        $response->assertJsonPath('revision', 1);
        $response->assertJsonPath('period_index', 'm');
        $response->assertJsonPath('period_start', '2026-09-01');
        $response->assertJsonPath('period_end', '2026-09-30');
        $response->assertJsonPath('entry_count', 1);
    }

    // ---- generating ----------------------------------------------------------

    public function test_regenerating_unchanged_data_reports_reuse_rather_than_creation(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);

        $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();
        $second = $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();

        $second->assertJsonPath('created', false);
        $second->assertJsonPath('has_previous_revision', true);
        $second->assertJsonPath('revision', 1);
        $this->assertSame(1, ProviderBillingInvoiceBatch::query()->count());
    }

    public function test_a_late_entry_is_reported_as_new_rather_than_as_a_change(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();

        $late = $this->freeEntry(['paid_on' => '2026-09-18', 'recorded_at' => '2026-09-20 09:00:00']);

        $response = $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();

        $response->assertJsonPath('created', true);
        $response->assertJsonPath('revision', 2);
        $response->assertJsonPath('diff.new', [$late->id]);
        $response->assertJsonPath('diff.billing_changed', []);
        $response->assertJsonPath('diff.master_data_changed', []);
        $response->assertJsonPath('diff.total_changes', 1);
    }

    public function test_a_supplier_correction_is_reported_as_a_billing_change(): void
    {
        // A priced (ratio) row, so a supplier-amount correction actually moves
        // the customer due and is reported as a billing change.
        $entry = $this->pricedEntry(sell: 12000, supplier: 10000, amountUsd: '110.00', paidOn: '2026-09-08');
        $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();

        $entry->forceFill(['amount_usd' => '150.00'])->save();

        $this->signedIn($this->finance)
            ->postJson(self::URL, [])
            ->assertOk()
            ->assertJsonPath('diff.billing_changed', [$entry->id])
            ->assertJsonPath('diff.master_data_changed', []);
    }

    public function test_a_non_free_row_with_no_plan_refuses_the_whole_export(): void
    {
        // The whole-month export prices every non-free row; one with no plan and
        // no baseline stops the entire ZIP and names the account.
        $this->freeEntry(['paid_on' => '2026-09-08', 'financial_status' => 'مدفوع']);

        $this->signedIn($this->finance)
            ->postJson(self::URL, [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invoice_population_incomplete');

        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count());
    }

    // ---- the undated warning -------------------------------------------------

    public function test_the_undated_warning_is_global_and_does_not_create_a_revision(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        // Undated rows belong to no period; the warning counts them ledger-wide.
        $this->freeEntry(['paid_on' => null, 'billing_month' => '2026-08']);
        $this->freeEntry(['paid_on' => null, 'billing_month' => '2024-01']);

        $this->signedIn($this->finance)
            ->postJson(self::URL, [])
            ->assertOk()
            ->assertJsonPath('global_undated_count', 2);
    }

    // ---- status --------------------------------------------------------------

    public function test_status_defaults_to_the_current_month_whole_period(): void
    {
        $response = $this->signedIn($this->finance)->getJson(self::URL)->assertOk();

        $response->assertJsonPath('billing_month', '2026-09');
        $response->assertJsonPath('period_index', 'm');
        $response->assertJsonPath('period_start', '2026-09-01');
        $response->assertJsonPath('period_end', '2026-09-30');
        // Null, not zero: never generated is a different answer from empty.
        $response->assertJsonPath('revision', null);
        $response->assertJsonPath('batch_id', null);
    }

    public function test_status_reports_the_latest_revision_once_one_exists(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        $this->signedIn($this->finance)->postJson(self::URL, [])->assertOk();

        $this->signedIn($this->finance)
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('revision', 1)
            ->assertJsonPath('entry_count', 1);
    }

    public function test_an_already_issued_half_month_batch_stays_readable_and_downloadable(): void
    {
        // A historical a/b batch exists (issued before the switch). It is created
        // here through the generator directly — the HTTP action can no longer
        // make one — and must stay readable and downloadable by explicit period.
        $this->freeEntry(['paid_on' => '2026-08-05', 'billing_month' => '2026-08', 'billing_period_month' => '2026-08']);
        app(InvoiceGenerator::class)->generate(InvoicePeriod::a('2026-08', 15), $this->finance);

        $status = $this->signedIn($this->finance)
            ->getJson(self::URL.'?billing_month=2026-08&period_index=a')
            ->assertOk()
            ->assertJsonPath('revision', 1)
            ->assertJsonPath('period_index', 'a');

        $batchId = $status->json('batch_id');
        $this->assertNotNull($batchId, 'the historical batch id must be returned for download');

        $bytes = $this->signedIn($this->finance)->get(self::URL.'/'.$batchId.'/download')->assertOk()->streamedContent();
        $this->assertSame('PK', substr($bytes, 0, 2), 'the historical download is not a ZIP');
    }

    // ---- download ------------------------------------------------------------

    public function test_the_archive_downloads_and_is_a_real_zip(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        $batchId = $this->signedIn($this->finance)->postJson(self::URL, [])->json('batch_id');

        $response = $this->signedIn($this->finance)->get(self::URL.'/'.$batchId.'/download')->assertOk();

        $bytes = $response->streamedContent();
        $this->assertSame('PK', substr($bytes, 0, 2), 'the download is not a ZIP');
        $this->assertSame(
            hash('sha256', $bytes),
            ProviderBillingInvoiceBatch::query()->findOrFail($batchId)->zip_sha256,
            'the downloaded bytes are not the ones the revision was cut from',
        );
    }

    public function test_a_missing_artifact_is_reported_as_gone_rather_than_not_found(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        $batchId = $this->signedIn($this->finance)->postJson(self::URL, [])->json('batch_id');

        $batch = ProviderBillingInvoiceBatch::query()->findOrFail($batchId);
        Storage::disk(InvoiceArtifactBuilder::DISK)->delete($batch->zip_disk_path);

        $this->signedIn($this->finance)
            ->getJson(self::URL.'/'.$batchId.'/download')
            ->assertStatus(410)
            ->assertJsonPath('code', 'invoice_artifact_missing');
    }

    public function test_an_unknown_batch_is_not_found(): void
    {
        $this->signedIn($this->finance)
            ->getJson(self::URL.'/999999/download')
            ->assertStatus(404)
            ->assertJsonPath('code', 'invoice_batch_not_found');
    }

    public function test_a_caller_without_the_view_cannot_download(): void
    {
        $this->freeEntry(['paid_on' => '2026-09-08']);
        $batchId = $this->signedIn($this->finance)->postJson(self::URL, [])->json('batch_id');

        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->signedIn($stranger)->getJson(self::URL.'/'.$batchId.'/download')->assertStatus(403);
    }

    // ---- helpers -------------------------------------------------------------

    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }

    /**
     * A FREE account's entry (due 0.00, no plan needed) — the default row for
     * the workflow tests, which do not exercise pricing.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function freeEntry(array $overrides = []): ProviderBillingEntry
    {
        $status = $overrides['financial_status'] ?? 'مجاني';
        unset($overrides['financial_status']);
        $acc = 'ACC-'.Str::random(6);
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'N'.substr(md5($acc), 0, 6),
            'acc_number' => $acc,
            'device_type' => 'standard',
        ]);
        $account->forceFill(['financial_status' => $status])->save();

        return $this->entry(array_merge(['acc_snapshot' => $acc, 'starlink_account_id' => $account->id], $overrides));
    }

    /** A fixed-plan account's entry with a current USD sell and supplier baseline. */
    private function pricedEntry(int $sell, int $supplier, string $amountUsd, string $paidOn): ProviderBillingEntry
    {
        $plan = CommercialPlan::create(['key' => 'fx-'.Str::random(6), 'name_ar' => 'باقة', 'status' => 'active', 'visible_in_new_activation' => true]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $sell, 'supplier_price_minor' => $supplier, 'cost_minor' => null,
            'billing_cycle' => 'monthly', 'effective_from' => now()->subDay(),
        ]);
        $acc = 'ACC-'.Str::random(6);
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'N'.substr(md5($acc), 0, 6),
            'acc_number' => $acc,
            'device_type' => 'standard',
        ]);
        $account->forceFill(['financial_status' => 'مدفوع', 'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id])->save();

        return $this->entry(['acc_snapshot' => $acc, 'starlink_account_id' => $account->id, 'amount_usd' => $amountUsd, 'paid_on' => $paidOn]);
    }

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
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'billing_period_month' => '2026-09',
            'due_date' => '2026-09-06',
            'paid_on' => '2026-09-08',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
