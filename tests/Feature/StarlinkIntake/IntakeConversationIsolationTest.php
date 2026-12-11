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
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * State that must not survive across commands, and buttons that must not fire
 * into the wrong conversation.
 *
 * `/new` collects a destination by public code. The five existing-account types
 * collect an account number and read their destination off the account row. A
 * field leaking from one into the other is how a request ends up filed against
 * a branch nobody chose, so each transition is exercised through the real
 * Telegram orchestration path rather than asserted about the service.
 */
final class IntakeConversationIsolationTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '8218990679';

    private Classification $classification;

    private Entity $north;

    private Entity $south;

    private DistributionPlace $northPlace;

    /** @return list<string> */
    private function sent(): array
    {
        return $this->intakeTelegramFake?->renderedTexts() ?? [];
    }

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
        $this->north = $this->entityNamed('فرع الشمال');
        $this->south = $this->entityNamed('فرع الجنوب');
        $this->northPlace = $this->placeNamed($this->north, 'مدرسة الزهور');
        $this->placeNamed($this->south, 'مدرسة النور');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->northPlace = $this->northPlace->fresh();

        $this->makeSupervisor();
        $this->account('700', $this->north, $this->northPlace);

        $telegram = $this->fakeIntakeTelegram();
    }

    // -- destination fields must not cross modes -------------------------------

    public function test_new_then_cancel_then_fault_files_from_the_account(): void
    {
        $bot = $this->bot();
        $bot->handle($this->tap('menu:new'));
        $bot->handle($this->message('M1HT12345678'));
        $bot->handle($this->message((string) $this->south->public_code));
        $bot->handle($this->message('/الغاء'));

        $submission = $this->fault('700');

        $this->assertNotNull($submission);
        // The south branch was named during /new and must leave no trace: the
        // account lives in the north one.
        $this->assertSame($this->north->id, $submission->entity_id);
        $this->assertSame($this->northPlace->id, $submission->distribution_place_id);
    }

    public function test_new_abandoned_without_cancel_then_fault_files_from_the_account(): void
    {
        $bot = $this->bot();
        $bot->handle($this->tap('menu:new'));
        $bot->handle($this->message('M1HT12345678'));
        $bot->handle($this->message((string) $this->south->public_code));

        // No /cancel. Starting a known command replaces the wizard outright.
        $submission = $this->fault('700');

        $this->assertNotNull($submission);
        $this->assertSame($this->north->id, $submission->entity_id);
    }

    public function test_fault_then_cancel_then_new_asks_for_a_code_again(): void
    {
        $bot = $this->bot();
        $this->driveFaultToReview('700');
        $bot->handle($this->message('/الغاء'));

        $this->intakeTelegramFake?->reset();
        $bot->handle($this->tap('menu:new'));
        $bot->handle($this->message('M1HT12345678'));

        // The account number from the fault must not satisfy the routing step.
        $this->assertStringContainsString('رمز الجهة', $this->lastMessage());
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_restarting_fault_at_the_review_screen_starts_clean(): void
    {
        $this->driveFaultToReview('700');

        $bot = $this->bot();
        $bot->handle($this->tap('menu:fault'));

        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertSame('ask_identifier', $conversation->step);
        $this->assertSame([], $conversation->collected);
    }

    public function test_a_successful_fault_leaves_nothing_for_the_next_command(): void
    {
        $this->assertNotNull($this->fault('700'));
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::CHAT)->first());

        $this->intakeTelegramFake?->reset();
        $this->bot()->handle($this->tap('menu:new'));
        $this->bot()->handle($this->message('M1HT12345678'));

        $this->assertStringContainsString('رمز الجهة', $this->lastMessage());
    }

    // -- stale and repeated confirm callbacks ----------------------------------

    public function test_a_confirm_callback_after_cancel_files_nothing(): void
    {
        $this->driveFaultToReview('700');
        $this->bot()->handle($this->message('/الغاء'));

        $this->intakeTelegramFake?->reset();
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count(), 'a cancelled request was submitted by a stale button');
    }

    public function test_a_stale_confirm_cannot_submit_a_newer_conversation(): void
    {
        // Reach review, restart the wizard, then press the *old* Confirm.
        $this->driveFaultToReview('700');
        $this->bot()->handle($this->tap('menu:fault'));

        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count(), 'a stale button finalised a half-built conversation');
    }

    public function test_two_rapid_confirms_create_one_request(): void
    {
        $this->driveFaultToReview('700');

        $bot = $this->bot();
        $bot->handle($this->tap('nt:skip'));
        $bot->handle($this->tap('rv:send'));
        $bot->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_a_confirm_after_success_reports_the_reference_instead_of_duplicating(): void
    {
        $this->fault('700');
        $reference = IntakeSubmission::query()->firstOrFail()->reference;

        $this->intakeTelegramFake?->reset();
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count());
        $reply = $this->lastMessage();
        $this->assertStringContainsString((string) $reference, $reply);
        $this->assertStringNotContainsString('لم أفهم طلبك', $reply);
    }

    // -- failure on either side of the commit ----------------------------------

    public function test_a_failure_before_commit_leaves_a_retryable_review(): void
    {
        $this->driveFaultToReview('700');

        DB::statement(
            'CREATE TRIGGER refuse_intake_submission BEFORE INSERT ON intake_submissions
             BEGIN SELECT RAISE(ABORT, \'simulated\'); END'
        );
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count());
        $conversation = IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
        $this->assertSame('review', $conversation->step);
        $this->assertSame('700', $conversation->collected['attributes']['identifier_value'] ?? null);

        // And the retry works once the fault clears.
        DB::statement('DROP TRIGGER IF EXISTS refuse_intake_submission');
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));
        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_a_committed_request_is_not_presented_as_failed_when_telegram_send_fails(): void
    {
        /*
         * The write succeeds and the confirmation cannot be delivered. The
         * request exists, so the one thing the bot must never do is invite a
         * resubmission — a duplicate is worse than an unconfirmed original.
         */
        $telegram = $this->fakeIntakeTelegram();
        $telegram->failSendsWhen(fn (string $chat, string $text): bool => str_contains($text, 'تم استلام'));

        $this->driveFaultToReview('700');
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count());
        $this->assertStringNotContainsString('بيانات الطلب محفوظة', implode("\n", $this->sent()));
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::CHAT)->first());
    }

    // -- the diagnostic writes nothing -----------------------------------------

    public function test_the_diagnostic_command_is_read_only(): void
    {
        $before = [
            'submissions' => IntakeSubmission::query()->count(),
            'audit' => DB::table('audit_events')->count(),
            'conversations' => IntakeConversation::query()->count(),
        ];
        $this->intakeTelegramFake?->reset();

        $this->artisan('intake:diagnose-account-request', [
            'account' => '700',
            '--telegram' => self::CHAT,
        ])->assertExitCode(0);

        $this->assertSame($before['submissions'], IntakeSubmission::query()->count());
        $this->assertSame($before['audit'], DB::table('audit_events')->count(), 'the diagnostic wrote an audit row');
        $this->assertSame($before['conversations'], IntakeConversation::query()->count());
        $this->assertSame([], $this->sent(), 'the diagnostic sent a Telegram message');
    }

    public function test_the_diagnostic_json_reports_ids_and_no_hierarchy_names(): void
    {
        $exit = Artisan::call('intake:diagnose-account-request', [
            'account' => '700',
            '--telegram' => self::CHAT,
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);

        $output = Artisan::output();

        $this->assertStringContainsString('"authorized": true', $output);
        $this->assertStringContainsString('"entity_id"', $output);
        foreach (['شركة الشام', 'فرع الشمال', 'مدرسة الزهور'] as $name) {
            $this->assertStringNotContainsString($name, $output, 'a hierarchy name reached the diagnostic output');
        }
    }

    // -- helpers ---------------------------------------------------------------

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    private function fault(string $number): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $this->driveFaultToReview($number);
        $this->bot()->handle($this->tap('nt:skip'));
        $this->bot()->handle($this->tap('rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private function driveFaultToReview(string $number): void
    {
        $bot = $this->bot();
        $bot->handle($this->tap('menu:fault'));
        $bot->handle($this->message($number));
        $bot->handle($this->message('تجربة'));
        $bot->handle($this->tap('rq:priority:critical'));
    }

    private function account(string $number, Entity $entity, DistributionPlace $place): void
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
    }

    private function makeSupervisor(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => self::CHAT,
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
            'telegram_id' => self::CHAT,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();
    }

    private function entityNamed(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeNamed(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function lastMessage(): string
    {
        $all = $this->sent();

        return $all === [] ? '' : (string) end($all);
    }

    /** @return array<string,mixed> */
    private function message(string $text): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(1, 999999),
                'chat' => ['id' => (int) self::CHAT, 'type' => 'private'],
                'from' => ['id' => (int) self::CHAT, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 999999),
                'from' => ['id' => (int) self::CHAT, 'is_bot' => false],
                'message' => [
                    'message_id' => $this->customerCallbackMessageId((string) self::CHAT),
                    'chat' => ['id' => (int) self::CHAT, 'type' => 'private'],
                ],
                'data' => $this->customerCallback((string) self::CHAT, $data),
            ],
        ];
    }
}
