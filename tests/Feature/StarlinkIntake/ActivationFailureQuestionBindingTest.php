<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Services\ActivationTelegramHandler;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TG-02: the supplier's «ما سبب عدم التفعيل؟» and the answer that closes it.
 *
 * A supplier could hold two open failure questions — one per device they
 * pressed «❌» on — and a typed reason names no device. The answer to the
 * question asked LAST closed whichever the database returned first: another
 * customer's request failed with those words, and its requester was told
 * (reproduced 2026-10-09, before this fix: job A failed with B's reason).
 *
 * The rules every test here is a case of: one open question per supplier; an
 * answer that names its question (a reply, a button on it) closes that one or
 * nothing; an answer that names none closes the only open one, or nothing when
 * there are two; the question says which device it is about.
 */
final class ActivationFailureQuestionBindingTest extends TestCase
{
    use EmailUsedFixtures;
    use RefreshDatabase;

    private const SERIAL_B = '4PBA05918911';

    public function test_a_second_question_waits_until_the_first_is_answered(): void
    {
        [$jobA] = $this->pendingJobWithFailToken();
        $jobB = $this->secondPendingJob();

        $this->tap('ia:fail_token_1234567890abc');
        $this->tap('ia:fail_token_1234567890abc_REQK0002');

        $this->assertSame(1, IntakeActivationFailurePrompt::query()->where('active_slot', 1)->count(), 'one supplier holds two open questions');
        $this->assertStringContainsString('سؤال مفتوح', (string) $this->telegram->lastCallbackAcknowledgement()['text']);
        $this->assertSame(ActivationStatus::Pending, $jobB->fresh()->status, 'the second device is untouched');
        $this->assertNull(IntakeActivationAction::query()->where('activation_job_id', $jobB->id)->where('action', 'fail')->value('claimed_at'), 'its button is still usable');

        // The answer can only be for the one open question.
        $this->privately('السبب الخاص بالجهاز الأول');
        $this->assertSame(ActivationStatus::Failed, $jobA->fresh()->status);
        $this->assertSame('السبب الخاص بالجهاز الأول', $jobA->fresh()->failure_reason);
        $this->assertSame(ActivationStatus::Pending, $jobB->fresh()->status);

        // Now the second device's «❌» opens its own question, naming it.
        $this->tap('ia:fail_token_1234567890abc_REQK0002');
        $prompt = IntakeActivationFailurePrompt::query()->where('active_slot', 1)->sole();
        $this->assertSame($jobB->id, $prompt->activation_job_id);
        $this->assertStringContainsString(self::SERIAL_B, (string) $this->telegram->lastRenderedText(self::SUPPLIER));
    }

    public function test_the_question_names_its_device(): void
    {
        $this->pendingJobWithFailToken();

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertStringContainsString('ما سبب عدم التفعيل للجهاز '.self::SERIAL, (string) $this->telegram->lastRenderedText(self::SUPPLIER));
    }

    /**
     * Two questions already open — rows from before one-question-per-supplier.
     * A plain answer names neither, so it closes neither; a reply to B's
     * question closes B and only B, and only B's requester hears.
     */
    public function test_two_open_questions_never_take_a_guess_and_a_reply_closes_its_own(): void
    {
        [[$jobA], [$jobB]] = $this->twoOpenQuestions();

        $this->privately('سبب بلا عنوان');

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $jobA->fresh()->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $jobB->fresh()->status);
        $this->assertStringContainsString('رُدّ (Reply) على رسالة السؤال', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
        $this->assertSenderHeardNothing();

        $this->privately('السبب الخاص بالجهاز الثاني', replyTo: 78);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $jobA->fresh()->status, 'the other device took the answer');
        $this->assertNull($jobA->fresh()->failure_reason);
        $this->assertSame(ActivationStatus::Failed, $jobB->fresh()->status);
        $this->assertSame('السبب الخاص بالجهاز الثاني', $jobB->fresh()->failure_reason);
        $told = implode("\n", $this->telegram->renderedTexts(self::SENDER));
        $this->assertStringContainsString('REQK0002', $told);
        $this->assertStringNotContainsString('REQK0001', $told);
    }

    /** A reply to some other message names no question: with one open, it is that one. */
    public function test_a_reply_to_an_unrelated_message_is_read_as_the_one_open_question(): void
    {
        [$job] = $this->awaitingJob();

        $this->privately('سبب في رد على رسالة أخرى', replyTo: 9999);

        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
    }

    public function test_a_reply_to_a_question_no_longer_open_files_nothing(): void
    {
        [[$jobA, $promptA], [$jobB]] = $this->twoOpenQuestions();
        $this->privately('السبب الأول', replyTo: 77);
        $this->assertSame(FailurePromptStatus::Consumed, $promptA->fresh()->status);

        $this->privately('رد متأخر على السؤال الأول', replyTo: 77);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $jobB->fresh()->status, 'a late reply closed the next question');
        $this->assertSame('السبب الأول', $jobA->fresh()->failure_reason);
        $this->assertStringContainsString('لم يعد مفتوحاً', (string) $this->telegram->lastRenderedText(self::SUPPLIER));
    }

    public function test_a_reason_button_left_on_an_old_question_answers_nothing(): void
    {
        [[$jobA, $promptA], [$jobB]] = $this->twoOpenQuestions();
        $promptA->forceFill(['status' => FailurePromptStatus::Abandoned])->save();

        $this->tapOn('iafr:invalid_serial', 77);

        $this->assertSame(ActivationStatus::AwaitingFailureReason, $jobB->fresh()->status);
        $this->assertNull($jobB->fresh()->failure_reason_code);

        // The control: the same button on B's own question concludes B.
        $this->tapOn('iafr:invalid_serial', 78);
        $this->assertSame(ActivationStatus::Failed, $jobB->fresh()->status);
    }

    public function test_the_email_used_offer_is_for_the_question_it_was_tapped_on(): void
    {
        [, [, $promptB]] = $this->twoOpenQuestions();
        $this->readyStock('790');

        $this->tapOn('iafr:email_used', 78);

        $this->assertContains('iatn:'.$promptB->id, $this->telegram->lastRenderedCallbacks(self::SUPPLIER));
    }

    public function test_cancelling_with_two_open_needs_a_reply_and_cancels_only_that_one(): void
    {
        [[$jobA, $promptA], [$jobB, $promptB]] = $this->twoOpenQuestions();

        $this->privately('/الغاء');
        $this->assertSame(FailurePromptStatus::Ready, $promptA->fresh()->status);
        $this->assertSame(FailurePromptStatus::Ready, $promptB->fresh()->status);

        $this->privately('/الغاء', replyTo: 77);

        $this->assertSame(FailurePromptStatus::Closed, $promptA->fresh()->status);
        $this->assertSame(ActivationStatus::Pending, $jobA->fresh()->status);
        $this->assertSame(FailurePromptStatus::Ready, $promptB->fresh()->status);
        $this->assertSame(ActivationStatus::AwaitingFailureReason, $jobB->fresh()->status);
    }

    /** A question whose time ran out holds nothing back: abandoned, its job waiting again. */
    public function test_an_expired_question_of_another_device_does_not_block_the_next(): void
    {
        [$jobA, , $promptA] = $this->awaitingJob();
        $promptA->forceFill(['expires_at' => now()->subMinute()])->save();
        $jobB = $this->secondPendingJob();

        $this->tap('ia:fail_token_1234567890abc_REQK0002');

        $this->assertSame(FailurePromptStatus::Abandoned, $promptA->fresh()->status);
        $this->assertSame(ActivationStatus::Pending, $jobA->fresh()->status);
        $this->assertSame($jobB->id, IntakeActivationFailurePrompt::query()->where('active_slot', 1)->sole()->activation_job_id);
        $this->assertTrue(AuditEvent::where('action', 'intake.activation.failure_prompt_expired')->exists());
    }

    /** Another supplier's open question is theirs: it never stops this one. */
    public function test_another_suppliers_question_does_not_count(): void
    {
        $other = $this->otherBilling('901');
        $this->awaitingJob(reference: 'REQK0003', number: '772', serial: '4PBA05918912', billing: $other);
        [$job] = $this->pendingJobWithFailToken();

        $this->tap('ia:fail_token_1234567890abc');

        $this->assertSame($job->id, IntakeActivationFailurePrompt::query()
            ->where('billing_user_id', $this->billing->id)->where('active_slot', 1)->sole()->activation_job_id);
    }

    // ---- helpers ---------------------------------------------------------------------

    private function secondPendingJob(): IntakeActivationJob
    {
        [$job] = $this->awaitingJob(reference: 'REQK0002', number: '771', serial: self::SERIAL_B, withPrompt: false, status: ActivationStatus::Pending);
        IntakeActivationAction::where('activation_job_id', $job->id)->update(['invalidated_at' => null, 'claimed_at' => null, 'claimed_by_user_id' => null]);

        return $job;
    }

    /**
     * Two questions open for the one supplier, as rows from before the rule
     * can leave them: A on message 77, B on message 78.
     *
     * @return array{array{IntakeActivationJob,IntakeActivationFailurePrompt},array{IntakeActivationJob,IntakeActivationFailurePrompt}}
     */
    private function twoOpenQuestions(): array
    {
        [$jobA, , $promptA] = $this->awaitingJob();
        [$jobB, , $promptB] = $this->awaitingJob(reference: 'REQK0002', number: '771', serial: self::SERIAL_B);
        $promptB->forceFill(['telegram_message_id' => 78])->save();

        return [[$jobA, $promptA], [$jobB, $promptB->fresh()]];
    }

    private function tapOn(string $data, int $messageId): void
    {
        app(ActivationTelegramHandler::class)->handleCallback([
            'id' => 'cb'.random_int(1000, 99999), 'data' => $data,
            'from' => ['id' => (int) self::SUPPLIER],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => (int) self::SUPPLIER]],
        ]);
    }

    private function privately(string $text, ?int $replyTo = null): void
    {
        $message = [
            'message_id' => random_int(1000, 1_000_000),
            'chat' => ['id' => (int) self::SUPPLIER, 'type' => 'private'],
            'from' => ['id' => (int) self::SUPPLIER],
            'text' => $text,
        ];
        if ($replyTo !== null) {
            $message['reply_to_message'] = ['message_id' => $replyTo];
        }
        app(IntakeBotService::class)->handle(['update_id' => random_int(1, 1_000_000), 'message' => $message]);
    }
}
