<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Commands\NewActivationCommand;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

final class NewActivationCommandTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.activation_workflow.enabled', true);
    }

    private function cmd(): NewActivationCommand
    {
        return $this->app->make(NewActivationCommand::class);
    }

    public function test_the_hierarchy_walk_no_longer_runs(): void
    {
        /*
         * The walk is gone. It used to preselect the sender's only
         * classification and then offer a list of entity names — which put the
         * name of every branch they could reach into Telegram, in a menu.
         *
         * What replaces it needs a sender linked to a platform user, because
         * the code it asks for is resolved against that user's own grants. This
         * fixture's sender has no link, so the answer here is a refusal — and
         * the assertion is that it is the *routing* refusal rather than the
         * hierarchy step, which is the behaviour change worth pinning.
         *
         * `EntityBoundTelegramIntakeTest` covers the linked sender reaching the
         * code prompt; `intake:verify-platform-identities` is what stops an
         * unlinked sender existing in production.
         */
        $this->hierarchy();
        $c = new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]);
        $r = $this->cmd()->handleAnswer($c, 'M1HT12345678');

        $this->assertNotSame('ask_hierarchy_entity', $r->nextStep, 'the legacy hierarchy walk is back');
        $this->assertNotSame('ask_hierarchy_classification', $r->nextStep);
    }

    public function test_no_hierarchy_name_is_offered_at_all(): void
    {
        /*
         * Stronger than the rule it replaces. It used to check that a foreign
         * classification's entity was not offered — true, and beside the point
         * once no name is offered to anybody.
         *
         * Both the sender's own branch and a foreign one are planted, so this
         * fails whether a leak comes from the wrong scope or the right one.
         */
        [$classification, $entity, $place] = $this->hierarchy();
        $other = Classification::create(['name' => 'tasnif akhar']);
        $otherEntity = new Entity;
        $otherEntity->forceFill(['classification_id' => $other->id, 'name' => 'jiha ukhra'])->save();

        $c = new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]);
        $r = $this->cmd()->handleAnswer($c, 'M1HT12345678');

        foreach ([$classification->name, $entity->name, $place->name, 'tasnif akhar', 'jiha ukhra'] as $name) {
            $this->assertStringNotContainsString($name, (string) $r->message, "[{$name}] was offered");
        }
    }

    public function test_a_sender_with_no_classification_cannot_start_a_structured_request(): void
    {
        $this->hierarchy();
        // The sender is what carries the classification now, so that is what
        // gets cleared. Nulling the retired party link would prove nothing.
        IntakeSender::query()->update(['classification_id' => null]);

        $c = new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]);
        $r = $this->cmd()->handleAnswer($c, 'M1HT12345678');

        $this->assertTrue($r->failed);
        // The routing path words this as an incomplete sender account rather
        // than a missing classification — the sender can get that fixed, and
        // naming the hierarchy in the refusal would defeat the point.
        $this->assertStringNotContainsString('tasnif', (string) $r->message);
    }

    public function test_a_classification_outside_the_party_link_is_refused_at_the_final_step(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $foreign = Classification::create(['name' => 'tasnif ajnabi']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $foreign->id, 'name' => 'jiha ajnabiya'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'makan ajnabi'])->save();

        // A hand-built conversation carrying a consistent but unauthorised
        // triple must not get through the final check.
        $c = new IntakeConversation([
            'step' => 'ask_priority', 'telegram_id' => '700',
            'collected' => [
                'identifier_type' => 'serial',
                'identifier_value' => 'M1HT12345678',
                'holder_name' => 'Ahmad Ali',
                'device_type' => 'mini',
                'classification_id' => $foreign->id,
                'entity_id' => $foreignEntity->id,
                'distribution_place_id' => $foreignPlace->id,
            ],
        ]);
        $r = $this->cmd()->handleAnswer($c, 'critical');

        $this->assertTrue($r->failed);
        $this->assertFalse($r->finished);
    }

    public function test_entity_and_place_are_chosen_by_number_from_their_parent(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();

        $c = new IntakeConversation([
            'step' => 'ask_hierarchy_entity', 'telegram_id' => '700',
            'collected' => ['classification_id' => $classification->id],
        ]);
        $r = $this->cmd()->handleAnswer($c, '1');
        $this->assertFalse($r->failed);
        $this->assertSame('ask_hierarchy_place', $r->nextStep);
        $this->assertSame($entity->id, $r->patch['entity_id']);

        $c = new IntakeConversation([
            'step' => 'ask_hierarchy_place', 'telegram_id' => '700',
            'collected' => ['classification_id' => $classification->id, 'entity_id' => $entity->id],
        ]);
        $r = $this->cmd()->handleAnswer($c, '1');
        $this->assertSame('ask_name', $r->nextStep);
        $this->assertSame($place->id, $r->patch['distribution_place_id']);
    }

    public function test_an_entity_may_be_chosen_by_typing_its_name(): void
    {
        [$classification, $entity] = $this->hierarchy();
        $c = new IntakeConversation([
            'step' => 'ask_hierarchy_entity', 'telegram_id' => '700',
            'collected' => ['classification_id' => $classification->id],
        ]);

        $r = $this->cmd()->handleAnswer($c, $entity->name);

        $this->assertSame($entity->id, $r->patch['entity_id']);
    }

    public function test_an_unknown_choice_is_refused_rather_than_guessed(): void
    {
        [$classification] = $this->hierarchy();
        $c = new IntakeConversation([
            'step' => 'ask_hierarchy_entity', 'telegram_id' => '700',
            'collected' => ['classification_id' => $classification->id],
        ]);

        $r = $this->cmd()->handleAnswer($c, 'not-a-real-entity');

        $this->assertTrue($r->failed);
        $this->assertSame(1, Entity::query()->count(), 'the bot must never create master data');
    }

    public function test_inactive_records_are_not_offered(): void
    {
        [, $entity] = $this->hierarchy();
        $entity->forceFill(['is_active' => false])->save();

        $c = new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]);
        $r = $this->cmd()->handleAnswer($c, 'M1HT12345678');

        // The branch has no selectable entity, so the sender is told to ask an
        // admin - the bot never creates one.
        $this->assertTrue($r->failed);
    }

    public function test_bad_identifier_fails_with_message_and_no_advance(): void
    {
        $c = new IntakeConversation(['step' => 'ask_identifier', 'collected' => []]);
        $r = $this->cmd()->handleAnswer($c, 'nope');
        $this->assertTrue($r->failed);
        $this->assertNotSame('', $r->message);
    }

    public function test_dynamic_activation_bot_lists_an_unmapped_fixed_offer_and_keeps_the_requesters_selection(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $plan = CommercialPlan::forceCreate([
            'key' => 'telegram-test', 'name_ar' => 'باقة تيليغرام', 'status' => CommercialPlan::STATUS_ACTIVE,
            'visible_in_new_activation' => true,
        ]);
        // Manual supplier fulfillment does not require a provider SKU mapping.
        $this->assertDatabaseCount('commercial_plan_provider_map', 0);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 8000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);

        $first = $this->cmd()->handleAnswer(
            new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]),
            'M1HT12345678',
        );

        $this->assertSame('ask_commercial_plan', $first->nextStep);
        // The plan is a button with its name only; the price has left the
        // chooser — it is frozen at filing and shown back on the review screen.
        $this->assertStringNotContainsString('115.00', $first->message);
        $this->assertStringNotContainsString('USD', $first->message);
        // Nor does it explain how the price is computed or kept (owner,
        // 2026-11-14): the requester picks a plan; the filing still freezes it.
        $this->assertSame("اختر الباقة المطلوبة للتفعيل من الأزرار أدناه.\nللإلغاء أرسل /الغاء.", $first->message);
        $this->assertSame('باقة تيليغرام', $first->keyboard[0][0]['text']);
        $this->assertSame('cp:plan:1', $first->keyboard[0][0]['callback_data']);
        $this->assertStringNotContainsString('USD', $first->keyboard[0][0]['text']);
        $this->assertArrayNotHasKey('cost_minor', $first->patch['commercial_plan_options'][0]);

        // The plan was visible when this screen was drawn, then hidden in the
        // catalog before the sender tapped its old button. The callback must
        // refresh the chooser and refuse to start a request with that offer.
        $plan->forceFill(['visible_in_new_activation' => false])->save();
        $stale = $this->cmd()->handleAnswer(
            new IntakeConversation([
                'step' => 'ask_commercial_plan', 'telegram_id' => '700',
                'collected' => $first->patch,
            ]),
            '1',
        );
        $this->assertFalse($stale->failed);
        $this->assertSame('ask_commercial_plan', $stale->nextStep);
        $this->assertArrayNotHasKey('commercial_plan_id', $stale->patch);
        $this->assertSame([], $stale->patch['commercial_plan_options']);

        // Re-showing the same plan makes it available to a fresh selection.
        $plan->forceFill(['visible_in_new_activation' => true])->save();
        $refreshed = $this->cmd()->handleAnswer(
            new IntakeConversation([
                'step' => 'ask_commercial_plan', 'telegram_id' => '700',
                'collected' => $stale->patch + [
                    'identifier_type' => $first->patch['identifier_type'],
                    'identifier_value' => $first->patch['identifier_value'],
                ],
            ]),
            '1',
        );
        $reopened = $this->cmd()->handleAnswer(
            new IntakeConversation([
                'step' => 'ask_commercial_plan', 'telegram_id' => '700',
                'collected' => $refreshed->patch + [
                    'identifier_type' => $first->patch['identifier_type'],
                    'identifier_value' => $first->patch['identifier_value'],
                ],
            ]),
            '1',
        );
        $this->assertSame($plan->id, $reopened->patch['commercial_plan_id']);

        $picked = $this->cmd()->handleAnswer(
            new IntakeConversation([
                'step' => 'ask_commercial_plan', 'telegram_id' => '700',
                'collected' => $first->patch,
            ]),
            '1',
        );

        $this->assertSame($plan->id, $picked->patch['commercial_plan_id']);
        $this->assertSame($price->id, $picked->patch['commercial_price_id']);
    }

    /**
     * The name is followed by the priority. It was followed by the device-type
     * question until the owner removed it (2026-10-14): the type is the
     * serial's, decided at the identifier step.
     */
    public function test_the_bot_lists_a_data_block_configuration_at_its_final_price_and_keeps_its_ids_and_token(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $plan = $this->dataBlockPlan();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $this->blockPrice($plan, 500, '100.00');
        $configuration = $this->publishedConfiguration($plan, [50 => 2, 500 => 1]);

        $first = $this->cmd()->handleAnswer(
            new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]),
            'M1HT12345678',
        );

        $this->assertSame('ask_commercial_plan', $first->nextStep);
        // Button caption is the configuration name only — its blocks, not its price.
        $this->assertSame('أولوية محلية — 2×50GB + 1×500GB', $first->keyboard[0][0]['text']);
        $this->assertStringNotContainsString('USD', $first->keyboard[0][0]['text']);
        $this->assertStringNotContainsString('180.00', $first->message);
        $option = $first->patch['commercial_plan_options'][0];
        $this->assertSame(['name_ar', 'plan_id', 'configuration_id', 'pricing_token', 'preview'], array_keys($option));

        $picked = $this->cmd()->handleAnswer(
            new IntakeConversation(['step' => 'ask_commercial_plan', 'telegram_id' => '700', 'collected' => $first->patch]),
            '1',
        );

        $this->assertSame($plan->id, $picked->patch['commercial_plan_id']);
        $this->assertSame($configuration->id, $picked->patch['commercial_configuration_id']);
        $this->assertSame($option['pricing_token'], $picked->patch['commercial_pricing_token']);
        $this->assertArrayNotHasKey('commercial_price_id', $picked->patch);
        $this->assertSame('أولوية محلية — 2×50GB + 1×500GB — 180.00 USD', $picked->patch['commercial_plan_preview']);
    }

    /** @return list<array<string,mixed>> Nine actual offers, like a long catalog. */
    private function nineOptions(): array
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        $this->createNineOffers();
        $result = $this->cmd()->handleAnswer(
            new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]),
            'M1HT12345678',
        );

        return $result->patch['commercial_plan_options'];
    }

    private function createNineOffers(): array
    {
        $plans = [];
        for ($i = 1; $i <= 9; $i++) {
            $plan = CommercialPlan::forceCreate([
                'key' => "synthetic-position-{$i}", 'name_ar' => "باقة {$i}", 'status' => CommercialPlan::STATUS_ACTIVE,
                'visible_in_new_activation' => true, 'sort_order' => $i,
            ]);
            $price = CommercialPlanPrice::create([
                'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
                'sell_price_minor' => 1000, 'cost_minor' => 700, 'billing_cycle' => 'monthly',
                'effective_from' => now()->subMinute(),
            ]);
            $plans[] = [$plan, $price];
        }

        return $plans;
    }

    public function test_a_pager_tap_redraws_the_plan_list_without_choosing_or_advancing(): void
    {
        // A page tap is navigation, not an answer: it must redraw the same
        // question at the next page and select nothing.
        $c = new IntakeConversation([
            'step' => 'ask_commercial_plan', 'telegram_id' => '700',
            'collected' => [
                'identifier_type' => 'serial_number', 'identifier_value' => 'M1HT12345678',
                'commercial_plan_options' => $this->nineOptions(), 'commercial_plan_page' => 0,
            ],
        ]);

        $r = $this->cmd()->handleAnswer($c, 'cp:page:1');

        $this->assertFalse($r->failed);
        $this->assertSame('ask_commercial_plan', $r->nextStep);
        $this->assertArrayNotHasKey('commercial_plan_id', $r->patch, 'a page tap selected a plan');
        $this->assertSame(1, $r->patch['commercial_plan_page']);
        // Page two draws the ninth plan at its absolute position.
        $this->assertSame('باقة 9', $r->keyboard[0][0]['text']);
        $this->assertSame('cp:plan:9', $r->keyboard[0][0]['callback_data']);
    }

    public function test_a_plan_button_selects_the_option_at_its_absolute_position(): void
    {
        // The ninth plan's button carries position 9 (`cp:plan:9` hands "9" to
        // the handler). Use actual catalog offers so this also exercises the
        // live visibility check used for a real callback.
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $plans = [];
        for ($i = 1; $i <= 9; $i++) {
            $plan = CommercialPlan::forceCreate([
                'key' => "position-{$i}", 'name_ar' => "باقة {$i}", 'status' => CommercialPlan::STATUS_ACTIVE,
                'visible_in_new_activation' => true, 'sort_order' => $i,
            ]);
            $price = CommercialPlanPrice::create([
                'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
                'sell_price_minor' => 1000, 'cost_minor' => 700, 'billing_cycle' => 'monthly',
                'effective_from' => now()->subMinute(),
            ]);
            $plans[] = [$plan, $price];
        }
        $first = $this->cmd()->handleAnswer(
            new IntakeConversation(['step' => 'ask_identifier', 'telegram_id' => '700', 'collected' => []]),
            'M1HT12345678',
        );

        $picked = $this->cmd()->handleAnswer(
            new IntakeConversation(['step' => 'ask_commercial_plan', 'telegram_id' => '700', 'collected' => $first->patch]),
            '9',
        );

        $this->assertSame($plans[8][0]->id, $picked->patch['commercial_plan_id']);
        $this->assertSame($plans[8][1]->id, $picked->patch['commercial_price_id']);
    }

    public function test_a_wrong_number_on_the_first_page_refuses_and_redraws_that_page(): void
    {
        // A mistaken number does not strand the sender on a bare text error: the
        // refusal carries the SAME page's buttons so the choices are in front of
        // them again. On page one that is the first plan at cp:plan:1.
        $c = new IntakeConversation([
            'step' => 'ask_commercial_plan', 'telegram_id' => '700',
            'collected' => [
                'identifier_type' => 'serial_number', 'identifier_value' => 'M1HT12345678',
                'commercial_plan_options' => $this->nineOptions(), 'commercial_plan_page' => 0,
            ],
        ]);

        $r = $this->cmd()->handleAnswer($c, '10');

        $this->assertTrue($r->failed);
        $this->assertArrayNotHasKey('commercial_plan_id', $r->patch);
        $this->assertSame('باقة 1', $r->keyboard[0][0]['text']);
        $this->assertSame('cp:plan:1', $r->keyboard[0][0]['callback_data']);
        // Nine plans ⇒ the pager is drawn as the last row, pointing to page two.
        $pager = $r->keyboard[array_key_last($r->keyboard)];
        $this->assertSame('cp:page:1', $pager[array_key_last($pager)]['callback_data']);
    }

    public function test_a_wrong_number_on_the_second_page_refuses_and_redraws_that_page(): void
    {
        // Same refusal, but the sender had paged forward: the redraw must keep
        // them on page two (the ninth plan at cp:plan:9), not reset to page one.
        $c = new IntakeConversation([
            'step' => 'ask_commercial_plan', 'telegram_id' => '700',
            'collected' => [
                'identifier_type' => 'serial_number', 'identifier_value' => 'M1HT12345678',
                'commercial_plan_options' => $this->nineOptions(), 'commercial_plan_page' => 1,
            ],
        ]);

        $r = $this->cmd()->handleAnswer($c, '0');

        $this->assertTrue($r->failed);
        $this->assertArrayNotHasKey('commercial_plan_id', $r->patch);
        $this->assertSame('باقة 9', $r->keyboard[0][0]['text']);
        $this->assertSame('cp:plan:9', $r->keyboard[0][0]['callback_data']);
    }

    public function test_a_valid_number_after_a_refusal_still_selects(): void
    {
        // The refusal changed no state, so a correct number next lands normally.
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $c = new IntakeConversation([
            'step' => 'ask_commercial_plan', 'telegram_id' => '700',
            'collected' => [
                'identifier_type' => 'serial_number', 'identifier_value' => 'M1HT12345678',
                'commercial_plan_options' => $this->nineOptions(), 'commercial_plan_page' => 1,
            ],
        ]);

        $picked = $this->cmd()->handleAnswer($c, '9');

        $this->assertFalse($picked->failed);
        $this->assertSame(9, $picked->patch['commercial_plan_id']);
    }

    public function test_the_review_repeats_the_chosen_plan_and_price_instead_of_a_dash(): void
    {
        $messages = app(IntakeMessageCatalog::class);

        $review = $messages->reviewFor('new_activation', [
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'Ahmad Ali', 'priority' => 'normal',
            'device_type' => 'mini', 'commercial_plan_preview' => 'أولوية محلية — 2×50GB + 1×500GB — 180.00 USD',
        ]);
        $this->assertStringContainsString('الباقة: أولوية محلية — 2×50GB + 1×500GB — 180.00 USD', $review);

        // Control: a legacy request still reads its package words.
        $legacy = $messages->reviewFor('new_activation', [
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'Ahmad Ali', 'priority' => 'normal',
            'device_type' => 'mini', 'package' => '100gb',
        ]);
        $this->assertStringNotContainsString('USD', $legacy);
        $this->assertStringContainsString('الباقة: باقة 100 GB', $legacy);
    }

    public function test_name_step_asks_device_type_without_package(): void
    {
        $c = new IntakeConversation(['step' => 'ask_name', 'collected' => []]);
        $r = $this->cmd()->handleAnswer($c, 'Ahmad Ali');

        $this->assertFalse($r->failed);
        $this->assertSame('ask_priority', $r->nextStep);
        $this->assertSame('Ahmad Ali', $r->patch['holder_name']);
        $this->assertArrayNotHasKey('device_type', $r->patch);
    }

    /**
     * A conversation left at the removed question moves on, typed by its serial.
     *
     * This was the type step itself. Only a conversation open when the
     * question was removed can still be at `ask_type`; whatever it answers —
     * here the WRONG type for an M1HT serial — it is decided from the serial
     * and sent on to the priority, rather than stuck at a question nobody asks.
     */
    public function test_type_step_asks_priority(): void
    {
        $c = new IntakeConversation([
            'step' => 'ask_type',
            'collected' => [
                'identifier_type' => 'serial',
                'identifier_value' => 'M1HT12345678',
                'entity' => 'جهة الاختبار',
                'distribution_place' => 'مستودع دمشق',
                'holder_name' => 'Ahmad Ali',
            ],
        ]);
        $r = $this->cmd()->handleAnswer($c, 'ستاندارد');

        $this->assertFalse($r->finished);
        $this->assertSame('ask_priority', $r->nextStep);
        // The answer is dropped, not stored: the type is the serial's when the
        // request is assembled.
        $this->assertArrayNotHasKey('device_type', $r->patch);
    }

    public function test_priority_step_marks_finished_and_builds_attributes(): void
    {
        $c = new IntakeConversation([
            'step' => 'ask_priority',
            'telegram_id' => '700',
            'collected' => [
                'identifier_type' => 'serial',
                'identifier_value' => 'M1HT12345678',
                'entity' => 'جهة الاختبار',
                'distribution_place' => 'مستودع دمشق',
                'holder_name' => 'Ahmad Ali',
                'device_type' => 'mini',
            ] + $this->hierarchyIds(),
        ]);
        $r = $this->cmd()->handleAnswer($c, 'critical');

        $this->assertTrue($r->finished);
        $this->assertNotNull($r->attributes['classification_id']);
        $this->assertNotNull($r->attributes['entity_id']);
        $this->assertNotNull($r->attributes['distribution_place_id']);
        $this->assertSame('mini', $r->attributes['device_type']);
        $this->assertSame('critical', $r->attributes['priority']);
        $this->assertSame('Ahmad Ali', $r->attributes['holder_name']);
        $this->assertSame('جهة الاختبار', $r->attributes['entity']);
        $this->assertSame('مستودع دمشق', $r->attributes['distribution_place']);
        $this->assertSame('new_activation', $r->attributes['command']);
        $this->assertSame([], $r->attributes['payload']);
    }

    /**
     * A conversation that answered the removed question finishes with the
     * serial's type, not its answer.
     *
     * Only one opened before the question was removed can carry an answer —
     * here the wrong one for an M1HT serial, or none at all. The request is
     * assembled from the serial either way.
     */
    public function test_a_stored_answer_never_outranks_the_serials_type(): void
    {
        foreach (['standard', null] as $stored) {
            $c = new IntakeConversation([
                'step' => 'ask_priority',
                'telegram_id' => '700',
                'collected' => array_filter([
                    'identifier_type' => 'serial',
                    'identifier_value' => 'M1HT12345678',
                    'entity' => 'جهة الاختبار',
                    'distribution_place' => 'مستودع دمشق',
                    'holder_name' => 'Ahmad Ali',
                    'device_type' => $stored,
                ], fn ($value) => $value !== null) + $this->hierarchyIds(),
            ]);

            $r = $this->cmd()->handleAnswer($c, 'normal');

            $this->assertTrue($r->finished);
            $this->assertSame('mini', $r->attributes['device_type'], 'stored: '.var_export($stored, true));
        }
    }

    public function test_disabled_workflow_preserves_legacy_active_conversation(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $c = new IntakeConversation([
            'step' => 'ask_priority',
            'collected' => [
                'identifier_type' => 'serial',
                'identifier_value' => 'M1HT12345678',
                'holder_name' => 'Ahmad Ali',
                'device_type' => 'mini',
            ],
        ]);
        $r = $this->cmd()->handleAnswer($c, 'normal');

        $this->assertFalse($r->failed);
        $this->assertTrue($r->finished);
        $this->assertNull($r->attributes['customer_party']);
    }

    /** @return array{0:Classification,1:Entity,2:DistributionPlace} */
    private function hierarchy(): array
    {
        $classification = Classification::query()->first() ?? Classification::create(['name' => 'tasnif']);
        // A sender may only file under its party's linked classification, so the
        // fixture has to establish that link for the wizard to open at all.
        $party = IntakeParty::query()->first() ?? IntakeParty::create(['name' => 'jihat istiqbal']);
        if ($party->classification_id === null) {
            $party->forceFill(['classification_id' => $classification->id])->save();
        }
        if (IntakeSender::query()->where('telegram_id', '700')->doesntExist()) {
            IntakeSender::create([
                'telegram_id' => '700', 'label' => 'mursil',
                'classification_id' => $this->classificationFor($party), 'is_active' => true,
            ]);
        }
        $entity = Entity::query()->where('classification_id', $classification->id)->first();
        if ($entity === null) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => 'jiha'])->save();
        }
        $place = DistributionPlace::query()->where('entity_id', $entity->id)->first();
        if ($place === null) {
            $place = new DistributionPlace;
            $place->forceFill(['entity_id' => $entity->id, 'name' => 'makan'])->save();
        }

        return [$classification, $entity, $place];
    }

    /** @return array<string,int> */
    private function hierarchyIds(): array
    {
        [$classification, $entity, $place] = $this->hierarchy();

        return [
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ];
    }
}
