<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\SubmitAnywhere;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationCompletionNotifier;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCallback;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestStatusNotifier;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Intake\SubmitAnywhereFixture;
use Tests\TestCase;

/**
 * A requester's support relay never carries another Classification's request
 * (owner, 2026-10-18) — after filing too.
 *
 * Every later notice about a request — approved, rejected, rejected with a
 * reason, a status change, a note, its completion, an activation's result and
 * its retry — still reaches the requester's private chat unchanged. It is
 * copied into their support relay only when the request belongs to the
 * Classification that relay belongs to now (`RequestNoticeRelay`): never into
 * the home relay for a request elsewhere, never into the destination's relay,
 * never by creating a topic.
 *
 * The boundary is the Classification, not the permission: a submit-anywhere
 * request into another branch of the requester's own Classification mirrors
 * like any home request (the control in `test_..._own_classification_...`).
 *
 * Relay destinations are the Classification Intake Groups from #72.
 * The requester's home topic is opened by an ordinary support message first,
 * so every "nothing was copied" has a topic it could have been copied into.
 */
final class RequestNoticeRelayTest extends TestCase
{
    use RefreshDatabase;
    use SubmitAnywhereFixture;

    private const RELAY_A = self::GROUP_A;

    private const RELAY_B = self::GROUP_B;

    private const SUPPORT = 'سؤال عن فاتورة الشهر';

    private IntakeBotService $bot;

    private int $nextMessageId = 900;

    /** @var array<int,string> what each requester message said, by its Telegram id */
    private array $typed = [];

    private Entity $ea2;

    private DistributionPlace $pa2;

    private StarlinkAccount $accountA2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubmitAnywhere();
        $this->telegram->willCreateForumTopic(4401);

        // A second branch of A, outside the Sender's own grant (EA).
        $this->ea2 = $this->entity($this->a, 'فرع الشام الثاني');
        $this->pa2 = $this->place($this->ea2, 'مدرسة الشام الثانية');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->accountA2 = $this->account('1400', $this->a, $this->ea2->fresh(), $this->pa2->fresh());

        $this->bot = app(IntakeBotService::class);
    }

    // ---- the notices of a request elsewhere --------------------------------------------------

    public function test_a_request_elsewhere_is_told_to_the_requester_and_copied_into_no_relay(): void
    {
        $this->openHomeTopic();
        // A thread on record in B's relay: history, never a place to deliver.
        $this->staleThread(self::RELAY_B, $this->b);
        $this->grantAnywhere($this->sender);
        $request = $this->fileStop('2400');
        $this->assertSame((int) $this->b->id, (int) $request->classification_id);
        $before = $this->relayTraffic();

        $told = $this->runLaterNotices($request, self::SUPERVISOR_B, $this->operatorRowB);

        foreach ($told as $text) {
            $this->assertContains($text, $this->telegram->renderedTexts(self::SENDER), 'the requester is still told');
        }
        $this->assertNotSame([], $told);
        $this->assertSame($before, $this->relayTraffic(), 'nothing in either relay');
        $this->assertNoSendMirrorsItself();
        $this->assertSame(2, IntakeRelayThread::query()->count(), 'and no topic was created for it');
        // Delivered as before: threaded onto the requester's confirmation.
        $anchor = (int) $request->fresh()->confirmation_telegram_message_id;
        $this->assertGreaterThan(0, $anchor);
        foreach ($this->telegram->renderHistoryFor(self::SENDER) as $message) {
            if (in_array($message->text, $told, true)) {
                $this->assertSame($anchor, $message->replyToMessageId);
            }
        }
        // B still has its own structured traffic.
        $this->assertNotSame([], $this->messagesAbout(self::SUPERVISOR_B, $request));
    }

    public function test_a_rejection_elsewhere_and_its_reason_reach_no_relay(): void
    {
        $this->openHomeTopic();
        $this->grantAnywhere($this->sender);
        $request = $this->fileStop('2400');
        $before = $this->relayTraffic();

        $this->pressAs(self::SUPERVISOR_B, ApprovalCallback::reject($request));
        $this->say(self::SUPERVISOR_B, 'الجهاز ما زال مستخدماً');

        $request = $request->fresh();
        $messages = app(IntakeMessageCatalog::class);
        $this->assertContains($messages->customerApprovalRejected($request), $this->telegram->renderedTexts(self::SENDER));
        $this->assertContains($messages->customerApprovalRejectedWithReason($request), $this->telegram->renderedTexts(self::SENDER));
        $this->assertSame($before, $this->relayTraffic());
        $this->assertNoSendMirrorsItself();
    }

    // ---- the control: the requester's own Classification -------------------------------------

    /** @return array<string,array{string,bool}> */
    public static function ownClassification(): array
    {
        return [
            'their own branch' => ['1300', false],
            'another branch of their Classification, by submit-anywhere' => ['1400', true],
        ];
    }

    #[DataProvider('ownClassification')]
    public function test_the_same_notices_of_a_request_in_their_own_classification_are_mirrored(string $device, bool $anywhere): void
    {
        $this->openHomeTopic();
        if ($anywhere) {
            $this->grantAnywhere($this->sender);
        }
        $request = $this->fileStop($device);
        $this->assertSame((int) $this->a->id, (int) $request->classification_id);

        $told = $this->runLaterNotices($request, self::SUPERVISOR_A, $this->operatorRowA);

        $mirrored = $this->mirroredInto(self::RELAY_A);
        foreach ($told as $text) {
            $this->assertContains($text, $mirrored, 'copied into their own relay');
        }
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
        $this->assertNoSendMirrorsItself();
    }

    // ---- the relay's own current answer, never history ---------------------------------------

    public function test_a_requester_who_moved_classification_is_answered_for_the_one_they_are_in_now(): void
    {
        $this->openHomeTopic();
        $homeRequest = $this->fileStop('1300');

        // An administrator moves their Sender profile to B; their relay follows.
        IntakeSender::query()->where('telegram_id', self::SENDER)->update(['classification_id' => $this->b->id]);
        $this->type(self::SENDER, self::SUPPORT);
        $this->assertSame([self::SUPPORT], $this->copiedInto(self::RELAY_B));
        $beforeA = $this->relayTraffic(self::RELAY_A);
        $beforeB = $this->relayTraffic(self::RELAY_B);

        // A's request does not follow the chat into B, and A's old topic is history.
        app(RequestStatusNotifier::class)->statusChanged($homeRequest->fresh());
        $this->assertSame($beforeA, $this->relayTraffic(self::RELAY_A));
        $this->assertSame($beforeB, $this->relayTraffic(self::RELAY_B));

        // A request of B is B's relay's — and only its current topic gets it.
        $requestInB = $this->submissionIn($this->b, 'REQN0B01');
        app(RequestStatusNotifier::class)->statusChanged($requestInB);
        $notice = app(IntakeMessageCatalog::class)->customerStatusUpdated($requestInB);
        $this->assertContains($notice, $this->mirroredInto(self::RELAY_B));
        $this->assertNotContains($notice, $this->mirroredInto(self::RELAY_A));
    }

    public function test_with_no_relay_the_requester_is_still_told(): void
    {
        IntakeGroup::query()->where('telegram_chat_id', self::GROUP_A)->update(['is_active' => false]);
        $request = $this->submissionIn($this->a, 'REQN0A01');

        app(RequestStatusNotifier::class)->statusChanged($request);

        $this->assertSame(app(IntakeMessageCatalog::class)->customerStatusUpdated($request), $this->telegram->lastRenderedText(self::SENDER));
        $this->assertSame([], $this->relayTraffic());
        $this->assertSame(0, IntakeRelayThread::query()->count());
    }

    // ---- an activation's result, and its retry -----------------------------------------------

    /** @return array<string,array{string,bool}> */
    public static function activationHomes(): array
    {
        return ['in their own Classification' => ['a', true], 'elsewhere' => ['b', false]];
    }

    #[DataProvider('activationHomes')]
    public function test_an_activation_result_and_its_retry_follow_the_same_rule(string $classification, bool $mirrored): void
    {
        $this->openHomeTopic();
        $before = $this->relayTraffic();
        $job = $this->activatedJob($this->{$classification});

        // The first send fails: nothing is copied for a notice nobody received.
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::SENDER);
        app(ActivationCompletionNotifier::class)->success($job);
        $delivery = IntakeActivationCompletionDelivery::query()->sole();
        $this->assertSame(ActivationDeliveryStatus::Failed, $delivery->status);
        $this->assertSame($before, $this->relayTraffic());

        $this->telegram->stopFailing();
        $this->travel(6)->minutes();
        $this->assertTrue(app(ActivationCompletionNotifier::class)->retryFailed($delivery->fresh()));

        $text = $this->telegram->lastRenderedText(self::SENDER);
        $this->assertStringContainsString('تم تفعيل الجهاز', $text);
        $this->assertSame(ActivationDeliveryStatus::Sent, $delivery->fresh()->status);
        $this->assertSame($mirrored ? [$text] : [], array_values(array_diff($this->relayTraffic(), $before)));
        $this->assertNoSendMirrorsItself();
    }

    public function test_a_failed_copy_never_fails_the_requesters_own_notice(): void
    {
        $this->openHomeTopic();
        $job = $this->activatedJob($this->a);
        $this->telegram->throwOnSendWhen(fn (string $chat): bool => $chat === self::RELAY_A);

        app(ActivationCompletionNotifier::class)->success($job);

        $delivery = IntakeActivationCompletionDelivery::query()->sole();
        $this->assertSame([ActivationDeliveryStatus::Sent, 1], [$delivery->status, (int) $delivery->attempt_count]);
        $this->assertStringContainsString('تم تفعيل الجهاز', $this->telegram->lastRenderedText(self::SENDER));
    }

    // ---- what the bot itself says about a filed request --------------------------------------

    public function test_a_status_inquiry_about_a_request_elsewhere_is_answered_and_not_mirrored(): void
    {
        $this->openHomeTopic();
        $home = $this->fileStop('1300');
        $this->grantAnywhere($this->sender);
        $elsewhere = $this->fileStop('2400');
        $this->revokeAnywhere($this->sender);
        $catalog = app(IntakeMessageCatalog::class);

        $this->type(self::SENDER, '/status '.$elsewhere->reference);
        $this->assertSame($catalog->statusInquiry($elsewhere->fresh()), $this->telegram->lastRenderedText(self::SENDER));
        $this->type(self::SENDER, '/status '.$home->reference);
        $this->assertSame($catalog->statusInquiry($home->fresh()), $this->telegram->lastRenderedText(self::SENDER));

        $mirrored = $this->mirroredInto(self::RELAY_A);
        $this->assertNotContains($catalog->statusInquiry($elsewhere->fresh()), $mirrored);
        $this->assertContains($catalog->statusInquiry($home->fresh()), $mirrored, 'the control');
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
    }

    /**
     * Whatever route put a request of B into this chat, the bot's own
     * confirmation of it stays out of A's relay.
     *
     * Built on purpose from a state the identity verifier reports as drift — an
     * Operator of A and B whose chat also has a Sender profile in A — because it
     * is the one way on this branch to file into another Classification from a
     * relayed chat without the permission, whose draft is held anyway. The rule
     * asks the request's Classification, not how it got there.
     */
    public function test_the_confirmation_of_a_request_elsewhere_follows_the_classification_not_the_route(): void
    {
        $this->operatorRowA->assignedClassifications()->sync([$this->a->id, $this->b->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::OPERATOR_A,
            'label' => 'مشغّل ومرسل',
            'classification_id' => $this->a->id,
            'user_id' => $this->operatorA->id,
            'is_active' => true,
        ])->save();

        $this->pressAs(self::OPERATOR_A, 'menu:fault');
        $this->type(self::OPERATOR_A, '2400');
        $this->type(self::OPERATOR_A, 'الصحن لا يلتقط');
        $this->bot->handle($this->tap(self::OPERATOR_A, 'rq:priority:normal'));
        $this->bot->handle($this->tap(self::OPERATOR_A, 'nt:skip'));
        $this->bot->handle($this->tap(self::OPERATOR_A, 'rv:send'));

        $request = IntakeSubmission::query()->sole();
        $this->assertSame((int) $this->b->id, (int) $request->classification_id);
        $confirmation = app(IntakeMessageCatalog::class)->confirmationFor($request);
        $this->assertSame($confirmation, $this->telegram->lastRenderedText(self::OPERATOR_A));
        $this->assertNotContains($confirmation, $this->mirroredInto(self::RELAY_A));
        $this->assertNotContains($confirmation, $this->mirroredInto(self::RELAY_B));
    }

    // ---- the decision itself -----------------------------------------------------------------

    public function test_the_decision_is_the_requests_classification_against_the_relays_current_one(): void
    {
        $inA = $this->submissionIn($this->a, 'REQN0A02');
        $inB = $this->submissionIn($this->b, 'REQN0B02');

        $this->assertTrue($this->reachesARelay(self::SENDER, $inA));
        $this->assertFalse($this->reachesARelay(self::SENDER, $inB));

        // Not the payload, not a stored thread, not the permission.
        $inB->forceFill(['payload' => ['classification_id' => $this->a->id]])->save();
        $this->staleThread(self::RELAY_B, $this->b);
        $this->grantAnywhere($this->sender);
        $this->assertFalse($this->reachesARelay(self::SENDER, $inB->fresh()));
        $this->assertTrue($this->reachesARelay(self::SENDER, $inA), 'a holder\'s own Classification is still theirs');

        // No relay Classification today: nothing is invented.
        $this->assertFalse($this->reachesARelay('771999', $inA), 'no Sender profile');
        $this->assertFalse($this->reachesARelay(self::SENDER, $this->submissionIn(null, 'REQN0X01')), 'a request with no Classification');
        IntakeSender::query()->where('telegram_id', self::SENDER)->update(['is_active' => false]);
        $this->assertFalse($this->reachesARelay(self::SENDER, $inA), 'an inactive Sender profile');
        IntakeSender::query()->where('telegram_id', self::SENDER)->update(['is_active' => true]);
        // Its Operator's relay switched off: A has no relay destination, and
        // its Intake Group — still active — does not stand in (2026-10-22).
        $this->operatorRowA->forceFill(['relay_enabled' => false])->save();
        $this->assertFalse($this->reachesARelay(self::SENDER, $inA), 'a Classification with no relay destination');
    }

    // ---- one read decides and delivers (review, 2026-10-18) ----------------------------------

    /**
     * The Sender is moved from A to B at the worst moment: the instant the relay
     * is first read for this request's confirmation. A check and a delivery made
     * from two reads would pass the check against A and deliver into B; one read
     * delivers into A, the Classification it checked, or nowhere.
     */
    public function test_a_request_message_is_checked_and_delivered_from_one_read(): void
    {
        $this->grantAnywhere($this->sender);
        $this->startFault('1400');
        $moved = $this->moveToBOnTheFirstRelayReadInside(IntakeBotService::class, 'mirrorToRelay');

        $this->bot->handle($this->tap(self::SENDER, 'rv:send'));

        $request = IntakeSubmission::query()->sole();
        $this->assertTrue($moved->value, 'the Sender was moved mid-mirror');
        $this->assertSame((int) $this->b->id, (int) IntakeSender::query()->where('telegram_id', self::SENDER)->value('classification_id'));
        $confirmation = app(IntakeMessageCatalog::class)->confirmationFor($request);
        $this->assertSame([$confirmation], $this->mirroredInto(self::RELAY_A), 'delivered where it was checked');
        $this->assertSame([], $this->relayTraffic(self::RELAY_B), 'A\'s request never reached B');
        $this->assertSame(0, IntakeRelayThread::query()->where('telegram_chat_id', self::RELAY_B)->count());
    }

    public function test_a_notice_is_checked_and_copied_from_one_read(): void
    {
        $this->openHomeTopic();
        $request = $this->submissionIn($this->a, 'REQN0A03');
        $before = $this->mirroredInto(self::RELAY_A);
        $moved = $this->moveToBOnTheFirstRelayReadInside(RequestNoticeRelay::class, 'mirror');
        // B's relay has a topic for them too, so a second read would find somewhere to put it.
        IntakeRelayThread::create(['telegram_chat_id' => self::RELAY_B, 'telegram_user_id' => self::SENDER, 'topic_id' => 4402, 'classification_id' => $this->b->id]);

        app(RequestStatusNotifier::class)->statusChanged($request);

        $notice = app(IntakeMessageCatalog::class)->customerStatusUpdated($request);
        $this->assertTrue($moved->value, 'the Sender was moved mid-copy');
        $this->assertSame([...$before, $notice], $this->mirroredInto(self::RELAY_A), 'copied where it was checked');
        $this->assertSame([], $this->mirroredInto(self::RELAY_B));
    }

    public function test_a_holders_confirmation_in_their_own_classification_opens_their_topic(): void
    {
        $this->grantAnywhere($this->sender);
        $this->startFault('1400');
        $this->assertSame(0, IntakeRelayThread::query()->count(), 'the held draft opened no topic');
        $this->assertSame([], $this->relayTraffic(), 'and copied nothing');

        $this->bot->handle($this->tap(self::SENDER, 'rv:send'));

        $request = IntakeSubmission::query()->sole();
        $this->assertSame((int) $this->a->id, (int) $request->classification_id);
        $confirmation = app(IntakeMessageCatalog::class)->confirmationFor($request);
        $this->assertSame($confirmation, $this->telegram->lastRenderedText(self::SENDER));
        $this->assertSame([$confirmation], $this->mirroredInto(self::RELAY_A), 'the filed request is confirmed into their relay');
        $this->assertSame(1, IntakeRelayThread::query()->where('telegram_chat_id', self::RELAY_A)->where('telegram_user_id', self::SENDER)->count(), 'its topic opened as any bot message would');
        $this->assertSame([], $this->relayTraffic(self::RELAY_B));
    }

    public function test_a_holders_confirmation_elsewhere_opens_no_topic(): void
    {
        $this->grantAnywhere($this->sender);
        $this->startFault('2400');

        $this->bot->handle($this->tap(self::SENDER, 'rv:send'));

        $request = IntakeSubmission::query()->sole();
        $this->assertSame((int) $this->b->id, (int) $request->classification_id);
        $this->assertSame(app(IntakeMessageCatalog::class)->confirmationFor($request), $this->telegram->lastRenderedText(self::SENDER));
        $this->assertSame([], $this->relayTraffic());
        $this->assertSame(0, IntakeRelayThread::query()->count());
        $this->telegram->assertNotCalled('createForumTopicDetailed');
    }

    /** The draft's own questions stay held even where the request it finds is the relay's own. */
    public function test_a_duplicate_question_inside_a_held_draft_stays_held(): void
    {
        $this->openHomeTopic();
        $this->grantAnywhere($this->sender);
        $this->startFault('1400');
        $this->bot->handle($this->tap(self::SENDER, 'rv:send'));
        $first = IntakeSubmission::query()->sole();
        $before = $this->relayTraffic();

        $this->startFault('1400');
        $this->bot->handle($this->tap(self::SENDER, 'rv:send'));
        $this->assertSame('duplicate', IntakeConversation::query()->where('telegram_id', self::SENDER)->value('step'));
        $this->bot->handle($this->tap(self::SENDER, 'dup:status'));

        $this->assertContains(app(IntakeMessageCatalog::class)->statusInquiry($first->fresh()), $this->telegram->renderedTexts(self::SENDER));
        $this->assertSame($before, $this->relayTraffic());
    }

    // ---- helpers -----------------------------------------------------------------------------

    /**
     * Every later notice the request gets, in order, through the real
     * surfaces: its Supervisor's approval, a status change, a note and the
     * completion. Returns what the requester was told.
     *
     * @return list<string>
     */
    private function runLaterNotices(IntakeSubmission $request, string $supervisor, IntakeOperator $operator): array
    {
        $messages = app(IntakeMessageCatalog::class);

        $this->pressAs($supervisor, ApprovalCallback::approve($request));
        $request = $request->fresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $request->approval_status);
        $told = [$messages->customerApprovalApproved($request)];

        app(RequestStatusNotifier::class)->statusChanged($request);
        $told[] = $messages->customerStatusUpdated($request);

        $request->forceFill(['note' => 'سيتم الإيقاف مساء اليوم'])->save();
        app(RequestStatusNotifier::class)->noteAdded($request);
        $told[] = $messages->customerNoteAdded($request);

        $this->assertNotNull(app(RequestCompletionService::class)->complete($operator, $request->fresh()));
        $told[] = app(CompletionCardCopy::class)->customerCompleted($request->fresh(), IntakeSubmission::STATUS_DONE);

        return $told;
    }

    /** A fault on this device, up to «إرسال». */
    private function startFault(string $identifier): void
    {
        $this->bot->handle($this->tap(self::SENDER, 'menu:fault'));
        $this->type(self::SENDER, $identifier);
        $this->type(self::SENDER, 'الصحن لا يلتقط');
        $this->bot->handle($this->tap(self::SENDER, 'rq:priority:normal'));
        $this->bot->handle($this->tap(self::SENDER, 'nt:skip'));
    }

    /** Did a bot message about this request reach any relay group? */
    private function reachesARelay(string $chat, IntakeSubmission $submission): bool
    {
        $probe = 'probe '.$submission->reference.' '.random_int(1000, 9999);
        app(RequestNoticeRelay::class)->mirrorBotMessage($chat, $submission, $probe);

        return in_array($probe, [...$this->mirroredInto(self::RELAY_A), ...$this->mirroredInto(self::RELAY_B)], true);
    }

    /**
     * Move the Sender's profile to B the first time their relay is read inside
     * `$class::$method` — after that read has seen A, before anything else can
     * read it. The row is updated beneath the model already loaded, as a
     * concurrent administrator's change would be.
     */
    private function moveToBOnTheFirstRelayReadInside(string $class, string $method): \stdClass
    {
        $moved = new \stdClass;
        $moved->value = false;
        IntakeSender::retrieved(function (IntakeSender $sender) use ($moved, $class, $method): void {
            if ($moved->value || (string) $sender->telegram_id !== self::SENDER) {
                return;
            }
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? null) === $class && ($frame['function'] ?? null) === $method) {
                    IntakeSender::query()->whereKey($sender->getKey())->update(['classification_id' => $this->b->id]);
                    $moved->value = true;

                    return;
                }
            }
        });

        return $moved;
    }

    private function fileStop(string $identifier): IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $this->bot->handle($this->tap(self::SENDER, 'menu:stop'));
        $this->type(self::SENDER, $identifier);
        $this->type(self::SENDER, 'الجهاز لم يعد مستخدماً');
        $this->bot->handle($this->tap(self::SENDER, 'nt:skip'));
        $this->bot->handle($this->tap(self::SENDER, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->firstOrFail();
    }

    private function openHomeTopic(): void
    {
        $this->type(self::SENDER, self::SUPPORT);
        $this->assertSame(1, IntakeRelayThread::query()->where('telegram_chat_id', self::RELAY_A)->where('telegram_user_id', self::SENDER)->count());
    }

    private function staleThread(string $relay, Classification $classification): void
    {
        IntakeRelayThread::create([
            'telegram_chat_id' => $relay,
            'telegram_user_id' => self::SENDER,
            'topic_id' => 9901,
            'classification_id' => $classification->id,
        ]);
    }

    private function submissionIn(?Classification $classification, string $reference): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT'.substr($reference, -4).'0000',
            'holder_name' => 'Ahmad Ali', 'device_type' => 'mini', 'sender_telegram_id' => self::SENDER,
            'classification_id' => $classification?->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $submission->forceFill(['confirmation_telegram_message_id' => 4242])->save();

        return $submission->fresh();
    }

    private function activatedJob(Classification $classification): IntakeActivationJob
    {
        $submission = $this->submissionIn($classification, 'REQN0J'.($classification->is($this->a) ? 'A' : 'B').'1');
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M'.random_int(1000, 9999), 'type' => 'legacy']);
        $account->forceFill(['device_type' => DeviceType::Mini, 'classification_id' => $classification->id])->save();

        return IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => $classification->name, 'device_type' => DeviceType::Mini,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'Ahmad Ali',
            'entity' => 'فرع', 'distribution_place' => 'مكان',
            'status' => ActivationStatus::Activated, 'processed_at' => now(),
        ]);
    }

    private function type(string $chat, string $text): void
    {
        $id = $this->nextMessageId++;
        $this->typed[$id] = $text;
        $this->bot->handle(['message' => [
            'message_id' => $id,
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'first_name' => 'Requester'],
            'text' => $text,
        ]]);
    }

    /** @return list<string> requester messages copied into this relay */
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

    /**
     * No message to the requester asked the client to mirror it.
     *
     * The client's own mirror copies into every relay thread on record, which
     * is exactly what the rule replaced; the recording fake does not perform
     * it, so a send that still asked for it would otherwise pass unseen.
     */
    private function assertNoSendMirrorsItself(): void
    {
        foreach ($this->telegram->renderHistoryFor(self::SENDER) as $message) {
            $this->assertFalse($message->mirrorToRelay, 'the requester\'s send mirrored itself: '.mb_substr($message->text, 0, 40));
        }
    }

    /** @return list<string> */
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
    private function relayTraffic(?string $relay = null): array
    {
        if ($relay !== null) {
            return [...$this->copiedInto($relay), ...$this->mirroredInto($relay)];
        }

        return [...$this->relayTraffic(self::RELAY_A), ...$this->relayTraffic(self::RELAY_B)];
    }
}
