<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeRequestOffer;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\IntakeSubmissionForwardingService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class IntakeBotServiceTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    /** @return array<string,mixed> */
    private function update(string $chatId, string $text): array
    {
        return ['message' => [
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'username' => 'u'],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function callbackPayload(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq1',
            'from' => ['id' => $chatId],
            'message' => ['chat' => ['id' => $chatId, 'type' => 'private']],
            'data' => $this->customerCallback($chatId, $data),
        ]];
    }

    public function test_full_new_activation_happy_path_persists_pending_approval(): void
    {
        config()->set('starlink_intake.threads.new_activation', '42');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);

        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/جديد'));
        $svc->handle($this->update('500', 'M1HT12345678'));
        $svc->handle($this->update('500', 'جهة الاختبار'));
        $svc->handle($this->update('500', 'Ahmad Ali'));
        $svc->handle($this->update('500', 'ميني'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $this->assertSame(0, IntakeSubmission::count(), 'Review must happen before creation.');
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertDatabaseHas('intake_submissions', [
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'customer_party' => 'جهة الاختبار',
            'device_type' => 'mini',
            'status' => 'pending',
            'sender_telegram_id' => '500',
        ]);
        $submission = IntakeSubmission::first();
        $this->assertNull($submission->forwarded_at);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNotNull($submission->approval_requested_at);
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);

        // This sender has no Classification, so no group could receive it
        // either way; the approval gate itself is held by
        // test_group_party_submission_routes_to_group_and_stores_party_snapshot,
        // whose Classification HAS a group. Until 2026-09-25 this line asserted
        // silence in the retired STARLINK_INTAKE_CHAT_ID group.
        $tg->assertNotRendered(fn ($chat) => str_starts_with((string) $chat, '-'));
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'بانتظار موافقة'))
            ->once();
    }

    public function test_group_party_submission_routes_to_group_and_stores_party_snapshot(): void
    {
        config()->set('starlink_intake.threads.new_activation', '42');
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-100777', 'thread_new_activation' => 77]);
        $party = IntakeParty::create(['name' => 'جهة', 'group_id' => $group->id]);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/جديد'));
        $svc->handle($this->update('500', 'M1HT12345678'));
        $svc->handle($this->update('500', 'جهة الاختبار'));
        $svc->handle($this->update('500', 'Ahmad Ali'));
        $svc->handle($this->update('500', 'ميني'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame($this->classificationFor($party), $submission->classification_id);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->forwarded_at);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null) => $chat === '-100777' && $thread === 77);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'رقم الطلب')
                && ! str_contains($message, $group->name)
                && ! str_contains($message, '-100777'))
            ->once();
    }

    /**
     * Was: the first active Operator of the pivot became the owner. With two
     * eligible Operators nobody is picked now (owner, 2026-10-22): the request
     * is filed with no owner and offered to both, to claim. The legacy party
     * operator is still not consulted.
     */
    public function test_new_submission_with_two_operators_is_filed_unowned_and_offered_to_both(): void
    {
        $first = $this->operator('700');
        $second = $this->operator('701');
        $legacy = $this->operator('702');
        $party = IntakeParty::create(['name' => 'جهة', 'operator_id' => $legacy->id]);
        $this->assignOperators($party, [$first->id, $second->id]);
        $this->linkedSender('500', ['M500'], $this->classificationFor($party));
        $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame($this->classificationFor($party), $submission->classification_id);
        $this->assertNull($submission->owner_operator_id);
        $this->assertSame(
            [$first->id, $second->id],
            IntakeRequestOffer::query()->where('submission_id', $submission->id)->orderBy('operator_id')->pluck('operator_id')->map(fn ($id): int => (int) $id)->all(),
        );
    }

    public function test_new_submission_owner_is_the_single_assigned_operator(): void
    {
        // There is no per-classification fallback operator column any more: the
        // pivot is the assignment. Migration 000006 turned every legacy value
        // into a pivot row, so this is the shape production has.
        $legacy = $this->operator('700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $legacy->id);
        $this->linkedSender('500', ['M500'], $this->classificationFor($party));
        $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertSame($legacy->id, IntakeSubmission::firstOrFail()->owner_operator_id);
    }

    public function test_help_menu_button_starts_new_activation_flow(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/help'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'جديد')
                && str_contains($message, 'عطل')
                && str_contains($message, 'كلمة المرور')
                && str_contains($message, 'رقم الطلب')
                && ! str_contains($message, 'دعم')
                && ! str_contains($message, 'تواصل مع الدعم')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard), 'menu:new')
                && ! str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'تواصل مع الدعم')
                && ! str_contains(json_encode($keyboard), 'menu:support'))
            ->once();

        $svc->handle($this->callbackPayload('500', 'menu:new'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'command' => 'new_activation', 'step' => 'ask_identifier']);
    }

    public function test_support_words_are_not_a_flow_and_problem_words_start_fault(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', 'دعم'));
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'لم أفهم')
                && ! str_contains($message, 'دعم'))
            ->once();

        $svc->handle($this->update('500', 'تواصل مع الدعم'));
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);

        $svc->handle($this->update('500', 'عندي مشكلة'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'command' => 'fault', 'step' => 'ask_identifier']);
    }

    /**
     * The device type is never asked; the review shows the exact serial
     * family's type. M1HT is a Mini, so the name goes straight to the next
     * question and no type button is drawn.
     */
    public function test_new_activation_package_and_device_type_buttons_store_values(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', '/جديد'));
        $svc->handle($this->update('500', 'M1HT12345678'));
        $svc->handle($this->update('500', 'جهة العميل'));
        $svc->handle($this->update('500', 'Ahmad Ali'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'step' => 'ask_priority']);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => is_array($keyboard)
                && str_contains(json_encode($keyboard), 'na:type:'), 'the device-type buttons were drawn');
        $tg->assertNotRendered(fn ($chat, $message) => is_string($message) && str_contains($message, 'نوع الجهاز؟'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'أولوية')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'عاجل جداً'))
            ->once();
        $svc->handle($this->callbackPayload('500', 'rq:priority:critical'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'بانتظار اختيار المشرف')
                && str_contains($message, 'ميني')
                && str_contains($message, 'عاجل جداً'))
            ->once();
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame('mini', $submission->device_type);
        $this->assertSame('critical', $submission->priority);
        $this->assertSame(['activation_notice_consent'], array_keys($submission->payload));
        $this->assertSame(NewActivationNotice::VERSION, $submission->payload['activation_notice_consent']['version']);
    }

    public function test_group_message_has_copy_buttons_for_available_fields(): void
    {
        config()->set('starlink_intake.threads.new_activation', '42');
        $classification = Classification::create(['name' => 'تصنيف النسخ']);
        $this->giveGroup($classification, '-100555');
        $tg = $this->fakeIntakeTelegram();
        $submission = IntakeSubmission::create([
            'reference' => 'COPY2345', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'Ahmad Ali',
            'sender_telegram_id' => '500', 'status' => 'pending', 'device_type' => 'mini',
            'payload' => ['package' => 'unlimited'], 'classification_id' => $classification->id,
        ]);

        $this->app->make(IntakeSubmissionForwardingService::class)->forward($submission);

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '-100555'
                && is_string($message)
                && str_contains($message, 'الباقة المفتوحة')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'copy_text')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'نسخ السيريال')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'نسخ الاسم'))
            ->once();
    }

    public function test_review_edit_flow_updates_field_before_creation(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/جديد'));
        $svc->handle($this->update('500', 'M1HT12345678'));
        $svc->handle($this->update('500', 'جهة قديمة'));
        $svc->handle($this->update('500', 'Ahmad Ali'));
        $svc->handle($this->update('500', 'ميني'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'rv:edit:customer_party'));
        $svc->handle($this->update('500', 'جهة جديدة'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertDatabaseHas('intake_submissions', [
            'sender_telegram_id' => '500',
            'customer_party' => 'جهة جديدة',
        ]);
        $this->assertDatabaseMissing('intake_submissions', ['customer_party' => 'جهة قديمة']);
    }

    public function test_cancel_during_wizard_removes_conversation_and_creates_no_submission(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', '/جديد'));
        $svc->handle($this->update('500', '/cancel'));

        $this->assertSame(0, IntakeSubmission::count());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, 'إلغاء الطلب'))
            ->once();
    }

    public function test_cancel_from_review_does_not_create_submission(): void
    {
        $this->linkedSender('500', ['M500']);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->callbackPayload('500', 'rv:cancel'));

        $this->assertSame(0, IntakeSubmission::count());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);
    }

    public function test_duplicate_owned_request_can_be_viewed_then_created_anyway(): void
    {
        $this->linkedSender('500', ['M500']);
        IntakeSubmission::create([
            'reference' => 'DUPA2345', 'command' => 'fault', 'identifier_type' => 'device',
            'identifier_value' => 'M500', 'sender_telegram_id' => '500', 'status' => 'pending',
        ]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/أعطال'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->update('500', 'لا يعمل'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertSame(1, IntakeSubmission::count());
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'step' => 'duplicate']);

        $svc->handle($this->callbackPayload('500', 'dup:status'));
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'تفاصيل الطلب')
                && str_contains($message, 'DUPA2345'))
            ->once();

        $svc->handle($this->callbackPayload('500', 'dup:create'));
        $this->assertSame(2, IntakeSubmission::count());
    }

    public function test_double_tapped_send_callback_creates_only_one_submission(): void
    {
        $this->linkedSender('500', ['M500']);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'm500'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertSame(1, IntakeSubmission::count());
        $this->assertDatabaseHas('intake_submissions', ['identifier_value' => 'M500']);
    }

    public function test_final_status_duplicate_does_not_block_new_request(): void
    {
        $this->linkedSender('500', ['M500']);
        IntakeSubmission::create([
            'reference' => 'DONE2345', 'command' => 'fault', 'identifier_type' => 'device',
            'identifier_value' => 'M500', 'sender_telegram_id' => '500', 'status' => 'done',
        ]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'm500'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertSame(2, IntakeSubmission::count());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500', 'step' => 'duplicate']);
    }

    public function test_duplicate_cancel_does_not_delete_existing_open_request(): void
    {
        $this->linkedSender('500', ['M500']);
        $existing = IntakeSubmission::create([
            'reference' => 'KEEP2345', 'command' => 'fault', 'identifier_type' => 'device',
            'identifier_value' => 'M500', 'sender_telegram_id' => '500', 'status' => 'pending',
        ]);
        $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', '/أعطال'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->update('500', 'لا يعمل'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));
        $svc->handle($this->callbackPayload('500', 'dup:cancel'));

        $this->assertDatabaseHas('intake_submissions', ['id' => $existing->id, 'deleted_at' => null]);
        $this->assertSame(1, IntakeSubmission::count());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);
    }

    public function test_duplicate_owned_by_another_user_does_not_leak_reference(): void
    {
        $this->linkedSender('500', ['M501']);
        IntakeSubmission::create([
            'reference' => 'LEAK2345', 'command' => 'fault', 'identifier_type' => 'device',
            'identifier_value' => 'M501', 'sender_telegram_id' => '501', 'status' => 'pending',
        ]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/أعطال'));
        $svc->handle($this->update('500', 'M501'));
        $svc->handle($this->update('500', 'لا يعمل'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertSame(1, IntakeSubmission::count());
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'لا يمكن عرض تفاصيله')
                && ! str_contains($message, 'LEAK2345'))
            ->once();
    }

    public function test_authorized_invalid_text_replies_without_violation_forward(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->update('500', 'random text'));

        $this->assertSame(0, IntakeSubmission::count());
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, 'لم أفهم'))
            ->once();
        // No group of any kind hears about it. The violations forwarder and
        // its STARLINK_INTAKE_CHAT_ID group were retired on 2026-09-25; this
        // asserted silence in that one group before.
        $tg->assertNotRendered(fn ($chat) => str_starts_with((string) $chat, '-'));
    }

    public function test_unauthorized_sender_gets_no_submission_and_no_violation_forward(): void
    {

        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->update('404', '/جديد'));

        $this->assertSame(0, IntakeSubmission::count());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '404']);

        // No group of any kind hears about it. The violations forwarder and
        // its STARLINK_INTAKE_CHAT_ID group were retired on 2026-09-25; this
        // asserted silence in that one group before.
        $tg->assertNotRendered(fn ($chat) => str_starts_with((string) $chat, '-'));
        $tg->assertNotRendered(fn ($chat) => $chat === '404');
    }

    public function test_fault_flow_persists_device_and_problem_and_forwards(): void
    {
        config()->set('starlink_intake.threads.fault', '55');
        $sender = $this->linkedSender('500', ['600']);
        // The Classification's OWN group. The topic still comes from the
        // configured thread, because the group names no fault topic.
        $this->giveGroup(Classification::findOrFail($sender->classification_id), '-100555');

        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/أعطال'));
        $svc->handle($this->update('500', '600'));
        $svc->handle($this->update('500', 'الجهاز لا يتصل بالشبكة'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:urgent'));
        $this->assertSame(0, IntakeSubmission::count(), 'Review must happen before creation.');
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $row = IntakeSubmission::where('command', 'fault')->first();
        $this->assertNotNull($row);
        $this->assertSame('600', $row->identifier_value);
        $this->assertSame(['problem' => 'الجهاز لا يتصل بالشبكة'], $row->payload);
        $this->assertNull($row->holder_name);
        $this->assertNotNull($row->forwarded_at);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $row->approval_status);

        $tg->assertRendered(fn ($chat, $message, $thread = null, ...$rest) => $chat === '-100555' && is_string($message) && $thread === 55)->once();
    }

    public function test_password_change_is_single_step_and_forwards(): void
    {
        config()->set('starlink_intake.threads.password_change', '66');
        $sender = $this->linkedSender('500', ['M500']);
        $this->giveGroup(Classification::findOrFail($sender->classification_id), '-100555');

        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:low'));
        $this->assertSame(0, IntakeSubmission::count(), 'Review must happen before creation.');
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $row = IntakeSubmission::where('command', 'password_change')->first();
        $this->assertNotNull($row);
        $this->assertSame('M500', $row->identifier_value);
        $this->assertSame([], $row->payload);
        $this->assertSame(IntakeSubmission::APPROVAL_NOT_REQUIRED, $row->approval_status);
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '500']);

        $tg->assertRendered(fn ($chat, $message, $thread = null, ...$rest) => $chat === '-100555' && is_string($message) && $thread === 66)->once();
    }

    public function test_operator_private_notification_has_copy_buttons_and_status_buttons(): void
    {
        $operator = $this->operator('700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);
        $this->linkedSender('500', ['M501'], $this->classificationFor($party));
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'M501'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700'
                && is_string($message)
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'copy_text')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'st:done:'))
            ->once();
    }

    public function test_direct_fault_and_password_creation_notify_owner_operator(): void
    {
        $operator = $this->operator('700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);
        $this->linkedSender('500', ['M500', 'M501'], $this->classificationFor($party));
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', '/أعطال'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->update('500', 'لا يعمل'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));
        $svc->handle($this->update('500', '/تغيير-كلمة-مرور'));
        $svc->handle($this->update('500', 'M501'));
        $svc->handle($this->callbackPayload('500', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('500', 'nt:skip'));
        $svc->handle($this->callbackPayload('500', 'rv:send'));

        $this->assertSame(2, IntakeSubmission::count());
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->twice();
    }

    public function test_invalid_identifier_keeps_conversation_on_same_step(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/جديد'));
        $svc->handle($this->update('500', 'not-valid'));

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'step' => 'ask_identifier']);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_fault_flow_shows_priority_buttons_immediately(): void
    {
        $this->linkedSender('500', ['M500']);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', 'عطل'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->update('500', 'لا يعمل'));

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'step' => 'ask_priority']);
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'ما أولوية الطلب؟')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:critical')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:urgent')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:high')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:normal')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:low'))
            ->once();
    }

    public function test_password_change_flow_shows_priority_buttons_immediately(): void
    {
        $this->linkedSender('500', ['M500']);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', 'كلمة المرور'));
        $svc->handle($this->update('500', 'M500'));

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'step' => 'ask_priority']);
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'ما أولوية الطلب؟')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:critical')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:urgent')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:high')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:normal')
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:low'))
            ->once();
    }

    public function test_priority_step_requires_inline_button(): void
    {
        $this->linkedSender('500', ['M500']);
        $tg = $this->fakeIntakeTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->update('500', '/أعطال'));
        $svc->handle($this->update('500', 'M500'));
        $svc->handle($this->update('500', 'لا يعمل'));
        $svc->handle($this->update('500', 'normal'));

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'step' => 'ask_priority']);
        $this->assertSame(0, IntakeSubmission::count());
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'الأولوية غير معروفة')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'rq:priority:normal'))
            ->once();
    }

    public function test_inquiry_returns_status_for_own_request(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        IntakeSubmission::create([
            'reference' => 'ABCD2345', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500', 'status' => 'done', 'note' => 'تم بنجاح',
        ]);

        $tg = $this->fakeIntakeTelegram();

        // Lowercase reference is normalised to the stored uppercase form.
        $this->app->make(IntakeBotService::class)->handle($this->update('500', '/استعلام abcd2345'));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500' && is_string($m)
                && str_contains($m, 'تم التفعيل') && str_contains($m, 'تم بنجاح'))
            ->once();
    }

    public function test_inquiry_does_not_leak_another_senders_request(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        IntakeSubmission::create([
            'reference' => 'XYZW2345', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '501', 'status' => 'done',
        ]);

        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->update('500', '/استعلام XYZW2345'));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500' && is_string($m) && str_contains($m, 'لا يوجد طلب'))
            ->once();
    }

    public function test_ascii_aliases_work_for_wizard_and_inquiry(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        IntakeSubmission::create([
            'reference' => 'ALIA2345', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500', 'status' => 'done',
        ]);

        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        // /new starts the activation wizard (conversation opened).
        $svc->handle($this->update('500', '/new'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'command' => 'new_activation']);

        // /status is an alias for /استعلام.
        $svc->handle($this->update('500', '/status ALIA2345'));
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500' && is_string($m) && str_contains($m, 'تم التفعيل'))->once();
    }

    public function test_party_supervisor_can_start_commands_without_sender_record(): void
    {
        $party = IntakeParty::create(['name' => 'جهة']);
        IntakePartySupervisor::create(['classification_id' => $this->classificationFor($party), 'name' => 'مشرف', 'telegram_id' => '700']);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('700', '/new'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'new_activation']);
        $svc->handle($this->update('700', '/الغاء'));
        $svc->handle($this->update('700', 'عطل'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'fault']);
        $svc->handle($this->update('700', '/الغاء'));
        $svc->handle($this->update('700', 'كلمة المرور'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'password_change']);

        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '700' && is_string($message) && str_contains($message, 'طلب تفعيل جديد'))
            ->once();
    }

    public function test_unlinked_party_supervisor_cannot_bypass_approval(): void
    {
        config()->set('starlink_intake.threads.new_activation', '42');
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-100777', 'thread_new_activation' => 77]);
        $party = IntakeParty::create(['name' => 'جهة', 'group_id' => $group->id]);
        $supervisor = IntakePartySupervisor::create(['classification_id' => $this->classificationFor($party), 'name' => 'مشرف', 'telegram_id' => '700']);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('700', 'جديد'));
        $svc->handle($this->update('700', 'M1HT12345678'));
        $svc->handle($this->update('700', 'جهة العميل'));
        $svc->handle($this->update('700', 'Ahmad Ali'));
        $svc->handle($this->update('700', 'ميني'));
        $svc->handle($this->callbackPayload('700', 'rq:priority:normal'));
        $svc->handle($this->callbackPayload('700', 'nt:skip'));
        $svc->handle($this->callbackPayload('700', 'rv:send'));

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame($this->classificationFor($party), $submission->classification_id);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->forwarded_at);

        $svc->handle($this->callbackPayload('700', "apkg:select:{$submission->id}:unlimited"));

        $submission->refresh();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->approved_by_supervisor_id);
        $this->assertNull($submission->approved_at);
        $this->assertNull($submission->forwarded_at);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null) => $chat === '-100777' && $thread === 77);
    }

    public function test_party_supervisor_help_unknown_and_bare_reference_are_scoped_to_party(): void
    {
        $party = IntakeParty::create(['name' => 'جهة']);
        $other = IntakeParty::create(['name' => 'أخرى']);
        IntakePartySupervisor::create(['classification_id' => $this->classificationFor($party), 'name' => 'مشرف', 'telegram_id' => '700']);
        IntakePartySupervisor::create(['classification_id' => $this->classificationFor($other), 'name' => 'مشرف آخر', 'telegram_id' => '701']);
        IntakeSubmission::create(['reference' => 'REQA2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500', 'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'status' => 'done']);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('700', 'مساعدة'));
        $svc->handle($this->update('700', 'نص غير مفهوم'));
        $svc->handle($this->update('700', 'REQA2345'));
        $svc->handle($this->update('701', 'REQA2345'));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '700' && is_string($m) && str_contains($m, 'أهلاً بك'))->once();
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '700' && is_string($m) && str_contains($m, 'لم أفهم'))->once();
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '700' && is_string($m) && str_contains($m, 'رقم الطلب: REQA2345'))->once();
        // The bare form falls through the identifier tier on a miss now, so
        // the foreign supervisor reads the combined not-found — still not
        // the request's data, and still one sentence.
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '701' && is_string($m) && str_contains($m, 'لم يتم العثور على طلب أو جهاز'))->once();
    }

    public function test_sender_aliases_bare_reference_and_random_device_do_not_create_request(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);
        IntakeSubmission::create(['reference' => 'ABCA2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500', 'sender_telegram_id' => '500', 'status' => 'done']);
        IntakeSubmission::create(['reference' => 'PEAK2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M501', 'sender_telegram_id' => '501', 'status' => 'done']);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->update('500', 'تفعيل'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'command' => 'new_activation']);
        $svc->handle($this->update('500', '/الغاء'));
        $svc->handle($this->update('500', 'بلاغ عطل'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'command' => 'fault']);
        $svc->handle($this->update('500', '/الغاء'));
        $svc->handle($this->update('500', 'كلمة المرور'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '500', 'command' => 'password_change']);
        $svc->handle($this->update('500', '/الغاء'));
        $svc->handle($this->update('500', 'ABCA2345'));
        $svc->handle($this->update('500', 'PEAK2345'));
        $svc->handle($this->update('500', 'M500'));

        $this->assertSame(2, IntakeSubmission::count());
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500' && is_string($m) && str_contains($m, 'تفاصيل الطلب'))->once();
        // PEAK2345 (someone else's reference) and M500 (an identifier-shaped
        // token this unlinked chat cannot resolve) both fall through to the
        // combined not-found — neither creates a request, neither leaks.
        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500' && is_string($m) && str_contains($m, 'لم يتم العثور على طلب أو جهاز'))->times(2);
    }

    private function operator(string $telegramId): IntakeOperator
    {
        $user = User::factory()->create([
            'telegram_chat_id' => $telegramId,
            'telegram_linked_at' => now(),
        ]);

        return IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => $telegramId,
        ]);
    }

    /** @param list<string> $accountNumbers */
    private function giveGroup(Classification $classification, string $chatId): IntakeGroup
    {
        $group = IntakeGroup::create(['name' => 'مجموعة '.$chatId, 'telegram_chat_id' => $chatId]);
        $classification->forceFill(['intake_group_id' => $group->id])->save();

        return $group;
    }

    private function linkedSender(string $telegramId, array $accountNumbers, ?int $classificationId = null): IntakeSender
    {
        config()->set('starlink_intake.entity_bound.enabled', true);
        $classification = $classificationId === null
            ? Classification::create(['name' => 'Classification '.$telegramId])
            : Classification::query()->findOrFail($classificationId);
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => $classification->id,
            'name' => 'Entity '.$telegramId,
        ])->save();
        $place = new DistributionPlace;
        $place->forceFill([
            'entity_id' => $entity->id,
            'name' => 'Place '.$telegramId,
        ])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => $telegramId,
            'telegram_linked_at' => now(),
        ]);
        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$entity->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();
        foreach ($accountNumbers as $accountNumber) {
            $account = (new StarlinkAccount)->forceFill(['account_number' => $accountNumber, 'type' => 'legacy']);
            $account->forceFill([
                'device_type' => DeviceType::Standard,
                'classification_id' => $classification->id,
                'entity_id' => $entity->id,
                'distribution_place_id' => $place->id,
                'is_active' => true,
            ])->save();
        }

        $sender = new IntakeSender;
        $sender->forceFill([
            'user_id' => $user->id,
            'telegram_id' => $telegramId,
            'label' => 'Partner',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'is_active' => true,
        ])->save();

        $readiness = app(EntityBoundReadinessService::class)->report();
        self::assertTrue($readiness['ready'], json_encode($readiness, JSON_UNESCAPED_UNICODE));

        return $sender;
    }

    public function test_inquiry_without_reference_shows_usage(): void
    {
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'is_active' => true]);

        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->update('500', '/استعلام'));

        $tg->assertRendered(fn ($chat, $m, ...$rest) => $chat === '500' && is_string($m) && str_contains($m, 'للاستعلام'))
            ->once();
    }
}
