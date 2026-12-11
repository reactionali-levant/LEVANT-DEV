<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * The completion interaction, redesigned: the note comes BEFORE the customer
 * hears anything.
 *
 * ## What the owner rejected
 *
 * Pressing an outcome used to update the request, notify the requester, and
 * then say «تم إشعار العميل بالحالة. أرسل ملاحظة الآن…». The note therefore
 * always arrived as a second message about a decision the person had already
 * read and acted on — and the copy announced the notification as a completed
 * fact before the operator had had any chance to shape it.
 *
 * ## The shape now
 *
 *   st:done / st:notdone  ->  STAGE the outcome, draw a card, tell nobody
 *   cf:fin / cf:note      ->  account fields, only where an effect will apply
 *   cf:cust               ->  the message the customer will receive
 *   cf:done               ->  ONE transaction, then ONE notification carrying it
 *
 * Every test here is about that ordering. The two that matter most are the
 * negative ones — nothing reaches the requester before إنهاء, and nothing
 * internal ever reaches them at all.
 */
final class StagedCompletionUxTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const OPERATOR = '700';

    private const REQUESTER = '500';

    private FakeIntakeTelegramClient $telegram;

    // ---- 1: the press stages and tells nobody ---------------------------------

    public function test_pressing_an_outcome_leaves_the_request_pending(): void
    {
        [$operator, $submission, $account] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->fresh()->service_status);
        $this->assertRequesterToldNothing();

        $draft = IntakeCompletionDraft::query()->where('submission_id', $submission->id)->firstOrFail();
        $this->assertSame(IntakeSubmission::STATUS_DONE, $draft->target_status);
        $this->assertNotNull($draft->card_message_id, 'no completion card was established');
    }

    public function test_the_card_offers_the_three_fields_for_a_successful_lifecycle_outcome(): void
    {
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame([
            "cf:fin:{$submission->id}",
            "cf:note:{$submission->id}",
            "cf:cust:{$submission->id}",
            "cf:done:{$submission->id}",
        ], $this->lastCardFor($operator)->callbackData());
    }

    // ---- 2: the customer note is captured, and still nothing is sent ----------

    public function test_a_customer_note_is_held_in_the_draft_and_previewed(): void
    {
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'تم إيقاف الخدمة بناءً على طلبكم');

        $draft = IntakeCompletionDraft::query()->where('submission_id', $submission->id)->firstOrFail();
        $this->assertSame('تم إيقاف الخدمة بناءً على طلبكم', $draft->customer_note);

        // Not on the request yet — that column is what `/ملاحظة` and the
        // requester's own screens read.
        $this->assertNull($submission->fresh()->note);
        $this->assertRequesterToldNothing();

        // And the card shows it as captured.
        $card = $this->lastCardFor($operator);
        $this->assertStringContainsString('✓ ملاحظة للعميل', $card->text);
        $this->assertStringContainsString('تم إيقاف الخدمة بناءً على طلبكم', $card->text);
    }

    // ---- 3: finishing -------------------------------------------------------

    public function test_finishing_commits_everything_and_notifies_once_with_the_note(): void
    {
        [$operator, $submission, $account] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'تم إيقاف الخدمة بناءً على طلبكم');
        $this->press($operator, "cf:done:{$submission->id}");

        $fresh = $submission->fresh();
        $this->assertSame(IntakeSubmission::STATUS_DONE, $fresh->status);
        $this->assertSame('تم إيقاف الخدمة بناءً على طلبكم', $fresh->note);
        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $submission->id]);

        // ONE message, and it carries the note.
        $sent = $this->requesterMessages();
        $this->assertCount(1, $sent, 'the requester was told a different number of times than once');
        $this->assertStringContainsString('تم إيقاف الخدمة بناءً على طلبكم', $sent[0]->text);
        $this->assertStringContainsString($fresh->reference, $sent[0]->text);
    }

    public function test_finishing_without_a_customer_note_still_works(): void
    {
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertNull($submission->fresh()->note);
        $this->assertCount(1, $this->requesterMessages());
    }

    public function test_the_completion_card_ends_with_no_actionable_buttons(): void
    {
        /*
         * The card evolves in place into a compact summary rather than leaving
         * a live إنهاء above a separate "تم إنهاء" message — so the assertion is
         * on the FINAL state of that one message, not on the history of edits
         * that led to it.
         */
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $cardId = (int) IntakeCompletionDraft::query()->value('card_message_id');

        $this->press($operator, "cf:done:{$submission->id}");

        $final = $this->lastRenderOf($operator, $cardId);
        $this->assertSame([], $final->callbackData(), 'the finished card still has buttons');
        $this->assertStringContainsString('تم إنهاء الطلب', $final->text);
    }

    // ---- 5 and 7: not_done ---------------------------------------------------

    /** @return array<string,array{0:string}> */
    public static function everyRequestType(): array
    {
        return [
            'إيقاف' => ['device_stop'],
            'إيقاف مؤقت' => ['device_temporary_stop'],
            'إعادة تفعيل' => ['stopped_device_reactivation'],
            'بلاغ عطل' => ['fault'],
            'كلمة المرور' => ['password_change'],
        ];
    }

    #[DataProvider('everyRequestType')]
    public function test_not_done_stages_and_offers_only_the_customer_note(string $command): void
    {
        [$operator, $submission, $account] = $this->fixture($command);

        $this->press($operator, "st:notdone:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertRequesterToldNothing();
        $this->assertSame([
            "cf:cust:{$submission->id}",
            "cf:done:{$submission->id}",
        ], $this->lastCardFor($operator)->callbackData());

        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
        // No operation happened, so nothing was written to the account.
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->fresh()->service_status);
        $this->assertCount(1, $this->requesterMessages());
    }

    // ---- 6: a request type with no account effect ----------------------------

    public function test_a_fault_gets_the_same_staged_interaction(): void
    {
        [$operator, $submission] = $this->fixture('fault');

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertRequesterToldNothing();
        $this->assertSame([
            "cf:cust:{$submission->id}",
            "cf:done:{$submission->id}",
        ], $this->lastCardFor($operator)->callbackData(), 'a fault was offered account fields');

        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
    }

    public function test_no_data_entry_task_is_created_without_an_account_effect(): void
    {
        /*
         * A completion card existing is not a reason to queue workbook work.
         * Both ways of having no effect are covered: a request type that has
         * none, and a `not_done` on one that would have.
         */
        [$operator, $fault] = $this->fixture('fault');
        $this->press($operator, "st:done:{$fault->id}");
        $this->press($operator, "cf:done:{$fault->id}");

        [$operator2, $stop] = $this->fixture('device_stop', operatorChat: '701', number: '110');
        $this->press($operator2, "st:notdone:{$stop->id}");
        $this->press($operator2, "cf:done:{$stop->id}");

        $this->assertSame(0, ActivationDataEntryTask::query()->count());
    }

    // ---- 8, 9, 10: the three notes stay apart --------------------------------

    public function test_the_internal_note_and_the_financial_status_never_reach_the_requester(): void
    {
        [$operator, $submission, $account] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, 'FINSECRET');
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'INTERNALSECRET');
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'رسالة للعميل');
        $this->press($operator, "cf:done:{$submission->id}");

        $requester = implode("\n", array_map(fn ($m) => $m->text, $this->requesterMessages()));

        $this->assertStringContainsString('رسالة للعميل', $requester);
        $this->assertStringNotContainsString('FINSECRET', $requester, 'the financial status reached the customer');
        $this->assertStringNotContainsString('INTERNALSECRET', $requester, 'the internal note reached the customer');

        // And each landed where it belongs.
        $fresh = $account->fresh();
        $this->assertSame('FINSECRET', $fresh->financial_status);
        $this->assertStringContainsString('INTERNALSECRET', (string) $fresh->notes);
        $this->assertSame('رسالة للعميل', $submission->fresh()->note);
    }

    public function test_the_customer_note_is_stored_on_the_request_and_not_on_the_account(): void
    {
        [$operator, $submission, $account] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'CUSTOMERSECRET');
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame('CUSTOMERSECRET', $submission->fresh()->note);
        $this->assertStringNotContainsString(
            'CUSTOMERSECRET',
            (string) $account->fresh()->notes,
            'the customer note was written into the account',
        );
    }

    // ---- 11 and 12: idempotency ---------------------------------------------

    public function test_a_double_finish_produces_exactly_one_of_everything(): void
    {
        [$operator, $submission, $account] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'رسالة واحدة');
        $this->press($operator, "cf:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame('رسالة واحدة', $submission->fresh()->note);
        $this->assertCount(1, $this->requesterMessages(), 'the requester was told twice');
        $this->assertSame(1, ActivationDataEntryTask::query()->count());
        $this->assertSame(
            1,
            AuditEvent::query()->where('action', 'intake.request.completed')->count(),
        );
        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
    }

    public function test_repeating_the_outcome_press_reuses_the_one_draft(): void
    {
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'نص محفوظ');
        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(1, IntakeCompletionDraft::query()->count(), 'a second draft was created');
        $this->assertSame(
            'نص محفوظ',
            IntakeCompletionDraft::query()->firstOrFail()->customer_note,
            'a re-press threw away what the operator had typed',
        );
    }

    public function test_correcting_the_outcome_restages_without_losing_the_note(): void
    {
        // An operator who pressed the wrong button presses the other one. The
        // outcome is overwritten; what they typed is not.
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'نص محفوظ');
        $this->press($operator, "st:notdone:{$submission->id}");

        $draft = IntakeCompletionDraft::query()->firstOrFail();
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $draft->target_status);
        $this->assertSame('نص محفوظ', $draft->customer_note);
    }

    // ---- 13: a rendering failure must not strand the operator -----------------

    public function test_a_card_that_cannot_be_drawn_leaves_the_original_actions_alone(): void
    {
        /*
         * The safety ordering. The original keyboard comes off only once there
         * is durable state AND a card on screen — so a Telegram failure leaves
         * the operator with the buttons they started with rather than with
         * nothing at all.
         */
        [$operator, $submission] = $this->fixture();
        $this->telegram->failSends();

        $this->press($operator, "st:done:{$submission->id}");

        $edits = array_filter(
            $this->telegram->renderHistoryFor(self::OPERATOR),
            fn (RenderedTelegramMessage $m): bool => $m->isEdit(),
        );

        $this->assertSame([], $edits, 'the original request card was edited with no card to replace it');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertRequesterToldNothing();
    }

    // ---- 14: the queue --------------------------------------------------------

    public function test_a_completed_request_leaves_the_operator_queue(): void
    {
        [$operator, $submission] = $this->fixture();

        $before = $this->queueText($operator);
        $this->assertStringContainsString($submission->reference, $before);

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertStringNotContainsString(
            $submission->reference,
            $this->queueText($operator),
            'a completed request is still in /طلباتي',
        );
    }

    public function test_a_staged_request_is_still_in_the_queue(): void
    {
        // The control: staging is not completing, so the request is still the
        // operator's work and must still be listed.
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertStringContainsString($submission->reference, $this->queueText($operator));
    }

    // ---- 15: the later note still works --------------------------------------

    public function test_the_post_completion_note_command_still_works(): void
    {
        /*
         * `/ملاحظة <reference>` adds a customer note to a request that is
         * already finished. It is a different workflow from the card — a second
         * thought after the fact — and the owner asked for it to be kept.
         */
        [$operator, $submission] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->say($operator, "/ملاحظة {$submission->reference}");
        $this->say($operator, 'ملاحظة لاحقة');

        $this->assertStringContainsString('ملاحظة لاحقة', (string) $submission->fresh()->note);

        $requester = implode("\n", array_map(fn ($m) => $m->text, $this->requesterMessages()));
        $this->assertStringContainsString('ملاحظة لاحقة', $requester);
    }

    // ---- a draft from before staging existed ---------------------------------

    public function test_a_pre_staging_draft_is_refused_rather_than_guessed(): void
    {
        /*
         * Every draft open when this deployed carries no `target_status`.
         * Inferring `done` would be almost always right — the old card only
         * opened on a successful lifecycle press — and "almost always" is not a
         * basis for completing a request, changing an account and telling a
         * customer it happened.
         *
         * It fails into a recoverable state: the operator presses the outcome
         * again and everything they typed survives.
         */
        [$operator, $submission] = $this->fixture();

        $draft = new IntakeCompletionDraft;
        $draft->forceFill([
            'submission_id' => $submission->id,
            'operator_telegram_id' => $operator->telegram_id,
            'account_note' => 'كُتبت قبل النشر',
            'target_status' => null,
        ])->save();

        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertRequesterToldNothing();
        $this->assertDatabaseHas('intake_completion_drafts', ['submission_id' => $submission->id]);

        // Recoverable: one press, and nothing typed was lost.
        $this->press($operator, "st:done:{$submission->id}");
        $this->assertSame('كُتبت قبل النشر', IntakeCompletionDraft::query()->firstOrFail()->account_note);

        $this->press($operator, "cf:done:{$submission->id}");
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
    }

    // ---- the original Operator card is retired -------------------------------

    public function test_staging_takes_the_buttons_off_the_original_request_card(): void
    {
        /*
         * The owner's second pain: after handling a batch, every original card
         * still carried its action keyboard and an operator scrolling the chat
         * could not tell which ones they had already dealt with.
         *
         * The buttons come off, and the body says why — a card whose keyboard
         * simply vanished reads as broken rather than as handled.
         */
        [$operator, $submission] = $this->fixture();
        $originId = $this->pressFrom($operator, "st:done:{$submission->id}", 4242);

        $original = $this->lastRenderOf($operator, $originId);

        $this->assertSame([], $original->callbackData(), 'the original card kept its actions');
        $this->assertStringContainsString('تم اختيار الإجراء', $original->text);
        $this->assertStringContainsString('بانتظار الإنهاء', $original->text);
        $this->assertStringContainsString($submission->reference, $original->text);
    }

    public function test_finishing_marks_the_original_card_as_finished(): void
    {
        [$operator, $submission] = $this->fixture();
        $originId = $this->pressFrom($operator, "st:done:{$submission->id}", 4242);

        $this->press($operator, "cf:done:{$submission->id}");

        $original = $this->lastRenderOf($operator, $originId);

        $this->assertSame([], $original->callbackData());
        $this->assertStringContainsString('تم إنهاء الطلب', $original->text);
    }

    public function test_the_staged_card_names_the_outcome_that_was_pressed(): void
    {
        // The control for the two above: a fixed «تم» would satisfy both while
        // telling an operator the opposite of what they chose.
        [$operator, $submission] = $this->fixture();
        $originId = $this->pressFrom($operator, "st:notdone:{$submission->id}", 4242);

        $this->assertStringContainsString('لم يتم', $this->lastRenderOf($operator, $originId)->text);
    }

    public function test_a_stale_press_on_a_finished_request_mutates_nothing(): void
    {
        /*
         * A second operator — or the same one on an old copy of the card —
         * pressing an outcome after the request is closed. It must change no
         * state, and it must say so rather than failing silently.
         */
        [$operator, $submission, $account] = $this->fixture();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $sentBefore = count($this->requesterMessages());
        $statusBefore = $account->fresh()->service_status;

        $this->press($operator, "st:notdone:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status, 'a stale press reopened the request');
        $this->assertSame($statusBefore, $account->fresh()->service_status);
        $this->assertCount($sentBefore, $this->requesterMessages(), 'a stale press notified the requester again');
        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'a stale press created a draft');

        $operatorText = implode("\n", array_map(
            fn (RenderedTelegramMessage $m): string => $m->text,
            $this->telegram->renderHistoryFor($operator->telegram_id),
        ));
        $this->assertStringContainsString('تمت معالجة الطلب مسبقاً', $operatorText);
    }

    // ---- helpers --------------------------------------------------------------

    /** @return array{0:IntakeOperator,1:IntakeSubmission,2:StarlinkAccount} */
    private function fixture(
        string $command = 'device_stop',
        string $operatorChat = self::OPERATOR,
        string $number = '109',
    ): array {
        $user = User::factory()->create([
            'is_admin' => true,
            'telegram_chat_id' => $operatorChat,
            'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $operatorChat]);

        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::NotYetActivated->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQ'.random_int(10000, 99999),
            'command' => $command,
            'identifier_type' => 'account',
            'identifier_value' => $number,
            'sender_telegram_id' => self::REQUESTER,
            'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
        ]);

        if (! isset($this->telegram)) {
            $this->telegram = $this->fakeIntakeTelegram();
        }

        return [$operator, $submission->fresh(), $account->fresh()];
    }

    /** Press from a KNOWN originating message, so its edits can be found. */
    private function pressFrom(IntakeOperator $operator, string $data, int $messageId): int
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1000, 99999),
            'from' => ['id' => $operator->telegram_id],
            'message' => [
                'message_id' => $messageId,
                'chat' => ['id' => $operator->telegram_id],
            ],
            'data' => $data,
        ]]);

        return $messageId;
    }

    private function press(IntakeOperator $operator, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1000, 99999),
            'from' => ['id' => $operator->telegram_id],
            'message' => [
                'message_id' => random_int(100, 999),
                'chat' => ['id' => $operator->telegram_id],
            ],
            'data' => $data,
        ]]);
    }

    private function say(IntakeOperator $operator, string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'chat' => ['id' => $operator->telegram_id, 'type' => 'private'],
            'from' => ['id' => $operator->telegram_id],
            'text' => $text,
        ]]);
    }

    /**
     * The live completion card, found by ITS OWN message id.
     *
     * Not "the last thing the operator saw": the original request message is
     * edited after the card is drawn, so the most recent render belongs to a
     * different message. Looking the card up by `card_message_id` is also the
     * stronger assertion, because it proves the card evolved in place rather
     * than being reposted.
     */
    private function lastCardFor(IntakeOperator $operator): RenderedTelegramMessage
    {
        $cardId = IntakeCompletionDraft::query()->value('card_message_id');
        $this->assertNotNull($cardId, 'no completion card was established');

        return $this->lastRenderOf($operator, (int) $cardId);
    }

    /** The most recent render of one message id. */
    private function lastRenderOf(IntakeOperator $operator, int $messageId): RenderedTelegramMessage
    {
        $matches = array_values(array_filter(
            $this->telegram->renderHistoryFor($operator->telegram_id),
            fn (RenderedTelegramMessage $m): bool => $m->messageId === $messageId,
        ));

        $this->assertNotEmpty($matches, "message {$messageId} was never rendered");

        return $matches[array_key_last($matches)];
    }

    /** @return list<RenderedTelegramMessage> */
    private function requesterMessages(): array
    {
        return array_values($this->telegram->renderHistoryFor(self::REQUESTER));
    }

    private function assertRequesterToldNothing(): void
    {
        $this->assertSame(
            [],
            $this->requesterMessages(),
            'the requester heard something before إنهاء',
        );
    }

    private function queueText(IntakeOperator $operator): string
    {
        $before = count($this->telegram->renderHistoryFor($operator->telegram_id));
        app(OperatorBotService::class)->handleMessage($operator->fresh(), $operator->telegram_id, '/mine');

        $after = array_slice($this->telegram->renderHistoryFor($operator->telegram_id), $before);

        return implode("\n", array_map(fn ($m) => $m->text, $after));
    }
}
