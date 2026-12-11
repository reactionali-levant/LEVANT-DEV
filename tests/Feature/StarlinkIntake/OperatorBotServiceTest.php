<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class OperatorBotServiceTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]];
    }

    private function callbackUpdate(string $fromId, string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq1',
            'from' => ['id' => $fromId],
            'message' => ['chat' => ['id' => $fromId]],
            'data' => $this->customerCallback($fromId, $data),
        ]];
    }

    private function operator(string $telegramId, bool $isAdmin = false): IntakeOperator
    {
        $user = User::factory()->create([
            'is_admin' => $isAdmin,
            'telegram_chat_id' => $telegramId,
            'telegram_linked_at' => now(),
        ]);

        return IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $telegramId]);
    }

    private function submissionFor(?IntakeOperator $owner, string $reference = 'AAAA2345'): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference,
            'command' => 'fault',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $owner?->id,
            'status' => 'pending',
        ]);
    }

    private function spyTelegram(): IntakeTelegramClient
    {
        $tg = $this->fakeIntakeTelegram();

        return $tg;
    }

    /**
     * Replaces the half of this that asserted an immediate completion.
     *
     * Pressing «تم الحل» used to set the status, notify the requester and then
     * offer a note. The owner reversed that order: the outcome is STAGED, the
     * card offers a note first, and the customer hears nothing until إنهاء.
     *
     * The audit trail follows: a staged outcome is `intake.request.outcome_staged`
     * and only the committed one is `intake.request.completed`, so the log
     * cannot claim a completion for a request that is still pending.
     */
    public function test_pressing_an_outcome_stages_it_and_tells_nobody(): void
    {
        $op = $this->operator('700');
        $sub = $this->submissionFor($op);
        $tg = $this->spyTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->callbackUpdate('700', "st:done:{$sub->id}"));

        $sub->refresh();
        $this->assertSame('pending', $sub->status, 'the press completed the request');
        $this->assertDatabaseHas('intake_completion_drafts', [
            'submission_id' => $sub->id,
            'target_status' => 'done',
        ]);
        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.request.outcome_staged',
        ]);
        $this->assertDatabaseMissing('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.request.completed',
        ]);

        // The requester has been told nothing at all.
        $this->assertSame([], $tg->renderHistoryFor('500'), 'the requester was notified before إنهاء');
    }

    public function test_finishing_completes_it_and_notifies_once(): void
    {
        // The other half of the test above: the completion still happens, one
        // press later, and the requester is told exactly once.
        $op = $this->operator('700');
        $sub = $this->submissionFor($op);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->callbackUpdate('700', "st:done:{$sub->id}"));
        $svc->handle($this->callbackUpdate('700', "cf:done:{$sub->id}"));

        $sub->refresh();
        $this->assertSame('done', $sub->status);
        $this->assertSame($op->user_id, $sub->status_updated_by_user_id);
        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.request.completed',
        ]);
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $sub->id]);

        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'AAAA2345')
                && str_contains($message, 'تم الحل'))
            ->once();
    }

    /**
     * Replaces `test_note_message_after_button_is_saved`.
     *
     * The note still reaches `intake_submissions.note` and the conversation is
     * still closed after it — those assertions are unchanged. What moved is
     * WHEN: the operator is asked on the card, before the customer is told, and
     * the text lands in the draft until إنهاء commits it.
     *
     * The old shape typed the note straight after the status press, because the
     * press had already notified the requester and opened a note prompt. That
     * prompt is gone from this path; the note is a button on the card.
     */
    public function test_a_customer_note_typed_on_the_card_is_saved_at_finish(): void
    {
        $op = $this->operator('700');
        $sub = $this->submissionFor($op);
        $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->callbackUpdate('700', "st:done:{$sub->id}"));
        $svc->handle($this->callbackUpdate('700', "cf:cust:{$sub->id}"));
        $svc->handle($this->message('700', 'تم الإصلاح بنجاح'));

        // Held in the draft, not yet on the request, and the customer knows
        // nothing.
        $this->assertSame('pending', $sub->fresh()->status);
        $this->assertDatabaseHas('intake_completion_drafts', [
            'submission_id' => $sub->id,
            'customer_note' => 'تم الإصلاح بنجاح',
        ]);
        $this->assertNull($sub->fresh()->note);

        $svc->handle($this->callbackUpdate('700', "cf:done:{$sub->id}"));

        $sub->refresh();
        $this->assertSame('تم الإصلاح بنجاح', $sub->note);
        $this->assertSame('done', $sub->status);
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '700']);
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $sub->id]);
    }

    public function test_manual_note_command_saves_note_and_notifies_customer(): void
    {
        $op = $this->operator('700');
        $sub = $this->submissionFor($op, 'NOTE2345');
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->message('700', '/ملاحظة NOTE2345'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'operator_note']);

        $svc->handle($this->message('700', 'يرجى إعادة التشغيل'));

        $this->assertSame('يرجى إعادة التشغيل', $sub->fresh()->note);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500'
                && is_string($message)
                && str_contains($message, 'NOTE2345')
                && str_contains($message, 'يرجى إعادة التشغيل'))
            ->once();
    }

    public function test_operator_cannot_act_on_a_submission_outside_their_parties(): void
    {
        $owner = $this->operator('700');
        $other = $this->operator('701');
        $sub = $this->submissionFor($owner);
        $tg = $this->spyTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->callbackUpdate('701', "st:done:{$sub->id}"));

        $this->assertSame('pending', $sub->fresh()->status);
        $tg->assertAcknowledged(null, 1);
    }

    public function test_disabled_platform_user_loses_operator_access(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['disabled_at' => now()])->save();
        $op = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);
        $sub = $this->submissionFor($op);
        $this->spyTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->callbackUpdate('700', "st:done:{$sub->id}"));

        $this->assertSame('pending', $sub->fresh()->status);
    }

    public function test_denied_callback_is_audited(): void
    {
        $owner = $this->operator('700');
        $this->operator('701');
        $sub = $this->submissionFor($owner);
        $this->spyTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->callbackUpdate('701', "st:done:{$sub->id}"));

        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.submission.callback_denied',
        ]);
    }

    /**
     * Was: an admin Operator could act on any Operator's request. Ownership is
     * explicit now (owner, 2026-10-22): another Operator's request is theirs,
     * for an administrator's Operator row too — refused, nothing staged. The
     * administrator works a request by claiming an unowned one, like anybody.
     */
    public function test_an_admin_operator_works_only_a_request_they_own(): void
    {
        $owner = $this->operator('700');
        $admin = $this->operator('702', isAdmin: true);
        $sub = $this->submissionFor($owner);
        $this->spyTelegram();

        $svc = $this->app->make(IntakeBotService::class);
        $svc->handle($this->callbackUpdate('702', "st:notdone:{$sub->id}"));
        $svc->handle($this->callbackUpdate('702', "cf:done:{$sub->id}"));
        $this->assertSame('pending', $sub->fresh()->status);
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $sub->id]);

        // Two presses on their own claimed request: staged, then finished.
        $unowned = $this->submissionFor(null, 'ADMN0002');
        $svc->handle($this->callbackUpdate('702', "cl:{$unowned->id}"));
        $this->assertSame($admin->id, (int) $unowned->fresh()->owner_operator_id);
        $svc->handle($this->callbackUpdate('702', "st:notdone:{$unowned->id}"));
        $this->assertSame('pending', $unowned->fresh()->status);
        $svc->handle($this->callbackUpdate('702', "cf:done:{$unowned->id}"));
        $this->assertSame('not_done', $unowned->fresh()->status);
    }

    public function test_request_lookup_is_scoped_to_owned_submissions(): void
    {
        $owner = $this->operator('700');
        $other = $this->operator('701');
        $sub = $this->submissionFor($owner, 'BBBB2345');
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        // Owner sees the card (a message carrying inline buttons).
        $svc->handle($this->message('700', '/طلب BBBB2345'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();

        // A different operator gets "not found" (no leakage, no buttons).
        $svc->handle($this->message('701', '/طلب BBBB2345'));
        $tg->assertRendered(fn ($chat, $m, $thread = null, $keyboard = null) => $chat === '701' && (is_string($m) && str_contains($m, 'لا يوجد')))->once();
    }

    /**
     * Was: an Operator was sent a New Activation «for visibility», with copy
     * buttons and no completion buttons. Since 2026-10-16 a New Activation is
     * not Operator work at all — the supplier and Billing take it from the
     * Supervisor's package decision — so no Operator is sent anything, even
     * for a row filed with an owner before the rule. The control: the same
     * Operator is sent a fault.
     */
    public function test_no_operator_is_sent_a_new_activation(): void
    {
        $op = $this->operator('700');
        $party = IntakeParty::create(['name' => 'الجهة']);
        $this->assignOperators($party, $op->id);
        $submission = IntakeSubmission::create([
            'reference' => 'OWNER2345',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classificationFor($party),
            'owner_operator_id' => $op->id,
            'status' => 'pending',
        ]);
        $fault = IntakeSubmission::create([
            'reference' => 'OWNER2346',
            'command' => 'fault',
            'identifier_type' => 'account_number',
            'identifier_value' => '1300',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classificationFor($party),
            'owner_operator_id' => $op->id,
            'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);
        $tg->assertNotRendered(fn ($chat) => $chat === '700');

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($fault);
        $tg->assertRendered(fn ($chat, $message) => $chat === '700' && is_string($message) && str_contains($message, 'OWNER2346'))->once();
    }

    public function test_new_submission_notifies_all_active_party_operators(): void
    {
        $first = $this->operator('700');
        $second = $this->operator('701');
        $party = IntakeParty::create(['name' => 'الجهة']);
        $this->assignOperators($party, [$first->id, $second->id]);
        $submission = IntakeSubmission::create([
            'reference' => 'MULT2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '701' && $thread === null && is_array($keyboard))->once();
    }

    public function test_new_submission_skips_inactive_assigned_operator(): void
    {
        $active = $this->operator('700');
        $inactive = $this->operator('701');
        $inactive->forceFill(['is_active' => false])->save();
        $party = IntakeParty::create(['name' => 'الجهة']);
        $this->assignOperators($party, [$active->id, $inactive->id]);
        $submission = IntakeSubmission::create([
            'reference' => 'SKIP2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '701' && $thread === null && is_array($keyboard));
    }

    public function test_owner_operator_is_notified_even_when_party_assignment_misses_them(): void
    {
        $owner = $this->operator('700');
        $assigned = $this->operator('701');
        $party = IntakeParty::create(['name' => 'الجهة']);
        $this->assignOperators($party, $assigned->id);
        $submission = IntakeSubmission::create([
            'reference' => 'OWNR2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'owner_operator_id' => $owner->id, 'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        /*
         * Was: both the owner and the assigned Operator were sent working
         * cards. An owner who does not serve the Classification cannot act on
         * it (the revocation protection), so leaving it theirs would strand it
         * (2026-10-22): it is released, audited, and offered to the
         * Classification's Operator to claim — nothing to the old owner.
         */
        $this->assertNull($submission->fresh()->owner_operator_id);
        $tg->assertNotRendered(fn ($chat, ...$rest) => $chat === '700');
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '701'
            && is_array($keyboard)
            && in_array("cl:{$submission->id}", array_column(array_merge(...$keyboard), 'callback_data'), true))->once();
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.request.ownership_released']);
    }

    public function test_owner_operator_notification_deduplicates_owner_also_assigned_to_party(): void
    {
        $owner = $this->operator('700');
        $party = IntakeParty::create(['name' => 'الجهة']);
        $this->assignOperators($party, $owner->id);
        $submission = IntakeSubmission::create([
            'reference' => 'DUPE2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'owner_operator_id' => $owner->id, 'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();
    }

    public function test_notification_skips_disabled_user_and_invalid_telegram_id(): void
    {
        $disabled = $this->operator('700');
        $disabled->user->forceFill(['disabled_at' => now()])->save();
        $invalid = $this->operator('not-a-chat');
        $party = IntakeParty::create(['name' => 'الجهة']);
        $this->assignOperators($party, [$disabled->id, $invalid->id]);
        $submission = IntakeSubmission::create([
            'reference' => 'BADT2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'owner_operator_id' => $disabled->id, 'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard));
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === 'not-a-chat' && $thread === null && is_array($keyboard));
    }

    public function test_operator_notification_failure_is_logged_without_crashing(): void
    {
        $owner = $this->operator('700');
        $submission = $this->submissionFor($owner, 'FAIL2345');
        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessage')->once()->andReturnFalse();
        $this->app->instance(IntakeTelegramClient::class, $tg);
        Log::shouldReceive('warning')
            ->once()
            ->with('intake.operator_notification.failed', Mockery::on(fn ($context) => is_array($context)
                && $context['submission_id'] === $submission->id
                && $context['reference'] === 'FAIL2345'
                && $context['operator_id'] === $owner->id
                && $context['operator_telegram_id'] === '700'
                && $context['command'] === 'fault'));

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $this->assertDatabaseHas('intake_submissions', ['id' => $submission->id, 'reference' => 'FAIL2345']);
    }

    public function test_duplicate_pivot_and_legacy_operator_is_notified_once(): void
    {
        $operator = $this->operator('700');
        $party = IntakeParty::create(['name' => 'الجهة', 'operator_id' => $operator->id]);
        $this->assignOperators($party, $operator->id);
        $submission = IntakeSubmission::create([
            'reference' => 'ONCE2345', 'command' => 'fault', 'identifier_type' => 'device', 'identifier_value' => 'M500',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'owner_operator_id' => $operator->id, 'status' => 'pending',
        ]);
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();
    }

    public function test_new_submission_notification_falls_back_to_legacy_owner(): void
    {
        $operator = $this->operator('700');
        $submission = $this->submissionFor($operator, 'LEGA2345');
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();
    }

    public function test_new_submission_with_no_operators_does_not_crash(): void
    {
        $submission = $this->submissionFor(null, 'NONE2345');
        $tg = $this->spyTelegram();

        $this->app->make(OperatorBotService::class)->notifyNewSubmission($submission);

        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $thread === null && is_array($keyboard));
    }

    public function test_mine_does_not_leak_other_operators_shared_party_requests(): void
    {
        $first = $this->operator('700');
        $second = $this->operator('701');
        $third = $this->operator('702');
        $party = IntakeParty::create(['name' => 'جهة مشتركة']);
        $this->assignOperators($party, [$first->id, $second->id, $third->id]);
        $firstOwned = $this->submissionForParty($party, 'MINE7001', $first);
        $secondOwned = $this->submissionForParty($party, 'MINE7011', $second);
        $unowned = $this->submissionForParty($party, 'NULL7001', null);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->message('700', '/mine'));
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '700' && is_string($message) && str_contains($message, $firstOwned->reference))->once();
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && (is_string($message) && str_contains($message, $secondOwned->reference)));
        // The unowned one is offered to claim — the claim button and nothing
        // that works it (2026-10-22). It used to be hidden from everybody.
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700'
            && is_string($message) && str_contains($message, $unowned->reference)
            && $this->bareCallbacks($keyboard) === ["cl:{$unowned->id}"])->once();

        $svc->handle($this->message('701', '/طلباتي'));
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '701' && is_string($message) && str_contains($message, $secondOwned->reference))->once();
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '701' && (is_string($message) && str_contains($message, $firstOwned->reference)));

        // Owning nothing, the third sees only what they may claim.
        $svc->handle($this->message('702', '/mine'));
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '702' && is_string($message) && str_contains($message, $unowned->reference))->once();
        $tg->assertNotRendered(fn ($chat, $message, ...$rest) => $chat === '702' && is_string($message)
            && (str_contains($message, $firstOwned->reference) || str_contains($message, $secondOwned->reference)));
    }

    /**
     * @param  array<int,array<int,array<string,string>>>|null  $keyboard
     * @return list<string> the callbacks that act, without copy buttons
     */
    private function bareCallbacks(?array $keyboard): array
    {
        return array_values(array_filter(
            array_column(array_merge(...($keyboard ?? [[]])), 'callback_data'),
            static fn (?string $data): bool => is_string($data) && ! str_starts_with($data, 'cp:'),
        ));
    }

    public function test_admin_mine_is_still_scoped_to_owned_submissions(): void
    {
        $admin = $this->operator('700', isAdmin: true);
        $owned = $this->submissionFor($admin, 'ADMN7001');
        $other = $this->submissionFor(null, 'CAP00001');
        $tg = $this->spyTelegram();

        $this->app->make(IntakeBotService::class)->handle($this->message($admin->telegram_id, '/mine'));

        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '700' && is_string($message) && str_contains($message, $owned->reference))->once();
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && (is_string($message) && str_contains($message, $other->reference)) && is_array($keyboard));
    }

    public function test_request_lookup_allows_assigned_operator_and_denies_unrelated(): void
    {
        $assignedOperator = $this->operator('700');
        $unrelatedOperator = $this->operator('701');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $assignedOperator->id);
        $submission = $this->submissionForParty($party, 'REQA2345');
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->message('700', '/req REQA2345'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard))->once();

        $svc->handle($this->message($unrelatedOperator->telegram_id, '/req REQA2345'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === $unrelatedOperator->telegram_id && (is_string($message) && str_contains($message, 'لا يوجد')))->once();
        $this->assertSame('pending', $submission->fresh()->status);
    }

    public function test_callback_allows_assigned_operator_and_denies_forged_unrelated_operator(): void
    {
        $assignedOperator = $this->operator('700');
        $unrelatedOperator = $this->operator('701');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $assignedOperator->id);
        $submission = $this->submissionForParty($party, 'CALL2345');
        $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        // An unrelated operator stages nothing at all — the refusal is now
        // visible one step earlier, in the absence of a draft, as well as in the
        // status.
        $svc->handle($this->callbackUpdate($unrelatedOperator->telegram_id, "st:done:{$submission->id}"));
        $this->assertSame('pending', $submission->fresh()->status);
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $submission->id]);

        // Unowned: even the assigned Operator claims it before working it
        // (2026-10-22), and the unrelated one cannot claim it at all.
        $svc->handle($this->callbackUpdate($assignedOperator->telegram_id, "st:done:{$submission->id}"));
        $this->assertDatabaseMissing('intake_completion_drafts', ['submission_id' => $submission->id]);
        $svc->handle($this->callbackUpdate($unrelatedOperator->telegram_id, "cl:{$submission->id}"));
        $this->assertNull($submission->fresh()->owner_operator_id);
        $svc->handle($this->callbackUpdate($assignedOperator->telegram_id, "cl:{$submission->id}"));
        $this->assertSame($assignedOperator->id, (int) $submission->fresh()->owner_operator_id);

        $svc->handle($this->callbackUpdate($assignedOperator->telegram_id, "st:done:{$submission->id}"));
        $this->assertSame('pending', $submission->fresh()->status, 'staging completed the request');

        // And a forged finish is refused just as the forged outcome was.
        $svc->handle($this->callbackUpdate($unrelatedOperator->telegram_id, "cf:done:{$submission->id}"));
        $this->assertSame('pending', $submission->fresh()->status);

        $svc->handle($this->callbackUpdate($assignedOperator->telegram_id, "cf:done:{$submission->id}"));
        $this->assertSame('done', $submission->fresh()->status);
    }

    public function test_note_allows_assigned_operator_and_denies_unrelated(): void
    {
        $assignedOperator = $this->operator('700');
        $unrelatedOperator = $this->operator('701');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $assignedOperator->id);
        // Their own request: a note is work, and work is the owner's (2026-10-22).
        $submission = $this->submissionForParty($party, 'NOTE3456', $assignedOperator);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->message($assignedOperator->telegram_id, '/note NOTE3456'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => $assignedOperator->telegram_id, 'command' => 'operator_note']);

        $svc->handle($this->message($unrelatedOperator->telegram_id, '/note NOTE3456'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === $unrelatedOperator->telegram_id && (is_string($message) && str_contains($message, 'لا يوجد')))->once();
        $this->assertNull($submission->fresh()->note);
    }

    public function test_note_capture_rechecks_authorization_before_saving(): void
    {
        $operator = $this->operator('700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->assignOperators($party, $operator->id);
        // Theirs, so the note is started — and it is the save that re-checks.
        $submission = $this->submissionForParty($party, 'RECK2345', $operator);
        $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $svc->handle($this->message('700', '/note RECK2345'));
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'operator_note']);
        $party->operators()->detach($operator->id);
        $svc->handle($this->message('700', 'لا تحفظ'));

        $this->assertNull($submission->fresh()->note);
    }

    private function submissionForParty(IntakeParty $party, string $reference, ?IntakeOperator $owner = null): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference,
            'command' => 'fault',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '500',
            'classification_id' => $this->classificationFor($party),
            'owner_operator_id' => $owner?->id,
            'status' => 'pending',
        ]);
    }
}
