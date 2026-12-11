<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Correcting committed financial history.
 *
 * The rule this file held was that a correction ADDS: the original kept every
 * value and merely stopped being current. The owner tested that against real
 * invoices and ruled against it — the second row reads as a second payment to
 * everybody looking at the screen.
 *
 * So a correction now UPDATES the row it corrects, and the before-and-after
 * moved to `audit_events`. That is a real trade and this file is where it is
 * stated: the table no longer carries its own history, so the audit row is not
 * decoration — it is the only record that the number ever changed.
 *
 * The permission moved too. `provider-billing.correct` left EXPLICIT_ONLY and
 * is a role default for `billing`, `finance` and `admin`; what replaced the
 * tier as the boundary is the SCOPE — see `SupplierCorrectionDeleteScopeTest`.
 */
final class ProviderBillingCorrectionTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_CORRECT);
    }

    public function test_a_correction_edits_the_row_it_corrects(): void
    {
        $original = $this->entry(['amount_usd' => '52.75']);
        $id = $original->id;

        $this->signInVerified($this->finance);
        // 200, not 201: nothing is created any more.
        $this->postJson($this->url($original), [
            'amount_usd' => '48',
            'reason' => 'المورد صحّح الفاتورة',
        ])->assertOk()->assertJsonPath('outcome', 'corrected');

        $original->refresh();
        $this->assertSame($id, $original->id, 'the entry keeps its identity');
        $this->assertSame('48.00', $original->amount_usd);
        $this->assertSame('المورد صحّح الفاتورة', $original->correction_reason);
        $this->assertTrue($original->isCurrent());
        $this->assertNull($original->superseded_at, 'an inline correction supersedes nothing');
        $this->assertSame(1, ProviderBillingEntry::query()->count(), 'no second row');
    }

    public function test_a_correction_leaves_every_snapshot_alone(): void
    {
        // The same property the append-only version guaranteed by INHERITING
        // these fields onto a new row: a correction restates an amount and
        // never moves the payment to another account, mailbox or month. It is
        // now guaranteed more simply — the row is not replaced, so there is
        // nothing to copy and nothing to copy wrongly.
        $original = $this->entry([
            'acc_snapshot' => 'ACC-DF-40000001-40000-41',
            'billing_account' => 'bg.6',
            'billing_month' => '2026-08',
            'due_date' => '2026-08-06',
        ]);

        $this->signInVerified($this->finance);
        $this->postJson($this->url($original), ['amount_usd' => '1', 'reason' => 'x'])->assertOk();

        $entry = ProviderBillingEntry::query()->current()->sole();
        $this->assertSame('ACC-DF-40000001-40000-41', $entry->acc_snapshot);
        $this->assertSame('bg.6', $entry->billing_account);
        $this->assertSame('2026-08', $entry->billing_month,
            'a correction belongs to the period it corrects, not to today');
    }

    public function test_a_supplier_cannot_correct(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $original = $this->entry();

        $this->signInVerified($supplier);
        $this->postJson($this->url($original), ['amount_usd' => '1', 'reason' => 'x'])
            ->assertStatus(403);

        $this->assertNull($original->fresh()->superseded_at);
    }

    public function test_view_alone_does_not_confer_correction(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($viewer, PlatformPermissionService::PROVIDER_BILLING_VIEW);
        $original = $this->entry();

        $this->signInVerified($viewer);
        $this->postJson($this->url($original), ['amount_usd' => '1', 'reason' => 'x'])
            ->assertStatus(403);
    }

    public function test_a_reason_is_required(): void
    {
        $original = $this->entry();

        $this->signInVerified($this->finance);
        $this->postJson($this->url($original), ['amount_usd' => '1'])->assertStatus(422);
        $this->postJson($this->url($original), ['amount_usd' => '1', 'reason' => '  '])->assertStatus(422);

        $this->assertNull($original->fresh()->superseded_at);
    }

    public function test_the_same_entry_can_be_corrected_twice(): void
    {
        /*
         * This asserted a 409 while corrections created rows: the original had
         * been superseded and the chain had to stay a list rather than a graph.
         *
         * Nothing is superseded now, so the second correction is just another
         * edit — which is what an operator expects, having mistyped twice. Both
         * are audited; the table holds one row.
         */
        $original = $this->entry();
        $this->signInVerified($this->finance);

        $this->postJson($this->url($original), ['amount_usd' => '1', 'reason' => 'first'])->assertOk();
        $this->postJson($this->url($original), ['amount_usd' => '2', 'reason' => 'again'])->assertOk();

        $this->assertSame(1, ProviderBillingEntry::query()->count());
        $this->assertSame('2.00', $original->fresh()->amount_usd);
    }

    public function test_an_unknown_entry_answers_the_same_as_somebody_elses(): void
    {
        $this->signInVerified($this->finance);

        $this->postJson('/api/accounts/provider-billing/entries/'.Str::ulid().'/corrections',
            ['amount_usd' => '1', 'reason' => 'x'])->assertStatus(404);
    }

    public function test_the_correction_is_audited_with_both_amounts(): void
    {
        $original = $this->entry(['amount_usd' => '52.75']);

        $this->signInVerified($this->finance);
        $this->postJson($this->url($original), ['amount_usd' => '48', 'reason' => 'r'])->assertOk();

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.corrected')->latest('id')->first();

        $this->assertNotNull($row);
        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame('52.75', $meta['previous_amount_usd']);
        $this->assertSame('48.00', $meta['amount_usd']);
        $this->assertSame($this->finance->id, (int) $row->actor_user_id);
    }

    /**
     * DELETE exists now, on exactly one URL. PUT and PATCH still do not.
     *
     * This asserted that provider billing was append-only and no verb could
     * remove or overwrite anything. The owner's product change replaced half of
     * that rule, so the test states the half that survives rather than being
     * deleted with the half that did not: there is ONE destructive route, it is
     * the entry itself, and nothing else under `/provider-billing` may be
     * removed — evidence in particular is still withdrawn through its own
     * audited POST rather than deleted.
     *
     * Read from the route table rather than fired: an unrouted verb answers 404
     * and so can a routed-but-guarded one, so a status code would not prove
     * absence.
     */
    public function test_only_the_entry_itself_may_be_deleted(): void
    {
        $destructive = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_contains($route->uri(), 'provider-billing')) {
                continue;
            }
            foreach (['DELETE', 'PUT', 'PATCH'] as $verb) {
                if (in_array($verb, $route->methods(), true)) {
                    $destructive[] = $verb.' '.$route->uri();
                }
            }
        }

        $this->assertSame(
            ['DELETE api/accounts/provider-billing/entries/{entry}'],
            $destructive,
            'exactly one destructive provider-billing route may exist, and it is the entry',
        );
    }

    // ---- helpers -----------------------------------------------------------

    private function url(ProviderBillingEntry $entry): string
    {
        return '/api/accounts/provider-billing/entries/'.$entry->public_id.'/corrections';
    }

    /** @param  array<string,mixed>  $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
            'billing_account' => 'bg.6',
            'amount_usd' => '10.00',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-06',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }
}
