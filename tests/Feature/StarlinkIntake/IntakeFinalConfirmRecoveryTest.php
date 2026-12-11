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
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * What the «إرسال» button does — including when the write underneath it fails.
 *
 * Two defects met on this path in production and this file covers both.
 *
 * **The write went to the wrong place.** `finalize()` handed the request to the
 * canonical `SenderRequestSubmissionService` only when the participant had an
 * `intake_senders` row. A classification supervisor and an operator have none
 * by design, so both fell through to a legacy write that never authorised the
 * account and never recorded where the request was going.
 *
 * **A failed write ate the conversation.** The confirm handler moves the
 * conversation out of `review` before writing, which is what stops a double tap
 * becoming two requests. When the write threw, nothing put it back: the sender
 * got no reply at all, and their next tap on the same button answered "لم أفهم
 * طلبك" — the message for text the bot cannot parse — while their answers sat
 * intact in a row nothing could reach.
 *
 * The failure is simulated with a real `BEFORE INSERT` trigger rather than a
 * mocked service, so the insert that fails is the actual insert, inside the
 * actual transaction. A mock would have proven the handler catches what the
 * mock throws; this proves it survives the database refusing the row.
 *
 * The column that caused the original failure is not testable here — SQLite
 * does not enforce `VARCHAR(n)`, which is precisely why five broken request
 * types shipped green. That belongs to `MySqlIntakeFinalConfirmTest`.
 */
final class IntakeFinalConfirmRecoveryTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const SUPERVISOR_CHAT = '9101';

    private const OPERATOR_CHAT = '9102';

    private const SENDER_CHAT = '9103';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private User $supervisor;

    /** @return list<string> */
    private function sent(): array
    {
        return $this->intakeTelegramFake?->renderedTexts() ?? [];
    }

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = $this->entityNamed($this->classification, 'فرع الشمال');
        $this->place = $this->placeNamed($this->entity, 'مدرسة الزهور');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->entity = $this->entity->fresh();
        $this->place = $this->place->fresh();

        $this->accountNumbered('M723', $this->entity, $this->place, $this->classification);

        $this->supervisor = $this->makeSupervisor();
        $this->makeOperator();
        $this->makeSender();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // -- the write reaches the canonical service, for everyone -------------------

    /** @return list<array{0:string}> */
    public static function initiators(): array
    {
        return [
            'classification supervisor' => [self::SUPERVISOR_CHAT],
            'operator' => [self::OPERATOR_CHAT],
            'sender' => [self::SENDER_CHAT],
        ];
    }

    #[DataProvider('initiators')]
    public function test_a_confirmed_fault_takes_its_hierarchy_from_the_account(string $chat): void
    {
        $submission = $this->fileFault($chat, 'M723');

        $this->assertNotNull($submission, 'pressing send produced no request');
        // All three, and the account's — not the initiator's. A supervisor holds
        // a whole classification, so "their" branch is not a single answer, and
        // the legacy write left entity_id and distribution_place_id null.
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertSame($this->entity->id, $submission->entity_id);
        $this->assertSame($this->place->id, $submission->distribution_place_id);
    }

    #[DataProvider('initiators')]
    public function test_an_account_outside_the_initiators_scope_is_refused(string $chat): void
    {
        /*
         * The boundary the legacy write did not have.
         *
         * Nothing about this account belongs to the initiator, and the only
         * thing standing between them and it is the authorisation the canonical
         * service runs. `test_a_confirmed_fault_takes_its_hierarchy_from_the_account`
         * is the control: an account they DO hold still files, so a blanket
         * refusal cannot be mistaken for this rule working.
         */
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = $this->entityNamed($foreign, 'فرع غريب');
        $foreignPlace = $this->placeNamed($foreignEntity, 'موقع غريب');
        $this->accountNumbered('M999', $foreignEntity, $foreignPlace, $foreign);

        $submission = $this->fileFault($chat, 'M999');

        $this->assertNull($submission, 'a request was filed against an account outside the initiator scope');
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    #[DataProvider('existingAccountTypes')]
    public function test_every_existing_account_type_confirms_without_code_routing(string $type): void
    {
        $submission = $this->runWizard(self::SUPERVISOR_CHAT, $type, 'M723');

        $this->assertNotNull($submission, "{$type} could not be confirmed");
        $this->assertSame($type, $submission->command);
        $this->assertSame($this->entity->id, $submission->entity_id);

        // The routing wizard belongs to a new activation. These types read the
        // destination off the account, so neither code question may appear.
        $all = implode("\n", $this->sent());
        $this->assertStringNotContainsString('رمز الجهة', $all);
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $all);
    }

    /** @return list<array{0:string}> */
    public static function existingAccountTypes(): array
    {
        return [
            ['fault'],
            ['password_change'],
            ['device_stop'],
            ['device_temporary_stop'],
            ['stopped_device_reactivation'],
        ];
    }

    // -- one tap, one request ---------------------------------------------------

    public function test_one_confirmation_creates_exactly_one_request(): void
    {
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_a_second_confirmation_creates_nothing_and_says_so(): void
    {
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');
        $reference = IntakeSubmission::query()->firstOrFail()->reference;

        $this->intakeTelegramFake?->reset();
        $this->app->make(IntakeBotService::class)->handle($this->tap(self::SUPERVISOR_CHAT, 'rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count(), 'a second tap filed a second request');

        $reply = implode("\n", $this->sent());
        $this->assertStringContainsString('تم إرسال هذا الطلب مسبقاً', $reply);
        $this->assertStringContainsString((string) $reference, $reply);
        // The message the second tap used to get. It means "I could not parse
        // your text", which on a button is never what happened.
        $this->assertStringNotContainsString('لم أفهم طلبك', $reply);
    }

    // -- a write that fails leaves something to retry ---------------------------

    public function test_a_failed_write_leaves_no_partial_request(): void
    {
        $this->refuseInserts();
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_failed_write_leaves_the_conversation_where_it_can_be_retried(): void
    {
        $this->refuseInserts();
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $conversation = IntakeConversation::query()->where('telegram_id', self::SUPERVISOR_CHAT)->first();

        $this->assertNotNull($conversation, 'the conversation was consumed by a write that never happened');
        $this->assertSame('review', $conversation->step, 'the conversation is stranded and no button can reach it');
        // The answers, still there. A recoverable step with an empty payload
        // would be a retry that asks every question again.
        $this->assertSame('M723', $conversation->collected['attributes']['identifier_value'] ?? null);
        $this->assertSame('urgent', $conversation->collected['attributes']['priority'] ?? null);
    }

    public function test_a_failed_write_reports_an_operational_failure_not_a_parse_failure(): void
    {
        $this->refuseInserts();
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $reply = implode("\n", $this->sent());
        $this->assertStringContainsString('تعذر إرسال الطلب', $reply);
        $this->assertStringContainsString('بيانات الطلب محفوظة', $reply);
        $this->assertStringNotContainsString('لم أفهم طلبك', $reply);
        // Nothing about the database reaches the chat.
        $this->assertStringNotContainsString('SQL', $reply);
        $this->assertStringNotContainsString('intake_submissions', $reply);
    }

    public function test_pressing_send_again_after_a_failure_files_the_request(): void
    {
        $this->refuseInserts();
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');
        $this->assertSame(0, IntakeSubmission::query()->count());

        $this->allowInserts();
        $this->intakeTelegramFake?->reset();
        $this->app->make(IntakeBotService::class)->handle($this->tap(self::SUPERVISOR_CHAT, 'rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count(), 'the retry did not file the request');
        $submission = IntakeSubmission::query()->firstOrFail();
        $this->assertSame('M723', $submission->identifier_value);
        $this->assertSame($this->entity->id, $submission->entity_id);
    }

    public function test_the_second_tap_while_a_write_is_still_running_does_not_start_another(): void
    {
        /*
         * Telegram redelivers a callback it believes went unanswered, so a
         * conversation parked in `submitting` is the ordinary shape of a retry
         * rather than an impatient finger. It must not be told the request was
         * misunderstood, and it must not start a second write.
         */
        $this->driveToReview(self::SUPERVISOR_CHAT, 'fault', 'M723');
        IntakeConversation::query()->where('telegram_id', self::SUPERVISOR_CHAT)->update(['step' => 'submitting']);

        $this->intakeTelegramFake?->reset();
        $this->app->make(IntakeBotService::class)->handle($this->tap(self::SUPERVISOR_CHAT, 'rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count());
        $reply = implode("\n", $this->sent());
        $this->assertStringContainsString('جارٍ إرسال طلبك', $reply);
        $this->assertStringNotContainsString('لم أفهم طلبك', $reply);
    }

    public function test_the_review_callback_is_answered_even_when_the_write_fails(): void
    {
        // A callback left unanswered spins in the client forever. It is answered
        // before dispatch, so this holds on the failure path too — assert it
        // there, because that is the path where it could quietly stop holding.
        $this->refuseInserts();
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $this->telegram->assertAcknowledged();
    }

    public function test_the_failure_is_logged_with_enough_structure_to_diagnose(): void
    {
        $captured = [];
        Log::listen(function ($log) use (&$captured): void {
            if ($log->message === 'intake.telegram.submission_failed') {
                $captured[] = $log->context;
            }
        });

        $this->refuseInserts();
        $this->fileFault(self::SUPERVISOR_CHAT, 'M723');

        $this->assertCount(1, $captured, 'the failure was not logged');
        $context = $captured[0];
        $this->assertSame('submission_persist', $context['stage']);
        $this->assertSame('fault', $context['command']);
        $this->assertSame('rv:send', $context['callback']);
        $this->assertNotNull($context['update_id']);
        $this->assertNotNull($context['sqlstate'] ?? null);
        // The free text the sender typed is business content and never a log field.
        $this->assertStringNotContainsString('لا يوجد اتصال', json_encode($context, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_duplicate_confirm_button_recovers_the_same_way(): void
    {
        /*
         * «إنشاء طلب جديد رغم ذلك» claims the conversation exactly as the review
         * button does and writes through the same code, so it could strand a
         * conversation in `submitting` for the same reason. Covered because the
         * reported failure happened to come through the other button.
         */
        $existing = new IntakeSubmission;
        $existing->forceFill([
            'command' => 'fault',
            'reference' => 'REFOPEN1',
            'identifier_type' => 'account_number',
            'identifier_value' => 'M723',
            'sender_telegram_id' => self::SUPERVISOR_CHAT,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ])->save();

        $bot = $this->app->make(IntakeBotService::class);
        $this->driveToReview(self::SUPERVISOR_CHAT, 'fault', 'M723');
        $bot->handle($this->tap(self::SUPERVISOR_CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::SUPERVISOR_CHAT, 'rv:send'));

        $conversation = IntakeConversation::query()->where('telegram_id', self::SUPERVISOR_CHAT)->firstOrFail();
        $this->assertSame('duplicate', $conversation->step, 'the duplicate screen was not reached');

        $captured = [];
        Log::listen(function ($log) use (&$captured): void {
            if ($log->message === 'intake.telegram.submission_failed') {
                $captured[] = $log->context;
            }
        });

        $this->refuseInserts();
        $this->intakeTelegramFake?->reset();
        $bot->handle($this->tap(self::SUPERVISOR_CHAT, 'dup:create'));

        $this->assertSame(
            'duplicate',
            IntakeConversation::query()->where('telegram_id', self::SUPERVISOR_CHAT)->firstOrFail()->step,
            'the duplicate conversation was stranded by a write that never happened',
        );
        $this->assertStringContainsString('بيانات الطلب محفوظة', implode("\n", $this->sent()));
        // The button that actually failed, not the other one. A hardcoded value
        // here would make both paths look like the review button in the logs.
        $this->assertSame('dup:create', $captured[0]['callback'] ?? null);
        $this->assertSame(1, IntakeSubmission::query()->count(), 'a second request was written');
    }

    // -- the message catalog owns the copy ---------------------------------------

    public function test_the_failure_copy_lives_in_the_catalog(): void
    {
        // Business services must not hold Arabic copy — one place to edit, and
        // one place a reviewer can read the whole voice of the bot.
        $catalog = app(IntakeMessageCatalog::class);

        $this->assertStringContainsString('بيانات الطلب محفوظة', $catalog->submissionTemporaryFailure());
        $this->assertStringContainsString('جارٍ إرسال طلبك', $catalog->submissionInProgress());
        $this->assertStringContainsString('لا ترسله مرة أخرى', $catalog->submissionRecordedWithoutConfirmation());
    }

    // -- helpers ----------------------------------------------------------------

    /**
     * Make the next insert fail the way a constraint does.
     *
     * A trigger rather than a mocked service: the statement that fails is the
     * real insert inside the real transaction, so the rollback, the exception
     * type and the escape route are all the production ones.
     */
    private function refuseInserts(): void
    {
        DB::statement(
            'CREATE TRIGGER refuse_intake_submission BEFORE INSERT ON intake_submissions
             BEGIN SELECT RAISE(ABORT, \'simulated persistence failure\'); END'
        );
    }

    private function allowInserts(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS refuse_intake_submission');
    }

    private function fileFault(string $chat, string $number): ?IntakeSubmission
    {
        return $this->runWizard($chat, 'fault', $number);
    }

    private function runWizard(string $chat, string $type, string $number): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $this->driveToReview($chat, $type, $number);
        $this->app->make(IntakeBotService::class)->handle($this->tap($chat, 'nt:skip'));
        $this->app->make(IntakeBotService::class)->handle($this->tap($chat, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    /** Everything up to and including the review screen, but not the send tap. */
    private function driveToReview(string $chat, string $type, string $number): void
    {
        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap($chat, 'menu:'.self::MENU[$type]));
        $bot->handle($this->message($chat, $number));

        foreach (self::ANSWERS[$type] as $answer) {
            $bot->handle(str_starts_with($answer, 'rq:')
                ? $this->tap($chat, $answer)
                : $this->message($chat, $answer));
        }

        $bot->handle($this->tap($chat, 'nt:skip'));
    }

    private const MENU = [
        'fault' => 'fault',
        'password_change' => 'password',
        'device_stop' => 'stop',
        'device_temporary_stop' => 'tempstop',
        'stopped_device_reactivation' => 'reactivate',
    ];

    /** What each wizard asks between the account number and the review screen. */
    private const ANSWERS = [
        'fault' => ['لا يوجد اتصال منذ الصباح', 'rq:priority:urgent'],
        'password_change' => ['rq:priority:urgent'],
        'device_stop' => ['انتهى العقد'],
        'device_temporary_stop' => ['إجازة صيفية'],
        'stopped_device_reactivation' => [],
    ];

    private function accountNumbered(string $number, Entity $entity, DistributionPlace $place, Classification $classification): void
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Mini,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
    }

    private function makeSupervisor(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => self::SUPERVISOR_CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'c:'.$this->classification->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        $row = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR_CHAT,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        return $user->fresh();
    }

    private function makeOperator(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => self::OPERATOR_CHAT,
            'telegram_linked_at' => now(),
        ])->save();

        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => self::OPERATOR_CHAT,
            'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach($this->classification->id);
    }

    private function makeSender(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::SENDER_CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'telegram_id' => self::SENDER_CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();
    }

    private function entityNamed(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeNamed(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    /** @return array<string,mixed> */
    private function message(string $chat, string $text): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(1, 999999),
                'chat' => ['id' => (int) $chat, 'type' => 'private'],
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function tap(string $chat, string $data): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 999999),
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'message' => [
                    'message_id' => $this->customerCallbackMessageId((string) $chat),
                    'chat' => ['id' => (int) $chat, 'type' => 'private'],
                ],
                'data' => $this->customerCallback((string) $chat, $data),
            ],
        ];
    }
}
