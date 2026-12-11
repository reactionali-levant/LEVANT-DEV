<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle as Cycle;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * «مزامنة LEVANT» on a real read, all the way to the account row: what plan
 * and price LEVANT holds afterwards — never just what the toast says.
 *
 * The rule (owner, 2026-11-10/11): the sync binds the plan the line ACTUALLY
 * renews; a confirmed upgrade applied to this cycle binds the new plan and its
 * price at once; a change reserved for the next cycle alone is not applied
 * before it starts; and where Starlink's read cannot tell an upgrade from a
 * one-off beside a scheduled change, only the employee's recorded operation
 * decides — otherwise nothing changes and the line is held for review.
 */
final class ProviderSyncPlanBindingEndToEndTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private const BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const B50 = 'cy-consumer-local-priority-50gb-data-block';

    private const B500 = 'cy-consumer-local-priority-500gb-data-block';

    private const LINE = 'SL-623000-80';

    /** When the sequences below are read: after the reviewed maps were provisioned (setUp). */
    private const READ = '2026-11-11T10:05:00Z';

    private User $actor;

    private StarlinkAccount $target;

    /** @var array<string, CommercialPlanPrice> */
    private array $prices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-11T10:00:00Z'));
        config(['accounts.dynamic_plans_enabled' => false, 'accounts.provider_fixed_plan_sync_mode' => 'live']);
        Http::preventStrayRequests();
        $this->bindFakeSyncAccess();
        $this->actor = User::factory()->admin()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($this->actor->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        foreach (['legacy-unlimited' => [null, true, 13000], 'legacy-100gb' => [100, false, 6500], 'localpriority50' => [50, false, 6500],
            'localpriority100' => [100, false, 9000], 'localpriority500' => [500, false, 18000], 'globalpriority50' => [50, false, 38000]] as $key => [$gb, $unlimited, $sell]) {
            $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb, 'is_unlimited' => $unlimited,
                'configuration_kind' => 'fixed', 'status' => 'active']);
            $this->prices[$key] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => 100, 'billing_cycle' => 'monthly',
                'effective_from' => now()->subMonth()]);
        }
        $provisioning = app(FixedPlanReadMapProvisioning::class);
        $provisioning->run($this->actor->fresh(), true, $provisioning->run()['digest']);
        $this->target = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC,
            'service_status' => 'فعال', 'financial_value_amount' => '65.00', 'account_name' => 'CUSTOMER NAME',
        ]);
        $this->travel(1)->minutes();
    }

    private function reviewRead(?string $token = null): ProviderSnapshot
    {
        $snapshot = $this->upgrades([['2026-11-11T10:02:00Z', 1]], 2);

        return new ProviderSnapshot(...array_replace(get_object_vars($snapshot), ['reviewedUpgradeConfirmation' => $token]));
    }

    public function test_explicit_review_corrects_only_the_previewed_plan_and_remains_a_separate_human_proof(): void
    {
        $this->link('localpriority50');
        $this->travelTo(CarbonImmutable::parse('2026-11-11T10:05:00Z'));
        $first = $this->sync($this->actor, $this->reviewRead());
        $this->assertSame(Cycle::UNCONFIRMED, $first->fixedPlanBinding['reason']);
        $token = $first->fixedPlanBinding['review_confirmation']['token'];
        $this->assertBoundTo('localpriority50');
        $this->assertDatabaseCount('provider_upgrade_reviews', 0);
        $this->travel(1)->minutes();
        $confirmed = $this->sync($this->actor, $this->reviewRead($token));
        $this->assertSame('current_cycle_upgrade_reviewed', $confirmed->fixedPlanBinding['reason']);
        $this->assertTrue($confirmed->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority100');
        $this->assertDatabaseCount('provider_upgrade_reviews', 1);
        $this->assertSame(0, Event::count(), 'a human review must not fabricate a provider event');
        $this->travel(1)->minutes();
        $later = $this->sync($this->actor, $this->reviewRead());
        $this->assertSame('unchanged', $later->fixedPlanBinding['state']);
        $this->assertBoundTo('localpriority100');
        $this->assertDatabaseCount('provider_upgrade_reviews', 1);
    }

    public function test_review_token_is_bound_to_actor_evidence_prior_binding_and_time(): void
    {
        foreach (['tampered', 'actor', 'expired', 'changed_read', 'changed_binding', 'new_operation'] as $case) {
            $this->travel(10)->minutes();
            Event::query()->delete();
            $this->link('localpriority50');
            $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
            $this->travel(1)->minutes();
            $actor = $this->actor;
            if ($case === 'tampered') {
                $token .= 'x';
            }
            if ($case === 'actor') {
                $actor = User::factory()->admin()->create();
                app(PlatformPermissionService::class)->bootstrapGrant($actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
            }
            if ($case === 'expired') {
                $this->travel(5)->minutes();
            }
            if ($case === 'changed_binding') {
                $this->link('legacy-100gb');
            }
            if ($case === 'new_operation') {
                $this->operation(now()->subSeconds(20), ['current' => false]);
            }
            $snapshot = $this->reviewRead($token);
            if ($case === 'changed_read') {
                $pool = $snapshot->dataPool;
                $pool['usage_limit_bytes'] = 99_000_000_000;
                $snapshot = new ProviderSnapshot(...array_replace(get_object_vars($snapshot), ['dataPool' => $pool]));
            }
            $result = $this->sync($actor, $snapshot);
            $this->assertFalse($result->fixedPlanBinding['applied'], $case);
            $this->assertDatabaseCount('provider_upgrade_reviews', 0);
            $this->assertBoundTo($case === 'changed_binding' ? 'legacy-100gb' : 'localpriority50', $case);
        }
    }

    public function test_financial_visibility_revocation_hides_offer_and_blocks_its_acceptance(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $firstRead = $this->reviewRead();
        $token = $this->sync($this->actor, $firstRead)->fixedPlanBinding['review_confirmation']['token'];
        $permission = DB::table('platform_permissions')->where('key', PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW)->value('id');
        DB::table('platform_role_permissions')->where('role', User::ROLE_ADMIN)->where('permission_id', $permission)->delete();
        $this->assertFalse(app(AccountCapabilities::class)->canViewSensitive($this->actor));
        $replayed = $this->sync($this->actor, $firstRead);
        $this->assertArrayNotHasKey('review_confirmation', $replayed->fixedPlanBinding);
        $this->travel(1)->minutes();
        $result = $this->sync($this->actor, $this->reviewRead($token));
        $this->assertFalse($result->fixedPlanBinding['applied']);
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->assertDatabaseCount('provider_upgrade_reviews', 0);
        $this->assertBoundTo('localpriority50');
    }

    public function test_account_visibility_revocation_hides_offer_even_for_plan_manager(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $this->identifiableAccountIds = [];
        $this->travel(1)->minutes();
        $result = $this->sync($this->actor, $this->reviewRead($token));
        $this->assertFalse($result->fixedPlanBinding['applied']);
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->assertBoundTo('localpriority50');
    }

    public function test_manual_confirmation_revision_invalidates_an_outstanding_review_offer(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $this->travel(1)->minutes();
        $this->target->refresh()->forceFill(['manual_package_confirmed_at' => now()])->saveQuietly();
        $this->travel(1)->minutes();
        $result = $this->sync($this->actor, $this->reviewRead($token));
        $this->assertFalse($result->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority50');
    }

    public function test_conflicting_fresh_evidence_permanently_invalidates_prior_human_review(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $this->travel(1)->minutes();
        $this->assertTrue($this->sync($this->actor, $this->reviewRead($token))->fixedPlanBinding['applied']);
        $this->travel(1)->minutes();
        $changed = $this->reviewRead();
        $pool = $changed->dataPool;
        $pool['usage_limit_bytes'] = 99_000_000_000;
        $changed = new ProviderSnapshot(...array_replace(get_object_vars($changed), ['dataPool' => $pool]));
        $this->assertSame('held', $this->sync($this->actor, $changed)->fixedPlanBinding['state']);
        $this->assertNotNull(DB::table('provider_upgrade_reviews')->sole()->invalidated_at);
        $this->travel(1)->minutes();
        $this->assertSame('held', $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['state']);
        $this->assertBoundTo('localpriority100');
    }

    public function test_review_cannot_invent_missing_capacity_or_bypass_unknown_mapping(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $this->review150();
        $snapshot = $this->priority([[self::B50, 3]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING), $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME)]);
        $result = $this->sync($this->actor, $snapshot);
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->assertBoundTo('localpriority50');
        $this->travel(1)->minutes();
        ProviderFixedPlanReadMap::query()->where('commercial_plan_id', $this->prices['localpriority100']->commercial_plan_id)->delete();
        $result = $this->sync($this->actor, $this->reviewRead());
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->assertBoundTo('localpriority50');
    }

    public function test_same_second_away_and_back_account_edits_revoke_old_token(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $originalStamp = $this->target->fresh()->updated_at;
        $this->target->refresh()->forceFill(['commercial_plan_id' => $this->prices['legacy-100gb']->commercial_plan_id])->saveQuietly();
        $this->target->refresh()->forceFill(['commercial_plan_id' => $this->prices['localpriority50']->commercial_plan_id, 'updated_at' => $originalStamp])->saveQuietly();
        $this->assertTrue($originalStamp->equalTo($this->target->fresh()->updated_at));
        $this->travel(1)->minutes();
        $this->assertFalse($this->sync($this->actor, $this->reviewRead($token))->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority50');
    }

    public function test_provider_evidence_away_and_back_revokes_outstanding_token_without_account_change(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $this->travel(1)->minutes();
        $changed = $this->reviewRead();
        $pool = $changed->dataPool;
        $pool['usage_limit_bytes'] = 99_000_000_000;
        $changed = new ProviderSnapshot(...array_replace(get_object_vars($changed), ['dataPool' => $pool]));
        $this->assertFalse($this->sync($this->actor, $changed)->fixedPlanBinding['applied']);
        $this->travel(1)->minutes();
        $this->assertFalse($this->sync($this->actor, $this->reviewRead($token))->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority50');
        // A newly reviewed offer for the current state remains usable.
        $this->travel(1)->minutes();
        $freshToken = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $this->travel(1)->minutes();
        $this->assertTrue($this->sync($this->actor, $this->reviewRead($freshToken))->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority100');
    }

    public function test_already_manually_corrected_plan_can_be_reviewed_without_repricing(): void
    {
        $this->link('localpriority100');
        $this->travel(5)->minutes();
        $first = $this->sync($this->actor, $this->reviewRead());
        $this->assertSame('held', $first->fixedPlanBinding['state']);
        $token = $first->fixedPlanBinding['review_confirmation']['token'];
        $this->travel(1)->minutes();
        $result = $this->sync($this->actor, $this->reviewRead($token));
        $this->assertSame('unchanged', $result->fixedPlanBinding['state']);
        $this->assertFalse($result->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority100');
        $this->assertDatabaseCount('provider_upgrade_reviews', 1);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'account.fixed_plan_upgrade_reviewed')->count());
        $this->travel(1)->minutes();
        $this->assertSame('unchanged', $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['state']);
    }

    public function test_scheduled_and_standby_reads_revoke_old_offer_even_when_not_bindable(): void
    {
        foreach (['delayed_product_id' => 'cy-other-plan', 'delayed_data_pool_id' => 'POOL-other', 'is_standby' => true, 'is_standby_pending' => true] as $field => $value) {
            $this->link('localpriority50');
            $this->travel(10)->minutes();
            $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
            $this->travel(1)->minutes();
            $changed = $this->reviewRead();
            $subscription = $changed->subscription;
            $subscription[$field] = $value;
            $changed = new ProviderSnapshot(...array_replace(get_object_vars($changed), ['subscription' => $subscription]));
            $this->assertFalse($this->sync($this->actor, $changed)->fixedPlanBinding['applied'], $field);
            $this->travel(1)->minutes();
            $this->assertFalse($this->sync($this->actor, $this->reviewRead($token))->fixedPlanBinding['applied'], $field);
            $this->assertBoundTo('localpriority50');
        }
    }

    public function test_plan_management_revocation_blocks_confirmation_without_hiding_normal_sync(): void
    {
        $this->link('localpriority50');
        $this->travel(5)->minutes();
        $token = $this->sync($this->actor, $this->reviewRead())->fixedPlanBinding['review_confirmation']['token'];
        $id = DB::table('platform_permissions')->where('key', PlatformPermissionService::PLANS_MANAGE)->value('id');
        DB::table('platform_user_permissions')->where('user_id', $this->actor->id)->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('role', User::ROLE_ADMIN)->where('permission_id', $id)->delete();
        $this->assertFalse(app(PlatformPermissionService::class)->allows($this->actor, PlatformPermissionService::PLANS_MANAGE));
        $this->travel(1)->minutes();
        $result = $this->sync($this->actor, $this->reviewRead($token));
        $this->assertFalse($result->fixedPlanBinding['applied']);
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->assertBoundTo('localpriority50');
    }

    public function test_review_never_offers_future_only_unknown_or_shadow_binding(): void
    {
        $this->link('localpriority50');
        $this->travelTo(CarbonImmutable::parse('2026-11-11T10:05:00Z'));
        $future = $this->priority([[self::B50, 2]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING)]);
        $result = $this->sync($this->actor, $future);
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->travel(1)->minutes();
        config(['accounts.provider_fixed_plan_sync_mode' => 'shadow']);
        $result = $this->sync($this->actor, $this->reviewRead());
        $this->assertArrayNotHasKey('review_confirmation', $result->fixedPlanBinding);
        $this->assertBoundTo('localpriority50');
    }

    public function test_roam_100_moved_to_unlimited_on_starlink_binds_unlimited_and_its_price(): void
    {
        $this->link('legacy-100gb');

        $result = $this->sync($this->actor, $this->roam(self::UNLIMITED));

        $this->assertSame(['applied', true], [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['applied']], (string) ($result->fixedPlanBinding['reason'] ?? ''));
        $this->assertBoundTo('legacy-unlimited');
        $this->assertSame('65.00', (string) $this->target->fresh()->financial_value_amount, 'the legacy amount is not the price');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->count());
        // A second press reads the same line: nothing more to do.
        $this->travel(1)->minutes();
        $this->assertSame('unchanged', $this->sync($this->actor, $this->roam(self::UNLIMITED))->fixedPlanBinding['state']);
        $this->assertBoundTo('legacy-unlimited');
    }

    public function test_a_regular_local_line_binds_the_plan_it_renews(): void
    {
        $result = $this->sync($this->actor, $this->priority([[self::B50, 1]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING)]));

        $this->assertTrue($result->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority50');
    }

    public function test_a_current_cycle_upgrade_the_employees_operation_proves_binds_the_new_plan_and_price_now(): void
    {
        $this->link('localpriority50');
        $event = $this->operation(now()->subMinutes(2));
        $read = $this->observedUpgrade(now()->subMinutes(2)->addSecond());

        $result = $this->sync($this->actor, $read);

        $this->assertSame(['applied', 'current_cycle_upgrade_proven', true],
            [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']]);
        $this->assertBoundTo('localpriority100');
        $audit = DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->sole();
        $metadata = json_decode((string) $audit->metadata, true);
        $this->assertSame([$event->event_uuid, 'reviewed_read_signature+current_cycle_operation'], [$metadata['proof_event_id'] ?? null, $metadata['verification'] ?? null]);
    }

    public function test_prorated_current_cycle_35_plus_50_binds_nominal_100_only_with_its_operation(): void
    {
        // Real 1030 capture, 2026-11-12: one nominal 50 GB recurring SKU
        // prorated to 34.946 GB, plus one full 50 GB top-up. The plan is
        // 100 GB, not the current-cycle allowance of 84.946 GB.
        $this->travelTo(CarbonImmutable::parse('2026-11-12T05:08:00Z'));
        $this->link('localpriority50');
        $recurring = $this->block(self::B50, 1, Cycle::TYPE_RECURRING, '2026-11-03T08:02:08.278917Z', '2026-11-25T00:00:00Z');
        $recurring['bytes'] = 34_946_236_559;
        $read = fn (): ProviderSnapshot => $this->priority([[self::B50, 2], [self::B500, 0]], [
            $recurring,
            $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME, '2026-11-12T05:07:29.365773Z', '2026-11-25T00:00:00Z'),
        ], 84_946_236_559);
        $held = $this->sync($this->actor, $read());
        $this->assertFalse($held->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority50');
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.fixed_plan_bound_from_provider_read']);

        $this->travel(1)->minutes(); // a fresh observation after the first sync's account update
        $this->operation(CarbonImmutable::parse('2026-11-12T05:07:30Z'));
        $result = $this->sync($this->actor, $read());
        $this->assertSame(['applied', 'current_cycle_upgrade_proven', true],
            [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']]);
        $this->assertBoundTo('localpriority100');
    }

    public function test_the_same_read_without_proof_is_held_for_review_and_changes_nothing(): void
    {
        $this->link('localpriority50');
        // Each case breaks ONE condition of the proof; the control below
        // passes them all, so a held case is that condition working, not a
        // blanket refusal.
        $op = fn (array $o = []): Event => $this->operation(now()->subMinutes(2), $o);
        $justAfter = fn (): CarbonInterface => now()->subMinutes(2)->addSecond();
        foreach ([
            'no operation recorded' => [fn () => null, $justAfter],
            'a failed operation' => [fn (): Event => $op(['result' => Event::RESULT_FAILURE, 'error' => 'provider_refused']), $justAfter],
            'an operation whose answer did not confirm it' => [fn (): Event => $op(['result' => Event::RESULT_VERIFICATION_UNKNOWN]), $justAfter],
            'an operation on another line' => [fn (): Event => $op(['line' => 'SL-999999-99']), $justAfter],
            'an operation on a line the page did not name' => [fn (): Event => $op(['line' => null]), $justAfter],
            'an operation for other blocks' => [fn (): Event => $op(['blocks' => [[self::B500, 1]]]), $justAfter],
            'an operation for the next cycle' => [fn (): Event => $op(['current' => false]), $justAfter],
            'an operation by the monthly path' => [fn (): Event => $op(['path' => Event::CHANGE_PATH_BULK_RESERVED]), $justAfter],
            'an operation whose time LEVANT did not trust' => [fn (): Event => $op(['untrusted' => true]), fn (): CarbonInterface => now()->subSecond()],
            'a one-off bought before the operation' => [fn (): Event => $op(), fn (): CarbonInterface => now()->subMinutes(30)],
            'one-offs beyond the difference the operation bought' => [fn (): Event => $op(), $justAfter,
                fn (): array => [$this->block(self::B500, 1, Cycle::TYPE_ONE_TIME, now()->subMinute()->toISOString())]],
        ] as $case => $row) {
            [$make, $bought] = $row;
            Event::query()->delete();
            $make();
            $result = $this->sync($this->actor, $this->observedUpgrade($bought(), isset($row[2]) ? $row[2]() : []));
            $this->assertSame(['held', Cycle::UNCONFIRMED, false],
                [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']], $case);
            $this->assertBoundTo('localpriority50', $case);
            $this->travel(1)->minutes();
        }

        // Control: the same shape, every condition met, binds.
        Event::query()->delete();
        $op();
        $this->assertTrue($this->sync($this->actor, $this->observedUpgrade($justAfter()))->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority100');
    }

    public function test_a_duplicated_operation_still_binds_once(): void
    {
        $this->link('localpriority50');
        $this->operation(now()->subMinutes(2));
        $this->operation(now()->subMinutes(2));

        $this->sync($this->actor, $this->observedUpgrade(now()->subMinutes(2)->addSecond()));
        $this->travel(1)->minutes();
        $again = $this->sync($this->actor, $this->observedUpgrade(now()->subMinutes(3)->addSecond()));

        $this->assertBoundTo('localpriority100');
        $this->assertSame('unchanged', $again->fixedPlanBinding['state']);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->count());
    }

    public function test_a_read_taken_before_starlink_showed_the_purchase_holds_and_the_next_read_binds(): void
    {
        $this->link('localpriority50');
        $this->operation(now()->subMinute());
        // Starlink has reserved the target but not yet shown the one-off.
        $early = $this->sync($this->actor, $this->priority([[self::B50, 2], [self::B500, 0]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING)]));
        $this->assertSame(['held', Cycle::PENDING], [$early->fixedPlanBinding['state'], $early->fixedPlanBinding['reason']]);
        $this->assertBoundTo('localpriority50');

        $this->travel(1)->minutes();
        $this->sync($this->actor, $this->observedUpgrade(now()->subMinutes(2)->addSecond()));
        $this->assertBoundTo('localpriority100');
    }

    public function test_a_change_reserved_for_the_next_cycle_alone_is_not_applied_before_it_starts(): void
    {
        $this->link('localpriority50');
        $this->operation(now()->subMinutes(2), ['current' => false]);

        $result = $this->sync($this->actor, $this->priority([[self::B50, 2]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING)]));
        $this->assertSame(['held', Cycle::PENDING, false], [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']]);
        $this->assertBoundTo('localpriority50');

        // The next cycle: its recurring blocks are the reservation.
        $this->travelTo(CarbonImmutable::parse('2026-12-06T09:00:00Z'));
        $renewed = $this->sync($this->actor, $this->priority([[self::B50, 2]], [$this->block(self::B50, 2, Cycle::TYPE_RECURRING, '2026-12-05T00:00:00Z', '2027-01-05T00:00:00Z')]));
        $this->assertTrue($renewed->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority100');
    }

    /**
     * The 2026-11-11 review's sequence: a real 50→100 «add to current» on
     * 30 Oct, reverted before the 5 Nov renewal; 100 reserved for the next
     * cycle alone on 10 Nov; then a separate 50 one-off on 11 Nov. The read
     * has the upgrade's shape — 50 renewing, 50 one-off, 100 reserved — and
     * the 30 Oct operation matches its target, but it proves nothing now.
     * Held, with the plan and its price where they were, whether the 10 Nov
     * change went through an observed page or not.
     */
    public function test_an_old_operation_never_proves_a_later_unrelated_top_up(): void
    {
        foreach (['the next-cycle change recorded' => true, 'the next-cycle change made where nothing observed it' => false] as $case => $recorded) {
            Event::query()->delete();
            $this->recordAt('2026-10-30T12:00:00Z');
            $this->recordAt('2026-11-02T08:00:00Z', ['path' => Event::CHANGE_PATH_BULK_RESERVED, 'current' => false, 'blocks' => [[self::B50, 1]],
                'result' => Event::RESULT_VERIFICATION_UNKNOWN, 'line' => null]);
            if ($recorded) {
                $this->recordAt('2026-11-10T15:00:00Z', ['current' => false]);
            }
            $this->travelTo(CarbonImmutable::parse(self::READ));
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->cycleRead('2026-11-05T00:00:03.412Z', '2026-11-11T09:00:00Z'));

            $this->assertSame(['held', Cycle::UNCONFIRMED, false],
                [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']], $case);
            $this->assertBoundTo('localpriority50', $case);
            $this->assertSame(0, DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->count(), $case);
        }
    }

    /**
     * Each barrier alone: the operation is one the read could otherwise be
     * proved by, and exactly one rule stands between it and a wrong binding —
     * then the same operation without that one problem binds.
     */
    public function test_each_barrier_alone_holds_a_read_the_operation_did_not_make(): void
    {
        $renewed = '2026-11-05T00:00:03.412Z';
        foreach ([
            // A newer recorded operation cancelled or changed it.
            'a newer change on the line' => [fn () => $this->recordAt('2026-11-08T09:00:00Z', ['current' => false, 'blocks' => [[self::B50, 1]]]), $renewed],
            'a newer change by the monthly path' => [fn () => $this->recordAt('2026-11-08T09:00:00Z', ['path' => Event::CHANGE_PATH_BULK_RESERVED, 'result' => Event::RESULT_VERIFICATION_UNKNOWN]), $renewed],
            'a newer change on a line the page did not name' => [fn () => $this->recordAt('2026-11-08T09:00:00Z', ['current' => false, 'line' => null]), $renewed],
            'a newer plan change' => [fn () => $this->recordAt('2026-11-08T09:00:00Z', ['operation' => Event::OP_SERVICE_PLAN_CHANGE]), $renewed],
            'a newer save of the same target LEVANT could not time' => [fn () => $this->recordAt('2026-11-08T09:00:00Z', ['untrusted' => true]), $renewed],
            // Its one-off is a later, separate purchase — nothing newer recorded.
            'a one-off bought after it' => [fn () => null, $renewed, '2026-11-11T09:00:00Z'],
            // Starlink re-made what renews after it.
            'renewing blocks started after it' => [fn () => null, '2026-11-08T09:00:00Z'],
            'renewing blocks with no start' => [fn () => null, null],
        ] as $case => $row) {
            [$after, $recurringStart] = $row;
            Event::query()->delete();
            $this->recordAt('2026-11-06T12:00:00Z');
            $after();
            $this->travelTo(CarbonImmutable::parse(self::READ));
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->cycleRead($recurringStart, $row[2] ?? '2026-11-06T12:00:02.118Z'));

            $this->assertSame(['held', Cycle::UNCONFIRMED, false],
                [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']], $case);
            $this->assertBoundTo('localpriority50', $case);
        }

        // Control: the same operation, standing, its own one-off, this cycle.
        Event::query()->delete();
        $this->recordAt('2026-11-06T12:00:00Z');
        $this->travelTo(CarbonImmutable::parse(self::READ));
        $this->link('localpriority50');
        $this->assertTrue($this->sync($this->actor, $this->cycleRead($renewed, '2026-11-06T12:00:02.118Z'))->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority100');
    }

    /**
     * What does NOT cancel a proven upgrade: a later operation Starlink
     * refused, a second save of the same target, and a read taken days after
     * — the delayed sync of a real operation still binds.
     */
    public function test_a_standing_upgrade_still_binds_after_a_refused_operation_a_repeat_save_or_days_later(): void
    {
        foreach ([
            'read five days later' => fn () => null,
            'a later operation Starlink refused' => fn () => $this->recordAt('2026-11-08T09:00:00Z', ['current' => false, 'blocks' => [[self::B50, 1]],
                'result' => Event::RESULT_FAILURE, 'error' => 'provider_refused']),
            'the same target saved again' => fn () => $this->recordAt('2026-11-06T12:40:00Z'),
            'an operation on another line of the account' => fn () => $this->recordAt('2026-11-08T09:00:00Z', ['current' => false, 'line' => 'SL-999999-99']),
        ] as $case => $after) {
            Event::query()->delete();
            $this->recordAt('2026-11-06T12:00:00Z');
            $after();
            $this->travelTo(CarbonImmutable::parse(self::READ));
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->cycleRead('2026-11-05T00:00:03.412Z', '2026-11-06T12:00:02.118Z'));

            $this->assertSame(['applied', 'current_cycle_upgrade_proven'], [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason']], $case);
            $this->assertBoundTo('localpriority100', $case);
        }
    }

    /** The one-off starts at the operation's moment, give or take the two clocks' five minutes — on either side. */
    public function test_the_one_off_must_start_within_the_clocks_skew_of_the_operation(): void
    {
        foreach (['4 min 59 s after' => ['+299 seconds', true], '5 min 1 s after' => ['+301 seconds', false],
            '4 min 59 s before' => ['-299 seconds', true], '5 min 1 s before' => ['-301 seconds', false]] as $case => [$offset, $binds]) {
            Event::query()->delete();
            $this->recordAt('2026-11-06T12:00:00Z');
            $this->travelTo(CarbonImmutable::parse(self::READ));
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->cycleRead('2026-11-05T00:00:03.412Z', CarbonImmutable::parse('2026-11-06T12:00:00Z')->modify($offset)->toISOString()));

            $this->assertSame($binds, $result->fixedPlanBinding['applied'], $case);
            $this->assertBoundTo($binds ? 'localpriority100' : 'localpriority50', $case);
        }
    }

    /**
     * Two upgrades in one cycle (second review, 2026-11-11): 50→100, then
     * 100→150, both «add to current». The read carries BOTH one-offs; the
     * latest operation bought only the second. Each operation is matched to
     * what it raised, at its own moment — so the second binds 150 and its
     * price, whether or not a sync bound 100 in between.
     */
    public function test_a_second_upgrade_in_the_same_cycle_binds_by_the_chain_of_operations(): void
    {
        $this->review150();
        foreach (['synced between the two' => true, 'synced only after both' => false] as $case => $between) {
            Event::query()->delete();
            $this->travelTo(CarbonImmutable::parse(self::READ));
            $this->link('localpriority50');
            $first = $this->recordAt('2026-11-11T10:10:00Z');
            if ($between) {
                $this->travelTo(CarbonImmutable::parse('2026-11-11T10:15:00Z'));
                $this->sync($this->actor, $this->upgrades([['2026-11-11T10:10:02.118Z', 1]], 2));
                $this->assertBoundTo('localpriority100', $case);
            }
            $second = $this->recordAt('2026-11-11T10:30:00Z', ['blocks' => [[self::B50, 3], [self::B500, 0]]]);
            $this->travelTo(CarbonImmutable::parse('2026-11-11T10:35:00Z'));

            $result = $this->sync($this->actor, $this->upgrades([['2026-11-11T10:10:02.118Z', 1], ['2026-11-11T10:30:01.540Z', 1]], 3));

            $this->assertSame(['applied', 'current_cycle_upgrade_proven', true],
                [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']], $case);
            $this->assertBoundTo('localpriority150', $case);
            $audit = DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->orderByDesc('id')->first();
            $this->assertSame($second->event_uuid, json_decode((string) $audit->metadata, true)['proof_event_id'] ?? null, $case.': the operation standing now');
            $this->assertNotSame($first->event_uuid, $second->event_uuid);
        }
    }

    /**
     * The chain never counts an old or independent one-off as an upgrade's:
     * every one-off must have been bought, at its moment, by a recorded
     * «add to current» in this cycle, exactly what that operation raised.
     */
    public function test_a_one_off_no_upgrade_in_the_chain_bought_holds_the_second_upgrade(): void
    {
        $this->review150();
        $upgrade150 = ['blocks' => [[self::B50, 3], [self::B500, 0]]];
        foreach ([
            'an earlier one-off no recorded operation bought' => [fn () => null, [['2026-11-11T10:10:02Z', 1], ['2026-11-11T10:30:01Z', 1]]],
            'the first upgrade recorded, its one-off bought at another moment' => [fn () => $this->recordAt('2026-11-11T10:10:00Z'),
                [['2026-11-11T10:20:00Z', 1], ['2026-11-11T10:30:01Z', 1]]],
            'the earlier operation was for the next cycle' => [fn () => $this->recordAt('2026-11-11T10:10:00Z', ['current' => false]),
                [['2026-11-11T10:10:02Z', 1], ['2026-11-11T10:30:01Z', 1]]],
            'the earlier operation came before this cycle' => [fn () => $this->recordAt('2026-11-04T10:10:00Z'),
                [['2026-11-04T10:10:02Z', 1], ['2026-11-11T10:30:01Z', 1]]],
            'one-offs that add up, but not per operation' => [fn () => $this->recordAt('2026-11-11T10:10:00Z'), [['2026-11-11T10:30:01Z', 2]]],
            // The second raise went through no observed page: the upgrade
            // standing now is for 100, not for the 150 reserved.
            'the newest recorded upgrade is for less than the reservation' => [fn () => $this->recordAt('2026-11-11T10:10:00Z'),
                [['2026-11-11T10:10:02Z', 1], ['2026-11-11T10:30:01Z', 1]], false],
        ] as $case => $row) {
            [$earlier, $oneOffs] = $row;
            Event::query()->delete();
            $earlier();
            if ($row[2] ?? true) {
                $this->recordAt('2026-11-11T10:30:00Z', $upgrade150);
            }
            $this->travelTo(CarbonImmutable::parse('2026-11-11T10:35:00Z'));
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->upgrades($oneOffs, 3));

            $this->assertSame(['held', Cycle::UNCONFIRMED, false],
                [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']], $case);
            $this->assertBoundTo('localpriority50', $case);
        }

        // Control: the same read, the first upgrade recorded at its one-off's
        // moment and saved twice — a repeat raises nothing and buys nothing.
        Event::query()->delete();
        $this->recordAt('2026-11-11T10:10:00Z');
        $this->recordAt('2026-11-11T10:12:00Z');
        $this->recordAt('2026-11-11T10:30:00Z', $upgrade150);
        $this->travelTo(CarbonImmutable::parse('2026-11-11T10:35:00Z'));
        $this->link('localpriority50');
        $this->assertTrue($this->sync($this->actor, $this->upgrades([['2026-11-11T10:10:02Z', 1], ['2026-11-11T10:30:01Z', 1]], 3))->fixedPlanBinding['applied']);
        $this->assertBoundTo('localpriority150');
    }

    public function test_an_unknown_cycle_changes_nothing(): void
    {
        $this->link('localpriority50');
        foreach ([
            'a block with no type' => [[['product_id' => self::B50, 'count' => 1, 'bytes' => 50_000_000_000, 'expires_at' => '2026-12-05T00:00:00Z']], Cycle::TYPE_UNKNOWN],
            'a block with no expiry' => [[['product_id' => self::B50, 'count' => 1, 'bytes' => 50_000_000_000, 'type' => Cycle::TYPE_RECURRING]], Cycle::UNDATED],
        ] as $case => [$current, $reason]) {
            $result = $this->sync($this->actor, $this->priority([[self::B50, 2]], $current));
            $this->assertSame(['unknown', $reason, false], [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason'], $result->fixedPlanBinding['applied']], $case);
            $this->assertBoundTo('localpriority50', $case);
            $this->travel(1)->minutes();
        }
    }

    private function assertBoundTo(string $planKey, string $message = ''): void
    {
        $account = $this->target->fresh();
        $this->assertSame([$this->prices[$planKey]->commercial_plan_id, $this->prices[$planKey]->id, null],
            [$account->commercial_plan_id, $account->commercial_plan_price_id, $account->commercial_price_quote_id], $message ?: $planKey);
    }

    private function link(string $planKey): void
    {
        // Linked well before the read (a value different from the row's, or
        // Eloquent stamps "now" — and the binding rightly holds an account
        // changed after the read it is judging). Refreshed first: a stale
        // copy would leave a plan an earlier sync bound in place.
        $this->target->refresh()->forceFill(['commercial_plan_id' => $this->prices[$planKey]->commercial_plan_id, 'commercial_plan_price_id' => $this->prices[$planKey]->id,
            'updated_at' => now()->subMinutes(30)])->saveQuietly();
    }

    /** An operation recorded when it happened: the extension reports it at once. */
    private function recordAt(string $at, array $o = []): Event
    {
        $this->travelTo(CarbonImmutable::parse($at));

        return $this->operation(now(), $o);
    }

    /**
     * The employee's «add to current cycle», as the page observer records it.
     *
     * @param  array{operation?: string, result?: string, error?: string, line?: ?string, blocks?: list<array{0:string,1:int}>, current?: bool, path?: string, untrusted?: bool}  $o
     */
    private function operation(CarbonInterface $at, array $o = []): Event
    {
        $at = CarbonImmutable::instance($at);
        $blocks = $o['blocks'] ?? [[self::B50, 2], [self::B500, 0]];

        return app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), $o['operation'] ?? Event::OP_DATA_BLOCK_CHANGE, Event::SOURCE_STARLINK_UI, $o['result'] ?? Event::RESULT_SUCCESS,
            account: $this->target, performedBy: $this->actor,
            identifiers: ['service_line_id' => array_key_exists('line', $o) ? $o['line'] : self::LINE],
            errorCode: $o['error'] ?? null, extensionVersion: '0.21.0',
            details: ['http_status' => ($o['result'] ?? Event::RESULT_SUCCESS) === Event::RESULT_SUCCESS ? 200 : 400,
                'change_path' => $o['path'] ?? Event::CHANGE_PATH_RECURRING_DATA, 'apply_to_current_month' => $o['current'] ?? true,
                'data_blocks' => array_map(fn (array $b): array => ['product_id' => $b[0], 'count' => $b[1]], $blocks)],
            // The extension's own operation time, assessed as the endpoint does.
            // An untrusted one (no delivery clock reading) is recorded at receipt.
            clientTime: ClientOperationTime::assess($at->toISOString(), ($o['untrusted'] ?? false) ? null : now()->toISOString(), CarbonImmutable::now()),
        );
    }

    /** The read observed on 2026-11-10: 50 GB renewing, a 50 GB one-off of the same id, 2 × 50 GB reserved. */
    /** @param  list<array<string,mixed>>  $extra  more one-offs beside the operation's own */
    private function observedUpgrade(CarbonInterface $bought, array $extra = []): ProviderSnapshot
    {
        $bought = CarbonImmutable::instance($bought);

        return $this->priority([[self::B50, 2], [self::B500, 0]], [
            $this->block(self::B50, 1, Cycle::TYPE_RECURRING, '2026-11-05T00:00:00Z'),
            $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME, $bought->toISOString()),
            ...$extra,
        ], 100_000_000_000);
    }

    /**
     * 50 GB renewing since `$recurringStart` (null: no start stated), one
     * 50 GB one-off started at `$oneOffStart`, 2 × 50 GB reserved — the
     * observed upgrade's shape, whoever made it.
     */
    private function cycleRead(?string $recurringStart, string $oneOffStart): ProviderSnapshot
    {
        return $this->priority([[self::B50, 2], [self::B500, 0]], [
            $this->block(self::B50, 1, Cycle::TYPE_RECURRING, $recurringStart),
            $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME, $oneOffStart),
        ], 100_000_000_000);
    }

    /**
     * 50 GB renewing since the 5 Nov renewal, `$reserved` × 50 GB reserved,
     * and 50 GB one-offs started when each `[start, count]` says.
     *
     * @param  list<array{0: string, 1: int}>  $oneOffs
     */
    private function upgrades(array $oneOffs, int $reserved): ProviderSnapshot
    {
        return $this->priority([[self::B50, $reserved], [self::B500, 0]], [
            $this->block(self::B50, 1, Cycle::TYPE_RECURRING, '2026-11-05T00:00:03.412Z'),
            ...array_map(fn (array $o): array => $this->block(self::B50, $o[1], Cycle::TYPE_ONE_TIME, $o[0]), $oneOffs),
        ], ($reserved) * 50_000_000_000);
    }

    /**
     * 150 GB (3 × 50 GB) reviewed as a plan here. The repository's manifest
     * has no such signature — no inventory line read it — so production binds
     * it only once somebody reviews it; the proof is what this exercises.
     */
    private function review150(): void
    {
        $plan = CommercialPlan::forceCreate(['key' => 'localpriority150', 'name_ar' => 'localpriority150', 'data_allowance_gb' => 150,
            'is_unlimited' => false, 'configuration_kind' => 'fixed', 'status' => 'active']);
        $this->prices['localpriority150'] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 11500, 'supplier_price_minor' => 100, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMonth()]);
        $map = ProviderFixedPlanReadMap::query()->where('commercial_plan_id', $this->prices['localpriority100']->commercial_plan_id)->sole()->replicate();
        $map->forceFill(['recurring_blocks' => [['product_id' => self::B50, 'units' => 3, 'unit_bytes' => 50_000_000_000]],
            'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $this->prices['localpriority150']->id])->save();
    }

    private function block(string $product, int $count, string $type, ?string $starts = '2026-11-05T00:00:00Z', string $expires = '2026-12-05T00:00:00Z'): array
    {
        return ['product_id' => $product, 'count' => $count, 'bytes' => $count * 50_000_000_000, 'type' => $type, 'starts_at' => $starts, 'expires_at' => $expires];
    }

    private function roam(string $product): ProviderSnapshot
    {
        return ProviderSnapshot::fromValidated($this->fixedPayload($product, null, null));
    }

    /** @param list<array{0:string,1:int}> $reserved */
    private function priority(array $reserved, array $current, ?int $usageLimit = null): ProviderSnapshot
    {
        $bytes = [self::B50 => 50_000_000_000, self::B500 => 500_000_000_000];

        return ProviderSnapshot::fromValidated($this->fixedPayload(self::BASE, 'DP-1', [
            'data_pool_id' => 'DP-1', 'base_product_id' => self::BASE, 'data_product_type' => 'Land',
            'usage_limit_bytes' => $usageLimit, 'automatic_top_up' => false,
            'recurring' => array_map(fn (array $b): array => ['product_id' => $b[0], 'units' => $b[1], 'unit_bytes' => $bytes[$b[0]]], $reserved),
            'current_cycle' => $current,
        ]));
    }

    private function fixedPayload(string $product, ?string $poolId, ?array $pool): array
    {
        $payload = $this->payload(['extension_version' => '0.20.1', 'observed_at' => now()->subSeconds(10)->toISOString(), 'data_pool' => $pool]);
        $payload['service_line']['subscription'] = [
            'product_id' => $product, 'product_description' => 'Plan', 'active' => true, 'is_suspended' => false, 'is_paused' => false,
            'subscription_reference_id' => 'SUB-1234', 'is_standby' => false, 'is_standby_pending' => false,
            'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'data_pool_id' => $poolId, 'consume_from_pool' => $poolId !== null,
        ];

        return $payload;
    }
}
