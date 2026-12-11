<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * «رقم الكتاب» in the New Activation wizard, on the production path (the
 * activation workflow and the entity-bound router on).
 *
 * Asked only where the destination's Classification turned it on, after the
 * customer's name and before the priority; optional — «لا يوجد كتاب» tapped or
 * typed is an answer; and stored as one of three states, the value as the text
 * it was typed as.
 */
final class NewActivationBookNumberTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '840200';

    private const SERIAL = 'M1HT12345678';

    private Classification $classification;

    private Entity $north;

    private DistributionPlace $place;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = new Entity;
        $this->north->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->north->id, 'name' => 'مدرسة الزهور'])->save();
        // A second place, so the router asks which one rather than choosing
        // the only one itself — the walk below answers every question it asks.
        (new DistributionPlace)->forceFill(['entity_id' => $this->north->id, 'name' => 'مخزن الشمال'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $this->north = $this->north->fresh();
        $this->place = $this->place->fresh();

        $user = User::factory()->create(['email' => 'supervisor@book.test']);
        $user->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR, 'telegram_chat_id' => self::CHAT, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'classification_id' => $this->classification->id, 'granted_at' => now()])->save();
        $row = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id, 'name' => 'مشرف', 'telegram_id' => self::CHAT, 'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    public function test_a_classification_that_does_not_ask_it_never_shows_the_question(): void
    {
        $this->walkToTheName();

        $this->assertSame('ask_priority', $this->conversation()->step);
        $this->telegram->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'رقم الكتاب'));

        $this->finish();
        $this->assertStored(BookNumber::NOT_ASKED, null);
    }

    public function test_without_the_question_the_counter_runs_to_five_and_ends_at_the_priority(): void
    {
        $this->walkToTheName();

        $this->assertCounter('(1/5)', 'Serial Number');
        $this->assertCounter('(4/5)', 'الاسم');
        $this->assertCounter('(5/5)', 'أولوية');
        $this->telegram->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, '/6)'));
    }

    public function test_with_the_question_the_counter_runs_to_six_and_never_ends_early(): void
    {
        $this->enable();
        $this->walkToTheName();
        $this->say('00012/A-26');

        $this->assertCounter('(1/6)', 'Serial Number');
        $this->assertCounter('(4/6)', 'الاسم');
        $this->assertCounter('(5/6)', 'رقم الكتاب');
        $this->assertCounter('(6/6)', 'أولوية');
        // Never «5/5» with a question still to come.
        $this->telegram->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, '/5)'));
    }

    public function test_a_typed_reference_is_asked_after_the_name_and_stored_as_text(): void
    {
        $this->enable();
        $this->walkToTheName();

        $this->assertSame('ask_book_number', $this->conversation()->step);
        $this->telegram->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_string($message)
            && str_contains($message, 'رقم الكتاب')
            && is_array($keyboard)
            && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), BookNumber::NONE_LABEL)
            && str_contains(json_encode($keyboard), 'na:book:none'));

        $this->say('00012/A-26');
        $this->assertSame('ask_priority', $this->conversation()->step, 'the priority does not follow the book number');

        $this->finish();
        $this->telegram->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'رقم الكتاب: 00012/A-26'));
        $this->assertStored(BookNumber::PROVIDED, '00012/A-26');
    }

    public function test_the_no_letter_button_answers_and_the_request_goes_on(): void
    {
        $this->enable();
        $this->walkToTheName();

        $this->tap('na:book:none');
        $this->assertSame('ask_priority', $this->conversation()->step);

        $this->finish();
        $this->telegram->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'رقم الكتاب: '.BookNumber::NONE_LABEL));
        $this->assertStored(BookNumber::NONE, null);
    }

    public function test_the_no_letter_words_typed_are_the_same_answer(): void
    {
        $this->enable();
        $this->walkToTheName();

        $this->say(BookNumber::NONE_LABEL);

        $this->finish();
        $this->assertStored(BookNumber::NONE, null);
    }

    public function test_a_value_that_is_not_a_reference_is_asked_again_and_nothing_is_lost(): void
    {
        $this->enable();
        $this->walkToTheName();

        $this->say('=HYPERLINK("x")');
        $this->assertSame('ask_book_number', $this->conversation()->step);
        $this->telegram->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'رقم الكتاب غير مقبول'));

        $this->say('A/204-ب');
        $this->finish();
        $this->assertStored(BookNumber::PROVIDED, 'A/204-ب');
    }

    public function test_a_hash_led_reference_is_a_reference(): void
    {
        $this->enable();
        $this->walkToTheName();

        $this->say('#00127');

        $this->finish();
        $this->assertStored(BookNumber::PROVIDED, '#00127');
    }

    public function test_the_setting_is_decided_when_the_destination_is_resolved(): void
    {
        // Turned on after the conversation started but before its destination
        // was known: the destination's setting at that moment decides.
        $this->say('/جديد');
        $this->say(self::SERIAL);
        $this->enable();
        $this->say((string) $this->north->public_code);
        $this->say((string) $this->place->public_code);
        $this->assertSame('ask_name', $this->conversation()->step);
        $this->assertCounter('(4/6)', 'الاسم');
        $this->say('Ahmad Ali');

        $this->assertSame('ask_book_number', $this->conversation()->step);
    }

    public function test_turned_on_after_the_destination_was_resolved_the_question_is_not_sprung(): void
    {
        $this->say('/جديد');
        $this->say(self::SERIAL);
        $this->say((string) $this->north->public_code);
        $this->say((string) $this->place->public_code);
        $this->assertSame('ask_name', $this->conversation()->step);
        $this->enable();

        $this->say('Ahmad Ali');

        $this->assertSame('ask_priority', $this->conversation()->step);
        $this->assertCounter('(5/5)', 'أولوية');
        $this->finish();
        // The sender is not bounced for a setting changed under them.
        $this->assertStored(BookNumber::NOT_ASKED, null);
    }

    public function test_turned_off_after_it_was_answered_the_answer_is_kept(): void
    {
        $this->enable();
        $this->walkToTheName();
        $this->say('00012/A-26');
        $this->classification->forceFill(['new_activation_book_number_enabled' => false])->save();

        $this->finish();

        $this->assertStored(BookNumber::PROVIDED, '00012/A-26');
    }

    // ---- the review edit ------------------------------------------------------------

    public function test_a_reference_is_corrected_from_the_review_and_nothing_else_moves(): void
    {
        $this->enable();
        $this->walkToTheName();
        $this->say('00012/A-26');
        $this->toTheReview();

        $this->tap('rv:edit_menu');
        $this->telegram->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
            && str_contains(json_encode($keyboard), 'rv:edit:book_number'));
        $this->tap('rv:edit:book_number');
        $this->assertSame('edit_book_number', $this->conversation()->step);
        $this->say('00013/B');

        $attributes = $this->conversation()->collected['attributes'];
        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame('00013/B', $attributes['book_number']);
        $this->assertSame('Ahmad Ali', $attributes['holder_name']);
        $this->assertSame('urgent', $attributes['priority']);
        $this->assertSame('mini', $attributes['device_type']);

        $this->tap('rv:send');
        $this->assertStored(BookNumber::PROVIDED, '00013/B');
    }

    public function test_a_reference_is_changed_to_no_letter_from_the_review(): void
    {
        $this->enable();
        $this->walkToTheName();
        $this->say('00012/A-26');
        $this->toTheReview();

        $this->tap('rv:edit:book_number');
        $this->telegram->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_string($message)
            && str_contains($message, 'رقم الكتاب الجديد')
            && is_array($keyboard) && str_contains(json_encode($keyboard), 'na:book:none'));
        $this->tap('na:book:none');

        $this->assertSame('review', $this->conversation()->step);
        $this->tap('rv:send');
        $this->assertStored(BookNumber::NONE, null);
    }

    public function test_no_letter_is_changed_to_a_reference_from_the_review(): void
    {
        $this->enable();
        $this->walkToTheName();
        $this->tap('na:book:none');
        $this->toTheReview();

        $this->tap('rv:edit:book_number');
        $this->say('=bad');
        $this->assertSame('edit_book_number', $this->conversation()->step);
        $this->telegram->assertRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'رقم الكتاب غير مقبول'));
        $this->say('A/204-ب');

        $this->tap('rv:send');
        $this->assertStored(BookNumber::PROVIDED, 'A/204-ب');
    }

    public function test_a_request_that_was_not_asked_offers_no_book_number_edit(): void
    {
        $this->walkToTheName();
        $this->toTheReview();

        $this->tap('rv:edit_menu');
        $this->telegram->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
            && str_contains(json_encode($keyboard), 'rv:edit:book_number'));
        // The control: the menu was drawn.
        $this->telegram->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
            && str_contains(json_encode($keyboard), 'rv:edit:holder_name'));

        // A forged tap opens nothing: the review stays as it was.
        $before = $this->conversation()->collected;
        $this->tap('rv:edit:book_number');
        $this->assertSame('review', $this->conversation()->step);
        $this->assertSame($before, $this->conversation()->collected);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_editing_the_serial_still_retypes_the_device_and_keeps_the_book_number(): void
    {
        $this->enable();
        $this->walkToTheName();
        $this->say('00012/A-26');
        $this->toTheReview();

        $this->tap('rv:edit:identifier');
        $this->say('4PBA00012345');

        $attributes = $this->conversation()->collected['attributes'];
        $this->assertSame('standard', $attributes['device_type']);
        $this->assertSame('00012/A-26', $attributes['book_number']);
        $this->tap('rv:send');
        $this->assertStored(BookNumber::PROVIDED, '00012/A-26');
    }

    public function test_a_conversation_left_at_the_type_question_moves_on_without_the_book_number(): void
    {
        // Open at the removed device-type question when this shipped: its name
        // came before the type, and both before «رقم الكتاب» existed.
        $this->enable();
        $this->walkToTheName();
        $conversation = $this->conversation();
        $collected = $conversation->collected;
        unset($collected['book_number_applies']);
        $conversation->forceFill(['step' => 'ask_type', 'collected' => $collected])->save();

        $this->tap('na:type:standard');

        $this->assertSame('ask_priority', $this->conversation()->step);
        $this->assertCounter('(5/5)', 'أولوية');
        $this->finish();
        $this->assertStored(BookNumber::NOT_ASKED, null);
        $this->assertSame('mini', IntakeSubmission::query()->latest('id')->firstOrFail()->device_type);
    }

    // ---- helpers ------------------------------------------------------------------

    private function enable(): void
    {
        $this->classification->forceFill(['new_activation_book_number_enabled' => true])->save();
    }

    private function walkToTheName(): void
    {
        $this->say('/جديد');
        $this->say(self::SERIAL);
        $this->say((string) $this->north->public_code);
        $this->say((string) $this->place->public_code);
        $this->assertSame('ask_name', $this->conversation()->step, 'the routing did not end where the walk expects');
        $this->say('Ahmad Ali');
    }

    private function finish(): void
    {
        $this->tap('rq:priority:normal');
        $this->tap('nt:skip');
        $this->assertSame('review', $this->conversation()->step);
        $this->tap('rv:send');
    }

    private function toTheReview(): void
    {
        $this->tap('rq:priority:urgent');
        $this->tap('nt:skip');
        $this->assertSame('review', $this->conversation()->step);
    }

    /** One message carried this counter beside this question. */
    private function assertCounter(string $counter, string $question): void
    {
        $this->telegram->assertRendered(fn ($chat, $message) => is_string($message)
            && str_contains($message, $counter) && str_contains($message, $question));
    }

    private function assertStored(string $status, ?string $value): void
    {
        $submission = IntakeSubmission::query()->latest('id')->firstOrFail();

        $this->assertSame('new_activation', $submission->command);
        $this->assertSame($status, $submission->book_number_status);
        $this->assertSame($value, $submission->book_number);
    }

    private function conversation(): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
    }

    private function say(string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT],
            'text' => $text,
        ]]);
    }

    private function tap(string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => self::CHAT],
            'message' => [
                'message_id' => $this->customerCallbackMessageId(self::CHAT),
                'chat' => ['id' => self::CHAT, 'type' => 'private'],
            ],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]]);
    }
}
