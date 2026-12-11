<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Three notes, three fields, and the one that used to eat the others.
 *
 * The request wizard captures the requester's own words, and the operator
 * captures a completion note that is sent to the customer. Both were written to
 * `intake_submissions.note`, so completing a request silently destroyed what
 * the requester had written — the second writer simply overwrote the first, and
 * nothing on screen said so.
 *
 * They are now separate columns:
 *
 *   requester_note  the requester's wizard note
 *   note            the operator's completion note, customer-visible
 *
 * and the internal account note that Billing/the operator may add during
 * completion is a third thing entirely, living on `starlink_accounts.notes` and
 * never leaving the estate. That one is covered by the completion tests; what
 * this file pins is that the first two cannot overwrite each other.
 */
final class RequestNoteSeparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_completion_note_does_not_destroy_the_requester_note(): void
    {
        $submission = $this->submission(['requester_note' => 'الجهاز في الطابق الثاني']);

        app(SubmissionStatusService::class)->change(
            $this->admin(),
            $submission,
            IntakeSubmission::STATUS_DONE,
            'تم الإيقاف من لوحة المزود',
            true,
        );

        $submission->refresh();
        $this->assertSame(
            'الجهاز في الطابق الثاني',
            $submission->requester_note,
            'completing the request overwrote what the requester wrote',
        );
        $this->assertSame('تم الإيقاف من لوحة المزود', $submission->note);
    }

    public function test_the_requester_note_survives_a_completion_that_carries_no_note(): void
    {
        // The control: the common case is an operator who completes without
        // typing anything, and `noteProvided: false` must leave both alone.
        $submission = $this->submission([
            'requester_note' => 'الرجاء التنسيق مع المشرف',
            'note' => 'ملاحظة سابقة للعميل',
        ]);

        app(SubmissionStatusService::class)->change(
            $this->admin(), $submission, IntakeSubmission::STATUS_DONE, null, false,
        );

        $submission->refresh();
        $this->assertSame('الرجاء التنسيق مع المشرف', $submission->requester_note);
        $this->assertSame('ملاحظة سابقة للعميل', $submission->note);
    }

    public function test_the_two_notes_are_independent_in_both_directions(): void
    {
        // A request filed with no note at all, completed with one, is the
        // mirror of the first case: the completion note must not appear as
        // though the requester had written it.
        $submission = $this->submission(['requester_note' => null]);

        app(SubmissionStatusService::class)->change(
            $this->admin(), $submission, IntakeSubmission::STATUS_DONE, 'أُغلق الطلب', true,
        );

        $submission->refresh();
        $this->assertNull($submission->requester_note, 'a completion note leaked into the requester field');
        $this->assertSame('أُغلق الطلب', $submission->note);
    }

    public function test_the_operator_card_shows_both_notes_and_tells_them_apart(): void
    {
        /*
         * The operator is the one reader who legitimately sees both: the
         * requester's words are why the request exists, and the completion note
         * is what was said back to the customer. They must be labelled, or the
         * operator cannot tell which of the two they are looking at.
         */
        $submission = $this->submission([
            'requester_note' => 'الجهاز في الطابق الثاني',
            'note' => 'تم الإيقاف من لوحة المزود',
        ]);

        $card = app(IntakeMessageCatalog::class)->operatorCard($submission->fresh());

        $this->assertStringContainsString('الجهاز في الطابق الثاني', $card, 'the requester note is missing from the operator card');
        $this->assertStringContainsString('تم الإيقاف من لوحة المزود', $card);
        $this->assertStringContainsString('ملاحظة مقدّم الطلب:', $card);
    }

    public function test_the_operator_card_omits_a_note_that_is_not_there(): void
    {
        // The control: labels appear because there is something to label, not
        // as empty furniture on every card.
        $card = app(IntakeMessageCatalog::class)->operatorCard($this->submission()->fresh());

        $this->assertStringNotContainsString('ملاحظة مقدّم الطلب:', $card);
    }

    /** @param array<string,mixed> $attributes */
    private function submission(array $attributes = []): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => 'REQNOTE'.random_int(1000, 9999),
            'command' => 'stop',
            'identifier_type' => 'account',
            'identifier_value' => '109',
            'holder_name' => 'عميل',
            'sender_telegram_id' => '500',
            'status' => IntakeSubmission::STATUS_PENDING,
            'payload' => [],
            ...$attributes,
        ])->save();

        return $submission->fresh();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }
}
