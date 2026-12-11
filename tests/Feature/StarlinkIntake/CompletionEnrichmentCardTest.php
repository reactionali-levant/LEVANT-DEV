<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * The optional enrichment card, between "تم الإيقاف" and the request closing.
 *
 * Completing a stop used to be one press: the status changed, the customer was
 * told, and that was that. Two things the operator knows at exactly that moment
 * had nowhere to go — what the provider is charging, and whatever is worth
 * recording on the account for whoever looks at it next.
 *
 * So the press now opens a card instead of finalising. Both fields are
 * optional; إنهاء finishes with whatever was given, including nothing.
 *
 * ## One message
 *
 * The card is drawn on ONE bot message and edited in place. A card that posted
 * a new message per field would leave the operator with a column of stale
 * keyboards, every one of them still tappable, which is the failure the wizard
 * presenter exists to prevent — and this is the same interaction.
 *
 * ## Ownership is not what changed here
 *
 * The actor is the same intake operator who could always complete these
 * requests. `CompletionAuthorizationTest` is what pins that; this file assumes
 * it and tests the card.
 */
final class CompletionEnrichmentCardTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    public function test_pressing_done_on_a_stop_opens_the_card_and_finalizes_nothing(): void
    {
        [$operator, $submission, $account] = $this->stopFixture();
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(
            IntakeSubmission::STATUS_PENDING,
            $submission->fresh()->status,
            'the request was finalised before the operator had finished with the card',
        );
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->fresh()->service_status);
        $telegram->assertRendered(fn ($chat, $message) => $chat === $operator->telegram_id
            && str_contains($message, 'الحالة المالية')
            && str_contains($message, 'ملاحظات')
            && str_contains($message, 'إنهاء'))->once();
    }

    public function test_a_captured_field_is_ticked_and_stops_being_offered(): void
    {
        [$operator, $submission] = $this->stopFixture();
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, 'مدفوع حتى 2026-09-01');

        $draft = IntakeCompletionDraft::query()->where('submission_id', $submission->id)->firstOrFail();
        $this->assertSame('مدفوع حتى 2026-09-01', $draft->financial_status);

        $last = $this->lastCardFor($operator);
        $this->assertStringContainsString('✓', $last->text);
        $this->assertNotContains("cf:fin:{$submission->id}", $last->callbackData(), 'a captured field was still offered');
        $this->assertContains("cf:note:{$submission->id}", $last->callbackData());
        $this->assertContains("cf:done:{$submission->id}", $last->callbackData());
    }

    public function test_with_both_fields_captured_only_finish_remains(): void
    {
        [$operator, $submission] = $this->stopFixture();
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, '130$');
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'الجهاز عند العميل');

        $draft = IntakeCompletionDraft::query()->where('submission_id', $submission->id)->firstOrFail();
        $this->assertSame('130$', $draft->financial_status);
        $this->assertSame('الجهاز عند العميل', $draft->account_note);

        /*
         * The customer-note button remains, and that is the change.
         *
         * This used to assert that إنهاء was the only button left once both
         * ACCOUNT fields were captured. A third field was added between them
         * and إنهاء — the message the customer receives — so "everything is
         * captured" now takes one more answer.
         */
        $this->assertSame(
            ["cf:cust:{$submission->id}", "cf:done:{$submission->id}"],
            $this->lastCardFor($operator)->callbackData(),
        );

        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'تم إيقاف الجهاز بناءً على طلبكم');

        // NOW only إنهاء remains.
        $this->assertSame(["cf:done:{$submission->id}"], $this->lastCardFor($operator)->callbackData());
    }

    public function test_the_whole_exchange_is_one_evolving_bot_message(): void
    {
        /*
         * The property that makes this a card rather than a thread. Five
         * interactions, one message: opening it, two prompts and two answers
         * all land on the same message id.
         */
        [$operator, $submission] = $this->stopFixture();
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, '130$');
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'ملاحظة');

        $history = $this->intakeTelegramFake?->renderHistoryFor($operator->telegram_id) ?? [];
        $sends = array_filter($history, fn ($m) => ! $m->isEdit());
        $edits = array_filter($history, fn ($m) => $m->isEdit());

        $this->assertCount(1, $sends, 'the card posted more than one message');
        $this->assertGreaterThanOrEqual(3, count($edits), 'the later states did not edit the card');
    }

    public function test_an_unrelated_callback_while_awaiting_text_does_not_corrupt_the_draft(): void
    {
        /*
         * The guarantee is that nothing lands in the WRONG field, not that the
         * open question survives being navigated away from.
         *
         * Pressing an unrelated button abandons the prompt — the operator went
         * somewhere else, and whatever they type next is an answer to wherever
         * they went. What must never happen is that text arriving into a
         * different question gets written onto this draft, or that a value
         * already captured is disturbed by the detour.
         */
        [$operator, $submission] = $this->stopFixture();
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, '130$');                 // captured
        $this->press($operator, "cf:note:{$submission->id}");
        $this->press($operator, 'menu:new');           // unrelated, mid-prompt
        $this->say($operator, 'هذا جواب لسؤال آخر');

        $draft = IntakeCompletionDraft::query()->where('submission_id', $submission->id)->firstOrFail();
        $this->assertSame('130$', $draft->financial_status, 'the detour disturbed a captured field');
        $this->assertNull($draft->account_note, 'text meant for another question was written to the draft');
    }

    public function test_a_second_press_of_done_reuses_the_same_draft(): void
    {
        [$operator, $submission] = $this->stopFixture();
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, '130$');
        $this->press($operator, "st:done:{$submission->id}");   // pressed the original button again

        $this->assertSame(1, IntakeCompletionDraft::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(
            '130$',
            IntakeCompletionDraft::query()->where('submission_id', $submission->id)->value('financial_status'),
            'reopening the card discarded what had already been entered',
        );
    }

    /**
     * Replaces `test_a_request_type_with_no_account_effect_still_finalizes_immediately`.
     *
     * That test asserted a fault completed on the press with no draft, because
     * the card existed only for the three lifecycle types. The owner extended
     * it to every type: the point of the redesign is that the customer is not
     * told anything before the operator has had the chance to write to them,
     * and that is as true of a fault as of a stop.
     *
     * What did NOT change is the shape. A fault has no account effect, so the
     * card offers the customer note alone — no financial status, no account
     * note — which is asserted below rather than assumed.
     */
    public function test_a_request_type_with_no_account_effect_gets_a_customer_note_card(): void
    {
        [$operator, $submission] = $this->stopFixture(command: 'fault');
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(1, IntakeCompletionDraft::query()->count());

        $this->assertSame(
            ["cf:cust:{$submission->id}", "cf:done:{$submission->id}"],
            $this->lastCardFor($operator)->callbackData(),
            'a request with no account effect was offered account fields',
        );

        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame(0, IntakeCompletionDraft::query()->count());
    }

    /**
     * Replaces `test_not_done_never_opens_the_card`.
     *
     * The REASON that test gave is unchanged and is asserted below exactly as
     * it was: «لم يتم الإيقاف» says the operation did not happen, so there is no
     * account effect and no financial status may be invited for it. The account
     * is untouched.
     *
     * What changed is the conclusion drawn from it. "No account effect" used to
     * mean "no card", which also meant the customer was told immediately. It
     * now means a card offering the CUSTOMER NOTE alone — because a request
     * that could not be done is exactly the one where an operator most needs to
     * explain why, and the old flow gave them that chance only after the person
     * had already been told it failed.
     */
    public function test_not_done_opens_a_customer_note_card_and_touches_no_account(): void
    {
        [$operator, $submission, $account] = $this->stopFixture();
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:notdone:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(
            ["cf:cust:{$submission->id}", "cf:done:{$submission->id}"],
            $this->lastCardFor($operator)->callbackData(),
            'a failed operation was offered account enrichment',
        );

        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
        $this->assertSame(0, IntakeCompletionDraft::query()->count());

        // Unchanged, and the whole reason the card is narrower here.
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->fresh()->service_status);
    }

    // ---- helpers -----------------------------------------------------------

    /** @return array{0:IntakeOperator,1:IntakeSubmission,2:StarlinkAccount} */
    private function stopFixture(string $command = 'device_stop'): array
    {
        $user = User::factory()->create([
            'is_admin' => true, 'telegram_chat_id' => '700', 'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);

        $account = StarlinkAccount::createWithNumber(['account_number' => '109']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::NotYetActivated->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQCF'.random_int(1000, 9999),
            'command' => $command,
            'identifier_type' => 'account',
            'identifier_value' => '109',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
        ]);

        return [$operator, $submission->fresh(), $account->fresh()];
    }

    private function press(IntakeOperator $operator, string $data): void
    {
        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cbq'.random_int(1000, 9999),
            'from' => ['id' => $operator->telegram_id],
            'message' => ['chat' => ['id' => $operator->telegram_id]],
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

    private function lastCardFor(IntakeOperator $operator): RenderedTelegramMessage
    {
        $history = $this->intakeTelegramFake?->renderHistoryFor($operator->telegram_id) ?? [];
        $this->assertNotEmpty($history, 'nothing was rendered to the operator');

        return $history[array_key_last($history)];
    }
}
