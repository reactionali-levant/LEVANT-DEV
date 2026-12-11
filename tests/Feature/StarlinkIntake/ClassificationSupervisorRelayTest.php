<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * A Classification Supervisor is a requester for support-relay purposes,
 * even though they do NOT have an IntakeSender row. No other identity or
 * Classification gains relay authority from this change.
 */
final class ClassificationSupervisorRelayTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const GROUP_A = '-100777';

    private const GROUP_B = '-100888';

    private function operatorFor(IntakeParty $party, string $group, string $chatId): void
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => $chatId,
            'relay_chat_id' => $group,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);
    }

    private function supervisor(string $chatId = '500'): IntakePartySupervisor
    {
        $party = IntakeParty::create(['name' => 'تصنيف المشرف']);
        $this->operatorFor($party, self::GROUP_A, '700');
        return IntakePartySupervisor::create([
            'classification_id' => $this->classificationFor($party),
            'name' => 'المشرف',
            'telegram_id' => $chatId,
            'is_active' => true,
        ]);
    }

    /** @return array<string,mixed> */
    private function privateMessage(string $text = 'مرحبا'): array
    {
        return [
            'message_id' => 10,
            'chat' => ['id' => '500', 'type' => 'private'],
            'from' => ['id' => '500', 'is_bot' => false, 'first_name' => 'Supervisor'],
            'text' => $text,
        ];
    }

    /** @return array<string,mixed> */
    private function groupReply(string $group, int $topic = 42): array
    {
        return [
            'message_id' => 33,
            'chat' => ['id' => $group, 'type' => 'supergroup'],
            'from' => ['id' => '700', 'is_bot' => false],
            'message_thread_id' => $topic,
            'text' => 'رد المشغّل',
        ];
    }

    public function test_supervisors_private_chat_is_mirrored_to_own_operators_and_bot_reply_returns_to_same_topic(): void
    {
        $this->supervisor();
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(static function ($request) {
            if (str_contains($request->url(), '/createForumTopic')) {
                return Http::response(['ok' => true, 'result' => ['message_thread_id' => 42]]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 44]]);
        });

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->privateMessage()]);

        Http::assertSentCount(4);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/copyMessage')
            && $request['chat_id'] === self::GROUP_A
            && $request['from_chat_id'] === '500'
            && (int) $request['message_thread_id'] === 42);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] === self::GROUP_A
            && (int) $request['message_thread_id'] === 42);
        $this->assertDatabaseHas('intake_relay_threads', [
            'telegram_chat_id' => self::GROUP_A,
            'telegram_user_id' => '500',
            'topic_id' => 42,
        ]);
    }

    public function test_operator_reply_to_a_supervisor_uses_current_classification_not_just_saved_thread(): void
    {
        $this->supervisor();
        IntakeRelayThread::create([
            'telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42,
        ]);

        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldReceive('sendMessage')->once()->with('500', 'رد المشغّل')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_A));
    }

    public function test_another_classifications_group_cannot_reply_to_the_supervisor(): void
    {
        $this->supervisor();
        $other = IntakeParty::create(['name' => 'تصنيف آخر']);
        $this->operatorFor($other, self::GROUP_B, '701');
        IntakeRelayThread::create([
            'telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 81,
        ]);

        $telegram = Mockery::mock(IntakeTelegramClient::class);
        $telegram->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $telegram);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_B, 81));
    }

    public function test_disabled_linked_supervisor_cannot_create_relay_or_receive_reply(): void
    {
        $supervisor = $this->supervisor();
        $person = User::factory()->create(['telegram_chat_id' => '500', 'disabled_at' => now()]);
        $supervisor->forceFill(['user_id' => $person->id])->save();
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage());
        Http::assertNothingSent();
        $this->assertDatabaseCount('intake_relay_threads', 0);

        IntakeRelayThread::create([
            'telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42,
        ]);
        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_A));
        Http::assertNothingSent();
    }

    public function test_explicit_outgoing_mirror_uses_supervisors_existing_authorized_topic(): void
    {
        $this->supervisor();
        IntakeRelayThread::create([
            'telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42,
        ]);
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 23]])]);

        $this->assertTrue($this->app->make(IntakeTelegramClient::class)->sendMessage('500', 'رد البوت', mirrorToRelay: true));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] === self::GROUP_A
            && $request['text'] === 'رد البوت'
            && (int) $request['message_thread_id'] === 42);
    }

    public function test_sender_keeps_priority_if_both_identity_rows_are_active(): void
    {
        $this->supervisor();
        $senderParty = IntakeParty::create(['name' => 'تصنيف المرسل']);
        $this->operatorFor($senderParty, self::GROUP_B, '702');
        IntakeSender::create([
            'telegram_id' => '500',
            'label' => 'مرسل أيضًا',
            'classification_id' => $this->classificationFor($senderParty),
            'is_active' => true,
        ]);
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(static function ($request) {
            if (str_contains($request->url(), '/createForumTopic')) {
                return Http::response(['ok' => true, 'result' => ['message_thread_id' => 42]]);
            }
            return Http::response(['ok' => true]);
        });

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/copyMessage')
            && $request['chat_id'] === self::GROUP_B);
        Http::assertNotSent(fn ($request): bool => (string) ($request['chat_id'] ?? '') === self::GROUP_A);
    }
}
