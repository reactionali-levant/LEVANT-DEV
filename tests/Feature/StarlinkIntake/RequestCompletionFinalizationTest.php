<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * What إنهاء actually commits, and what it refuses to do twice.
 *
 * One transaction writes the request, the account and the follow-up task; every
 * Telegram call happens after it commits. Both halves of that are load-bearing:
 * a customer told "تم الإيقاف" for a write that rolled back has been lied to,
 * and an HTTP call inside the transaction would hold row locks for as long as
 * Telegram cares to take.
 */
final class RequestCompletionFinalizationTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    // ---- the account effect ------------------------------------------------

    public function test_stop_suspends_the_account(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
    }

    public function test_temporary_stop_reaches_the_same_status_but_keeps_its_own_type(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_temporary_stop');
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
        // The request stays a temporary stop, and the follow-up records which
        // of the two it was — the account status cannot say.
        $this->assertSame('device_temporary_stop', $submission->fresh()->command);
        $this->assertSame(
            'device_temporary_stop',
            ActivationDataEntryTask::query()->where('submission_id', $submission->id)->value('operation'),
        );
    }

    public function test_reactivation_activates_the_account(): void
    {
        [$operator, $submission, $account] = $this->fixture('stopped_device_reactivation');
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $this->assertSame(ServiceStatus::Active->value, $account->fresh()->service_status);
    }

    // ---- the optional fields -----------------------------------------------

    public function test_a_skipped_financial_status_preserves_the_existing_value(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $account->forceFill(['financial_status' => 'مدفوع سابقاً'])->saveQuietly();
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);          // إنهاء with nothing entered

        $this->assertSame('مدفوع سابقاً', $account->fresh()->financial_status);
    }

    public function test_a_supplied_financial_status_overwrites(): void
    {
        [$operator, $submission, $account] = $this->fixture('stopped_device_reactivation');
        $account->forceFill(['financial_status' => 'قديم'])->saveQuietly();
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, 'تناسبي 12 يوماً + هامش');
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame('تناسبي 12 يوماً + هامش', $account->fresh()->financial_status);
    }

    public function test_an_internal_note_is_appended_rather_than_replacing_history(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $account->forceFill(['notes' => 'ملاحظة قديمة مهمة'])->saveQuietly();
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'الجهاز في المستودع');
        $this->press($operator, "cf:done:{$submission->id}");

        $notes = (string) $account->fresh()->notes;
        $this->assertStringContainsString('ملاحظة قديمة مهمة', $notes, 'the previous note was destroyed');
        $this->assertStringContainsString('الجهاز في المستودع', $notes);
        $this->assertStringContainsString((string) $submission->reference, $notes, 'the note does not say which request left it');
    }

    public function test_a_skipped_note_preserves_the_existing_notes(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $account->forceFill(['notes' => 'ملاحظة قائمة'])->saveQuietly();
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $this->assertSame('ملاحظة قائمة', $account->fresh()->notes);
    }

    // ---- the customer boundary ---------------------------------------------

    public function test_the_customer_notification_never_carries_the_internal_account_note(): void
    {
        /*
         * The whole reason there are three separate note fields. This one is
         * written for whoever opens the account next; sending it to the
         * customer would publish an internal remark to the person it is about.
         */
        [$operator, $submission] = $this->fixture('device_stop');
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'العميل متأخر بالدفع');
        $this->press($operator, "cf:fin:{$submission->id}");
        $this->say($operator, 'يدين بـ 200$');
        $this->press($operator, "cf:done:{$submission->id}");

        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '500' && str_contains($message, 'العميل متأخر'));
        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '500' && str_contains($message, '200$'));
        $telegram->assertRendered(fn ($chat, $message) => $chat === '500' && str_contains($message, (string) $submission->reference))->once();
    }

    public function test_a_failed_finalization_never_tells_the_customer_it_completed(): void
    {
        // The account row is gone under the request, so the write cannot be
        // what it claims. The customer must hear nothing at all.
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        StarlinkAccount::query()->whereKey($account->id)->delete();
        $this->press($operator, "cf:done:{$submission->id}");

        /*
         * The boundary moved. This used to assert that the request completed
         * anyway — "the operator did the work" — which left it reading «تم»
         * over a device nobody stopped, with a log line as the only trace. A
         * «تم» whose account change has nowhere to land is refused whole now:
         * the request stays pending, the draft keeps its outcome, no data-entry
         * item exists, and the customer still hears nothing.
         */
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertNotNull(IntakeCompletionDraft::query()->where('submission_id', $submission->id)->first());
        $this->assertSame(0, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '500');
        // The operator is told which number did not resolve and that nothing changed.
        $telegram->assertRendered(fn ($chat, $message) => $chat === '700'
            && str_contains($message, 'رقم الحساب 109 غير موجود في LEVANT')
            && str_contains($message, 'لم يتم تغيير أي شيء'));
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.request.completion_refused']);
    }

    public function test_a_completion_is_never_redirected_to_another_account(): void
    {
        // No substitute match: an account that carries the request's number
        // as its SERIAL is not the account the request was filed under.
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();
        $account->forceFill(['account_number' => '110'])->saveQuietly();
        $impostor = StarlinkAccount::createWithNumber(['account_number' => '111']);
        $impostor->forceFill(['serial_number' => '109', 'service_status' => ServiceStatus::Active->value])->saveQuietly();

        $this->complete($operator, $submission);

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);
        $this->assertSame(ServiceStatus::Active->value, $impostor->fresh()->service_status);
        $this->assertSame(ServiceStatus::NotYetActivated->value, $account->fresh()->service_status);
    }

    public function test_not_done_still_finishes_without_an_account(): void
    {
        // The control. `not_done` has no account effect, so a request whose
        // number resolves to nothing can still be closed honestly.
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();
        StarlinkAccount::query()->whereKey($account->id)->delete();

        $this->press($operator, "st:notdone:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
    }

    // ---- idempotency -------------------------------------------------------

    public function test_a_second_finish_changes_nothing_and_appends_no_second_note(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $telegram = $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:note:{$submission->id}");
        $this->say($operator, 'مرة واحدة فقط');
        $this->press($operator, "cf:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");   // the double-press

        $notes = (string) $account->fresh()->notes;
        $this->assertSame(1, substr_count($notes, 'مرة واحدة فقط'), 'the note was appended twice');
        $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
        $telegram->assertRendered(fn ($chat, $message) => $chat === '500' && str_contains($message, (string) $submission->reference))->once();
    }

    public function test_the_draft_is_cleared_so_a_repeat_cannot_reapply_it(): void
    {
        [$operator, $submission] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();

        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");

        $this->assertSame(0, IntakeCompletionDraft::query()->where('submission_id', $submission->id)->count());
    }

    // ---- the follow-up task ------------------------------------------------

    public function test_exactly_one_follow_up_task_is_created(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $tasks = ActivationDataEntryTask::query()->where('submission_id', $submission->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame($account->id, $tasks[0]->starlink_account_id);
        $this->assertSame('device_stop', $tasks[0]->operation);
        $this->assertNull($tasks[0]->activation_job_id);
    }

    public function test_a_missing_data_entry_topic_does_not_roll_back_the_completion(): void
    {
        /*
         * A misconfigured chat id is an operational problem, not a reason to
         * pretend the operator's work did not happen. The account change, the
         * request status and the queued task all stand; only the nudge is
         * missing, and it is logged.
         */
        [$operator, $submission, $account] = $this->fixture('device_stop');
        $this->settings(dataEntryTopic: null);
        $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
    }

    public function test_the_data_entry_notice_goes_to_the_configured_topic_and_never_the_activation_one(): void
    {
        [$operator, $submission] = $this->fixture('device_stop');
        $this->settings(activationTopic: 11, dataEntryTopic: 77);
        $telegram = $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $entries = array_filter(
            $this->intakeTelegramFake?->renderHistoryFor('-100999') ?? [],
            fn ($m) => str_contains($m->text, 'استكمال بيانات'),
        );
        $this->assertCount(1, $entries, 'the data-entry notice was not sent once');
        $this->assertSame(77, reset($entries)->threadId, 'the notice did not go to the data-entry topic');
    }

    public function test_the_data_entry_notice_names_the_operation_and_the_account(): void
    {
        [$operator, $submission, $account] = $this->fixture('device_temporary_stop');
        $this->settings(dataEntryTopic: 77);
        $telegram = $this->fakeIntakeTelegram();

        $this->complete($operator, $submission);

        $telegram->assertRendered(fn ($chat, $message) => $chat === '-100999'
            && str_contains($message, 'استكمال بيانات')
            && str_contains($message, (string) $account->account_number)
            && str_contains($message, ServiceStatus::Suspended->value))->once();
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
            'service_status' => ServiceStatus::NotYetActivated->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQFN'.random_int(1000, 9999),
            'command' => $command,
            'identifier_type' => 'account',
            'identifier_value' => '109',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $operator->id,
            'status' => IntakeSubmission::STATUS_PENDING,
        ]);

        return [$operator, $submission->fresh(), $account->fresh()];
    }

    /** Open the card and finish immediately, entering nothing. */
    private function complete(IntakeOperator $operator, IntakeSubmission $submission): void
    {
        $this->press($operator, "st:done:{$submission->id}");
        $this->press($operator, "cf:done:{$submission->id}");
    }

    /**
     * The destinations singleton.
     *
     * `forceFill` with an explicit id, because the row is guarded and the table
     * carries a singleton constraint that refuses anything but id 1.
     */
    private function settings(?int $activationTopic = 10, ?int $dataEntryTopic = null): void
    {
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-100999',
            'activation_group_topic_id' => $activationTopic,
            'data_entry_group_topic_id' => $dataEntryTopic,
        ])->save();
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
}
