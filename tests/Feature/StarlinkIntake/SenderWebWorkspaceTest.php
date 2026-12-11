<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * «جهتي», «تقديم طلب» and «طلباتي» — the sender's web workspace.
 *
 * The property under test throughout: a sender sees and can act on their own
 * entity and nothing else, and no parameter they send changes that. There is no
 * entity id, classification id or user id in any of these endpoints, so the
 * tests forge the only identifier there is — a place — and check it buys
 * nothing.
 */
final class SenderWebWorkspaceTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    private Classification $mine;

    private Entity $myEntity;

    private Entity $theirEntity;

    private DistributionPlace $myPlace;

    private DistributionPlace $foreignPlace;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $theirs = Classification::create(['name' => 'شركة الفرات']);
        $this->myEntity = $this->entityFor($this->mine, 'المدير محمد');
        $this->theirEntity = $this->entityFor($theirs, 'مدير الفرات');

        $this->myPlace = $this->placeFor($this->myEntity, 'مدرسة الزهور');
        $this->placeFor($this->myEntity, 'مدرسة النور');
        $this->foreignPlace = $this->placeFor($this->theirEntity, 'مركز الفرات');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->myPlace = $this->myPlace->fresh();
        $this->foreignPlace = $this->foreignPlace->fresh();

        $this->sender = $this->linkedSender('700100', $this->myEntity, $this->mine);
    }

    // -- جهتي -------------------------------------------------------------------

    public function test_my_entity_shows_one_entity_and_its_own_places(): void
    {
        $this->loginAs($this->sender);

        $body = $this->getJson('/api/platform/intake/my-entity')->assertOk();

        $this->assertSame('المدير محمد', $body->json('entity.name'));
        $this->assertSame('شركة الشام', $body->json('classification.name'));
        $this->assertSame(
            ['مدرسة الزهور', 'مدرسة النور'],
            array_column((array) $body->json('places'), 'name'),
        );
        $this->assertSame($this->myPlace->public_code, $body->json('places.0.public_code'));
    }

    public function test_my_entity_never_contains_a_foreign_place_or_entity(): void
    {
        $this->loginAs($this->sender);

        $content = $this->getJson('/api/platform/intake/my-entity')->assertOk()->getContent() ?: '';

        foreach (['مركز الفرات', 'مدير الفرات', 'شركة الفرات', (string) $this->foreignPlace->public_code] as $leak) {
            $this->assertStringNotContainsString($leak, $content, "[{$leak}] leaked into جهتي");
        }
    }

    public function test_my_entity_carries_no_account_or_grant_data(): void
    {
        $this->loginAs($this->sender);

        $payload = $this->getJson('/api/platform/intake/my-entity')->assertOk()->json();

        $this->assertSame(['entity', 'classification', 'places', 'capabilities', 'request_types', 'activation_notice'], array_keys($payload));
        $this->assertSame(['id', 'name', 'public_code', 'is_active'], array_keys($payload['places'][0]));
    }

    public function test_a_query_parameter_cannot_widen_my_entity(): void
    {
        $this->loginAs($this->sender);

        foreach ([
            'entity_id='.$this->theirEntity->id,
            'classification_id=99',
            'user_id=1',
            'entity='.$this->theirEntity->id,
        ] as $attempt) {
            $body = $this->getJson('/api/platform/intake/my-entity?'.$attempt)->assertOk();
            $this->assertSame('المدير محمد', $body->json('entity.name'), "[{$attempt}] changed the entity");
            $this->assertCount(2, (array) $body->json('places'));
        }
    }

    public function test_a_broken_sender_identity_gets_a_setup_state(): void
    {
        UserScopeGrant::query()->where('user_id', $this->sender->id)->delete();
        $this->loginAs($this->sender);

        $this->getJson('/api/platform/intake/my-entity')
            ->assertStatus(403)
            ->assertJsonPath('code', 'sender_setup_incomplete');
    }

    public function test_a_non_sender_cannot_reach_the_sender_workspace(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE, User::ROLE_BILLING, User::ROLE_CLASSIFICATION_SUPERVISOR] as $role) {
            $user = User::factory()->create(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN]);
            $this->loginAs($user);

            $this->getJson('/api/platform/intake/my-entity')->assertStatus(403);
        }
    }

    // -- تقديم طلب ---------------------------------------------------------------

    public function test_a_sender_files_a_request_for_its_own_place(): void
    {
        $this->loginAs($this->sender);

        $body = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertCreated();

        $submission = IntakeSubmission::query()->findOrFail($body->json('request.id'));

        // Not sent and not asked: the serial's own type (owner, 2026-10-14).
        $this->assertSame('mini', $submission->device_type);

        $this->assertSame($this->sender->id, $submission->created_by_user_id);
        $this->assertSame($this->mine->id, $submission->classification_id);
        $this->assertSame($this->myEntity->id, $submission->entity_id);
        $this->assertSame($this->myPlace->id, $submission->distribution_place_id);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->status);
    }

    public function test_unmapped_fixed_activation_persists_the_customer_price_selected_at_submission(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        [$plan, $price] = $this->commercialActivationOffer();
        $this->loginAs($this->sender);

        $this->getJson('/api/platform/intake/commercial-plans/new_activation')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('offers.0.plan.id', $plan->id)
            ->assertJsonPath('offers.0.price.id', $price->id)
            ->assertDontSee('cost_minor')
            ->assertDontSee('provider_product_id');

        $response = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'commercial_plan_id' => $plan->id,
            'commercial_price_id' => $price->id,
        ])->assertCreated();

        $submission = IntakeSubmission::query()->findOrFail($response->json('request.id'));
        $snapshot = $submission->payload['commercial_selection'];
        $this->assertSame(11500, $snapshot['sell_price_minor']);
        $this->assertSame('USD', $snapshot['currency']);

        // A later price version cannot re-price a request already filed.
        $price->forceFill(['effective_to' => now()])->save();
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id,
            'currency' => 'USD',
            'minor_unit_exponent' => 2,
            'sell_price_minor' => 13000,
            'cost_minor' => 9000,
            'billing_cycle' => 'monthly',
            'effective_from' => now(),
        ]);
        $this->assertSame(11500, $submission->fresh()->payload['commercial_selection']['sell_price_minor']);

        // A second filing cannot reuse the price that has since been replaced.
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION, 'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345679',
            'commercial_plan_id' => $plan->id, 'commercial_price_id' => $price->id,
        ])->assertUnprocessable()->assertJsonPath('code', 'commercial_plan_unavailable');
        $this->assertDatabaseCount('intake_submissions', 1);

        $projected = $this->getJson('/api/platform/requests')->assertOk()->json('items.0.commercial_selection');
        $this->assertSame('باقة التفعيل', $projected['plan_name_ar']);
        $this->assertSame(11500, $projected['sell_price_minor']);
        $this->assertArrayNotHasKey('cost_minor', $projected);
    }

    public function test_a_hidden_new_activation_plan_is_removed_from_choices_and_rejected_until_shown_again(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        [$plan, $price] = $this->commercialActivationOffer();
        $this->loginAs($this->sender);
        $body = [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION, 'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678', 'commercial_plan_id' => $plan->id,
            'commercial_price_id' => $price->id,
        ];

        $plan->forceFill(['visible_in_new_activation' => false])->save();
        $this->getJson('/api/platform/intake/commercial-plans/new_activation')
            ->assertOk()->assertJsonPath('offers', []);
        $this->postJson('/api/platform/intake/my-requests', $body)
            ->assertUnprocessable()->assertJsonPath('code', 'commercial_plan_unavailable');
        $this->assertSame(0, IntakeSubmission::query()->count());

        $plan->forceFill(['visible_in_new_activation' => true])->save();
        $this->getJson('/api/platform/intake/commercial-plans/new_activation')
            ->assertOk()->assertJsonPath('offers.0.plan.id', $plan->id);
        $this->postJson('/api/platform/intake/my-requests', $body)->assertCreated();
        $this->assertSame(CommercialPlan::STATUS_ACTIVE, $plan->fresh()->status);
        $this->assertSame(11500, $price->fresh()->sell_price_minor);
    }

    public function test_web_new_activation_derives_m1fv_as_mini_without_a_client_type(): void
    {
        $this->loginAs($this->sender);

        $response = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1FV01061750TRK',
            'priority' => 'normal',
        ])->assertCreated();

        $submission = IntakeSubmission::query()->findOrFail($response->json('request.id'));
        $this->assertSame('M1FV01061750TRK', $submission->identifier_value);
        $this->assertSame('mini', $submission->device_type);
    }

    public function test_a_data_block_activation_files_the_configuration_with_its_frozen_quote(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        [$plan, $configuration] = $this->dataBlockActivationOffer();
        $this->loginAs($this->sender);

        $listing = $this->getJson('/api/platform/intake/commercial-plans/new_activation')
            ->assertOk()
            ->assertJsonPath('configurations.0.configuration.id', $configuration->id)
            ->assertJsonPath('configurations.0.configuration.name_ar', 'أولوية محلية — 2×50GB + 1×500GB')
            ->assertJsonPath('configurations.0.price.sell_price_minor', 18000)
            ->assertDontSee('components')
            ->assertDontSee('cost_minor');

        $response = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'commercial_plan_id' => $plan->id,
            'commercial_configuration_id' => $configuration->id,
            'commercial_pricing_token' => $listing->json('configurations.0.price.pricing_token'),
        ])->assertCreated();

        $selection = IntakeSubmission::query()->findOrFail($response->json('request.id'))->payload['commercial_selection'];
        $quote = CommercialPriceQuote::query()->findOrFail($selection['quote_id']);
        $this->assertSame([18000, 'USD', $configuration->id], [$quote->final_sell_price_minor, $quote->currency, $quote->commercial_plan_configuration_id]);
        $this->assertSame([18000, null, [50 => 2, 500 => 1]], [$selection['sell_price_minor'], $selection['price_id'], $selection['block_quantities']]);

        // A later price cannot re-price a request already filed.
        $this->blockPrice($plan, 50, '35.00', 'USD', Carbon::now()->addSecond());
        $this->travel(2)->seconds();
        $this->assertSame(18000, $quote->fresh()->final_sell_price_minor);

        $projected = $this->getJson('/api/platform/requests')->assertOk()->json('items.0.commercial_selection');
        $this->assertSame('أولوية محلية — 2×50GB + 1×500GB', $projected['plan_name_ar']);
        $this->assertSame(18000, $projected['sell_price_minor']);
    }

    public function test_a_forged_or_stale_pricing_token_files_nothing(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        [$plan, $configuration] = $this->dataBlockActivationOffer();
        $this->loginAs($this->sender);
        $shown = $this->getJson('/api/platform/intake/commercial-plans/new_activation')->json('configurations.0.price.pricing_token');
        $file = fn (string $token, string $serial) => $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => $serial,
            'commercial_plan_id' => $plan->id,
            'commercial_configuration_id' => $configuration->id,
            'commercial_pricing_token' => $token,
        ]);

        $file(str_repeat('a', 64), 'M1HT12345678')->assertStatus(422)->assertJsonPath('code', 'commercial_plan_unavailable');

        // The price moved after the requester saw it: the old token is refused,
        // never filed at the new figure.
        $this->blockPrice($plan, 500, '120.00', 'USD', Carbon::now()->addSecond());
        $this->travel(2)->seconds();
        $file($shown, 'M1HT12345679')->assertStatus(422)->assertJsonPath('code', 'commercial_plan_unavailable');

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertSame(0, CommercialPriceQuote::query()->count());

        // Control: the token for the price as it stands now files.
        $current = $this->getJson('/api/platform/intake/commercial-plans/new_activation')->json('configurations.0.price.pricing_token');
        $file($current, 'M1HT12345680')->assertCreated();
        $this->assertSame(20000, CommercialPriceQuote::query()->sole()->final_sell_price_minor);
    }

    public function test_a_client_cannot_name_a_price_or_a_quote(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        [$plan, $configuration] = $this->dataBlockActivationOffer();
        $this->loginAs($this->sender);
        $token = $this->getJson('/api/platform/intake/commercial-plans/new_activation')->json('configurations.0.price.pricing_token');
        $base = [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'commercial_plan_id' => $plan->id,
            'commercial_configuration_id' => $configuration->id,
            'commercial_pricing_token' => $token,
        ];

        foreach ([
            ['sell_price_minor' => 100],
            ['commercial_sell_price_minor' => 100],
            ['commercial_selection' => ['sell_price_minor' => 100]],
            ['commercial_price_quote_id' => 1],
            ['commercial_price_id' => (int) $plan->prices()->value('id')],
        ] as $forged) {
            $this->postJson('/api/platform/intake/my-requests', $base + $forged)
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error');
        }
        $missingToken = $base;
        unset($missingToken['commercial_pricing_token']);
        $this->postJson('/api/platform/intake/my-requests', $missingToken)->assertStatus(422)->assertJsonPath('code', 'validation_error');
        $this->assertSame(0, IntakeSubmission::query()->count());

        // Control: the same request without the forged keys files.
        $this->postJson('/api/platform/intake/my-requests', $base)->assertCreated();
    }

    public function test_a_configuration_choice_is_refused_while_the_catalog_is_off(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        [$plan, $configuration] = $this->dataBlockActivationOffer();
        $this->loginAs($this->sender);
        $token = $this->getJson('/api/platform/intake/commercial-plans/new_activation')->json('configurations.0.price.pricing_token');
        config()->set('accounts.dynamic_plans_enabled', false);

        $this->getJson('/api/platform/intake/commercial-plans/new_activation')
            ->assertOk()->assertExactJson(['enabled' => false, 'offers' => [], 'configurations' => []]);
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'commercial_plan_id' => $plan->id,
            'commercial_configuration_id' => $configuration->id,
            'commercial_pricing_token' => $token,
        ])->assertStatus(422)->assertJsonPath('code', 'commercial_plan_unavailable');
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_dynamic_plan_change_catalog_is_enabled_but_requires_a_supported_account_number(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->loginAs($this->sender);

        // The response also lists data-block configurations (2026-10-30), and
        // without an account number it offers none of either kind.
        $this->getJson('/api/platform/intake/commercial-plans/plan_change')
            ->assertOk()
            ->assertExactJson(['enabled' => true, 'offers' => [], 'configurations' => []]);
    }

    /**
     * The web form does not choose the device type either (owner, 2026-10-14).
     *
     * The server reads it from the serial; a client naming one is refused by
     * name and nothing is filed — never quietly overridden, so a form still
     * asking cannot let somebody believe their choice counted.
     */
    public function test_the_device_type_is_the_serials_and_a_client_cannot_name_one(): void
    {
        $this->loginAs($this->sender);
        $request = [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ];

        $this->postJson('/api/platform/intake/my-requests', $request + [
            'identifier_value' => '4PBA00012345', 'device_type' => 'standard',
        ])->assertStatus(422)->assertJsonPath('code', 'server_selects_device_type');
        $this->assertSame(0, IntakeSubmission::query()->count());

        $body = $this->postJson('/api/platform/intake/my-requests', $request + ['identifier_value' => '4PBA00012345'])
            ->assertCreated();
        $this->assertSame('standard', IntakeSubmission::query()->findOrFail($body->json('request.id'))->device_type);
    }

    public function test_a_serial_that_only_starts_like_a_family_is_still_refused_on_the_web(): void
    {
        $this->loginAs($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HX12345678',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertStatus(422);

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_every_request_type_uses_the_existing_lifecycle(): void
    {
        $this->loginAs($this->sender);

        foreach (['new_activation'] as $index => $type) {
            $body = $this->postJson('/api/platform/intake/my-requests', [
                'type' => $type,
                'activation_notice_version' => NewActivationNotice::VERSION,
                'public_code' => $this->myPlace->public_code,
                'identifier_value' => sprintf('4PBA%08d', $index),
                'priority' => 'normal',
                'problem' => $type === 'fault' ? 'لا يوجد اتصال' : null,
            ])->assertCreated();

            $submission = IntakeSubmission::query()->findOrFail($body->json('request.id'));
            $this->assertSame($type, $submission->command);
            $this->assertContains($submission->status, IntakeSubmission::STATUSES);
            $this->assertContains($submission->approval_status, IntakeSubmission::APPROVAL_STATUSES);
        }
    }

    public function test_a_forged_foreign_place_is_refused_without_saying_why(): void
    {
        $this->loginAs($this->sender);

        $byId = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'distribution_place_id' => $this->foreignPlace->id,
            'identifier_value' => 'M1HT12345678',
        ])->assertStatus(422);

        $byCode = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->foreignPlace->public_code,
            'identifier_value' => '4PBA00000038',
        ])->assertStatus(422);

        $unknown = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => 'B29RHT',
            'identifier_value' => '4PBA00000039',
        ])->assertStatus(422);

        // All three answer identically: a real foreign place, a real foreign
        // code and an invented code are the same event as far as the caller
        // can tell.
        $this->assertSame($unknown->json(), $byId->json());
        $this->assertSame($unknown->json(), $byCode->json());
        $this->assertSame('place_unavailable', $unknown->json('code'));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_forged_field_with_no_parameter_is_ignored(): void
    {
        $this->loginAs($this->sender);

        $body = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            // None of these have a parameter. They are dropped by validation
            // and, even if they were not, none of them is read.
            // (`classification_id` was in this list. It has a parameter now —
            // see `test_a_forged_classification_is_refused_rather_than_ignored`.)
            'created_by_user_id' => 1,
            'owner_operator_id' => 42,
            'status' => 'done',
            'approval_status' => 'approved',
        ])->assertCreated();

        $submission = IntakeSubmission::query()->findOrFail($body->json('request.id'));

        $this->assertSame($this->mine->id, $submission->classification_id);
        $this->assertSame($this->myEntity->id, $submission->entity_id);
        $this->assertSame($this->sender->id, $submission->created_by_user_id);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->status);
    }

    public function test_a_forged_entity_is_refused_rather_than_ignored(): void
    {
        /*
         * `entity_id` used to have no parameter, so sending somebody else's was
         * noise: it was dropped and the request was filed against the sender's
         * own branch. It has one now, because a Place may serve several
         * branches and the id is the only thing that says which one a request
         * is for.
         *
         * So the rule changed, and it changed in the safe direction. A branch
         * the sender does not hold is **refused**, not quietly replaced with
         * one they do — a substitution would file a real request somewhere the
         * caller did not ask for and report success.
         *
         * The refusal is the same `place_unavailable` every other bad
         * destination gets, so the response does not confirm that the id names
         * a real branch.
         */
        $this->loginAs($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'entity_id' => $this->theirEntity->id,
        ])->assertStatus(422)->assertJsonPath('code', 'place_unavailable');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_forged_classification_is_refused_rather_than_ignored(): void
    {
        /*
         * `classification_id` used to have no parameter and was dropped, like
         * `entity_id` before it. It has one now: an Operator who serves several
         * Classifications chooses one before the branch (owner, 2026-10-21),
         * and the form sends that answer. It is a narrowing — the branch must
         * be inside it — so the rule moved the same safe way `entity_id`'s
         * did: one that does not contain the branch is refused, with the
         * answer every bad destination gets, and never ignored or obeyed. A
         * Sender is never asked, and sending one buys nothing.
         */
        $this->loginAs($this->sender);

        foreach ([(int) $this->theirEntity->classification_id, 999] as $forged) {
            $this->postJson('/api/platform/intake/my-requests', [
                'type' => 'new_activation',
                'activation_notice_version' => NewActivationNotice::VERSION,
                'public_code' => $this->myPlace->public_code,
                'identifier_value' => 'M1HT12345678',
                'entity_id' => $this->myEntity->id,
                'classification_id' => $forged,
            ])->assertStatus(422)->assertJsonPath('code', 'place_unavailable');
        }
        $this->assertSame(0, IntakeSubmission::query()->count());

        // The control: the branch's own Classification files as it always did.
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'entity_id' => $this->myEntity->id,
            'classification_id' => $this->mine->id,
        ])->assertCreated();
    }

    public function test_the_senders_own_branch_may_be_named_explicitly(): void
    {
        // The other half: naming a branch they do hold is the ordinary case,
        // and it has to work or the form the plural page posts would be
        // refused for everybody.
        $this->loginAs($this->sender);

        $body = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
            'entity_id' => $this->myEntity->id,
        ])->assertCreated();

        $submission = IntakeSubmission::query()->findOrFail($body->json('request.id'));

        $this->assertSame($this->myEntity->id, $submission->entity_id);
    }

    public function test_a_disabled_sender_cannot_file(): void
    {
        $this->loginAs($this->sender);
        $this->sender->forceFill(['disabled_at' => now()])->save();

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
        ])->assertStatus(403);

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_inactive_compatibility_row_cannot_file(): void
    {
        IntakeSender::query()->where('user_id', $this->sender->id)->update(['is_active' => false]);
        $this->loginAs($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
        ])->assertStatus(403);
    }

    public function test_filing_is_refused_while_the_rollout_is_off(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', false);
        $this->loginAs($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
        ])->assertStatus(503)->assertJsonPath('code', 'entity_bound_disabled');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_broken_branch_elsewhere_does_not_refuse_a_healthy_one(): void
    {
        /*
         * This asserted a 503, and that was the defect.
         *
         * An active place with no code fails the estate audit and always will.
         * It is in another branch, this sender cannot see it, and the branch
         * they are filing for has a coded place — so the request is filed. The
         * estate-wide read is what turned one unfinished row into an outage.
         */
        $orphanEntity = $this->entityFor($this->mine, 'فرع بلا رمز');
        $this->placeFor($orphanEntity, 'بدون رمز');
        $this->loginAs($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
        ])->assertStatus(201);

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    /**
     * The other half — and its boundary moved (owner, 2026-10-20).
     *
     * The sender's own branch has nothing serving it any more. That used to
     * refuse the request as temporarily unavailable (`entity_bound_not_ready`,
     * 503): a branch with no selectable Place was an estate fault. A Place is
     * optional metadata now, so the branch files with no Place; only the Place
     * they named — whose relationship was retired — is refused, as a Place they
     * may not use, never as an outage.
     */
    public function test_a_branch_with_no_selectable_place_files_without_one(): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->myEntity->id)
            ->update(['is_active' => false]);
        $this->loginAs($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
        ])->assertStatus(422)->assertJsonPath('code', 'place_unavailable');
        $this->assertSame(0, IntakeSubmission::query()->count());

        $id = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'identifier_value' => 'M1HT12345678',
        ])->assertCreated()->json('request.id');

        $submission = IntakeSubmission::query()->findOrFail($id);
        $this->assertSame($this->myEntity->id, $submission->entity_id);
        $this->assertNull($submission->distribution_place_id);
    }

    public function test_a_replayed_submission_produces_one_request(): void
    {
        $this->loginAs($this->sender);
        $payload = [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => 'M1HT12345678',
        ];

        $this->postJson('/api/platform/intake/my-requests', $payload)->assertCreated();
        // The same form submitted twice: the duplicate guard sees the open
        // request for the same device and refuses the second.
        $this->postJson('/api/platform/intake/my-requests', $payload)->assertStatus(422)
            ->assertJsonPath('code', 'duplicate_open_request');

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_new_activation_requires_current_notice_acceptance_without_writing_a_request(): void
    {
        $this->loginAs($this->sender);
        $payload = ['type' => 'new_activation', 'public_code' => $this->myPlace->public_code, 'identifier_value' => 'M1HT12345678'];
        foreach ([null, 'old-version'] as $version) {
            // The SPA tells this refusal apart by exactly this code and key
            // (`refusesActivationNotice()`) and asks for a reload.
            $this->postJson('/api/platform/intake/my-requests', $payload + ($version === null ? [] : ['activation_notice_version' => $version]))
                ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors('activation_notice_version');
        }
        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->postJson('/api/platform/intake/my-requests', $payload + ['activation_notice_version' => NewActivationNotice::VERSION])->assertCreated();
        $receipt = IntakeSubmission::query()->sole()->payload['activation_notice_consent'];
        $this->assertSame(NewActivationNotice::VERSION, $receipt['version']);
        $this->assertSame($this->sender->id, $receipt['user_id']);
        $this->assertSame('web', $receipt['source']);
        $this->assertNotEmpty($receipt['accepted_at']);
    }

    // -- طلباتي ------------------------------------------------------------------

    public function test_my_requests_shows_web_and_telegram_requests_together(): void
    {
        $web = $this->fileWebRequest('M1HT12345678');
        $telegram = $this->historicalTelegramRequest($this->sender, '700100');

        $this->loginAs($this->sender);
        $body = $this->getJson('/api/platform/requests')->assertOk();

        $ids = array_column((array) $body->json('items'), 'id');
        $this->assertContains($web, $ids, 'the web request is missing');
        $this->assertContains($telegram, $ids, 'the Telegram request is missing');
        $this->assertSame('sender', $body->json('mode'));
    }

    public function test_a_historical_request_with_no_attribution_still_belongs_to_its_chat(): void
    {
        // The rollout state: `created_by_user_id` is null and ownership is
        // established by the exact chat id, the same evidence the backfill uses.
        $id = $this->historicalTelegramRequest($this->sender, '700100');
        $this->assertNull(IntakeSubmission::query()->findOrFail($id)->created_by_user_id);

        $this->loginAs($this->sender);

        $this->assertContains(
            $id,
            array_column((array) $this->getJson('/api/platform/requests')->assertOk()->json('items'), 'id'),
        );
    }

    public function test_another_senders_requests_are_absent(): void
    {
        $mine = $this->fileWebRequest('M1HT12345678');

        $other = $this->linkedSender('700200', $this->theirEntity, Classification::query()->find($this->theirEntity->classification_id));
        $this->loginAs($other);

        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame([], array_column((array) $body->json('items'), 'id'));
        $this->assertSame(0, $body->json('meta.total'));
        $this->assertNotNull(IntakeSubmission::query()->find($mine));
    }

    public function test_a_sender_with_no_linked_chat_does_not_inherit_other_web_requests(): void
    {
        // Two senders, both with no Telegram chat, both storing `''` in
        // `sender_telegram_id`. Without the empty-string guard each would see
        // the other's requests.
        User::query()->whereKey($this->sender->id)->update(['telegram_chat_id' => null]);
        $mine = $this->fileWebRequest('M1HT12345678');

        $other = $this->linkedSender(null, $this->theirEntity, Classification::query()->find($this->theirEntity->classification_id));
        $this->loginAs($other);

        $this->assertSame([], array_column((array) $this->getJson('/api/platform/requests')->assertOk()->json('items'), 'id'));
        $this->assertNotNull(IntakeSubmission::query()->find($mine));
    }

    public function test_my_requests_offers_no_action_and_leaks_no_internal_identity(): void
    {
        $this->fileWebRequest('M1HT12345678');
        $this->loginAs($this->sender);

        $body = $this->getJson('/api/platform/requests')->assertOk();
        $row = (array) $body->json('items.0');

        $this->assertSame([], $row['capabilities'], 'a sender was offered an action');
        $this->assertSame(['can_view' => true], $body->json('capabilities'));

        foreach ([
            'owner_operator_id', 'sender_telegram_id', 'created_by_user_id', 'note',
            'classification_id', 'entity_id', 'distribution_place_id', 'party_id',
        ] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $row, "[{$forbidden}] reached the sender");
        }
    }

    public function test_my_requests_shows_the_place_the_sender_chose(): void
    {
        $this->fileWebRequest('M1HT12345678');
        $this->loginAs($this->sender);

        $row = (array) $this->getJson('/api/platform/requests')->assertOk()->json('items.0');

        $this->assertSame('مدرسة الزهور', $row['distribution_place']);
        $this->assertSame($this->myPlace->public_code, $row['distribution_place_public_code']);
    }

    // -- helpers -----------------------------------------------------------------

    private function fileWebRequest(string $identifier): int
    {
        $this->loginAs($this->sender);

        return (int) $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'new_activation',
            'activation_notice_version' => NewActivationNotice::VERSION,
            'public_code' => $this->myPlace->public_code,
            'identifier_value' => $identifier,
            'priority' => 'normal',
        ])->assertCreated()->json('request.id');
    }

    /** @return array{CommercialPlan,CommercialPlanPrice} */
    private function commercialActivationOffer(): array
    {
        $plan = CommercialPlan::forceCreate([
            'key' => 'activation-test', 'name_ar' => 'باقة التفعيل', 'status' => CommercialPlan::STATUS_ACTIVE,
            'visible_in_new_activation' => true,
        ]);
        // Manual supplier fulfillment does not require a provider SKU mapping.
        $this->assertDatabaseCount('commercial_plan_provider_map', 0);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 8200, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);

        return [$plan, $price];
    }

    /** @return array{CommercialPlan,CommercialPlanConfiguration} */
    private function dataBlockActivationOffer(): array
    {
        $plan = $this->dataBlockPlan();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $this->blockPrice($plan, 500, '100.00');

        return [$plan, $this->publishedConfiguration($plan, [50 => 2, 500 => 1])];
    }

    /** A request as it exists before the attribution backfill: chat id only. */
    private function historicalTelegramRequest(User $owner, string $chatId): int
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'command' => 'fault',
            'reference' => 'REF-'.$chatId,
            'identifier_type' => 'serial',
            'identifier_value' => 'ut-legacy-'.$chatId,
            'sender_telegram_id' => $chatId,
            'sender_label' => 'مرسل',
            'classification_id' => $this->mine->id,
            'entity_id' => $this->myEntity->id,
            'distribution_place_id' => $this->myPlace->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ])->save();

        DB::table('intake_submissions')->where('id', $submission->id)->update(['created_by_user_id' => null]);

        return (int) $submission->id;
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function linkedSender(?string $chatId, Entity $entity, ?Classification $classification): User
    {
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => $chatId,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();

        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => $chatId ?? ('web-'.$user->id),
            'label' => 'مرسل',
            'classification_id' => $classification?->id,
            'entity_id' => $entity->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $user->fresh();
    }

    private function loginAs(User $user): void
    {
        app('auth')->forgetGuards();
        // Re-read before deciding: a helper may be called twice for the same
        // person, and the in-memory copy would not know they enrolled.
        $fresh = User::query()->findOrFail($user->getKey());
        if (! app(TwoFactorService::class)->isEnrolled($fresh)) {
            $svc = app(TwoFactorService::class);
            $payload = $svc->beginSetup($fresh);
            $svc->confirmSetup($fresh, $this->totpCodeFor($payload['secret']));
            $fresh->refresh();
        }
        $this->actingAs($fresh);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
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
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
