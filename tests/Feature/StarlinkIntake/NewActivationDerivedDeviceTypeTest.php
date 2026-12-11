<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\ActivationSnapshot;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Every confirmed family derives its type from `SerialNumber::deviceType()`;
 * M1FV and M1HT are Mini, while 4PBA remains Standard.
 */
final class NewActivationDerivedDeviceTypeTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '500';

    protected function setUp(): void
    {
        parent::setUp();

        IntakeSender::create(['telegram_id' => self::CHAT, 'label' => 'Partner', 'is_active' => true]);
    }

    public function test_a_4pba_serial_is_filed_as_standard_without_being_asked(): void
    {
        $tg = $this->fakeIntakeTelegram();

        $this->walkToTheReview('4PBA00012345');

        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'ستاندارد'));
        // Four questions now that the type is not one of them — serial,
        // party, name and priority on this (workflow-off) path. The counter
        // used to stop at the name, «(3/3)», with the priority still to come;
        // it now counts the priority as the last question it is.
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, '(1/4)'));
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, '(3/4)') && str_contains($message, 'الاسم'));
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, '(4/4)') && str_contains($message, 'أولوية'));
        $tg->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'نوع الجهاز؟'));

        $this->tap('rv:send');
        $this->assertSame('standard', IntakeSubmission::query()->firstOrFail()->device_type);
    }

    public function test_a_serial_that_only_starts_like_a_family_is_refused_as_before(): void
    {
        $tg = $this->fakeIntakeTelegram();

        // An `M` — even `M1H` — is not a Mini: the grammar decides first, and
        // this fails it exactly as an invalid serial always has.
        $this->say('/جديد');
        $this->say('M1HX12345678');

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => self::CHAT, 'step' => 'ask_identifier']);
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'Serial Number غير صحيح'));
        $this->assertSame([], IntakeConversation::query()->firstOrFail()->collected);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_an_m1fv_serial_with_a_digit_in_its_suffix_is_accepted_and_filed_as_mini(): void
    {
        // The shape a real request was refused on (2026-11-14): its label
        // ends `…D9D`, and the bot answered that the serial was invalid.
        $tg = $this->fakeIntakeTelegram();
        $this->walkToTheReview('M1FV00012345D9D');
        $tg->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'Serial Number غير صحيح'));

        $this->tap('rv:send');
        $submission = IntakeSubmission::query()->firstOrFail();
        $this->assertSame(['M1FV00012345D9D', 'mini'], [$submission->identifier_value, $submission->device_type]);
    }

    public function test_the_serial_question_and_its_refusal_name_every_family_the_grammar_accepts(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->say('/جديد');
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'أرسل Serial Number')
            && collect(SerialNumber::EXAMPLES)->every(fn (string $example): bool => str_contains($message, $example)));

        $this->say('M1HX12345678');
        $families = 'يبدأ بـ '.implode(' أو ', array_map(static fn (string $family): string => "\u{200E}".$family, SerialNumber::FAMILIES));
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'Serial Number غير صحيح')
            && str_contains($message, $families) && str_contains($message, 'لازمة مع'));
    }

    public function test_a_bare_serial_of_any_family_is_answered_as_a_lookup_that_found_nothing(): void
    {
        // Outside a wizard, a token shaped like a serial that matches nothing
        // gets the not-found reply, not the teaching menu — for every family.
        $tg = $this->fakeIntakeTelegram();
        $catalog = app(IntakeMessageCatalog::class);
        foreach ([...array_values(SerialNumber::EXAMPLES), 'M1FV00012345D9D'] as $serial) {
            $this->say($serial);
            $this->assertSame($catalog->inquiryNothingFound(), $tg->lastRendered(self::CHAT)->text, $serial);
        }
        // Control: ordinary text (not a greeting, which is welcomed) keeps the menu.
        $this->say('ما هذا الشيء');
        $this->assertSame($catalog->unknown(), $tg->lastRendered(self::CHAT)->text);
    }

    public function test_m1fv_format_is_accepted_and_automatically_typed_as_mini(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->say('/جديد');
        $this->say('m1fv01061750trk');

        $this->assertSame('ask_customer_party', $this->conversation()->step);
        $this->assertSame('M1FV01061750TRK', $this->conversation()->collected['identifier_value']);
        $this->assertSame('mini', $this->conversation()->collected['device_type']);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => (is_string($message) && str_contains($message, 'اختر نوع الجهاز')) || (is_array($keyboard) && str_contains(json_encode($keyboard), 'na:type:')));

        $this->say('جهة العميل');
        $this->say('Ahmad Ali');
        $this->tap('rq:priority:normal');
        $this->tap('nt:skip');
        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame('mini', $this->conversation()->collected['attributes']['device_type']);

        $this->tap('rv:send');
        $submission = IntakeSubmission::query()->firstOrFail();
        $this->assertSame('M1FV01061750TRK', $submission->identifier_value);
        $this->assertSame('mini', $submission->device_type);
    }

    public function test_an_existing_m1fv_type_question_ignores_a_stale_standard_button_and_continues_as_mini(): void
    {
        $this->fakeIntakeTelegram();
        $this->say('/جديد');
        $this->say('M1FV01061750TRK');

        // Simulate a persisted conversation from the short release that asked
        // the requester to choose a type before proceeding.
        $conversation = $this->conversation();
        $conversation->forceFill([
            'step' => 'ask_device_type',
            'collected' => ['identifier_type' => 'serial', 'identifier_value' => 'M1FV01061750TRK', 'device_type' => 'standard'],
        ])->save();

        $this->tap('na:type:standard');

        $conversation = $this->conversation();
        $this->assertSame('ask_customer_party', $conversation->step);
        $this->assertSame('mini', $conversation->collected['device_type']);
    }

    public function test_m1fv_type_choice_keeps_dynamic_commercial_plan_buttons_in_the_bot(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $plan = CommercialPlan::forceCreate([
            'key' => 'm1fv-commercial', 'name_ar' => 'Unlimited',
            'status' => CommercialPlan::STATUS_ACTIVE, 'is_unlimited' => true,
            'visible_in_new_activation' => true,
        ]);
        CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 8000, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);
        $tg = $this->fakeIntakeTelegram();

        $this->say('/جديد');
        $this->say('M1FV01061750TRK');

        $conversation = $this->conversation();
        $this->assertSame('ask_commercial_plan', $conversation->step);
        $this->assertSame('mini', $conversation->collected['device_type']);
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
            && str_contains(json_encode($keyboard), 'cp:plan:1'));

        // Hide the offer after the keyboard was rendered. Its callback must
        // refresh the chooser and cannot continue with the hidden offer.
        $plan->forceFill(['visible_in_new_activation' => false])->save();
        $this->tap('cp:plan:1');
        $conversation = $this->conversation();
        $this->assertSame('ask_commercial_plan', $conversation->step);
        $this->assertArrayNotHasKey('commercial_plan_id', $conversation->collected);
        $this->assertSame([], $conversation->collected['commercial_plan_options']);

        // Re-enabling restores the offer to a newly started request.
        $plan->forceFill(['visible_in_new_activation' => true])->save();
        // The now-empty conversation needs one refresh to store the restored
        // catalog in its state before a choice can resolve against it.
        $this->say('1');
        $this->assertSame('ask_commercial_plan', $this->conversation()->step);
        $this->assertSame($plan->id, $this->conversation()->collected['commercial_plan_options'][0]['plan_id']);
        $this->tap('cp:plan:1');
        $this->assertSame('ask_customer_party', $this->conversation()->step);
        $this->assertSame('mini', $this->conversation()->collected['device_type']);
        $this->assertSame($plan->id, $this->conversation()->collected['commercial_plan_id']);
    }

    public function test_an_invalid_answer_refreshes_changed_plan_choices_and_keeps_buttons_bound_to_the_new_order(): void
    {
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $plans = [];
        for ($i = 1; $i <= 3; $i++) {
            $plan = CommercialPlan::forceCreate([
                'key' => "callback-plan-{$i}", 'name_ar' => "باقة {$i}",
                'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_new_activation' => true,
                'sort_order' => $i,
            ]);
            CommercialPlanPrice::create([
                'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
                'sell_price_minor' => 1000 * $i, 'cost_minor' => 700 * $i, 'billing_cycle' => 'monthly',
                'effective_from' => now()->subMinute(),
            ]);
            $plans[] = $plan;
        }

        $this->fakeIntakeTelegram();
        $this->say('/جديد');
        $this->say('M1HT12345678');
        $before = $this->conversation();
        $this->assertSame(array_map(static fn (CommercialPlan $plan): int => $plan->id, $plans), array_column($before->collected['commercial_plan_options'], 'plan_id'));

        // Hiding A shifts the positions of B and C. A malformed answer must
        // refresh both the stored options and the rendered callbacks together.
        $plans[0]->forceFill(['visible_in_new_activation' => false])->save();
        $this->say('ليس رقماً');
        $after = $this->conversation();
        $this->assertSame('ask_commercial_plan', $after->step);
        $this->assertGreaterThan($before->state_version, $after->state_version);
        $this->assertSame([$plans[1]->id, $plans[2]->id], array_column($after->collected['commercial_plan_options'], 'plan_id'));

        // The visible second button is C in the new keyboard and must resolve
        // to C in the atomically refreshed state, not old position 2 (B).
        $this->tap('cp:plan:2');
        $this->assertSame($plans[2]->id, $this->conversation()->collected['commercial_plan_id']);
        $this->assertSame('ask_customer_party', $this->conversation()->step);
    }

    public function test_editing_the_serial_from_the_review_retypes_the_device(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->walkToTheReview('M1HT12345678');

        $this->tap('rv:edit:identifier');
        $this->say('4PBA00012345');

        // The latest review is the one the edit produced.
        $this->assertSame('standard', $this->conversation()->collected['attributes']['device_type']);
        $tg->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, '4PBA00012345') && str_contains($message, 'ستاندارد'));

        $this->tap('rv:send');
        $this->assertSame('standard', IntakeSubmission::query()->firstOrFail()->device_type);
    }

    public function test_editing_a_reviewed_serial_to_m1fv_retypes_it_as_mini(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->walkToTheReview('M1HT12345678');
        $this->tap('rv:edit:identifier');

        // A malformed M1FV value keeps the original generic invalid-edit path.
        $this->say('M1FV12345678');
        $tg->assertRendered(fn ($chat, $message) => is_string($message)
            && str_contains($message, 'القيمة غير صالحة')
            && str_contains($message, '/الغاء'));
        $this->assertSame('edit_identifier', $this->conversation()->step);

        // The confirmed family derives Mini during an in-place review edit.
        $this->say('M1FV01061750TRK');
        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame('M1FV01061750TRK', $this->conversation()->collected['attributes']['identifier_value']);
        $this->assertSame('mini', $this->conversation()->collected['attributes']['device_type']);

        $this->tap('rv:send');
        $this->assertSame('M1FV01061750TRK', IntakeSubmission::query()->firstOrFail()->identifier_value);
        $this->assertSame('mini', IntakeSubmission::query()->firstOrFail()->device_type);
    }

    public function test_the_review_offers_no_device_type_edit(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->walkToTheReview('M1HT12345678');

        $this->tap('rv:edit_menu');
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
            && str_contains(json_encode($keyboard), 'rv:edit:device_type'), 'the edit menu still offers the device type');
        // The control: the menu was drawn, with the fields that stay editable.
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
            && str_contains(json_encode($keyboard), 'rv:edit:identifier'));

        // A stale button from an old menu opens nothing.
        $this->tap('rv:edit:device_type');
        $this->assertSame('review', $this->conversation()->step);
    }

    /**
     * A conversation open at the old question when this shipped.
     *
     * Its serial is already validated; the tap on a type button — here the
     * WRONG one for an M1HT serial — moves it on to the priority, typed by the
     * serial, with the priority buttons in front of the sender.
     */
    public function test_a_conversation_left_at_the_type_question_moves_on(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->say('/جديد');
        $this->say('M1HT12345678');
        $this->say('جهة العميل');
        $this->say('Ahmad Ali');
        $this->asIfAtTheRemovedQuestion('ask_type');

        $this->tap('na:type:standard');

        $this->assertSame('ask_priority', $this->conversation()->step);
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_string($message)
            && str_contains($message, 'أولوية')
            && is_array($keyboard)
            && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'عاجل جداً'));

        $this->tap('rq:priority:normal');
        $this->tap('nt:skip');
        $this->tap('rv:send');
        $this->assertSame('mini', IntakeSubmission::query()->firstOrFail()->device_type);
    }

    public function test_a_conversation_left_at_the_type_edit_returns_to_its_review(): void
    {
        $tg = $this->fakeIntakeTelegram();
        $this->walkToTheReview('M1HT12345678');
        $attributes = $this->conversation()->collected['attributes'];
        $this->conversation()->forceFill([
            'step' => 'edit_device_type',
            'collected' => ['attributes' => ['device_type' => 'standard'] + $attributes, 'note_resolved' => true],
        ])->save();

        $this->say('ستاندارد');

        $conversation = $this->conversation();
        $this->assertSame('review', $conversation->step);
        $this->assertSame('mini', $conversation->collected['attributes']['device_type'], 'the answer, not the serial, decided the type');
    }

    /**
     * A request filed before the question was removed keeps its recorded type.
     *
     * It was approved with the type its sender chose, and activating it reads
     * that — a later rule does not quietly re-type a persisted request.
     */
    public function test_a_persisted_request_activates_with_the_type_it_was_filed_with(): void
    {
        $classification = Classification::create(['name' => 'تصنيف']);
        $submission = IntakeSubmission::create([
            'reference' => 'OLDTYPE1', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'Ahmad Ali', 'entity' => 'جهة',
            'distribution_place' => 'مستودع', 'sender_telegram_id' => self::CHAT, 'status' => 'pending',
            'device_type' => 'standard', 'priority' => 'normal', 'classification_id' => $classification->id,
        ]);
        $submission->forceFill(['party_name_snapshot' => 'تصنيف'])->save();

        $snapshot = ActivationSnapshot::fromSubmission($submission->fresh(), ActivationPackage::from('unlimited'), app(IntakeValidator::class));

        $this->assertSame(DeviceType::Standard, $snapshot->deviceType);
    }

    // ---- helpers ------------------------------------------------------------------

    private function walkToTheReview(string $serial): void
    {
        $this->say('/جديد');
        $this->say($serial);
        $this->say('جهة العميل');
        $this->say('Ahmad Ali');
        $this->tap('rq:priority:normal');
        $this->tap('nt:skip');
        $this->assertSame('review', $this->conversation()->step);
    }

    private function asIfAtTheRemovedQuestion(string $step): void
    {
        $conversation = $this->conversation();
        $collected = $conversation->collected;
        unset($collected['device_type']);
        $conversation->forceFill(['step' => $step, 'collected' => $collected])->save();
    }

    private function conversation(): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
    }

    private function say(string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'username' => 'u'],
            'text' => $text,
        ]]);
    }

    private function tap(string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1, 99999),
            'from' => ['id' => self::CHAT],
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private']],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]]);
    }
}
