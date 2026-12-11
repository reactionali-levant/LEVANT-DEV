<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\TelegramAccountLookup\Services\LookupAudit;
use App\Modules\TelegramAccountLookup\Services\MarkdownV2;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupSendResult;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use App\Platform\Telegram\BotMaintenanceGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Maintenance mode for both Telegram bots.
 *
 * IntakeBotService, RelayBotService and AccountLookupBotService are all final,
 * so "the handler was not reached" is asserted from what the handler would
 * observably have done — a conversation row, a submission, an approval, an
 * activated account, a relayed message, an audit trail — rather than from a
 * spy. That is the stronger assertion anyway: a spy proves a method was not
 * called, while these prove nothing happened.
 *
 * Almost every blocked case is paired with a control that runs the identical
 * payload with maintenance off. Without it, "nothing changed" could be passing
 * because the payload never did anything in the first place.
 */
final class TelegramMaintenanceModeTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    /** The approved text, byte for byte. Changing this is a product decision. */
    private const NOTICE = "الإخوة الأكارم،\n"
        ."البوت متوقف مؤقتًا لإجراء أعمال صيانة وتحديثات مهمة، تشمل تحسين الأداء ورفع مستوى الحماية والأمان وإضافة عدد من التحسينات الجديدة.\n"
        ."سيتم إعلامكم فور انتهاء أعمال الصيانة وعودة الخدمة.\n"
        .'شكرًا لتفهمكم.';

    private const INTAKE_SECRET = 'intake-maintenance-secret';

    private const LOOKUP_SECRET = 'lookup-maintenance-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.webhook_secret', self::INTAKE_SECRET);
        config()->set('telegram_account_lookup.webhook_secret', self::LOOKUP_SECRET);
        config()->set('telegram_account_lookup.enabled', true);

        // Every flag starts absent — what a server that has never heard of
        // maintenance mode looks like.
        config()->set('platform.telegram.maintenance.enabled', null);
        config()->set('starlink_intake.maintenance.enabled', null);
        config()->set('telegram_account_lookup.maintenance.enabled', null);
    }

    // ---- the notice ---------------------------------------------------------

    public function test_the_notice_is_the_approved_text_byte_for_byte(): void
    {
        $notice = $this->guard()->notice();

        $this->assertSame(self::NOTICE, $notice);
        $this->assertSame(392, strlen($notice), 'UTF-8 byte length of the approved notice.');
        $this->assertSame(213, mb_strlen($notice));
        $this->assertCount(4, explode("\n", $notice));
        $this->assertSame($notice, mb_convert_encoding($notice, 'UTF-8', 'UTF-8'), 'Notice must be valid UTF-8.');
    }

    // ---- configuration parsing ---------------------------------------------

    /** @return list<array{string}> */
    public static function enabledValues(): array
    {
        return [['true'], ['1'], ['yes'], ['on'], ['TRUE'], ['Yes'], ['ON'], ['  true  '], ["\ttrue\n"]];
    }

    /** @return list<array{string}> */
    public static function disabledValues(): array
    {
        return [['false'], ['0'], ['no'], ['off'], ['FALSE'], ['No'], ['OFF'], ['  false  '], [''], ['   ']];
    }

    #[DataProvider('enabledValues')]
    public function test_enabled_values_switch_maintenance_on(string $raw): void
    {
        config()->set('starlink_intake.maintenance.enabled', $raw);

        $this->assertTrue($this->guard()->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    #[DataProvider('disabledValues')]
    public function test_disabled_values_switch_maintenance_off(string $raw): void
    {
        // Global says on, so a false-ish per-bot value has to actively win for
        // this to pass — it is not passing because everything is unset.
        config()->set('platform.telegram.maintenance.enabled', 'true');
        config()->set('starlink_intake.maintenance.enabled', $raw);

        $this->assertFalse($this->guard()->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_an_unrecognised_value_does_not_take_the_bot_off_the_air(): void
    {
        config()->set('starlink_intake.maintenance.enabled', 'maybe');

        $this->assertFalse($this->guard()->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_everything_unset_means_maintenance_is_off(): void
    {
        $guard = $this->guard();

        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP));
    }

    public function test_the_global_flag_is_inherited_when_a_bot_says_nothing(): void
    {
        config()->set('platform.telegram.maintenance.enabled', 'true');
        $guard = $this->guard();

        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP));
    }

    public function test_a_per_bot_false_overrides_a_true_global(): void
    {
        config()->set('platform.telegram.maintenance.enabled', 'true');
        config()->set('starlink_intake.maintenance.enabled', 'false');
        $guard = $this->guard();

        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP), 'The other bot still inherits.');
    }

    public function test_an_explicitly_empty_per_bot_value_overrides_a_true_global(): void
    {
        // The distinction the raw-value storage exists for: "" is a decision,
        // null is the absence of one.
        config()->set('platform.telegram.maintenance.enabled', 'true');
        config()->set('starlink_intake.maintenance.enabled', '');

        $this->assertFalse($this->guard()->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_a_per_bot_true_overrides_a_false_global(): void
    {
        config()->set('platform.telegram.maintenance.enabled', 'false');
        config()->set('telegram_account_lookup.maintenance.enabled', 'true');
        $guard = $this->guard();

        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP));
        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_the_two_bots_are_switched_independently(): void
    {
        config()->set('starlink_intake.maintenance.enabled', 'on');
        config()->set('telegram_account_lookup.maintenance.enabled', 'off');
        $guard = $this->guard();

        $this->assertTrue($guard->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE));
        $this->assertFalse($guard->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP));
    }

    // ---- identity and bypass ------------------------------------------------

    public function test_an_active_linked_admin_bypasses_both_bots(): void
    {
        $this->enableEverywhere();
        $this->linkedUser('900100', User::ROLE_ADMIN);
        $guard = $this->guard();

        $this->assertFalse($guard->shouldBlock('900100', BotMaintenanceGuard::BOT_INTAKE));
        $this->assertFalse($guard->shouldBlock('900100', BotMaintenanceGuard::BOT_LOOKUP));
    }

    public function test_a_disabled_admin_is_blocked(): void
    {
        $this->enableEverywhere();
        $admin = $this->linkedUser('900101', User::ROLE_ADMIN);
        $admin->forceFill(['disabled_at' => now()])->save();

        $this->assertTrue($this->guard()->shouldBlock('900101', BotMaintenanceGuard::BOT_INTAKE));
    }

    /**
     * `classification_supervisor` and `sender` are the roles the approved
     * roadmap adds in Phase 1. Pinning them now means the guard cannot start
     * honouring them by accident when the enum grows.
     *
     * @return list<array{string,string}>
     */
    public static function nonAdminRoles(): array
    {
        return [
            [User::ROLE_EMPLOYEE, '900201'],
            [User::ROLE_BILLING, '900202'],
            ['classification_supervisor', '900203'],
            ['sender', '900204'],
        ];
    }

    #[DataProvider('nonAdminRoles')]
    public function test_every_non_admin_role_is_blocked(string $role, string $chatId): void
    {
        $this->enableEverywhere();
        $this->linkedUser($chatId, $role);
        $guard = $this->guard();

        $this->assertTrue($guard->shouldBlock($chatId, BotMaintenanceGuard::BOT_INTAKE));
        $this->assertTrue($guard->shouldBlock($chatId, BotMaintenanceGuard::BOT_LOOKUP));
    }

    public function test_an_unlinked_chat_is_blocked(): void
    {
        $this->enableEverywhere();
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $this->assertTrue($this->guard()->shouldBlock('900300', BotMaintenanceGuard::BOT_INTAKE));
    }

    public function test_an_empty_or_non_numeric_actor_cannot_bypass(): void
    {
        $this->enableEverywhere();
        $guard = $this->guard();

        foreach (['', '   ', 'abc', '-1001234', '900100abc'] as $actor) {
            $this->assertTrue(
                $guard->shouldBlock($actor, BotMaintenanceGuard::BOT_INTAKE),
                "Actor [{$actor}] must not bypass maintenance.",
            );
        }
    }

    public function test_a_telegram_only_identity_never_bypasses(): void
    {
        $this->enableEverywhere();

        // Each of these is an intake-bot identity in its own right, and none of
        // them is a platform admin. A Telegram row is not authority.
        IntakeBotAdmin::create(['telegram_id' => '900401', 'name' => 'مشرف البوت', 'is_active' => true]);
        IntakeSender::create(['telegram_id' => '900402', 'label' => 'مرسل', 'is_active' => true]);
        IntakePartySupervisor::create([
            'classification_id' => Classification::create(['name' => 'تصنيف'])->id,
            'name' => 'مشرف', 'telegram_id' => '900403', 'is_active' => true,
        ]);
        IntakeOperator::create([
            'user_id' => User::factory()->create(['role' => User::ROLE_EMPLOYEE])->id,
            'telegram_id' => '900404', 'is_active' => true,
        ]);

        $guard = $this->guard();
        foreach (['900401', '900402', '900403', '900404'] as $actor) {
            $this->assertTrue($guard->shouldBlock($actor, BotMaintenanceGuard::BOT_INTAKE));
        }
    }

    public function test_a_username_matching_an_admin_does_not_bypass(): void
    {
        $this->linkedUser('900500', User::ROLE_ADMIN, 'Rana Admin');
        // A real sender, so the control below proves the payload works.
        IntakeSender::create(['telegram_id' => '900501', 'label' => 'مرسل', 'is_active' => true]);
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $this->postIntake([
            'message' => [
                'chat' => ['id' => '900501', 'type' => 'private'],
                'from' => ['id' => '900501', 'is_bot' => false, 'username' => 'Rana Admin', 'first_name' => 'Rana Admin'],
                'text' => '/جديد',
            ],
        ])->assertOk();

        $this->assertSame(0, IntakeConversation::count());
        $telegram->assertRendered(fn ($chat, $message) => $chat === '900501' && $message === self::NOTICE)->once();
    }

    // ---- intake: private messages -------------------------------------------

    public function test_a_blocked_sender_receives_the_exact_notice_and_starts_no_conversation(): void
    {
        IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'is_active' => true]);
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $this->postIntake($this->privateMessage('700100', '/جديد'))->assertOk()->assertJson(['ok' => true]);

        $telegram->assertRendered(fn ($chat, $message) => $chat === '700100' && $message === self::NOTICE)->once();
        $this->assertSame(0, IntakeConversation::count());
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_the_same_message_does_start_a_conversation_when_maintenance_is_off(): void
    {
        // The control: the payload is real.
        IntakeSender::create(['telegram_id' => '700101', 'label' => 'مرسل', 'is_active' => true]);
        $this->intakeTelegram();

        $this->postIntake($this->privateMessage('700101', '/جديد'))->assertOk();

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700101', 'step' => 'ask_identifier']);
    }

    public function test_an_existing_conversation_does_not_advance_while_blocked(): void
    {
        IntakeSender::create(['telegram_id' => '700102', 'label' => 'مرسل', 'is_active' => true]);
        $conversation = IntakeConversation::create([
            'telegram_id' => '700102', 'command' => 'new_activation', 'step' => 'ask_identifier',
            'collected' => [], 'expires_at' => now()->addMinutes(15),
        ]);
        $this->enableIntakeOnly();
        $this->intakeTelegram();

        $this->postIntake($this->privateMessage('700102', 'M1HT12345678'))->assertOk();

        $fresh = $conversation->fresh();
        $this->assertSame('ask_identifier', $fresh->step);
        $this->assertSame([], $fresh->collected);
        $this->assertSame(0, IntakeSubmission::count());
    }

    public function test_an_active_linked_admin_still_reaches_the_intake_bot(): void
    {
        $this->linkedUser('700103', User::ROLE_ADMIN);
        IntakeSender::create(['telegram_id' => '700103', 'label' => 'مدير', 'is_active' => true]);
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $this->postIntake($this->privateMessage('700103', '/جديد'))->assertOk();

        // Not merely "the service was reached" — the wizard actually started.
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700103', 'step' => 'ask_identifier']);
        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '700103' && $message === self::NOTICE);
    }

    // ---- intake: callbacks --------------------------------------------------

    public function test_a_blocked_supervisor_cannot_approve_or_reject(): void
    {
        $submission = $this->submission('REQ-AP-1');
        $supervisor = $this->supervisorFor($submission);
        $this->enableIntakeOnly();
        $this->intakeTelegram();

        foreach (['ap:ok:'.$submission->id, 'ap:no:'.$submission->id] as $data) {
            $this->postIntake($this->callbackUpdate($supervisor->telegram_id, $data))->assertOk();
        }

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $fresh->approval_status);
        $this->assertNull($fresh->approved_at);
        $this->assertNull($fresh->rejected_at);
        $this->assertNull($fresh->approved_by_supervisor_id);
        $this->assertSame(0, IntakeConversation::count());
    }

    public function test_a_supervisor_rejection_does_work_when_maintenance_is_off(): void
    {
        $submission = $this->submission('REQ-AP-2');
        $supervisor = $this->supervisorFor($submission);
        $this->intakeTelegram();

        $this->postIntake($this->callbackUpdate($supervisor->telegram_id, 'ap:no:'.$submission->id))->assertOk();

        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $submission->fresh()->approval_status);
    }

    public function test_a_blocked_billing_completion_callback_does_not_activate(): void
    {
        [$job, $activateToken] = $this->activationJobWithActions();
        $this->linkedUser('700200', User::ROLE_BILLING);
        $this->enableIntakeOnly();
        $this->intakeTelegram();

        $this->postIntake($this->callbackUpdate('700200', 'ia:'.$activateToken))->assertOk();

        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertNull($job->fresh()->processed_at);
        $this->assertNull(
            IntakeActivationAction::where('action', ActivationActionType::Activate)->firstOrFail()->consumed_at,
        );
    }

    public function test_the_same_completion_callback_activates_when_maintenance_is_off(): void
    {
        [$job, $activateToken] = $this->activationJobWithActions();
        $this->linkedUser('700201', User::ROLE_BILLING);
        $this->intakeTelegram();

        $this->postIntake($this->callbackUpdate('700201', 'ia:'.$activateToken))->assertOk();

        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Activated, $job->account->fresh()->allocation_status);
    }

    public function test_a_blocked_billing_failure_callback_does_not_change_the_job(): void
    {
        [$job, , $failToken] = $this->activationJobWithActions();
        $this->linkedUser('700202', User::ROLE_BILLING);
        $this->enableIntakeOnly();
        $this->intakeTelegram();

        $this->postIntake($this->callbackUpdate('700202', 'ia:'.$failToken))->assertOk();

        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertSame(0, DB::table('intake_activation_failure_prompts')->count());
    }

    public function test_a_blocked_operator_action_does_not_change_the_submission_status(): void
    {
        $submission = $this->submission('REQ-OP-1', IntakeSubmission::APPROVAL_NOT_REQUIRED);
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create(['role' => User::ROLE_EMPLOYEE])->id,
            'telegram_id' => '700300', 'is_active' => true,
        ]);
        $submission->forceFill(['owner_operator_id' => $operator->id])->save();
        $this->enableIntakeOnly();
        $this->intakeTelegram();

        $this->postIntake($this->callbackUpdate('700300', 'st:done:'.$submission->id))->assertOk();

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertNull($submission->fresh()->status_updated_at);
        $this->assertSame(0, IntakeConversation::count());
    }

    public function test_a_blocked_callback_is_answered_so_the_button_stops_spinning(): void
    {
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $this->postIntake($this->callbackUpdate('700400', 'st:done:1'))->assertOk();

        $telegram->assertAcknowledged(fn ($id) => $id === 'cb-1', 1);
        $telegram->assertRendered(fn ($chat, $message) => $chat === '700400' && $message === self::NOTICE)->once();
    }

    // ---- intake: relay group ------------------------------------------------

    public function test_a_relay_group_message_is_blocked_and_never_relayed(): void
    {
        $this->relayThread('-1009999', 7, '700777');
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $this->postIntake($this->relayMessage('-1009999', 7, '700500', 'حالة الطلب؟'))->assertOk();

        // The notice went to the group; the operator's text was never mirrored
        // on to the customer, which is all handleRelayGroupMessage does.
        $telegram->assertRendered(fn ($chat, $message) => $chat === '-1009999' && $message === self::NOTICE)->once();
        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '700777' && $message === 'حالة الطلب؟');
        $this->assertSame(0, IntakeSubmission::count());
        $this->assertSame(0, IntakeConversation::count());
    }

    public function test_the_same_relay_message_is_mirrored_when_maintenance_is_off(): void
    {
        $this->relayThread('-1009999', 7, '700777');
        $telegram = $this->intakeTelegram();

        $this->postIntake($this->relayMessage('-1009999', 7, '700500', 'حالة الطلب؟'))->assertOk();

        $telegram->assertRendered(fn ($chat, $message) => $chat === '700777' && $message === 'حالة الطلب؟')->once();
    }

    public function test_a_group_chat_id_is_never_treated_as_the_human_actor(): void
    {
        // The admin is linked to the GROUP id, which must not hand a bypass to
        // whoever posts in it — a negative id is a chat, never a person.
        $this->linkedUser('-1009998', User::ROLE_ADMIN);
        $this->relayThread('-1009998', 7, '700778');
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $this->postIntake($this->relayMessage('-1009998', 7, '700501', 'مرحبا'))->assertOk();

        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '700778' && $message === 'مرحبا');
    }

    public function test_a_bot_authored_relay_message_is_blocked_without_a_notice(): void
    {
        $this->relayThread('-1009997', 7, '700779');
        $this->enableIntakeOnly();
        $telegram = $this->intakeTelegram();

        $message = $this->relayMessage('-1009997', 7, '700502', 'نسخة آلية');
        $message['message']['from']['is_bot'] = true;
        $this->postIntake($message)->assertOk();

        $telegram->assertNothingRendered();
    }

    // ---- lookup -------------------------------------------------------------

    public function test_a_blocked_lookup_user_receives_the_notice_and_no_search_runs(): void
    {
        $this->linkedUser('800100', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $telegram = $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800100', 'M500', 'u-1'))->assertOk()->assertJson(['ok' => true]);

        $this->assertSame([['800100', MarkdownV2::text(self::NOTICE)]], $telegram->sent);
        // The bot audits every message it processes. No row means it never ran.
        $this->assertSame(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
    }

    public function test_the_same_lookup_does_reach_the_bot_when_maintenance_is_off(): void
    {
        $this->linkedUser('800103', User::ROLE_EMPLOYEE);
        $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800103', 'M500', 'u-3'))->assertOk();

        $this->assertGreaterThan(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
    }

    public function test_the_escaped_lookup_notice_still_carries_the_approved_text(): void
    {
        // MarkdownV2 escaping is a transport detail; what the reader sees must
        // be the approved string with nothing added or reordered.
        $escaped = MarkdownV2::text(self::NOTICE);

        $this->assertNotSame(self::NOTICE, $escaped, 'The full stops must be escaped for MarkdownV2.');
        $this->assertSame(self::NOTICE, str_replace('\\', '', $escaped));
    }

    public function test_an_active_linked_admin_still_reaches_the_lookup_bot(): void
    {
        $this->linkedUser('800101', User::ROLE_ADMIN);
        $this->enableLookupOnly();
        $telegram = $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800101', 'M500', 'u-2'))->assertOk();

        $this->assertGreaterThan(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
        $this->assertSame([], array_filter($telegram->sent, fn (array $s): bool => $s[1] === MarkdownV2::text(self::NOTICE)));
    }

    public function test_a_telegram_retry_of_a_blocked_update_does_not_send_a_second_notice(): void
    {
        $this->linkedUser('800102', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $telegram = $this->lookupTelegram();

        $update = $this->lookupUpdate('800102', 'M500', 'retry-1');
        $this->postLookup($update)->assertOk();
        $this->postLookup($update)->assertOk();

        // The dedup claim stops the replay before the guard is even consulted.
        $this->assertCount(1, $telegram->sent);
        $this->assertSame(1, DB::table('telegram_lookup_updates')->count());
    }

    // ---- throttle -----------------------------------------------------------

    public function test_the_notice_is_sent_once_per_actor_per_ten_minutes(): void
    {
        $this->linkedUser('800200', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $telegram = $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800200', 'M500', 'w-1'))->assertOk();
        $this->postLookup($this->lookupUpdate('800200', 'M501', 'w-2'))->assertOk();
        $this->assertCount(1, $telegram->sent);

        $this->travel(11)->minutes();
        $this->postLookup($this->lookupUpdate('800200', 'M502', 'w-3'))->assertOk();
        $this->assertCount(2, $telegram->sent);
    }

    public function test_two_actors_do_not_share_a_throttle_slot(): void
    {
        $this->linkedUser('800300', User::ROLE_EMPLOYEE, 'A', 'a@example.test');
        $this->linkedUser('800301', User::ROLE_EMPLOYEE, 'B', 'b@example.test');
        $this->enableLookupOnly();
        $telegram = $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800300', 'M500', 's-1'))->assertOk();
        $this->postLookup($this->lookupUpdate('800301', 'M500', 's-2'))->assertOk();

        $this->assertCount(2, $telegram->sent);
    }

    public function test_the_two_bots_do_not_share_a_throttle_slot(): void
    {
        $this->enableEverywhere();
        $guard = $this->guard();

        $this->assertTrue($guard->shouldSendNotice('800400', BotMaintenanceGuard::BOT_INTAKE));
        $this->assertFalse($guard->shouldSendNotice('800400', BotMaintenanceGuard::BOT_INTAKE));
        $this->assertTrue($guard->shouldSendNotice('800400', BotMaintenanceGuard::BOT_LOOKUP));
    }

    public function test_a_throttled_update_is_still_blocked(): void
    {
        $this->linkedUser('800500', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $telegram = $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800500', 'M500', 't-1'))->assertOk();
        $this->postLookup($this->lookupUpdate('800500', 'M501', 't-2'))->assertOk();

        $this->assertCount(1, $telegram->sent);
        // Silence is not service: the second update reached no handler either.
        $this->assertSame(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
    }

    public function test_an_admin_bypass_never_consumes_a_notice_slot(): void
    {
        $this->linkedUser('800600', User::ROLE_ADMIN);
        $this->enableEverywhere();
        $guard = $this->guard();

        $this->assertFalse($guard->shouldBlock('800600', BotMaintenanceGuard::BOT_INTAKE));
        // The slot is untouched, so a later demotion still gets a first notice.
        $this->assertTrue($guard->shouldSendNotice('800600', BotMaintenanceGuard::BOT_INTAKE));
    }

    // ---- audit --------------------------------------------------------------

    public function test_the_audit_row_carries_a_hash_and_never_the_raw_actor_id(): void
    {
        $this->linkedUser('800700', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $this->lookupTelegram();

        $this->postLookup($this->lookupUpdate('800700', 'M500', 'a-1'))->assertOk();

        $row = DB::table('audit_events')->where('action', 'telegram.maintenance.blocked')->first();
        $this->assertNotNull($row);
        $this->assertSame('denied', $row->result);
        $metadata = json_decode((string) $row->metadata, true);
        $this->assertSame(BotMaintenanceGuard::BOT_LOOKUP, $metadata['bot']);
        $this->assertTrue($metadata['notice_sent']);
        $this->assertSame(substr(hash('sha256', '800700'), 0, 32), $metadata['actor_hash']);
        $this->assertStringNotContainsString('800700', (string) $row->metadata);
    }

    public function test_a_throttled_block_writes_no_further_audit_rows(): void
    {
        $this->linkedUser('800800', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $this->lookupTelegram();

        foreach (['n-1', 'n-2', 'n-3'] as $updateId) {
            $this->postLookup($this->lookupUpdate('800800', 'M500', $updateId))->assertOk();
        }

        $this->assertSame(1, DB::table('audit_events')->where('action', 'telegram.maintenance.blocked')->count());
    }

    // ---- maintenance off ----------------------------------------------------

    public function test_with_maintenance_off_both_bots_behave_normally(): void
    {
        IntakeSender::create(['telegram_id' => '900900', 'label' => 'مرسل', 'is_active' => true]);
        $this->linkedUser('900901', User::ROLE_EMPLOYEE);
        $this->intakeTelegram();
        $this->lookupTelegram();

        $this->postIntake($this->privateMessage('900900', '/جديد'))->assertOk();
        $this->postLookup($this->lookupUpdate('900901', 'M500', 'off-1'))->assertOk();

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '900900']);
        $this->assertGreaterThan(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
        $this->assertSame(0, DB::table('audit_events')->where('action', 'telegram.maintenance.blocked')->count());
    }

    public function test_intake_maintenance_leaves_the_lookup_bot_live(): void
    {
        IntakeSender::create(['telegram_id' => '901000', 'label' => 'مرسل', 'is_active' => true]);
        $this->linkedUser('901001', User::ROLE_EMPLOYEE);
        $this->enableIntakeOnly();
        $this->intakeTelegram();
        $this->lookupTelegram();

        $this->postIntake($this->privateMessage('901000', '/جديد'))->assertOk();
        $this->postLookup($this->lookupUpdate('901001', 'M500', 'split-1'))->assertOk();

        $this->assertSame(0, IntakeConversation::count());
        $this->assertGreaterThan(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
    }

    public function test_lookup_maintenance_leaves_the_intake_bot_live(): void
    {
        IntakeSender::create(['telegram_id' => '901100', 'label' => 'مرسل', 'is_active' => true]);
        $this->linkedUser('901101', User::ROLE_EMPLOYEE);
        $this->enableLookupOnly();
        $this->intakeTelegram();
        $this->lookupTelegram();

        $this->postIntake($this->privateMessage('901100', '/جديد'))->assertOk();
        $this->postLookup($this->lookupUpdate('901101', 'M500', 'split-2'))->assertOk();

        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '901100']);
        $this->assertSame(0, DB::table('audit_events')->where('module', LookupAudit::MODULE)->count());
    }

    // ---- helpers ------------------------------------------------------------

    private function guard(): BotMaintenanceGuard
    {
        return $this->app->make(BotMaintenanceGuard::class);
    }

    private function enableEverywhere(): void
    {
        config()->set('platform.telegram.maintenance.enabled', 'true');
    }

    private function enableIntakeOnly(): void
    {
        config()->set('starlink_intake.maintenance.enabled', 'true');
    }

    private function enableLookupOnly(): void
    {
        config()->set('telegram_account_lookup.maintenance.enabled', 'true');
    }

    private function intakeTelegram(): mixed
    {
        $spy = $this->fakeIntakeTelegram();

        return $spy;
    }

    /**
     * A recording lookup client.
     *
     * A Mockery spy cannot be used here: verifying a call makes Mockery build a
     * stand-in for the declared return type, and LookupSendResult is final. A
     * real subclass records the same facts and never touches the network.
     */
    private function lookupTelegram(): CapturingMaintenanceLookupClient
    {
        $client = new CapturingMaintenanceLookupClient;
        $this->app->instance(LookupTelegramClient::class, $client);

        return $client;
    }

    /** @param array<string,mixed> $body */
    private function postIntake(array $body): TestResponse
    {
        return $this->postJson('/api/starlink-intake/telegram/webhook', $body, [
            'X-Telegram-Bot-Api-Secret-Token' => self::INTAKE_SECRET,
        ]);
    }

    /** @param array<string,mixed> $body */
    private function postLookup(array $body): TestResponse
    {
        return $this->postJson('/api/telegram-account-lookup/webhook', $body, [
            'X-Telegram-Bot-Api-Secret-Token' => self::LOOKUP_SECRET,
        ]);
    }

    /** @return array<string,mixed> */
    private function privateMessage(string $chatId, string $text): array
    {
        return ['message' => [
            'message_id' => 1,
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'is_bot' => false],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function callbackUpdate(string $fromId, string $data): array
    {
        return ['callback_query' => [
            'id' => 'cb-1',
            'from' => ['id' => $fromId, 'is_bot' => false],
            'message' => ['message_id' => 2, 'chat' => ['id' => $fromId, 'type' => 'private']],
            'data' => $data,
        ]];
    }

    /** @return array<string,mixed> */
    private function relayMessage(string $chatId, int $topicId, string $fromId, string $text): array
    {
        return ['message' => [
            'message_id' => 4,
            'chat' => ['id' => $chatId, 'type' => 'supergroup'],
            'message_thread_id' => $topicId,
            'from' => ['id' => $fromId, 'is_bot' => false],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function lookupUpdate(string $chatId, string $text, string $updateId): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => 3,
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'from' => ['id' => $chatId, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /**
     * A relay thread plus the routing that authorises it.
     *
     * The reply direction re-derives the sender's current destinations instead
     * of trusting the stored mapping, so a bare thread row would now be inert
     * and these tests would pass for the wrong reason — maintenance mode would
     * look like it had blocked a message the router had already dropped.
     */
    private function relayThread(string $chatId, int $topicId, string $customerId): IntakeRelayThread
    {
        $party = IntakeParty::create(['name' => 'جهة '.$chatId.'-'.$topicId]);
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => '99'.$topicId.substr($chatId, -3),
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);
        // The Classification's group is where its conversations are relayed.
        $this->conversationGroupFor($party, $chatId);
        IntakeSender::create([
            'telegram_id' => $customerId,
            'label' => 'Customer '.$customerId,
            'is_active' => true,
            'classification_id' => $this->classificationFor($party),
        ]);

        $thread = new IntakeRelayThread;
        $thread->forceFill([
            'telegram_user_id' => $customerId,
            'telegram_chat_id' => $chatId,
            'topic_id' => $topicId,
        ])->save();

        return $thread;
    }

    private function linkedUser(
        string $chatId,
        string $role,
        string $name = 'مستخدم',
        ?string $email = null,
    ): User {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email ?? ('u'.ltrim($chatId, '-').'@example.test'),
        ]);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'telegram_chat_id' => $chatId,
            'telegram_linked_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function submission(string $reference, string $approval = IntakeSubmission::APPROVAL_PENDING): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'FAIZ SHIKH HAMAD', 'device_type' => 'standard',
            'sender_telegram_id' => '700999', 'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING, 'approval_status' => $approval,
            'classification_id' => Classification::create(['name' => 'تصنيف '.$reference])->id,
        ]);
    }

    private function supervisorFor(IntakeSubmission $submission): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $submission->classification_id,
            'name' => 'مشرف', 'telegram_id' => '700600', 'is_active' => true,
        ]);
    }

    /**
     * A dispatched activation job with usable activate/fail action tokens.
     *
     * @return array{0:IntakeActivationJob,1:string,2:string}
     */
    private function activationJobWithActions(): array
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        (new IntakeBotSetting)->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        $classification = Classification::create(['name' => 'مدارس']);
        $submission = IntakeSubmission::create([
            'reference' => 'REQ-IA-1', 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => 'FAIZ SHIKH HAMAD', 'device_type' => 'standard',
            'sender_telegram_id' => '700998', 'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'classification_id' => $classification->id, 'package' => '100gb',
        ]);

        $account = StarlinkAccount::createWithNumber(['account_number' => '500', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard, 'classification_id' => $classification->id,
            'allocation_status' => AllocationStatus::Reserved, 'allocation_order' => 1,
            'service_status' => 'غير فعال', 'reserved_at' => now(),
        ])->save();

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => 'مدارس', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'FAIZ SHIKH HAMAD',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);

        // The workflow refuses to complete a job whose messages were never
        // delivered, so the deliveries have to exist for the control test to
        // prove anything.
        foreach ([['activation', '-1001', 10, 101], ['billing', '-1002', 20, 202]] as [$destination, $chat, $topic, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id,
                'destination' => $destination,
                'telegram_chat_id' => $chat,
                'telegram_topic_id' => $topic,
                'telegram_message_id' => $messageId,
                'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        $activate = 'activate_token_1234567890';
        $fail = 'failure_token_12345678901';
        foreach ([[ActivationActionType::Activate, $activate], [ActivationActionType::Fail, $fail]] as [$type, $token]) {
            IntakeActivationAction::create([
                'activation_job_id' => $job->id,
                'token_hash' => hash('sha256', $token),
                'action' => $type,
                'expires_at' => now()->addHour(),
            ]);
        }

        return [$job, $activate, $fail];
    }
}

/**
 * Records what the lookup bot would have sent. Never touches the network, and
 * needs no token: the constructor deliberately takes none.
 */
final class CapturingMaintenanceLookupClient extends LookupTelegramClient
{
    /** @var list<array{0:string,1:string}> */
    public array $sent = [];

    public function __construct() {}

    public function sendMessage(int|string $chatId, string $text): LookupSendResult
    {
        $this->sent[] = [(string) $chatId, $text];

        return LookupSendResult::success(1);
    }
}
