<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\SubmitAnywhere;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Intake\SubmitAnywhereFixture;
use Tests\TestCase;

/**
 * A holder's request draft never reaches a support relay (owner, 2026-10-18).
 *
 * The relay copies a Sender's private chat into the support group of their own
 * Classification. A holder of `starlink-intake.requests.submit-anywhere` builds
 * requests for any Classification in that chat, so a draft they open is held
 * out of every relay for as long as it exists — their messages, the bot's
 * questions and its refusals. The filed request's confirmation comes after the
 * draft and is `RequestNoticeRelayTest`'s: never into a relay for a request of
 * another Classification, which every flow here files. The request reaches its
 * own Classification through intake routing; the person's support chat is not
 * moved there. Outside such a draft their relay is untouched.
 *
 * The support relay and structured Intake routing now share the Classification
 * Intake Group (#72). Relay traffic below counts only topic traffic; a structured
 * request forward is an untopiced group post. Every quiet assertion is paired with
 * the same exchange, minus the permission or outside the draft, reaching the
 * relay.
 */
final class SubmitAnywhereRelayPrivacyTest extends TestCase
{
    use RefreshDatabase;
    use SubmitAnywhereFixture;

    private const RELAY_A = self::GROUP_A;

    private const RELAY_B = self::GROUP_B;

    private const OTHER_SENDER = '771110';

    /** Free-form support, not a word any command or help answers to. */
    private const SUPPORT = 'سؤال عن فاتورة الشهر';

    private IntakeBotService $bot;

    private int $nextMessageId = 700;

    /** @var array<int,string> what each requester message said, by its Telegram id */
    private array $typed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubmitAnywhere();
        $this->telegram->willCreateForumTopic(4401);
        // One instance for the whole test, as in a long-lived worker: what one
        // update decided must not carry into the next.
        $this->bot = app(IntakeBotService::class);
    }

    // ---- A. the update that opens the draft --------------------------------------------------

    /** @return array<string,array{string,string}> */
    public static function typedRequests(): array
    {
        return [
            'New Activation' => ['/new', 'new_activation'],
            'device stop' => ['/ايقاف', 'device_stop'],
        ];
    }

    #[DataProvider('typedRequests')]
    public function test_a_holders_typed_request_and_its_first_question_never_reach_the_relay(string $command, string $key): void
    {
        // Without the permission: the command and its first question are mirrored.
        $this->type(self::SENDER, $command);
        $this->assertSame([$command], $this->copiedInto(self::RELAY_A));
        $firstQuestion = $this->telegram->lastRenderedText(self::SENDER);
        $this->assertSame([$firstQuestion], $this->mirroredInto(self::RELAY_A));
        $this->assertFalse($this->draft()->relay_suppressed);
        $this->type(self::SENDER, '/cancel');
        $before = $this->relayTraffic(self::RELAY_A);

        $this->grantAnywhere($this->sender);
        $this->type(self::SENDER, $command);

        // Answered, and nothing new in the relay — not even the command itself.
        $this->assertSame($firstQuestion, $this->telegram->lastRenderedText(self::SENDER));
        $this->assertSame($before, $this->relayTraffic(self::RELAY_A));
        $this->assertSame([$key, true], [$this->draft()->command, $this->draft()->relay_suppressed]);
    }

    public function test_a_request_opened_from_the_menu_is_held_the_same_way(): void
    {
        $this->press(self::SENDER, 'menu:stop');
        $this->assertSame([$this->telegram->lastRenderedText(self::SENDER)], $this->mirroredInto(self::RELAY_A));
        $this->type(self::SENDER, '/cancel');
        $before = $this->relayTraffic(self::RELAY_A);

        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');

        $this->assertSame($before, $this->relayTraffic(self::RELAY_A));
        $this->assertTrue($this->draft()->relay_suppressed);
    }

    // ---- B, C, G. every step of the draft, into another Classification -----------------------

    public function test_a_new_activation_built_for_another_classification_reaches_no_relay_and_routes_to_it(): void
    {
        $this->grantAnywhere($this->sender);

        $this->press(self::SENDER, 'menu:new');
        $this->type(self::SENDER, 'abc');                       // refused: not a serial
        $this->type(self::SENDER, 'M1HT12345678');
        $entities = $this->telegram->lastRenderedText(self::SENDER);
        $this->assertStringContainsString((string) $this->eb->public_code, $entities, 'the widened list was offered');
        $this->type(self::SENDER, (string) $this->eb->public_code);
        $this->type(self::SENDER, (string) $this->pb1->public_code);
        $this->type(self::SENDER, 'Ahmad Ali');
        $this->press(self::SENDER, 'rq:priority:normal');
        $this->type(self::SENDER, 'ملاحظة عن فرع النور');
        $this->press(self::SENDER, 'rv:edit_menu');
        $this->press(self::SENDER, 'rv:edit:note');
        $this->type(self::SENDER, 'ملاحظة معدّلة عن فرع النور');
        $this->press(self::SENDER, 'rv:send');

        $request = IntakeSubmission::query()->sole();

        // C. Nothing in the home relay, and the destination's relay did not
        // become this person's: no copy, no message, no topic in either.
        $this->assertSame([], $this->relayTraffic(self::RELAY_A));
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
        $this->assertSame(0, IntakeRelayThread::query()->count());
        $this->telegram->assertNotCalled('createForumTopicDetailed');

        // The request itself went where it belongs, through intake routing.
        $this->assertSame([$this->b->id, $this->eb->id, $this->pb1->id], [
            (int) $request->classification_id, (int) $request->entity_id, (int) $request->distribution_place_id,
        ]);
        $this->assertNotSame([], $this->messagesAbout(self::SUPERVISOR_B, $request));
        $this->assertSame([], $this->telegram->renderedTexts(self::SUPERVISOR_A));
        $this->assertSame([], $this->telegram->renderedTexts(self::GROUP_A));
        // The requester was answered all along, confirmation included.
        $this->assertNotSame([], $this->messagesAbout(self::SENDER, $request));

        // The marker is the conversation's, never the request's.
        $this->assertStringNotContainsString('relay', (string) json_encode($request->payload));

        // Their support chat is still A's, and only A's.
        $this->type(self::SENDER, self::SUPPORT);
        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A));
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
    }

    public function test_an_existing_account_request_for_another_classification_reaches_no_relay(): void
    {
        $this->grantAnywhere($this->sender);

        $request = $this->fileFault('UTSERIAL2400', 'الصحن لا يلتقط في فرع النور');

        // A second one on the same device stops at the duplicate question.
        $this->press(self::SENDER, 'menu:fault');
        $this->type(self::SENDER, '2400');
        $this->type(self::SENDER, 'عطل ثانٍ');
        $this->press(self::SENDER, 'rq:priority:normal');
        $this->press(self::SENDER, 'nt:skip');
        $this->press(self::SENDER, 'rv:send');
        $this->assertSame('duplicate', $this->draft()->step);
        $this->press(self::SENDER, 'dup:status');
        $this->press(self::SENDER, 'dup:cancel');

        $this->assertSame([], $this->relayTraffic(self::RELAY_A));
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
        $this->assertSame(1, IntakeSubmission::query()->count());
        // Routed to B's group, by the structured routing alone.
        $this->assertSame((int) $this->b->id, (int) $request->classification_id);
        $this->assertNotSame([], array_filter($this->telegram->renderedTexts(self::GROUP_B), fn (string $text): bool => str_contains($text, '2400')));
        $this->assertSame([], $this->telegram->renderedTexts(self::GROUP_A));

        $this->type(self::SENDER, self::SUPPORT);
        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A));
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
    }

    public function test_a_photo_where_the_note_was_asked_is_answered_inside_the_draft_too(): void
    {
        $note = app(IntakeMessageCatalog::class)->noteExpectsText();

        $this->reachTheNoteOfAStop('1300');
        $this->sendPhoto(self::SENDER);
        $this->assertContains($note, $this->mirroredInto(self::RELAY_A), 'the control: an ordinary draft mirrors it');
        $this->type(self::SENDER, '/cancel');

        $this->grantAnywhere($this->sender);
        $this->reachTheNoteOfAStop('2400');
        $this->assertSame('awaiting_optional_note', $this->draft()->step);
        $before = $this->relayTraffic(self::RELAY_A);
        $this->sendPhoto(self::SENDER);

        $this->assertSame($note, $this->telegram->lastRenderedText(self::SENDER));
        $this->assertSame($before, $this->relayTraffic(self::RELAY_A));
    }

    // ---- D. revoked mid-draft: the request refused, the draft still private -------------------

    public function test_revoked_mid_draft_what_is_typed_next_still_stays_out_of_the_home_relay(): void
    {
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:new');
        $this->type(self::SENDER, 'M1HT12345678');

        $this->revokeAnywhere($this->sender);
        // A code from the list the revoked holder was shown.
        $this->type(self::SENDER, (string) $this->eb->public_code);
        $this->type(self::SENDER, (string) $this->pb1->public_code);

        $this->assertSame([], $this->relayTraffic(self::RELAY_A));
        $this->assertSame(0, IntakeSubmission::query()->count(), 'authorization read the grant live');
        $this->assertTrue($this->draft()->relay_suppressed, 'the marker outlived the grant');

        // Until the draft ends.
        $this->type(self::SENDER, '/cancel');
        $this->type(self::SENDER, self::SUPPORT);
        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A));
    }

    public function test_revoked_before_send_the_refusal_is_not_mirrored_either(): void
    {
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');
        $this->type(self::SENDER, '2400');
        $this->type(self::SENDER, 'الجهاز لم يعد مستخدماً');
        $this->press(self::SENDER, 'nt:skip');

        $this->revokeAnywhere($this->sender);
        $this->press(self::SENDER, 'rv:send');

        $this->assertSame(0, IntakeSubmission::query()->count());
        $this->assertSame(app(IntakeMessageCatalog::class)->accountNumberUnavailable(), $this->telegram->lastRenderedText(self::SENDER));
        $this->assertSame([], $this->relayTraffic(self::RELAY_A));
    }

    // ---- E. when the draft ends, the relay is theirs again -----------------------------------

    public function test_after_a_held_draft_is_cancelled_the_next_message_is_mirrored(): void
    {
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');
        $this->type(self::SENDER, '2400');
        $this->type(self::SENDER, '/cancel');
        $this->assertSame([], $this->relayTraffic(self::RELAY_A), 'the cancel and its answer are the draft\'s');

        $this->type(self::SENDER, self::SUPPORT);

        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A));
        $this->assertSame([$this->telegram->lastRenderedText(self::SENDER)], $this->mirroredInto(self::RELAY_A));
    }

    /**
     * The hold covers every relay destination the Sender has: with two
     * Operators serving A in two groups (2026-10-22), the held draft reaches
     * neither, and the support message after it reaches both.
     */
    public function test_a_held_draft_reaches_none_of_several_operator_groups_and_support_reaches_all(): void
    {
        $second = User::factory()->create(['telegram_chat_id' => '771401']);
        IntakeOperator::create([
            'user_id' => $second->id, 'telegram_id' => '771401', 'is_active' => true,
            'relay_chat_id' => '-100771999', 'relay_enabled' => true,
        ])->assignedClassifications()->sync([$this->a->id]);

        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');
        $this->type(self::SENDER, '2400');
        $this->type(self::SENDER, '/cancel');
        $this->assertSame([], $this->relayTraffic(self::RELAY_A));
        $this->assertSame([], $this->relayTraffic('-100771999'));

        $this->type(self::SENDER, self::SUPPORT);

        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A));
        $this->assertSame([self::SUPPORT], $this->copiedInto('-100771999'));
    }

    public function test_after_a_held_request_is_filed_the_next_message_is_mirrored(): void
    {
        $this->grantAnywhere($this->sender);
        $request = $this->fileFault('2400', 'الصحن لا يلتقط');
        $this->assertNotNull($request);
        $this->assertSame([], $this->relayTraffic(self::RELAY_A));

        $this->type(self::SENDER, self::SUPPORT);

        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A));
        $this->assertSame([$this->telegram->lastRenderedText(self::SENDER)], $this->mirroredInto(self::RELAY_A));
    }

    public function test_an_expired_or_pruned_draft_does_not_keep_the_relay_held(): void
    {
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');
        $this->type(self::SENDER, '2400');

        $this->travel(16)->minutes();
        $this->type(self::SENDER, self::SUPPORT);
        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_A), 'expired');

        $this->artisan('intake:prune-conversations')->assertSuccessful();
        $this->assertSame(0, IntakeConversation::query()->count());
        $this->type(self::SENDER, 'سؤال آخر');
        $this->assertSame([self::SUPPORT, 'سؤال آخر'], $this->copiedInto(self::RELAY_A), 'pruned');
    }

    // ---- F. nothing changes for anybody else, or outside the draft ----------------------------

    public function test_a_sender_without_the_permission_is_mirrored_exactly_as_before(): void
    {
        $this->press(self::SENDER, 'menu:new');
        $firstQuestion = $this->telegram->lastRenderedText(self::SENDER);
        $typed = ['M1HT12345678', (string) $this->ea->public_code, 'Ahmad Ali'];
        foreach ($typed as $text) {
            $this->type(self::SENDER, $text);
        }
        $this->press(self::SENDER, 'rq:priority:normal');
        $this->press(self::SENDER, 'nt:skip');
        $this->press(self::SENDER, 'rv:send');
        $request = IntakeSubmission::query()->sole();

        $this->assertSame($typed, $this->copiedInto(self::RELAY_A));
        $mirrored = $this->mirroredInto(self::RELAY_A);
        $this->assertContains($firstQuestion, $mirrored);
        $this->assertNotSame([], array_filter($mirrored, fn (string $text): bool => str_contains($text, (string) $request->reference)), 'the confirmation');
        $this->assertSame((int) $this->a->id, (int) $request->classification_id);
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
    }

    /**
     * The New Activation review reaches the relay as it always did, and the
     * approved notice never does.
     *
     * The notice's first version drew this screen without the relay copy, so
     * the summary vanished from every Sender's relay along with the consent
     * text — while the answers it summarises were still mirrored. Nothing
     * ruled that (owner, 2026-10-22: the conversation is mirrored; 2026-10-18:
     * only a holder's draft is held, which the held tests above still prove).
     * The requester's screen is the relay's copy plus the notice, exactly.
     */
    public function test_a_senders_new_activation_review_is_mirrored_without_the_requester_only_notice(): void
    {
        $this->press(self::SENDER, 'menu:new');
        foreach (['M1HT12345678', (string) $this->ea->public_code, 'Ahmad Ali'] as $text) {
            $this->type(self::SENDER, $text);
        }
        $this->press(self::SENDER, 'rq:priority:normal');
        $this->press(self::SENDER, 'nt:skip');

        $screen = (string) $this->telegram->lastRenderedText(self::SENDER);
        $mirrored = $this->mirroredInto(self::RELAY_A);
        $summary = (string) end($mirrored);
        $this->assertStringContainsString('M1HT12345678', $summary, 'the review summary reached the relay');
        $this->assertSame($summary."\n\n".NewActivationNotice::TEXT, $screen);
        foreach ($this->relayTraffic(self::RELAY_A) as $text) {
            $this->assertStringNotContainsString(NewActivationNotice::TEXT, $text);
            $this->assertStringNotContainsString('أقرّ بإبلاغ صاحب الجهاز', $text);
        }

        // And the acceptance on that screen still files once, with its receipt.
        $this->press(self::SENDER, 'rv:send');
        $this->assertSame(NewActivationNotice::VERSION, IntakeSubmission::query()->sole()->payload['activation_notice_consent']['version']);
        foreach ($this->relayTraffic(self::RELAY_A) as $text) {
            $this->assertStringNotContainsString(NewActivationNotice::TEXT, $text);
        }
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
    }

    public function test_holding_the_permission_with_no_draft_open_changes_nothing(): void
    {
        $this->grantAnywhere($this->sender);

        foreach ([self::SUPPORT, '/help', '/devices', '/status AB12CD34'] as $text) {
            $this->type(self::SENDER, $text);
        }

        $this->assertSame([self::SUPPORT, '/help', '/devices', '/status AB12CD34'], $this->copiedInto(self::RELAY_A));
        $this->assertCount(4, $this->mirroredInto(self::RELAY_A));
    }

    public function test_a_question_that_reads_is_mirrored_even_inside_a_held_draft(): void
    {
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');
        $this->type(self::SENDER, '2400');

        $this->type(self::SENDER, '/help');
        $this->assertSame(['/help'], $this->copiedInto(self::RELAY_A));
        $this->assertSame([app(IntakeMessageCatalog::class)->help()], $this->mirroredInto(self::RELAY_A));

        // The draft is still open and still held.
        $this->type(self::SENDER, 'الجهاز لم يعد مستخدماً');
        $this->assertSame(['/help'], $this->copiedInto(self::RELAY_A));
        $this->assertTrue($this->draft()->relay_suppressed);
    }

    public function test_a_conversation_that_is_not_a_request_draft_never_keeps_the_hold(): void
    {
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');
        $this->assertTrue($this->draft()->relay_suppressed);
        $conversations = app(ConversationService::class);

        // A step of the same draft — even one that turns it into another request type.
        $conversations->startWith(self::SENDER, 'stopped_device_reactivation', 'review', ['attributes' => []]);
        $this->assertTrue($this->draft()->relay_suppressed);

        // Anything else replaces the draft, and the hold goes with it.
        $conversations->startWith(self::SENDER, 'approval_rejection', 'await_reason');
        $this->assertFalse($this->draft()->relay_suppressed);

        // And a request opened over it decides afresh.
        $this->assertFalse($conversations->start(self::SENDER, 'fault')->relay_suppressed);
    }

    // ---- H. only this person's live permission decides ---------------------------------------

    public function test_another_requesters_messages_are_not_held_by_this_ones_draft(): void
    {
        $this->otherSender();
        $this->grantAnywhere($this->sender);
        $this->press(self::SENDER, 'menu:stop');

        $this->type(self::OTHER_SENDER, self::SUPPORT);
        $this->type(self::OTHER_SENDER, '/new');

        $this->assertSame([self::SUPPORT, '/new'], $this->copiedInto(self::RELAY_A));
        $this->assertFalse($this->draft(self::OTHER_SENDER)->relay_suppressed);
        $this->assertTrue($this->draft()->relay_suppressed);
    }

    public function test_a_disabled_holder_holds_nothing(): void
    {
        $this->grantAnywhere($this->sender);
        $this->sender->forceFill(['disabled_at' => now()])->save();

        $this->type(self::SENDER, '/new');

        $this->assertSame([], $this->copiedInto(self::RELAY_A));
        $this->assertNull($this->draft());
    }

    public function test_a_chat_the_holder_no_longer_answers_to_holds_nothing(): void
    {
        $this->grantAnywhere($this->sender);
        // The person moved to another chat; the Sender row still names the old one.
        $this->sender->forceFill(['telegram_chat_id' => '771199'])->save();

        $this->type(self::SENDER, '/new');

        $this->assertSame([], $this->copiedInto(self::RELAY_A));
        $this->assertNull($this->draft());
    }

    public function test_nothing_the_client_sends_can_set_the_hold(): void
    {
        $this->type(self::SENDER, '/new', ['relay_suppressed' => true, 'collected' => ['relay_suppressed' => true]]);
        $this->press(self::SENDER, 'menu:stop~relay');

        $this->assertSame(['/new'], $this->copiedInto(self::RELAY_A));
        $this->assertCount(2, $this->mirroredInto(self::RELAY_A));
        $this->assertFalse($this->draft()->relay_suppressed);
        $this->assertArrayNotHasKey('relay_suppressed', $this->draft()->collected);
    }

    // ---- restarts and grants: each draft decides for itself ----------------------------------

    /** @return array<string,array{string}> */
    public static function restarts(): array
    {
        return [
            'the same type (discarded and reopened)' => ['/new'],
            'another type (opened over it)' => ['/ايقاف'],
        ];
    }

    #[DataProvider('restarts')]
    public function test_a_request_restarted_after_revocation_is_an_ordinary_draft(string $restart): void
    {
        $this->grantAnywhere($this->sender);
        $this->type(self::SENDER, '/new');
        $this->revokeAnywhere($this->sender);

        $this->type(self::SENDER, $restart);
        // The restart still belongs to the held draft it ends …
        $this->assertSame([], $this->relayTraffic(self::RELAY_A));
        // … and the new draft is decided from the grant as it is now.
        $this->assertFalse($this->draft()->relay_suppressed);

        $this->type(self::SENDER, $restart === '/new' ? 'M1HT12345678' : '2400');
        $this->assertSame([$restart === '/new' ? 'M1HT12345678' : '2400'], $this->copiedInto(self::RELAY_A));
    }

    public function test_a_request_restarted_after_a_grant_is_held(): void
    {
        $this->type(self::SENDER, '/new');
        $this->grantAnywhere($this->sender);
        $before = $this->relayTraffic(self::RELAY_A);

        $this->type(self::SENDER, '/new');
        $this->type(self::SENDER, 'M1HT12345678');

        $this->assertSame($before, $this->relayTraffic(self::RELAY_A));
        $this->assertTrue($this->draft()->relay_suppressed);
    }

    public function test_granted_mid_draft_the_draft_is_held_from_then_on(): void
    {
        $this->press(self::SENDER, 'menu:new');
        $this->assertFalse($this->draft()->relay_suppressed);
        $before = $this->relayTraffic(self::RELAY_A);

        $this->grantAnywhere($this->sender);
        // This answer is what draws the widened branch list.
        $this->type(self::SENDER, 'M1HT12345678');
        $this->assertStringContainsString((string) $this->eb->public_code, $this->telegram->lastRenderedText(self::SENDER));

        $this->assertSame($before, $this->relayTraffic(self::RELAY_A));
        $this->assertTrue($this->draft()->relay_suppressed);

        $this->revokeAnywhere($this->sender);
        $this->type(self::SENDER, (string) $this->eb->public_code);
        $this->assertSame($before, $this->relayTraffic(self::RELAY_A));
    }

    // ---- the migration -----------------------------------------------------------------------

    public function test_the_marker_is_off_for_every_existing_conversation_and_rolls_back_cleanly(): void
    {
        $migration = $this->migration();
        $this->type(self::SENDER, '/new');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('intake_conversations', 'relay_suppressed'));
        $this->assertSame(1, IntakeConversation::query()->count(), 'the rollback keeps the conversations');

        // Upgraded with a conversation already open: it keeps ordinary relay
        // behaviour — nothing is guessed about the drafts already there.
        $migration->up();
        $this->assertTrue(Schema::hasColumn('intake_conversations', 'relay_suppressed'));
        $this->assertFalse(IntakeConversation::query()->sole()->relay_suppressed);
    }

    // ---- helpers -----------------------------------------------------------------------------

    /** @param array<string,mixed> $extra */
    private function type(string $chat, string $text, array $extra = []): void
    {
        $id = $this->nextMessageId++;
        $this->typed[$id] = $text;
        $this->bot->handle(['message' => [
            'message_id' => $id,
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'first_name' => 'Requester'],
            'text' => $text,
        ] + $extra]);
    }

    private function sendPhoto(string $chat): void
    {
        $this->bot->handle(['message' => [
            'message_id' => $this->nextMessageId++,
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'first_name' => 'Requester'],
            'photo' => [['file_id' => 'photo-1', 'width' => 10, 'height' => 10]],
        ]]);
    }

    private function press(string $chat, string $data): void
    {
        $this->bot->handle($this->tap($chat, $data));
    }

    private function fileFault(string $identifier, string $problem): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $this->press(self::SENDER, 'menu:fault');
        $this->type(self::SENDER, $identifier);
        $this->type(self::SENDER, $problem);
        $this->press(self::SENDER, 'rq:priority:normal');
        $this->type(self::SENDER, 'ملاحظة');
        $this->press(self::SENDER, 'rv:send');

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private function reachTheNoteOfAStop(string $identifier): void
    {
        $this->press(self::SENDER, 'menu:stop');
        $this->type(self::SENDER, $identifier);
        $this->type(self::SENDER, 'الجهاز لم يعد مستخدماً');
    }

    private function draft(string $chat = self::SENDER): ?IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', $chat)->first();
    }

    /** @return list<string> the requester messages copied into this relay group, oldest first */
    private function copiedInto(string $relay): array
    {
        $copied = [];
        foreach ($this->telegram->otherCalls() as $call) {
            if ($call['method'] === 'copyMessageDetailed' && $call['arguments'][0] === $relay) {
                $copied[] = $this->typed[$call['arguments'][2]] ?? '#'.$call['arguments'][2];
            }
        }

        return $copied;
    }

    /** @return list<string> the bot messages mirrored into this relay group, oldest first */
    private function mirroredInto(string $relay): array
    {
        return array_values(array_map(
            fn ($message): string => $message->text,
            array_filter(
                $this->telegram->renderHistoryFor($relay),
                fn ($message): bool => $message->threadId !== null,
            ),
        ));
    }

    /** @return list<string> */
    private function relayTraffic(string $relay): array
    {
        return [...$this->copiedInto($relay), ...$this->mirroredInto($relay)];
    }

    private function otherSender(): void
    {
        $user = $this->platformUser(User::ROLE_SENDER, self::OTHER_SENDER, ['entity_id' => $this->ea->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::OTHER_SENDER,
            'label' => 'مرسل الشام الثاني',
            'classification_id' => $this->a->id,
            'entity_id' => $this->ea->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();
    }

    private function migration(): Migration
    {
        return require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_18_000002_add_relay_suppressed_to_intake_conversations.php');
    }
}
