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
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * The wizard is one message, and it survives Telegram misbehaving.
 *
 * Two properties, tested together because they are the same property seen from
 * either side: the sender has exactly one live screen, and anything that is not
 * that screen must not be able to move the request.
 *
 * Everything here drives real updates through `IntakeBotService`. A test that
 * called the presenter directly would prove the presenter works and say nothing
 * about whether the bot uses it, which is the half that actually broke.
 */
final class WizardSingleMessageTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '500';

    private FakeIntakeTelegramClient $tg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkedSender(['700', 'M701']);
        $this->tg = $this->fakeIntakeTelegram();
    }

    // -- one message ----------------------------------------------------------

    public function test_the_first_prompt_is_sent_and_its_message_id_is_stored(): void
    {
        $this->bot()->handle($this->update('بلاغ عطل'));

        $first = $this->tg->renderHistory()[0];
        $this->assertSame(RenderedTelegramMessage::METHOD_SEND, $first->method);
        $this->assertSame($first->messageId, $this->conversation()->telegram_wizard_message_id);
    }

    public function test_every_later_state_edits_that_same_message(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));
        $messageId = $this->conversation()->telegram_wizard_message_id;

        // Text input advances the wizard; the sender's own message stays where
        // it is and the bot's canonical one becomes the next question.
        $bot->handle($this->update('700'));
        $bot->handle($this->update('لا يعمل'));
        // And a tapped button does the same.
        $bot->handle($this->tap('rq:priority:normal'));

        $after = array_slice($this->tg->renderHistory(), 1);
        $this->assertNotSame([], $after);
        foreach ($after as $render) {
            $this->assertTrue($render->isEdit(), 'a later state was sent as a new message: '.$render->text);
            $this->assertSame($messageId, $render->messageId);
        }
        $this->assertSame($messageId, $this->conversation()->telegram_wizard_message_id);
    }

    public function test_the_finished_request_leaves_no_confirm_button_behind(): void
    {
        $this->driveToReview();
        $messageId = $this->conversation()->telegram_wizard_message_id;

        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count());
        $last = $this->tg->lastRendered(self::CHAT);
        // The confirmation replaces the review *on the review's own message*.
        // The conversation is deleted before this is sent, which is what used to
        // make it a fresh message with the old keyboard still live above it.
        $this->assertTrue($last->isEdit());
        $this->assertSame($messageId, $last->messageId);
        $this->assertSame([], $last->callbackData());
    }

    public function test_a_cancelled_flow_leaves_no_buttons_behind(): void
    {
        $this->driveToReview();
        $messageId = $this->conversation()->telegram_wizard_message_id;

        $this->bot()->handle($this->tap('rv:cancel'));

        $last = $this->tg->lastRendered(self::CHAT);
        $this->assertSame($messageId, $last->messageId);
        $this->assertSame([], $last->callbackData());
        $this->assertNull($this->conversation());
    }

    // -- edit failure ---------------------------------------------------------

    public function test_a_message_that_can_no_longer_be_edited_is_replaced(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));
        $original = $this->conversation()->telegram_wizard_message_id;

        $this->tg->failEditsAsUneditable();
        $bot->handle($this->update('700'));

        $replacement = $this->conversation()->telegram_wizard_message_id;
        $this->assertNotNull($replacement);
        $this->assertNotSame($original, $replacement, 'the wizard kept pointing at a message it cannot edit');
        $this->assertSame($replacement, $this->tg->lastRenderedMessageId(self::CHAT));
    }

    public function test_message_is_not_modified_is_harmless(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));
        $original = $this->conversation()->telegram_wizard_message_id;

        $this->tg->failEditsAsUnmodified();
        $bot->handle($this->update('700'));

        // Telegram calls it an error; nothing is wrong, so nothing is resent and
        // the wizard keeps the message it already has.
        $this->assertSame($original, $this->conversation()->telegram_wizard_message_id);
        $this->assertSame(1, count(array_filter(
            $this->tg->renderHistory(),
            fn (RenderedTelegramMessage $m): bool => ! $m->isEdit(),
        )), 'a duplicate message was sent for an edit that was already correct');
    }

    public function test_an_unexpected_edit_failure_does_not_duplicate_the_prompt(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));

        $this->tg->failEditsUnexpectedly();
        $bot->handle($this->update('700'));

        $this->assertSame(1, count(array_filter(
            $this->tg->renderHistory(),
            fn (RenderedTelegramMessage $m): bool => ! $m->isEdit(),
        )), 'a network blip posted the prompt a second time');
    }

    public function test_a_total_telegram_failure_leaves_the_conversation_recoverable(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));

        // Neither the edit nor the replacement can be delivered.
        $this->tg->failEditsAsUneditable()->failSends();
        $bot->handle($this->update('700'));

        // The answer was still taken. Business state is authoritative and is
        // never rolled back because a screen could not be drawn.
        $this->assertSame('ask_problem', $this->conversation()->step);

        $this->tg->stopFailing();
        $bot->handle($this->update('لا يعمل'));
        $this->assertSame('ask_priority', $this->conversation()->step);
        $this->assertNotNull($this->tg->lastRenderedKeyboard(self::CHAT), 'the sender never got a usable screen back');
    }

    // -- the revision ---------------------------------------------------------

    public function test_every_drawn_customer_button_carries_the_current_revision(): void
    {
        $this->driveToReview();

        $revision = (int) $this->conversation()->state_version;
        $drawn = $this->tg->lastRenderedCallbacks(self::CHAT);
        $this->assertNotSame([], $drawn);
        foreach ($drawn as $callback) {
            $this->assertSame($revision, CustomerCallback::parse($callback)[1], "«{$callback}» was drawn at another revision");
        }
    }

    public function test_the_current_revision_is_accepted(): void
    {
        $this->driveToReview();

        $this->bot()->handle($this->tap('rv:send'));

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_a_stale_revision_from_the_same_message_is_refused(): void
    {
        $this->driveToReview();

        // The exact case message ownership cannot catch: same message, same
        // step, a keyboard drawn one render ago.
        $stale = $this->stale('rv:send');
        $this->bot()->handle($this->tapRaw($stale));

        $this->assertSame(0, IntakeSubmission::query()->count(), 'a stale button filed a request');
        $this->assertSame('review', $this->conversation()->step);
        $this->tg->assertAcknowledged('لم يعد صالحاً');
    }

    public function test_a_stale_tap_changes_nothing_on_screen(): void
    {
        $this->driveToReview();
        $before = $this->tg->lastRendered(self::CHAT);

        $this->bot()->handle($this->tapRaw($this->stale('rv:edit_menu')));

        // Deliberately no redraw: the live message already shows the current
        // state, and replacing its keyboard with a generic one would be the
        // stale-button problem again, wearing the fix's clothes.
        $this->assertSame($before, $this->tg->lastRendered(self::CHAT));
    }

    public function test_a_tap_from_a_superseded_message_is_refused(): void
    {
        $this->driveToReview();
        $current = $this->tg->lastRenderedCallbacks(self::CHAT);
        $send = $this->callbackNamed($current, 'rv:send');

        // Same revision, different message: the one the presenter abandoned when
        // an edit failed still shows its old keyboard for as long as the sender
        // scrolls back to it.
        $payload = $this->tapRaw($send);
        $payload['callback_query']['message']['message_id'] = 999999;
        $this->bot()->handle($payload);

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->tg->assertAcknowledged('لم يعد صالحاً');
    }

    public function test_a_button_from_before_this_release_cannot_file_a_request(): void
    {
        $this->driveToReview();

        // No revision at all — a keyboard drawn by the previous build, still on
        // somebody's phone at deploy time.
        $this->bot()->handle($this->tapRaw('rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count(), 'a pre-release Confirm filed a request');
        $this->assertSame('review', $this->conversation()->step);
        $this->tg->assertAcknowledged('لم يعد صالحاً');
    }

    public function test_a_malformed_revision_is_treated_as_no_revision(): void
    {
        $this->driveToReview();

        $this->bot()->handle($this->tapRaw('rv:send~not-a-number'));

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_second_confirm_is_still_idempotent(): void
    {
        $this->driveToReview();

        $bot = $this->bot();
        $send = $this->callbackNamed($this->tg->lastRenderedCallbacks(self::CHAT), 'rv:send');
        $bot->handle($this->tapRaw($send));
        // The same button pressed again — the revision is not what stops this,
        // the atomic review-to-submitting claim is, and it still has to.
        $bot->handle($this->tapRaw($send));

        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_a_completed_flow_cannot_be_revived(): void
    {
        $this->driveToReview();
        $send = $this->callbackNamed($this->tg->lastRenderedCallbacks(self::CHAT), 'rv:send');
        $edit = $this->callbackNamed($this->tg->lastRenderedCallbacks(self::CHAT), 'rv:edit_menu');
        $this->bot()->handle($this->tapRaw($send));

        // The keyboard is still on the sender's phone after the request is filed.
        $this->bot()->handle($this->tapRaw($edit));

        $this->assertSame(1, IntakeSubmission::query()->count());
        $this->assertNull($this->conversation());
    }

    public function test_a_cancelled_flow_cannot_be_revived(): void
    {
        $this->driveToReview();
        $send = $this->callbackNamed($this->tg->lastRenderedCallbacks(self::CHAT), 'rv:send');
        $this->bot()->handle($this->tap('rv:cancel'));

        $this->bot()->handle($this->tapRaw($send));

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertNull($this->conversation());
    }

    public function test_a_conversation_from_before_the_column_existed_still_works(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));

        // Exactly what an open conversation looks like at deploy time: a step,
        // no wizard message, no revision.
        $this->conversation()->forceFill(['telegram_wizard_message_id' => null, 'state_version' => 0])->save();
        $bot->handle($this->update('700'));

        $conversation = $this->conversation();
        $this->assertSame('ask_problem', $conversation->step);
        $this->assertNotNull($conversation->telegram_wizard_message_id, 'the wizard never adopted a message');
        $this->assertGreaterThan(0, (int) $conversation->state_version);
    }

    public function test_an_unauthorized_chat_is_refused_before_anything_else(): void
    {
        $this->driveToReview();

        $payload = $this->tapRaw($this->callbackNamed($this->tg->lastRenderedCallbacks(self::CHAT), 'rv:send'));
        $payload['callback_query']['from']['id'] = '999999';
        $payload['callback_query']['message']['chat']['id'] = '999999';
        $this->bot()->handle($payload);

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->tg->assertAcknowledged('غير مصرّح');
    }

    public function test_the_menu_is_not_versioned_and_still_starts_a_request(): void
    {
        $this->bot()->handle($this->update('مساعدة'));

        foreach ($this->tg->lastRenderedCallbacks(self::CHAT) as $callback) {
            $this->assertStringNotContainsString(CustomerCallback::REVISION_SEPARATOR, $callback);
        }

        // An entry button reads no conversation, so a menu drawn before this
        // release keeps working — the same as typing the command.
        $this->bot()->handle($this->tapRaw('menu:fault'));
        $this->assertSame('fault', $this->conversation()->command);
    }

    // -- helpers ---------------------------------------------------------------

    private function bot(): IntakeBotService
    {
        return $this->app->make(IntakeBotService::class);
    }

    private function driveToReview(): void
    {
        $bot = $this->bot();
        $bot->handle($this->update('بلاغ عطل'));
        $bot->handle($this->update('700'));
        $bot->handle($this->update('لا يعمل'));
        $bot->handle($this->tap('rq:priority:normal'));
        $bot->handle($this->tap('nt:skip'));
        $this->assertSame('review', $this->conversation()->step);
    }

    private function conversation(): ?IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', self::CHAT)->first();
    }

    /** The same button, stamped one revision behind the screen. */
    private function stale(string $bare): string
    {
        $behind = max(0, (int) $this->conversation()->state_version - 1);

        return $bare.CustomerCallback::REVISION_SEPARATOR.base_convert((string) $behind, 10, 36);
    }

    /** @param list<string> $drawn */
    private function callbackNamed(array $drawn, string $bare): string
    {
        foreach ($drawn as $callback) {
            if (CustomerCallback::parse($callback)[0] === $bare) {
                return $callback;
            }
        }

        self::fail("«{$bare}» is not on the current keyboard");
    }

    /** @return array<string,mixed> */
    private function update(string $text): array
    {
        return ['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'username' => 'u'],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $bare): array
    {
        return $this->tapRaw($this->customerCallback(self::CHAT, $bare));
    }

    /** @return array<string,mixed> */
    private function tapRaw(string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq-'.md5($data),
            'from' => ['id' => self::CHAT],
            'message' => [
                'message_id' => $this->customerCallbackMessageId(self::CHAT),
                'chat' => ['id' => self::CHAT, 'type' => 'private'],
            ],
            'data' => $data,
        ]];
    }

    /** @param list<string> $accountNumbers */
    private function linkedSender(array $accountNumbers): void
    {
        config()->set('starlink_intake.entity_bound.enabled', true);
        $classification = Classification::create(['name' => 'تصنيف']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$entity->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();

        foreach ($accountNumbers as $number) {
            $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
            $account->forceFill([
                'device_type' => str_starts_with($number, 'M') ? DeviceType::Mini : DeviceType::Standard,
                'classification_id' => $classification->id,
                'entity_id' => $entity->id,
                'distribution_place_id' => $place->id,
                'is_active' => true,
            ])->save();
        }

        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'telegram_id' => self::CHAT,
            'label' => 'مرسل',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'is_active' => true,
        ])->save();
    }
}
