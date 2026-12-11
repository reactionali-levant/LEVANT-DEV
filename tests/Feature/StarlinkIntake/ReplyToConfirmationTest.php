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
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * Status updates arrive as replies to the requester's own confirmation.
 *
 * The submission stores the id of the ACTUAL confirmation message the
 * requester ended up seeing: the wizard message when the closing edit
 * succeeded, the fresh fallback message when it did not. A later update sent
 * with `reply_parameters` renders as a visual reply to that confirmation —
 * a NEW message with its own notification, never an edit — and
 * `allow_sending_without_reply` keeps the send alive when the original was
 * deleted. A null anchor (historic rows, web filings) degrades to today's
 * plain send with no error.
 */
final class ReplyToConfirmationTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '700100';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 200);
    }

    // ---- capture: the effective confirmation message id -----------------------

    public function test_a_successful_closing_edit_stores_the_wizard_message_id(): void
    {
        $this->seed700();
        $this->fakeIntakeTelegram();

        $submission = $this->fileFault();

        $confirmation = $this->renderedContaining('تم استلام بلاغ العطل');
        $this->assertNotNull($confirmation, 'no confirmation reached the requester');
        $this->assertTrue($confirmation->isEdit(), 'the closing confirmation should edit the wizard message');
        $this->assertSame(
            $confirmation->messageId,
            (int) $submission->fresh()->confirmation_telegram_message_id,
            'the stored anchor is not the message the requester sees',
        );
    }

    public function test_a_failed_edit_stores_the_fallback_sends_new_message_id(): void
    {
        $this->seed700();
        $tg = $this->fakeIntakeTelegram();
        $tg->failEditsAsUneditable();

        $submission = $this->fileFault();

        $confirmation = $this->lastRenderedContaining('تم استلام بلاغ العطل', sendsOnly: true);
        $this->assertNotNull($confirmation, 'the fallback send never happened');
        $this->assertSame(
            $confirmation->messageId,
            (int) $submission->fresh()->confirmation_telegram_message_id,
            'the stored anchor is the superseded wizard message, not the message actually delivered',
        );
    }

    // ---- attach: updates reply to the stored anchor ---------------------------

    public function test_an_operator_status_update_replies_to_the_confirmation(): void
    {
        [$operator, $submission] = $this->operatorFixture();
        $submission->forceFill(['confirmation_telegram_message_id' => 9123])->saveQuietly();

        $tg = $this->fakeIntakeTelegram();
        $this->pressStatus($operator, $submission);

        $update = $this->renderedContaining('تم حل عطل الجهاز');
        $this->assertNotNull($update);
        $this->assertSame(9123, $update->replyToMessageId, 'the status update did not reply to the confirmation');
    }

    public function test_a_null_anchor_degrades_to_a_plain_send(): void
    {
        [$operator, $submission] = $this->operatorFixture();
        $this->assertNull($submission->confirmation_telegram_message_id);

        $tg = $this->fakeIntakeTelegram();
        $this->pressStatus($operator, $submission);

        $update = $this->renderedContaining('تم حل عطل الجهاز');
        $this->assertNotNull($update, 'the historic row got no notification at all');
        $this->assertNull($update->replyToMessageId);
    }

    // ---- the wire format -------------------------------------------------------

    public function test_the_payload_carries_reply_parameters_with_the_survival_flag(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $client->sendMessageDetailed('500', 'تحديث', replyToMessageId: 9123);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/sendMessage')) {
                return false;
            }
            $reply = json_decode((string) ($request['reply_parameters'] ?? 'null'), true);

            return is_array($reply)
                && $reply['message_id'] === 9123
                && $reply['allow_sending_without_reply'] === true;
        });
    }

    public function test_a_plain_send_carries_no_reply_parameters(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $client->sendMessageDetailed('500', 'تحديث');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
            && ! isset($request['reply_parameters']));
    }

    // ---- helpers ----------------------------------------------------------------

    private function fileFault(): IntakeSubmission
    {
        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->message(self::CHAT, 'عطل'));
        $bot->handle($this->message(self::CHAT, '700'));
        $bot->handle($this->message(self::CHAT, 'الجهاز لا يقلع'));
        $bot->handle($this->tap(self::CHAT, 'rq:priority:normal'));
        $bot->handle($this->tap(self::CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::CHAT, 'rv:send'));

        return IntakeSubmission::query()->latest('id')->firstOrFail();
    }

    /** @return array{0:IntakeOperator,1:IntakeSubmission} */
    private function operatorFixture(): array
    {
        $user = User::factory()->create([
            'is_admin' => true, 'telegram_chat_id' => '700', 'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);

        $submission = IntakeSubmission::create([
            'reference' => '8PYMEMAV',
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1036',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $operator->id,
            'status' => 'pending',
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);

        return [$operator, $submission];
    }

    /**
     * Press the outcome AND finish it.
     *
     * Two presses where there used to be one. The outcome is staged first and
     * the requester is notified only at إنهاء, so a single `st:done` now sends
     * nothing at all — and these tests are about the reply anchor ON that
     * notification. Completing the request is what they always meant.
     */
    private function pressStatus(IntakeOperator $operator, IntakeSubmission $submission): void
    {
        $bot = $this->app->make(IntakeBotService::class);

        foreach (["st:done:{$submission->id}", "cf:done:{$submission->id}"] as $index => $data) {
            $bot->handle(['callback_query' => [
                'id' => 'cbq'.$index,
                'from' => ['id' => $operator->telegram_id],
                'message' => ['chat' => ['id' => $operator->telegram_id]],
                'data' => $data,
            ]]);
        }
    }

    private function renderedContaining(string $needle): ?RenderedTelegramMessage
    {
        foreach ($this->intakeTelegramFake?->renderHistory() ?? [] as $message) {
            if (str_contains($message->text, $needle)) {
                return $message;
            }
        }

        return null;
    }

    private function lastRenderedContaining(string $needle, bool $sendsOnly = false): ?RenderedTelegramMessage
    {
        $found = null;
        foreach ($this->intakeTelegramFake?->renderHistory() ?? [] as $message) {
            if (str_contains($message->text, $needle) && (! $sendsOnly || ! $message->isEdit())) {
                $found = $message;
            }
        }

        return $found;
    }

    private function seed700(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$entity->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'telegram_id' => self::CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();

        $account = (new StarlinkAccount)->forceFill(['account_number' => '700', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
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
                    'message_id' => $this->customerCallbackMessageId($chat),
                    'chat' => ['id' => (int) $chat, 'type' => 'private'],
                ],
                'data' => $this->customerCallback($chat, $data),
            ],
        ];
    }
}
