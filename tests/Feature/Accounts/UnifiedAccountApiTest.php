<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * HTTP contract for the unified accounts API: scope, capabilities, sensitive
 * omission, hierarchy validation and the quick-change endpoints.
 */
final class UnifiedAccountApiTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private Entity $otherEntity;

    private DistributionPlace $otherPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = $this->entity($this->classification, 'جهة أ١');
        $this->place = $this->place($this->entity, 'مكان أ١أ');

        $other = Classification::create(['name' => 'تصنيف ب']);
        $this->otherEntity = $this->entity($other, 'جهة ب١');
        $this->otherPlace = $this->place($this->otherEntity, 'مكان ب١أ');
    }

    // -- Listing & scope -----------------------------------------------------

    public function test_schedule_is_separate_from_confirmed_status_and_hidden_after_identity_change(): void
    {
        $account = $this->accountAt($this->place, '100');
        $this->loginAs(User::ROLE_ADMIN);
        ProviderServiceSchedule::create([
            'starlink_account_id' => $account->id,
            'identity_hash' => hash('sha256', json_encode([$account->acc_number, $account->serial_number, $account->kit_number, $account->ut_number], JSON_THROW_ON_ERROR)),
            'service_line_id' => 'SL-SYNTHETIC',
            'provider_account_reference' => 'ACC-SYNTHETIC',
            'kind' => 'provider_service_end',
            'state' => 'due_unverified',
            'effective_at' => '2026-11-18 12:00:00',
            'observed_at' => '2026-11-18 11:59:00',
            'client_operation_id' => (string) Str::uuid(),
        ]);
        $this->get('/api/accounts/starlink-accounts')->assertOk()
            ->assertJsonPath('items.0.service_end_schedule.state', 'due_unverified')
            ->assertJsonPath('items.0.service_status', $account->service_status);
        $account->forceFill(['serial_number' => 'NEW-DEVICE'])->saveQuietly();
        $this->get('/api/accounts/starlink-accounts')->assertOk()
            ->assertJsonPath('items.0.service_end_schedule', null);
    }

    public function test_listing_requires_authentication_and_verified_2fa(): void
    {
        $this->getJson('/api/accounts/starlink-accounts')->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $this->json('GET', '/api/accounts/starlink-accounts', [], ['Referer' => 'http://localhost/'])
            ->assertForbidden();
    }

    public function test_user_without_grants_sees_zero_rows(): void
    {
        $this->accountAt($this->place, '100');
        // Employees are globally visible by role now, so "no grants" only
        // means "no rows" once that is withdrawn.
        $this->withdrawGlobalAccountVisibility($this->loginAs(User::ROLE_EMPLOYEE));

        $this->get('/api/accounts/starlink-accounts')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_entity_grant_limits_the_listing(): void
    {
        $this->accountAt($this->place, '100');
        $this->accountAt($this->otherPlace, '200');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->get('/api/accounts/starlink-accounts')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.account_number', '100');
    }

    public function test_listing_supports_filters_and_pagination_envelope(): void
    {
        $this->accountAt($this->place, '100');
        $this->accountAt($this->place, '101')->forceFill(['availability_status' => 'unavailable'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/starlink-accounts?availability_status=unavailable')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('items.0.account_number', '101');

        $this->get('/api/accounts/starlink-accounts?per_page=10&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.page', 1);
    }

    public function test_hierarchy_names_are_returned_not_only_ids(): void
    {
        $this->accountAt($this->place, '100');
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/starlink-accounts')
            ->assertOk()
            ->assertJsonPath('items.0.classification_name', 'تصنيف أ')
            ->assertJsonPath('items.0.entity_name', 'جهة أ١')
            ->assertJsonPath('items.0.distribution_place_name', 'مكان أ١أ');
    }

    // -- Sensitive fields ----------------------------------------------------

    public function test_sensitive_plan_price_is_frozen_read_only_and_unknown_without_a_link(): void
    {
        $a = $this->accountAt($this->place, '100');
        $plan = CommercialPlan::forceCreate(['key' => 'price-view', 'name_ar' => 'Local 50', 'configuration_kind' => 'fixed', 'status' => 'active']);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => 6500, 'effective_from' => now()->subYear(), 'effective_to' => now()->subDay()]);
        $a->forceFill(['financial_value_amount' => '130', 'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id])->save();
        $this->loginAs(User::ROLE_ADMIN);
        $this->get('/api/accounts/starlink-accounts')->assertOk()
            ->assertJsonPath('items.0.plan_sell_price', ['amount' => '65.00', 'currency' => 'USD'])
            ->assertJsonPath('items.0.financial_value_amount', '130.00');
        $plan->forceFill(['configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS])->save();
        $this->get('/api/accounts/starlink-accounts')->assertOk()->assertJsonPath('items.0.plan_sell_price', null);
        $a->forceFill(['commercial_plan_id' => null, 'commercial_plan_price_id' => null])->save();
        $this->get('/api/accounts/starlink-accounts')->assertOk()->assertJsonPath('items.0.plan_sell_price', null);
        $this->assertSame('130.00', $a->fresh()->financial_value_amount);
    }

    public function test_sensitive_fields_are_omitted_not_nulled_without_permission(): void
    {
        $account = $this->accountAt($this->place, '100');
        $account->forceFill([
            'financial_status' => 'متأخر',
            'billing_account' => 'BILL-1',
            'ameen_code' => 'حاجة',
        ])->save();

        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $response = $this->get('/api/accounts/starlink-accounts')->assertOk();
        $item = $response->json('items.0');

        $this->assertArrayNotHasKey('financial_status', $item);
        $this->assertArrayNotHasKey('plan_sell_price', $item);
        $this->assertArrayNotHasKey('billing_account', $item);
        $this->assertArrayNotHasKey('ameen_code', $item);
        // Payment dates are not sensitive and stay visible.
        $this->assertArrayHasKey('payment_due_date', $item);
    }

    public function test_billing_is_refused_the_account_list_even_with_a_scope_grant(): void
    {
        // Billing used to receive this list *including* the financial columns.
        // A scope grant no longer opens it: the role itself has no account
        // access, so the request never reaches the row scope.
        $account = $this->accountAt($this->place, '100');
        $account->forceFill(['financial_status' => 'متأخر'])->save();
        $user = $this->loginAs(User::ROLE_BILLING);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $response = $this->getJson('/api/accounts/starlink-accounts')->assertStatus(403);

        $this->assertStringNotContainsString('متأخر', (string) $response->getContent());
    }

    // -- Capabilities --------------------------------------------------------

    public function test_filters_endpoint_returns_capabilities_and_visible_columns(): void
    {
        // An admin holds the sensitive-field permission by role seed, so this
        // still exercises the "capabilities and columns are server-computed"
        // contract that Billing used to stand in for.
        $this->loginAs(User::ROLE_ADMIN);

        $response = $this->get('/api/accounts/starlink-accounts/filters')->assertOk();

        $response->assertJsonPath('capabilities.can_create', true);
        $response->assertJsonPath('capabilities.can_view_sensitive', true);
        $this->assertContains('financial_status', $response->json('visible_columns'));
    }

    public function test_billing_is_refused_the_filters_endpoint(): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $this->getJson('/api/accounts/starlink-accounts/filters')->assertStatus(403);
    }

    public function test_employee_capabilities_allow_normal_account_work(): void
    {
        $this->loginAs(User::ROLE_EMPLOYEE);

        $this->get('/api/accounts/starlink-accounts/filters')
            ->assertOk()
            ->assertJsonPath('capabilities.can_create', true)
            ->assertJsonPath('capabilities.can_update_availability', true)
            ->assertJsonPath('capabilities.can_view_sensitive', false)
            ->assertJsonPath('capabilities.can_delete', false);
    }

    // -- Create --------------------------------------------------------------

    public function test_employee_creates_an_account_inside_scope(): void
    {
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'classification_id', $this->classification->id);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => 'M700',
            'device_type' => 'mini',
            'account_name' => 'حساب',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertCreated()
            ->assertJsonPath('account.account_number', 'M700')
            ->assertJsonPath('account.origin', 'manual');
    }

    public function test_duplicate_account_number_is_rejected(): void
    {
        $this->accountAt($this->place, '100');
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => '100',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'account_number_taken');
    }

    public function test_mismatched_hierarchy_is_rejected_by_the_server(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => '701',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->otherEntity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'entity_outside_classification');
    }

    public function test_place_outside_entity_is_rejected(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => '702',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->otherPlace->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'place_outside_entity');
    }

    public function test_billing_cannot_create_an_account(): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => '703',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
    }

    // -- Quick changes -------------------------------------------------------

    public function test_availability_can_be_changed_from_the_list(): void
    {
        $account = $this->accountAt($this->place, '100');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}/availability", [
            'availability_status' => 'unavailable',
        ], ['Referer' => 'http://localhost/'])
            ->assertOk()
            ->assertJsonPath('account.availability_status', 'unavailable');

        $this->assertDatabaseHas('audit_events', ['action' => 'account.availability_changed']);
    }

    /**
     * The old version of this test sent `عطل كهرباء` and expected 200, because
     * `service_status` was free text. It is not any more — `محجوز` on this
     * column now decides whether a device can be handed to a customer, so the
     * endpoint accepts the approved seven and refuses the rest.
     *
     * The assertion the old test existed for is unchanged and is the second
     * half here: a broad operational status must not reach the machine column.
     */
    public function test_an_approved_operational_status_does_not_touch_the_inventory_column(): void
    {
        $account = $this->accountAt($this->place, '100');
        $account->forceFill(['inventory_service_status' => 'غير فعال'])->save();
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}/service-status", [
            'service_status' => 'محظور',
        ], ['Referer' => 'http://localhost/'])->assertOk();

        $account = $account->fresh();
        $this->assertSame('محظور', $account->service_status);
        $this->assertSame('غير فعال', $account->inventory_service_status);
    }

    public function test_the_endpoint_refuses_a_status_outside_the_approved_seven(): void
    {
        $account = $this->accountAt($this->place, '101');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}/service-status", [
            'service_status' => 'عطل كهرباء',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'service_status_not_approved');

        $this->assertNull($account->fresh()->service_status);
    }

    /**
     * Notes still round-trip. The row colour did too, through its own route,
     * until 2026-11-14: nobody sets a row's colour by hand any more (owner).
     */
    public function test_notes_round_trip_and_a_stored_row_colour_is_still_sent(): void
    {
        $account = $this->accountAt($this->place, '100');
        $account->forceFill(['row_color' => '#123456'])->save();
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}/notes", [
            'notes' => 'ملاحظة تشغيلية',
        ], ['Referer' => 'http://localhost/'])->assertOk()
            ->assertJsonPath('account.has_notes', true)
            // Kept and drawn: the colour stored before the controls left.
            ->assertJsonPath('account.row_color', '#123456');
    }

    /**
     * Every way a row's colour used to be changed, closed — and none of them
     * touches the colour already stored. The one-row route answered 422 for
     * `red` and saved `#123456`; it no longer exists.
     */
    public function test_no_entry_point_changes_a_row_colour_and_the_stored_one_stays(): void
    {
        $account = $this->accountAt($this->place, '100');
        $account->forceFill(['row_color' => '#123456'])->save();
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);
        $this->assertTrue(app(PlatformPermissionService::class)->allows($user, PlatformPermissionService::ACCOUNTS_ROW_COLOR_UPDATE), 'the user does not hold the retired key, so the refusals below would prove nothing');

        foreach (['#654321', null, 'red'] as $color) {
            $this->patchJson("/api/accounts/starlink-accounts/{$account->id}/row-color", ['row_color' => $color], ['Referer' => 'http://localhost/'])
                ->assertNotFound();
        }
        // The general edit has never carried it, and still drops it.
        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['row_color' => '#654321', 'ownership_type' => 'ملك'], ['Referer' => 'http://localhost/'])
            ->assertOk()->assertJsonPath('account.ownership_type', 'ملك');
        $this->postJson('/api/accounts/starlink-accounts/bulk/preview', ['ids' => [$account->id], 'operation' => 'row_color', 'value' => '#654321'], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)->assertJsonValidationErrors('operation');

        $this->assertSame('#123456', $account->fresh()->row_color);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.row_color_changed']);
        $this->assertArrayNotHasKey('can_update_row_color', $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk()->json('capabilities'));
    }

    public function test_account_outside_scope_is_not_reachable(): void
    {
        $outside = $this->accountAt($this->otherPlace, '200');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->patchJson("/api/accounts/starlink-accounts/{$outside->id}/notes", [
            'notes' => 'محاولة',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'account_not_found');
    }

    // -- Detail, delete ------------------------------------------------------

    public function test_detail_applies_scope(): void
    {
        $inside = $this->accountAt($this->place, '100');
        $outside = $this->accountAt($this->otherPlace, '200');
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->get("/api/accounts/starlink-accounts/{$inside->id}")
            ->assertOk()->assertJsonPath('account.account_number', '100');
        $this->get("/api/accounts/starlink-accounts/{$outside->id}")
            ->assertStatus(404);
    }

    public function test_delete_requires_the_explicit_permission(): void
    {
        $account = $this->accountAt($this->place, '100');
        $this->loginAs(User::ROLE_ADMIN);

        $this->deleteJson("/api/accounts/starlink-accounts/{$account->id}", [], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
    }

    // -- Master data ---------------------------------------------------------

    public function test_option_endpoints_cascade_and_respect_scope(): void
    {
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->get('/api/accounts/master-data/classifications/options')
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.name', 'تصنيف أ');

        $this->get('/api/accounts/master-data/entities/options?classification_id='.$this->classification->id)
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.name', 'جهة أ١');

        $this->get('/api/accounts/master-data/distribution-places/options?entity_id='.$this->otherEntity->id)
            ->assertOk()
            ->assertJsonCount(0, 'options');
    }

    public function test_pending_values_are_grouped_and_resolved_in_bulk(): void
    {
        $hash = hash('sha256', 'شركة الشام');
        foreach (['900', '901'] as $number) {
            $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
            $account->forceFill([
                'pending_classification_name' => 'شركة الشام',
                'pending_classification_hash' => $hash,
            ])->save();
        }
        $actor = $this->loginAs(User::ROLE_ADMIN);
        // Classification management is explicit-only: being an admin is not enough.
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        $this->get('/api/accounts/master-data/pending?level=classification')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'شركة الشام')
            ->assertJsonPath('items.0.account_count', 2);

        $this->postJson('/api/accounts/master-data/pending/resolve', [
            'level' => 'classification',
            'hash' => $hash,
            'target_id' => $this->classification->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertOk()
            ->assertJsonPath('accounts_updated', 2);

        $this->assertDatabaseHas('starlink_accounts', [
            'account_number' => '900',
            'classification_id' => $this->classification->id,
            'pending_classification_hash' => null,
        ]);
    }

    public function test_creating_a_duplicate_classification_is_rejected(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        // classification management is explicit-only; admin alone is not enough
        $this->postJson('/api/accounts/master-data/classifications', ['name' => 'تصنيف جديد'], ['Referer' => 'http://localhost/'])
            ->assertStatus(403);

        $this->postJson('/api/accounts/master-data/entities', [
            'classification_id' => $this->classification->id,
            'name' => 'جهة أ١',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'duplicate_name');
    }

    // -- Helpers -------------------------------------------------------------

    public function test_linked_plan_is_presented_and_filtered_without_financial_data_or_scope_leaks(): void
    {
        $plan = new CommercialPlan;
        $plan->forceFill(['key' => 'test-local-500', 'name_ar' => 'Local Priority - 500GB', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $foreign = new CommercialPlan;
        $foreign->forceFill(['key' => 'test-global-500', 'name_ar' => 'Global Priority - 500GB', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $mine = $this->accountAt($this->place, '100');
        $mine->forceFill(['package' => '100gb', 'commercial_plan_id' => $plan->id])->save();
        $this->accountAt($this->place, '101')->forceFill(['package' => 'unlimited'])->save();
        $this->accountAt($this->otherPlace, '200')->forceFill(['commercial_plan_id' => $foreign->id])->save();
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $item = $this->getJson('/api/accounts/starlink-accounts?commercial_plan_id='.$plan->id)
            ->assertOk()->assertJsonPath('meta.total', 1)->json('items.0');
        $this->assertSame('100gb', $item['package']);
        $this->assertSame('Local Priority - 500GB', $item['package_label']);
        $this->assertSame(['id' => $plan->id, 'key' => $plan->key, 'name_ar' => $plan->name_ar], $item['commercial_plan']);
        $this->assertArrayNotHasKey('financial_value_amount', $item);
        $this->assertArrayNotHasKey('prices', $item['commercial_plan']);
        $this->assertArrayNotHasKey('plan_sell_price', $item);
        $this->getJson('/api/accounts/starlink-accounts?search=Local%20Priority')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/accounts/starlink-accounts?commercial_plan_id='.$foreign->id)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/accounts/starlink-accounts?commercial_plan_id=-1')->assertStatus(422);
        $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk()
            ->assertJsonPath('commercial_plans', [['id' => $plan->id, 'name_ar' => $plan->name_ar]]);
        $export = $this->get('/api/accounts/starlink-accounts-export?format=csv&commercial_plan_id='.$plan->id)->assertOk();
        $csv = $export->streamedContent();
        $this->assertStringContainsString('Local Priority - 500GB', $csv);
        $this->assertStringNotContainsString('Global Priority - 500GB', $csv);
        $this->assertStringNotContainsString('غير محدود', $csv);
    }

    public function test_search_matches_the_displayed_frozen_configuration_name_only_for_matching_plans_in_scope(): void
    {
        ['quote' => $quote] = $this->frozenActivationSelection();
        $plan = $quote->plan;
        $plan->forceFill(['name_ar' => 'Renamed current catalog'])->save();
        $linked = ['commercial_plan_id' => $plan->id, 'commercial_price_quote_id' => $quote->id];
        $this->accountAt($this->place, '100')->forceFill($linked)->save();
        $this->accountAt($this->otherPlace, '200')->forceFill($linked)->save();

        $other = CommercialPlan::forceCreate([
            'key' => 'mismatched-quote-plan', 'name_ar' => 'Other plan',
            'configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS, 'status' => CommercialPlan::STATUS_ACTIVE,
        ]);
        // A stale quote on a different or unlinked plan is not its displayed label.
        $this->accountAt($this->place, '101')->forceFill([
            'commercial_plan_id' => $other->id, 'commercial_price_quote_id' => $quote->id,
        ])->save();
        $this->accountAt($this->place, '102')->forceFill(['commercial_price_quote_id' => $quote->id])->save();
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        foreach ([$quote->name_snapshot, '2×50GB'] as $term) {
            $this->getJson('/api/accounts/starlink-accounts?search='.rawurlencode($term))
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('items.0.account_number', '100')
                ->assertJsonPath('items.0.package_label', $quote->name_snapshot);
        }

        $csv = $this->get('/api/accounts/starlink-accounts-export?format=csv&search='.rawurlencode($quote->name_snapshot))
            ->assertOk()->streamedContent();
        $this->assertSame(1, substr_count($csv, $quote->name_snapshot));
        foreach (['101', '102', '200'] as $excluded) {
            $this->assertStringNotContainsString('"'.$excluded.'"', $csv);
        }
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $binary = pack('N*', 0).pack('N*', $counter);
        $hash = hash_hmac('sha1', $binary, $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function accountAt(DistributionPlace $place, string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account;
    }

    private function grantScope(User $user, string $column, int $id): void
    {
        $this->withdrawGlobalAccountVisibility($user);

        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now()])->save();
    }
}
