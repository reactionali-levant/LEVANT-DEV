<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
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
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\Lifecycle\ServiceStateNoOp;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A request whose device already holds the state it asks for is refused, not
 * filed (owner, 2026-10-16).
 *
 * A temporary stop for a device already «إيقاف مؤقت», or a reactivation for one
 * already «فعال», went to a Supervisor and an Operator who then «did» nothing.
 * `ServiceStateNoOp` decides it from `RequestLifecycleEffect`, the rule
 * completing a request writes, so every service-state type is covered here
 * from the registry rather than by name. «إيقاف الجهاز» ends a service and is
 * never refused: the estate cannot tell an ended device from a paused one.
 *
 * The wizard says it early; the write decides it (bot and web alike), on the
 * account as it is then; an Operator's conversion is held to it too.
 */
final class ServiceStateNoOpRequestTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700600';

    private const ACCOUNT = '1400';

    private const MENU_MESSAGE = 4343;

    private Classification $classification;

    private Entity $north;

    private StarlinkAccount $account;

    private User $sender;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        (new IntakeBotSetting)->forceFill(['id' => IntakeBotSetting::SINGLETON_ID])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = new Entity;
        $this->north->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->north->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->account = StarlinkAccount::createWithNumber(['account_number' => self::ACCOUNT, 'type' => 'legacy']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'distribution_place_id' => $place->id,
            'allocation_status' => AllocationStatus::Activated,
            'activated_at' => now()->subDay(),
        ])->save();
        $this->setState(ServiceStatus::Active->value);

        $this->sender = User::factory()->create(['email' => 'noop-sender@example.test', 'telegram_chat_id' => self::CHAT]);
        $this->sender->forceFill(['role' => User::ROLE_SENDER])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $this->sender->id, 'entity_id' => $this->north->id, 'granted_at' => now()])->save();
        (new IntakeSender)->forceFill([
            'telegram_id' => self::CHAT, 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id, 'user_id' => $this->sender->id, 'is_active' => true,
        ])->save();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- the rule, for every request type the registry knows ---------------------

    /**
     * Every registered type against every approved state: refused exactly when
     * completing it would write the state the device already holds — and
     * never for «إيقاف الجهاز», nor for a type that writes no state.
     */
    public function test_the_rule_follows_the_completion_effect_for_every_type_and_state(): void
    {
        $refused = [];
        foreach (app(CommandRegistry::class)->keys() as $command) {
            foreach (ServiceStatus::cases() as $state) {
                $this->account->service_status = $state->value;
                $held = ServiceStateNoOp::alreadyIn($command, $this->account);
                $effect = RequestLifecycleEffect::forCommand($command);
                $expected = $effect !== null
                    && $effect->operation !== RequestLifecycleEffect::OPERATION_STOP
                    && $effect->serviceStatus === $state;

                $this->assertSame($expected, $held === $state, "{$command} on «{$state->value}»");
                $this->assertTrue($held === null || $held === $state);
                if ($held !== null) {
                    $refused[] = "{$command}:{$state->value}";
                }
            }
        }

        // The two the owner named, and only those: a temporary stop on a
        // paused device and a reactivation on an active one.
        sort($refused);
        $this->assertSame(['device_temporary_stop:إيقاف مؤقت', 'stopped_device_reactivation:فعال'], $refused);
    }

    public function test_an_unreadable_state_or_no_account_proves_nothing(): void
    {
        foreach ([null, '', 'غير فعال', 'something else'] as $raw) {
            $this->account->service_status = $raw;
            $this->assertNull(ServiceStateNoOp::alreadyIn('device_temporary_stop', $this->account), var_export($raw, true));
            $this->assertNull(ServiceStateNoOp::alreadyIn('stopped_device_reactivation', $this->account), var_export($raw, true));
        }
        $this->assertNull(ServiceStateNoOp::alreadyIn('stopped_device_reactivation', null));

        // The estate's own spelling variant is the same state.
        $this->account->service_status = 'ايقاف مؤقت';
        $this->assertSame(ServiceStatus::Suspended, ServiceStateNoOp::alreadyIn('device_temporary_stop', $this->account));
    }

    // ---- Telegram -------------------------------------------------------------------

    /** @return array<string,array{string,string}> */
    public static function noOps(): array
    {
        return [
            'a temporary stop on a paused device' => ['device_temporary_stop', ServiceStatus::Suspended->value],
            'a reactivation on an active device' => ['stopped_device_reactivation', ServiceStatus::Active->value],
        ];
    }

    #[DataProvider('noOps')]
    public function test_the_wizard_says_so_at_the_device_question_and_files_nothing(string $type, string $state): void
    {
        $this->setState($state);

        $this->start($type);
        $this->say(self::ACCOUNT);

        $this->assertSame(
            app(IntakeMessageCatalog::class)->deviceAlreadyInStateAskAgain(ServiceStatus::from($state)),
            $this->telegram->lastRendered(self::CHAT)->text,
        );
        // Still at the device question: another device may be named.
        $this->assertSame('ask_identifier', $this->conversation()->step);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_the_wording_names_the_state(): void
    {
        $messages = app(IntakeMessageCatalog::class);

        $this->assertStringContainsString('هذا الجهاز في حالة «إيقاف مؤقت» بالفعل', $messages->deviceAlreadyInState(ServiceStatus::Suspended));
        $this->assertStringContainsString('هذا الجهاز «فعال» بالفعل ولا يحتاج إلى إعادة تفعيل', $messages->deviceAlreadyInState(ServiceStatus::Active));
    }

    /** The real transitions file as they always did — the control for every refusal here. */
    public function test_a_real_transition_files_normally(): void
    {
        $this->setState(ServiceStatus::Active->value);
        $this->fileThroughTheBot('device_temporary_stop');
        $this->assertSame(1, IntakeSubmission::query()->where('command', 'device_temporary_stop')->count());

        IntakeSubmission::query()->delete();
        $this->setState(ServiceStatus::Suspended->value);
        $this->fileThroughTheBot('stopped_device_reactivation');
        $this->assertSame(1, IntakeSubmission::query()->where('command', 'stopped_device_reactivation')->count());
    }

    /** «إيقاف الجهاز» on a paused device ends it — real work, never refused. */
    public function test_ending_a_paused_device_is_never_refused(): void
    {
        $this->setState(ServiceStatus::Suspended->value);
        $this->fileThroughTheBot('device_stop');

        $this->assertSame(1, IntakeSubmission::query()->where('command', 'device_stop')->count());
    }

    /**
     * The wizard passed the device while it was «فعال»; a sync paused it before
     * the send. The write reads the account again and refuses.
     */
    public function test_a_device_that_moved_while_the_wizard_was_open_is_refused_at_the_send(): void
    {
        $this->setState(ServiceStatus::Active->value);
        $this->walkToTheReview('device_temporary_stop');

        $this->setState(ServiceStatus::Suspended->value);
        $this->tap('rv:send');

        $this->assertSame(0, IntakeSubmission::count());
        $this->assertSame(
            app(IntakeMessageCatalog::class)->deviceAlreadyInStateAtSubmit(ServiceStatus::Suspended),
            $this->telegram->lastRendered(self::CHAT)->text,
        );
    }

    // ---- web --------------------------------------------------------------------------

    #[DataProvider('noOps')]
    public function test_the_web_form_is_refused_by_name_and_files_nothing(string $type, string $state): void
    {
        $this->setState($state);
        $this->signInVerified($this->sender);

        $this->postJson('/api/platform/intake/my-requests', $this->webBody($type))
            ->assertStatus(422)
            ->assertExactJson(['code' => 'device_already_in_requested_state', 'refusal' => ['service_status' => $state]]);

        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_the_web_form_files_a_real_transition(): void
    {
        $this->setState(ServiceStatus::Suspended->value);
        $this->signInVerified($this->sender);

        $this->postJson('/api/platform/intake/my-requests', $this->webBody('stopped_device_reactivation'))->assertCreated();
        $this->assertSame(1, IntakeSubmission::count());
    }

    // ---- an Operator's conversion -------------------------------------------------------

    public function test_a_conversion_into_a_state_the_device_holds_is_refused_and_never_offered(): void
    {
        [$operator, $fault] = $this->pendingFaultWithAnOperator();
        $this->setState(ServiceStatus::Active->value);
        $conversions = app(RequestConversionService::class);

        $this->assertNotContains('stopped_device_reactivation', $conversions->targetsFor($fault));
        $this->assertContains('device_temporary_stop', $conversions->targetsFor($fault));

        $refused = $conversions->convert($operator, $fault->id, 0, 'stopped_device_reactivation', 'الجهاز متوقف');
        $this->assertSame('already_in_state', $refused->refusal);
        $this->assertSame('fault', $fault->fresh()->command);

        // The control: a conversion that changes something goes through.
        $converted = $conversions->convert($operator, $fault->id, 0, 'device_temporary_stop', 'إيقاف بطلب العميل');
        $this->assertTrue($converted->ok(), (string) $converted->refusal);
        $this->assertSame('device_temporary_stop', $fault->fresh()->command);
    }

    // ---- helpers --------------------------------------------------------------------------

    private function setState(string $state): void
    {
        $this->account->forceFill(['service_status' => $state, 'inventory_service_status' => $state])->save();
    }

    /** @return array<string,mixed> */
    private function webBody(string $type): array
    {
        return ['type' => $type, 'identifier_value' => self::ACCOUNT]
            + (in_array($type, ['device_stop', 'device_temporary_stop'], true) ? ['stop_reason' => 'بطلب العميل'] : []);
    }

    private function fileThroughTheBot(string $type): void
    {
        $this->walkToTheReview($type);
        $this->tap('rv:send');
    }

    private function walkToTheReview(string $type): void
    {
        $this->start($type);
        for ($i = 0; $i < 8 && $this->conversation()->step !== 'review'; $i++) {
            match ($this->conversation()->step) {
                'ask_identifier' => $this->say(self::ACCOUNT),
                'ask_stop_reason' => $this->say('بطلب العميل'),
                'awaiting_optional_note' => $this->tap('nt:skip'),
                default => $this->fail("unexpected step {$this->conversation()->step}"),
            };
        }
        $this->assertSame('review', $this->conversation()->step, "{$type} did not reach its review");
    }

    /** @return array{IntakeOperator, IntakeSubmission} */
    private function pendingFaultWithAnOperator(): array
    {
        $operatorUser = User::factory()->create(['telegram_chat_id' => '700601']);
        $operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => '700601', 'is_active' => true]);
        $operator->assignedClassifications()->sync([$this->classification->id]);
        (new UserScopeGrant)->forceFill(['user_id' => $operatorUser->id, 'classification_id' => $this->classification->id, 'granted_at' => now()])->save();

        $supervisorUser = User::factory()->create(['telegram_chat_id' => '700602']);
        $supervisorUser->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();
        (new IntakePartySupervisor)->forceFill([
            'classification_id' => $this->classification->id, 'telegram_id' => '700602',
            'user_id' => $supervisorUser->id, 'name' => 'مشرف', 'is_active' => true,
        ])->save();

        $fault = IntakeSubmission::create([
            'reference' => 'NOOP2345', 'command' => 'fault', 'identifier_type' => 'account_number',
            'identifier_value' => self::ACCOUNT, 'sender_telegram_id' => self::CHAT, 'status' => 'pending',
        ]);
        $fault->forceFill([
            'classification_id' => $this->classification->id,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'owner_operator_id' => $operator->id,
        ])->save();

        return [$operator->fresh(), $fault->fresh()];
    }

    private function start(string $type): void
    {
        $this->tapOn(self::MENU_MESSAGE, PublicRequestTypes::all()[$type]['callback']);
    }

    private function conversation(): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::CHAT)->firstOrFail();
    }

    private function say(string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(100000, 999999),
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'username' => 'u'],
            'text' => $text,
        ]]);
    }

    private function tap(string $data): void
    {
        $this->tapOn($this->customerCallbackMessageId(self::CHAT), $this->customerCallback(self::CHAT, $data));
    }

    private function tapOn(int $messageId, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1, 999999),
            'from' => ['id' => self::CHAT],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => self::CHAT, 'type' => 'private']],
            'data' => $data,
        ]]);
    }
}
