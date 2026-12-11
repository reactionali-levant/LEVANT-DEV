<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\BotAdminService;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class IntakeBotSettingsAndAdminCommandsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_admin_can_add_bot_admin_and_flags_persist(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/admin/intake/bot-settings/admins', [
            'telegram_id' => '900',
            'name' => 'مدير',
            'can_receive_unauthorized' => true,
            'can_manage_senders' => true,
        ])->assertCreated()->assertJsonPath('admin.can_receive_unauthorized', true);

        $this->assertDatabaseHas('intake_bot_admins', ['telegram_id' => '900', 'can_manage_senders' => true]);
    }

    public function test_non_admin_cannot_access_bot_settings_and_fresh_2fa_required_for_write(): void
    {
        $this->freshEmployee();
        $this->getJson('/api/platform/admin/intake/bot-settings/admins')->assertForbidden();

        $admin = $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => time() - 3600]);
        $this->postJson('/api/platform/admin/intake/bot-settings/admins', ['telegram_id' => '901'])->assertForbidden();
        $this->assertSame(User::ROLE_ADMIN, $admin->role);
    }

    /**
     * Was: `/admin` listed «إضافة مرسل», «إضافة مشغّل», «إضافة تصنيف» and
     * «إضافة مجموعة». Since 2026-10-16 the intake bot administers nothing —
     * every identity and routing write is the platform's «إدارة الاستقبال» —
     * so `/admin` says where, to every active bot admin, and creates nothing.
     */
    public function test_active_bot_admin_not_sender_is_sent_to_the_platform(): void
    {
        IntakeBotAdmin::create([
            'telegram_id' => '7584854472',
            'is_active' => true,
            'can_manage_senders' => true,
            'can_manage_operators' => true,
            'can_manage_parties' => true,
            'can_manage_groups' => true,
        ]);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle(['message' => $this->message('7584854472', '/admin')]);
        $svc->handle(['message' => $this->message('7584854472', 'إدارة')]);

        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '7584854472'
                && $message === BotAdminService::movedToThePlatform())
            ->twice();
        $this->assertDatabaseMissing('intake_senders', ['telegram_id' => '7584854472']);
    }

    public function test_a_bot_admin_without_flags_is_sent_to_the_platform_too(): void
    {
        IntakeBotAdmin::create(['telegram_id' => '900', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('900', '/admin')]);

        $tg->assertRendered(fn ($chat, $message) => $chat === '900' && $message === BotAdminService::movedToThePlatform())
            ->once();
    }

    public function test_bot_admin_only_normal_customer_command_does_not_start_flow_or_relay(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');
        IntakeBotAdmin::create(['telegram_id' => '900', 'is_active' => true, 'can_manage_senders' => true]);
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('900', 'جديد')]);

        $tg->assertRendered(fn ($chat, $message) => $chat === '900' && $message === $this->app->make(BotAdminService::class)->botAdminOnlyMessage())->once();
        $tg->assertNotCalled('createForumTopicDetailed');
        $tg->assertNotCalled('copyMessage');

        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '900']);
        $this->assertSame(0, IntakeRelayThread::count());
    }

    public function test_unauthorized_message_notifies_only_active_recipients_with_permission(): void
    {
        IntakeBotAdmin::create(['telegram_id' => '900', 'name' => 'A', 'is_active' => true, 'can_receive_unauthorized' => true]);
        IntakeBotAdmin::create(['telegram_id' => '901', 'name' => 'B', 'is_active' => true, 'can_receive_unauthorized' => false]);
        IntakeBotAdmin::create(['telegram_id' => '902', 'name' => 'C', 'is_active' => false, 'can_receive_unauthorized' => true]);
        config()->set('starlink_intake.relay_group_id', '-100777');
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->never()->with('intake.relay.operator_group_missing', Mockery::any());
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('555', 'hello')]);

        $tg->assertRendered(fn ($chat, $m) => $chat === '900' && str_contains($m, 'رسالة من شخص غير مصرح له') && str_contains($m, '555'))->once();
        $tg->assertNotCalled('createForumTopicDetailed');
        $tg->assertNotCalled('copyMessage');

        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '555']);
        $this->assertSame(0, IntakeRelayThread::count());
    }

    public function test_party_supervisor_not_sender_does_not_enter_relay_or_sender_not_found_log(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');
        $party = IntakeParty::create(['name' => 'جهة']);
        IntakePartySupervisor::create(['classification_id' => $this->classificationFor($party), 'name' => 'مشرف', 'telegram_id' => '253504142']);
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->never()->with('intake.relay.sender_not_found', Mockery::any());
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('253504142', 'نص عادي')]);

        $tg->assertNotCalled('createForumTopicDetailed');
        $tg->assertNotCalled('copyMessage');
        $this->assertSame(0, IntakeRelayThread::count());
    }

    public function test_operator_not_sender_can_use_mine_without_relay(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');
        $user = User::factory()->create(['telegram_chat_id' => '700', 'telegram_linked_at' => now()]);
        IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700', 'is_active' => true]);
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('700', '/mine')]);

        $tg->assertRendered(fn ($chat, $m) => $chat === '700' && is_string($m))->once();
        $tg->assertNotCalled('createForumTopicDetailed');
        $tg->assertNotCalled('copyMessage');
        $this->assertSame(0, IntakeRelayThread::count());
    }

    /**
     * An active sender enters relay routing — through its own operator group.
     *
     * This used to rely on `starlink_intake.relay_group_id` catching a sender
     * with no classification. That fallback is gone: it is what put private
     * conversations into a group chosen by configuration rather than by the
     * sender's routing. The destination is now explicit, and the test says so.
     */
    public function test_active_sender_still_enters_relay_routing(): void
    {
        // Configured, and deliberately not a destination.
        config()->set('starlink_intake.relay_group_id', '-100777');

        $party = IntakeParty::create(['name' => 'تصنيف أ', 'is_active' => true]);
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => '7100',
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);
        // Where the Classification's conversations go (2026-10-16).
        $this->conversationGroupFor($party, '-100111');
        IntakeSender::create([
            'telegram_id' => '555',
            'label' => 'مرسل',
            'is_active' => true,
            'classification_id' => $this->classificationFor($party),
        ]);

        $tg = $this->fakeIntakeTelegram();
        $tg->willCreateForumTopic(77);

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('555', '/help')]);

        $tg->assertCalled('createForumTopicDetailed', null, 1);
        $tg->assertCalled('copyMessageDetailed', fn (array $a): bool => $a === ['-100111', '555', 10, 77], 1);

        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => '-100111', 'telegram_user_id' => '555', 'topic_id' => 77]);
        $this->assertDatabaseMissing('intake_relay_threads', ['telegram_chat_id' => '-100777']);
    }

    public function test_private_message_and_admin_command_are_safely_logged(): void
    {
        IntakeBotAdmin::create(['telegram_id' => '900', 'is_active' => true, 'can_manage_senders' => true]);
        Log::spy();
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('900', '/admin')]);

        Log::shouldHaveReceived('info')->with('intake.telegram.private_message_received', Mockery::on(fn ($context) => $context['telegram_id'] === '900'
            && $context['chat_id'] === '900'
            && $context['message_id'] === 10
            && $context['text_command'] === '/admin'
            && $context['has_text'] === true
            && $context['is_bot_admin'] === true
            && $context['is_sender'] === false
            && $context['is_supervisor'] === false
            && $context['is_operator'] === false));
        Log::shouldHaveReceived('info')->with('intake.bot_admin.command_received', Mockery::on(fn ($context) => $context['telegram_id'] === '900'
            && $context['command'] === '/admin'
            && $context['admin_found'] === true
            && $context['can_manage_senders'] === true));
    }

    public function test_inactive_bot_admin_cannot_use_admin_commands(): void
    {
        IntakeBotAdmin::create(['telegram_id' => '900', 'is_active' => false, 'can_manage_parties' => true]);
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('900', '/admin')]);

        $tg->assertNotRendered(fn ($chat) => $chat === '900');
    }

    /**
     * Was: a bot admin added a Sender by a typed chat id (no Platform User
     * behind it), an Operator with a typed chat and relay group, a group no
     * Classification used, and linked Operators to Classifications — each a
     * write beside the platform's own, and the way an identity drifted from
     * its person. Since 2026-10-16 each command says where to do it, is
     * audited as refused, and writes nothing; a classification was already
     * refused here.
     */
    public function test_every_retired_administration_command_writes_nothing(): void
    {
        $user = User::factory()->create(['email' => 'op@example.test']);
        $classification = Classification::create(['name' => 'جهة']);
        IntakeBotAdmin::create([
            'telegram_id' => '900', 'is_active' => true, 'can_manage_senders' => true,
            'can_manage_operators' => true, 'can_manage_parties' => true, 'can_manage_groups' => true,
        ]);
        $tg = $this->fakeIntakeTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $commands = ['إضافة تصنيف', 'إضافة جهة', 'إضافة مرسل', 'إضافة مجموعة', 'إضافة مشغّل', 'ربط مشغّل بتصنيف', 'ربط مشغّل بجهة', 'إعداد مجموعة مشغّل'];
        foreach ($commands as $command) {
            $svc->handle(['message' => $this->message('900', $command)]);
            // What the old wizard asked for next, answered: none of it may land.
            foreach (['555', (string) $user->email, '700', '-100700', (string) $classification->id, 'نعم'] as $answer) {
                $svc->handle(['message' => $this->message('900', $answer)]);
            }
        }

        $tg->assertRendered(fn ($chat, $message) => $chat === '900' && $message === BotAdminService::movedToThePlatform())->times(count($commands));
        $this->assertSame(0, IntakeSender::count());
        $this->assertSame(0, IntakeOperator::count());
        $this->assertSame(0, IntakeGroup::count());
        $this->assertSame(0, IntakeParty::count());
        $this->assertFalse($classification->fresh()->operators()->exists());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '900']);
        $this->assertSame(count($commands), AuditEvent::query()->where('action', 'intake.bot_admin.command_retired')->where('result', 'denied')->count());
    }

    /** A wizard left open from before the release is closed, and changes nothing. */
    public function test_a_wizard_open_from_before_is_closed(): void
    {
        IntakeBotAdmin::create(['telegram_id' => '900', 'is_active' => true, 'can_manage_senders' => true]);
        app(ConversationService::class)->startWith('900', 'bot_admin', 'add_sender_party', ['admin_id' => 1, 'telegram_id' => '555', 'label' => 'مرسل']);
        $tg = $this->fakeIntakeTelegram();

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->message('900', '0')]);

        $tg->assertRendered(fn ($chat, $message) => $chat === '900' && $message === BotAdminService::movedToThePlatform())->once();
        $this->assertSame(0, IntakeSender::count());
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '900']);
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['message_id' => 10, 'chat' => ['id' => $chatId, 'type' => 'private'], 'from' => ['id' => $chatId, 'first_name' => 'Ali', 'username' => 'u'.$chatId], 'text' => $text];
    }
}
