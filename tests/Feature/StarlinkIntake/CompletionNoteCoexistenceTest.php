<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\Support\Telegram\RenderedTelegramMessage;
use Tests\TestCase;

/**
 * All three notes, on one request, none of them replacing another.
 *
 * The estate has three note concepts and they are easy to confuse because two
 * of them are captured the same way — a free-text Telegram message answering a
 * prompt:
 *
 *   requester_note              the requester typed it in the wizard
 *   intake_submissions.note     the operator's message TO THE CUSTOMER
 *   starlink_accounts.notes     the operator's INTERNAL note on the account
 *
 * ## The regression this file exists for
 *
 * Completing a stop, temporary stop or reactivation used to end with the bot
 * inviting a customer-facing note. The completion card was added in front of
 * that and returned early, so for exactly those three request types the
 * product's own note offer stopped happening — leaving the card's INTERNAL
 * account note as the only note an operator was prompted for.
 *
 * That is the substitution this separation exists to prevent: the internal note
 * is never sent to the customer, so silently swapping one for the other means
 * the customer stops being told anything while the operator believes they wrote
 * to them.
 *
 * The card now hands back to the same customer-note prompt after it finalises.
 */
final class CompletionNoteCoexistenceTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    /** @return array<string,array{0:string}> */
    public static function cardCommands(): array
    {
        return [
            'stop' => ['device_stop'],
            'temporary stop' => ['device_temporary_stop'],
            'reactivation' => ['stopped_device_reactivation'],
        ];
    }

    #[DataProvider('cardCommands')]
    /**
     * Replaces `test_the_card_still_hands_over_to_the_customer_note`.
     *
     * The guarantee is the same and it is the one that matters: completing a
     * request must offer the operator a message for the CUSTOMER, and the
     * failure this guards against is that opportunity silently disappearing.
     *
     * Where it sits moved. It used to open as a prompt AFTER إنهاء had
     * finalised and the requester had already been told; the owner reversed
     * that, so it is a button ON the card and the customer hears nothing until
     * إنهاء. So the assertion moved from "a conversation is waiting afterwards"
     * to "the card offered it beforehand" — and the second is the stronger
     * claim, because a prompt nobody answers leaves the customer with nothing
     * while a card button is part of the flow.
     */
    public function test_the_card_offers_the_customer_note_before_anything_is_sent(string $command): void
    {
        [$operator, $submission] = $this->fixture($command);
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");

        $card = $this->lastCardFor($operator);
        $this->assertContains(
            "cf:cust:{$submission->id}",
            $card->callbackData(),
            "completing {$command} offered no customer note at all",
        );

        // And nothing has been sent to the requester yet.
        $this->assertSame(
            [],
            $telegram->renderHistoryFor((string) $submission->sender_telegram_id),
            "completing {$command} told the requester before the note was offered",
        );
    }

    public function test_all_three_notes_coexist_on_one_request(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $submission->forceFill(['requester_note' => 'الجهاز لا يعمل منذ الصباح'])->save();
        $account->forceFill(['notes' => 'ملاحظة قديمة'])->saveQuietly();
        $this->fakeIntakeTelegram();

        /*
         * All three notes are now captured on one card, before anything is
         * committed — which is the only part of this test that changed. The
         * customer-facing note used to be typed into a prompt that opened after
         * إنهاء had already finalised and notified.
         */
        $this->press($operator, "st:done:{$submission->id}");

        // The INTERNAL account note.
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'أوقفناه من لوحة المزود');

        // The CUSTOMER-facing note, on the same card.
        $this->press($operator, "cf:cust:{$submission->id}");
        $this->say($operator, 'تم إيقاف الخدمة بناءً على طلبكم');

        $this->press($operator, "cf:done:{$submission->id}");

        $submission = $submission->fresh();
        $account = $account->fresh();

        $this->assertSame('الجهاز لا يعمل منذ الصباح', $submission->requester_note, 'the requester note was overwritten');
        $this->assertSame('تم إيقاف الخدمة بناءً على طلبكم', $submission->note, 'the customer note did not land');
        $this->assertStringContainsString('أوقفناه من لوحة المزود', (string) $account->notes, 'the internal note did not land');
        $this->assertStringContainsString('ملاحظة قديمة', (string) $account->notes, 'the internal note destroyed what was already there');

        // And they really are three different strings in three different places.
        $this->assertNotSame($submission->note, $submission->requester_note);
        $this->assertStringNotContainsString('أوقفناه من لوحة المزود', (string) $submission->note);
    }

    public function test_the_internal_account_note_is_never_sent_to_the_customer(): void
    {
        [$operator, $submission] = $this->fixture('device_stop');
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'رقم سري داخلي لا يخرج');
        $this->press($operator, "cf:done:{$submission->id}");

        foreach ($telegram->renderHistoryFor('500') as $rendered) {
            $this->assertStringNotContainsString(
                'رقم سري داخلي لا يخرج',
                $rendered->text,
                'the internal account note reached the customer',
            );
        }
    }

    public function test_a_new_activation_cannot_enter_the_operator_completion_note_flow(): void
    {
        [$operator, $submission] = $this->fixture('new_activation');
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");

        $conversation = IntakeConversation::query()->where('telegram_id', $operator->telegram_id)->first();
        $this->assertNull($conversation);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertNull($submission->fresh()->note);
    }

    // ---- helpers -----------------------------------------------------------

    /** @return array{0:IntakeOperator,1:IntakeSubmission,2:StarlinkAccount} */
    private function fixture(string $command): array
    {
        $user = User::factory()->create([
            'is_admin' => true, 'telegram_chat_id' => '700', 'telegram_linked_at' => now(),
        ]);
        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);

        $account = StarlinkAccount::createWithNumber(['account_number' => '109']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::Active->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQNC'.random_int(1000, 9999),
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
            'message_id' => random_int(1000, 9999),
            'chat' => ['id' => $operator->telegram_id, 'type' => 'private'],
            'from' => ['id' => $operator->telegram_id],
            'text' => $text,
        ]]);
    }

    /** The most recent message the operator saw — the live completion card. */
    private function lastCardFor(IntakeOperator $operator): RenderedTelegramMessage
    {
        $history = $this->intakeTelegramFake?->renderHistoryFor($operator->telegram_id) ?? [];
        $this->assertNotEmpty($history, 'nothing was rendered to the operator');

        return $history[array_key_last($history)];
    }
}
