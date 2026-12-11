<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminderDelivery;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderLifecycle;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Intake\StopDueReminderFixture;
use Tests\TestCase;

/**
 * When a near-due stop warns its Operator, how often, who hears it, and what
 * a failed, uncertain or abandoned send does — through the real approval and
 * the real sweep, on the recording Telegram fake.
 *
 * Every request is filed on 2026-10-18 at 10:00, two days before its due date.
 */
final class StopDueReminderDeliveryTest extends TestCase
{
    use RefreshDatabase;
    use StopDueReminderFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStopDueFixture();
    }

    // ---- C: approval ------------------------------------------------------------------------

    public function test_nothing_reaches_an_operator_while_the_supervisor_has_not_approved(): void
    {
        $submission = $this->fileStop();
        $this->travelTo($this->at('2026-10-18 17:00'));

        $this->sweep();
        $outcome = $this->remind($this->reminderFor($submission));

        $this->assertSame('paused', $outcome->status);
        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->assertSame([], $this->messagesAbout(self::OWNER, $submission));
        $this->assertNull($this->reminderFor($submission)->next_reminder_at);
    }

    public function test_approval_sends_the_first_warning_on_the_owners_card(): void
    {
        $submission = $this->fileStop();

        $this->approve($submission);

        // The owner: ONE message — the warning above their card, with its buttons.
        $toOwner = $this->messagesAbout(self::OWNER, $submission);
        $this->assertCount(1, $toOwner, 'the owner was sent the card and the warning separately');
        $this->assertStringStartsWith('⚠️ تاريخ استحقاق هذا الجهاز قريب جداً.', $toOwner[0]);
        foreach (['نوع الطلب: إيقاف', 'رقم الجهاز: 1300', 'تاريخ الاستحقاق: 2026-10-20', 'المتبقي: يومان', '📨 طلب — إيقاف الجهاز', (string) $submission->reference] as $line) {
            $this->assertStringContainsString($line, $toOwner[0]);
        }
        $this->assertContains("st:done:{$submission->id}:0", $this->telegram->lastRenderedCallbacks(self::OWNER));

        // The other Operator gets nothing: a request with an owner is that
        // Operator's, and its card goes to them alone (2026-10-22 — it used to
        // reach every Operator of the Classification, with working buttons).
        $this->assertSame([], $this->messagesAbout(self::OTHER, $submission));
        $this->assertSame([], $this->warningsTo(self::OTHER));

        $reminder = $this->reminderFor($submission);
        $this->assertSame(1, $reminder->delivered_count);
        $this->assertSame('2026-10-18 16:00:00', $reminder->next_reminder_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($reminder->first_sent_at);
        $this->assertSame([[IntakeStopDueReminderDelivery::STATUS_SENT, $this->owner->id]], $this->deliveries($reminder));
        $this->assertSame('first', $this->lastAudit('intake.stop_due_reminder.sent')['kind'] ?? null);
    }

    public function test_a_rejected_request_never_warns_anybody(): void
    {
        $submission = $this->fileStop();

        $this->reject($submission);
        $this->sweep();
        $this->travelTo($this->at('2026-10-19 10:00'));
        $this->sweep();

        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->assertSame([], $this->warningsTo(self::OTHER));
        $reminder = $this->reminderFor($submission);
        $this->assertSame(IntakeStopDueReminder::STATUS_ENDED, $reminder->status);
        $this->assertSame(IntakeStopDueReminder::ENDED_NOT_DONE, $reminder->ended_reason);
        $this->assertSame(1, $this->audits('intake.stop_due_reminder.ended'));
    }

    /** A Supervisor's own stop needs nobody's approval: the very first card carries the warning. */
    public function test_a_request_needing_no_approval_is_warned_on_its_first_card(): void
    {
        $submission = $this->fileStop('menu:stop', self::SUPERVISOR);

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertNull($submission->approved_by_supervisor_id);
        $toOwner = $this->messagesAbout(self::OWNER, $submission);
        $this->assertCount(1, $toOwner);
        $this->assertStringStartsWith('⚠️ تاريخ استحقاق هذا الجهاز قريب جداً.', $toOwner[0]);
    }

    /** The ungated branch of the notifier, as the bot's no-approval path calls it. */
    public function test_an_ungated_stop_is_warned_with_its_first_notification(): void
    {
        $submission = DB::transaction(function (): IntakeSubmission {
            $row = new IntakeSubmission;
            $row->forceFill([
                'command' => 'device_temporary_stop',
                'reference' => 'TMP00001',
                'identifier_type' => 'account_number',
                'identifier_value' => self::ACCOUNT,
                'holder_name' => '',
                'device_type' => 'standard',
                'sender_telegram_id' => self::SENDER,
                'classification_id' => $this->classification->id,
                'owner_operator_id' => $this->owner->id,
                'status' => IntakeSubmission::STATUS_PENDING,
                'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
                'payload' => ['stop_reason' => 'سبب'],
            ])->save();
            app(StopDueReminderLifecycle::class)->armForNewRequestLocked($row);

            return $row;
        });

        app(OperatorBotService::class)->notifyNewSubmission($submission);

        $toOwner = $this->messagesAbout(self::OWNER, $submission);
        $this->assertCount(1, $toOwner);
        $this->assertStringContainsString('نوع الطلب: إيقاف مؤقت', $toOwner[0]);
    }

    // ---- D: repetition ----------------------------------------------------------------------

    public function test_the_warning_repeats_every_six_hours_and_never_twice_in_one(): void
    {
        $submission = $this->fileStop();
        $this->approve($submission);

        $this->travelTo($this->at('2026-10-18 15:59'));
        $this->sweep();
        $this->assertCount(1, $this->warningsTo(self::OWNER), 'repeated before six hours');

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(2, $warnings);
        $this->assertStringStartsWith('⚠️ تذكير: طلب إيقاف الجهاز 1300 ما زال مفتوحاً، وتاريخ الاستحقاق 2026-10-20 قريب. يرجى إكمال الطلب.', $warnings[1]);
        $this->assertStringContainsString((string) $submission->reference, $warnings[1], 'the reminder lost the request card');
        $this->assertContains("st:done:{$submission->id}:0", $this->telegram->lastRenderedCallbacks(self::OWNER));

        // Every run inside the interval is a no-op — and writes no audit row.
        $audits = AuditEvent::query()->count();
        foreach (['2026-10-18 16:00', '2026-10-18 17:00', '2026-10-18 21:59'] as $at) {
            $this->travelTo($this->at($at));
            $this->sweep();
        }
        $this->assertCount(2, $this->warningsTo(self::OWNER));
        $this->assertSame($audits, AuditEvent::query()->count(), 'an idle run wrote audit rows');

        $this->travelTo($this->at('2026-10-18 22:00'));
        $this->sweep();
        $this->sweep();
        $this->assertCount(3, $this->warningsTo(self::OWNER));
        $this->assertSame(3, $this->reminderFor($submission)->delivered_count);
        $this->assertSame([], $this->warningsTo(self::OTHER));
    }

    public function test_a_temporary_stop_is_never_called_a_stop(): void
    {
        $submission = $this->fileStop('menu:tempstop');
        $this->approve($submission);
        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();

        [$first, $repeat] = $this->warningsTo(self::OWNER);
        $this->assertStringContainsString('نوع الطلب: إيقاف مؤقت', $first);
        $this->assertStringStartsWith('⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً', $repeat);
        $this->assertStringNotContainsString('طلب إيقاف الجهاز', $repeat);
    }

    // ---- F: responsibility ------------------------------------------------------------------

    public function test_without_an_owner_each_current_operator_is_warned_once(): void
    {
        $submission = $this->fileStop();
        $submission->forceFill(['owner_operator_id' => null])->save();

        $this->approve($submission);

        foreach ([self::OWNER, self::OTHER] as $chat) {
            $about = $this->messagesAbout($chat, $submission);
            $this->assertCount(1, $about, "chat {$chat} was sent the request more than once");
            $this->assertStringStartsWith('⚠️', $about[0]);
        }
        $this->assertEqualsCanonicalizing([$this->owner->id, $this->other->id], $this->lastAudit('intake.stop_due_reminder.sent')['operator_ids']);
    }

    public function test_a_reassigned_request_warns_the_new_owner_and_not_the_old_one(): void
    {
        $submission = $this->fileStop();
        $this->approve($submission);
        $submission->fresh()->forceFill(['owner_operator_id' => $this->other->id])->save();

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();

        $this->assertCount(1, $this->warningsTo(self::OWNER), 'the previous owner kept receiving reminders');
        $this->assertCount(1, $this->warningsTo(self::OTHER));
        $this->assertStringStartsWith('⚠️ تذكير', $this->warningsTo(self::OTHER)[0]);
    }

    public function test_a_disabled_owner_is_not_warned_and_the_classification_is(): void
    {
        $this->owner->user->forceFill(['disabled_at' => now()])->save();
        $submission = $this->fileStop();

        $this->approve($submission);

        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->assertCount(1, $this->warningsTo(self::OTHER));
        // A disabled user is never made the owner (2026-10-22), so the request
        // was filed unowned and the warning offers it to claim.
        $this->assertNull($submission->fresh()->owner_operator_id);
        $this->assertContains("cl:{$submission->id}", $this->telegram->lastRendered(self::OTHER)?->callbackData() ?? []);
    }

    /**
     * Disabled after the request became theirs: it is released — audited —
     * before the warning is drawn, so the warning reaches the other Operator
     * as the request to claim, not as somebody else's card.
     */
    public function test_an_owner_disabled_after_filing_is_released_before_the_warning(): void
    {
        $submission = $this->fileStop();
        $this->assertSame((int) $this->owner->id, (int) $submission->owner_operator_id);
        $this->owner->user->forceFill(['disabled_at' => now()])->save();

        $this->approve($submission);

        $this->assertNull($submission->fresh()->owner_operator_id);
        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->assertCount(1, $this->warningsTo(self::OTHER));
        $this->assertContains("cl:{$submission->id}", $this->telegram->lastRendered(self::OTHER)?->callbackData() ?? []);
        $released = AuditEvent::query()->where('action', 'intake.request.ownership_released')->sole();
        $this->assertSame('owner_ineligible', $released->metadata['reason']);
    }

    /**
     * Unowned, the warning IS the claim card (2026-10-22): each current
     * Operator gets one, and once one of them claims it the other's leaves
     * their phone like any other claim card.
     */
    public function test_an_unowned_warning_is_retired_from_the_other_phone_on_a_claim(): void
    {
        $submission = $this->fileStop();
        $submission->forceFill(['owner_operator_id' => null])->save();
        $this->approve($submission);

        $warnings = [];
        foreach ([self::OWNER, self::OTHER] as $chat) {
            $warning = $this->telegram->lastRendered($chat);
            $this->assertStringStartsWith('⚠️', (string) $warning?->text);
            $this->assertContains("cl:{$submission->id}", $warning->callbackData());
            $warnings[$chat] = $warning->messageId;
        }

        $this->pressAs(self::OTHER, "cl:{$submission->id}");

        $this->assertSame((int) $this->other->id, (int) $submission->fresh()->owner_operator_id);
        $this->assertContains([self::OWNER, $warnings[self::OWNER]], $this->telegram->deletedMessages());
    }

    /** An Operator row still holding a chat its user moved away from is an old phone. */
    public function test_an_owner_whose_user_moved_chat_is_not_warned_at_the_old_one(): void
    {
        $this->owner->user->forceFill(['telegram_chat_id' => '790999'])->save();
        $submission = $this->fileStop();

        $this->approve($submission);

        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->assertSame([], $this->warningsTo('790999'));
        $this->assertCount(1, $this->warningsTo(self::OTHER));
        // Still the owner's request (2026-10-22): the other Operator is told,
        // and offered nothing that works it.
        $actions = array_filter(
            $this->telegram->lastRendered(self::OTHER)?->callbackData() ?? [],
            static fn (string $data): bool => preg_match('/^(st|cf|cv|oh|cl):/', $data) === 1,
        );
        $this->assertSame([], array_values($actions));
    }

    public function test_an_owner_no_longer_on_the_classification_is_replaced_by_who_is(): void
    {
        $submission = $this->fileStop();
        $this->owner->assignedClassifications()->sync([]);

        $this->approve($submission);

        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->assertCount(1, $this->warningsTo(self::OTHER));
    }

    public function test_nobody_reachable_keeps_the_reminder_owed_and_says_so_once(): void
    {
        $submission = $this->fileStop();
        IntakeSubmission::query()->whereKey($submission->id)->update(['owner_operator_id' => null]);
        $this->other->forceFill(['is_active' => false])->save();
        $this->owner->forceFill(['is_active' => false])->save();

        $this->approve($submission);
        foreach (['2026-10-18 11:00', '2026-10-18 12:00', '2026-10-18 13:00'] as $at) {
            $this->travelTo($this->at($at));
            $this->sweep();
        }

        $reminder = $this->reminderFor($submission);
        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $reminder->status);
        $this->assertSame(0, $reminder->delivered_count);
        $this->assertNull($reminder->last_sent_at, 'nobody was reached, so nothing was sent');
        $this->assertNull($reminder->next_reminder_at, 'an unreached reminder must stay owed');
        $this->assertNotNull($reminder->unreachable_since);
        $this->assertSame(1, $this->audits('intake.stop_due_reminder.unreachable'));
        $this->assertSame(0, IntakeStopDueReminderDelivery::query()->count());

        // Somebody comes back: the next run reaches them with the FIRST warning.
        $this->other->forceFill(['is_active' => true])->save();
        $this->travelTo($this->at('2026-10-18 14:00'));
        $this->sweep();

        $this->assertCount(1, $this->warningsTo(self::OTHER));
        $this->assertStringStartsWith('⚠️ تاريخ استحقاق هذا الجهاز', $this->warningsTo(self::OTHER)[0]);
        $this->assertNull($this->reminderFor($submission)->unreachable_since);
    }

    // ---- Telegram failure -------------------------------------------------------------------

    public function test_a_failed_send_is_not_a_send_and_is_retried(): void
    {
        $submission = $this->fileStop();
        $this->telegram->failSendsWhen(fn (string $chat): bool => $chat === self::OWNER);

        $this->approve($submission);

        $reminder = $this->reminderFor($submission);
        $this->assertNull($reminder->last_sent_at);
        $this->assertSame(0, $reminder->delivered_count);
        $this->assertSame(1, $reminder->consecutive_failures);
        $this->assertSame('2026-10-18 10:05:00', $reminder->next_reminder_at->format('Y-m-d H:i:s'));
        $this->assertSame([[IntakeStopDueReminderDelivery::STATUS_FAILED, $this->owner->id]], $this->deliveries($reminder));
        $this->assertSame(1, $this->audits('intake.stop_due_reminder.delivery_failed'));

        $this->telegram->stopFailing();
        $this->telegram->reset();
        $this->travelTo($this->at('2026-10-18 10:04'));
        $this->sweep();
        $this->assertSame([], $this->warningsTo(self::OWNER));

        $this->travelTo($this->at('2026-10-18 10:05'));
        $this->sweep();
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('⚠️ تاريخ استحقاق هذا الجهاز قريب جداً.', $warnings[0], 'the first warning that landed must be the first warning');
        $reminder = $reminder->fresh();
        $this->assertSame(1, $reminder->delivered_count);
        $this->assertSame(0, $reminder->consecutive_failures);
        $this->assertSame('2026-10-18 16:05:00', $reminder->next_reminder_at->format('Y-m-d H:i:s'));
    }

    public function test_repeated_failures_back_off_doubling_up_to_the_interval(): void
    {
        $submission = $this->fileStop();
        $this->telegram->failSends();
        $this->approve($submission);

        // 5, 10, 20, 40, 80, 160, 320 minutes — then the six-hour interval, never more.
        $expected = ['10:05', '10:15', '10:35', '11:15', '12:35', '15:15', '20:35', '02:35'];
        foreach ($expected as $i => $next) {
            $reminder = $this->reminderFor($submission);
            $this->assertSame($i + 1, $reminder->consecutive_failures);
            $this->assertSame($next, $reminder->next_reminder_at->setTimezone((string) config('app.timezone'))->format('H:i'), 'after failure '.($i + 1));
            $this->travelTo($reminder->next_reminder_at);
            $this->sweep();
        }
        $this->assertNull($this->reminderFor($submission)->last_sent_at);
    }

    public function test_an_uncertain_send_is_not_repeated_within_its_interval(): void
    {
        $submission = $this->fileStop();
        $this->telegram->failSendsAsUncertain();
        $this->approve($submission);

        $reminder = $this->reminderFor($submission);
        $this->assertNull($reminder->last_sent_at, 'an unconfirmed send is not a send');
        $this->assertSame('2026-10-18 16:00:00', $reminder->next_reminder_at->format('Y-m-d H:i:s'));
        $this->assertSame([[IntakeStopDueReminderDelivery::STATUS_UNCERTAIN, $this->owner->id]], $this->deliveries($reminder));

        $this->telegram->stopFailing();
        $this->telegram->reset();
        $this->travelTo($this->at('2026-10-18 11:00'));
        $this->sweep();
        $this->assertSame([], $this->warningsTo(self::OWNER), 'an uncertain warning was sent again');

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $this->assertCount(1, $this->warningsTo(self::OWNER));
    }

    public function test_an_abandoned_claim_is_settled_as_uncertain_and_never_resent_early(): void
    {
        $submission = $this->fileStop();
        $this->telegram->failSends();
        $this->approve($submission);
        $this->telegram->stopFailing();
        $this->telegram->reset();

        // A worker claimed cycle 2 at 10:05 and died before it could finish.
        $this->travelTo($this->at('2026-10-18 10:05'));
        $reminder = $this->reminderFor($submission);
        $reminder->forceFill(['claimed_at' => now(), 'claim_cycle' => 2])->save();
        (new IntakeStopDueReminderDelivery)->forceFill([
            'reminder_id' => $reminder->id, 'cycle' => 2, 'operator_id' => $this->owner->id,
            'telegram_chat_id' => self::OWNER, 'status' => IntakeStopDueReminderDelivery::STATUS_SENDING, 'attempted_at' => now(),
        ])->save();

        $this->travelTo($this->at('2026-10-18 10:15'));
        $this->assertSame('in_flight', $this->remind($reminder)->status);

        $this->travelTo($this->at('2026-10-18 10:20'));
        $this->assertSame('marked_uncertain', $this->remind($reminder)->status);
        $reminder = $reminder->fresh();
        $this->assertNull($reminder->claimed_at);
        $this->assertSame('2026-10-18 16:05:00', $reminder->next_reminder_at->format('Y-m-d H:i:s'));
        $this->assertSame(IntakeStopDueReminderDelivery::STATUS_UNCERTAIN, IntakeStopDueReminderDelivery::query()->where('cycle', 2)->value('status'));

        $this->sweep();
        $this->assertSame([], $this->warningsTo(self::OWNER));
        $this->travelTo($this->at('2026-10-18 16:05'));
        $this->sweep();
        $this->assertCount(1, $this->warningsTo(self::OWNER));
        $this->assertSame(3, $this->reminderFor($submission)->cycle);
    }

    public function test_a_telegram_exception_is_a_failed_send_not_a_failed_approval(): void
    {
        $submission = $this->fileStop();
        $this->telegram->throwOnSendWhen(fn (string $chat, string $text): bool => $chat === self::OWNER && str_contains($text, 'تاريخ استحقاق'));

        $this->approve($submission);

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
        $reminder = $this->reminderFor($submission);
        $this->assertSame(1, $reminder->consecutive_failures);
        $this->assertSame([[IntakeStopDueReminderDelivery::STATUS_FAILED, $this->owner->id]], $this->deliveries($reminder));
        // The owner's card rides on the warning that failed, and is retried
        // with it; nobody else is sent the request (owner-only since
        // 2026-10-22 — this line used to check the other Operator's copy).
        $this->assertSame([], $this->messagesAbout(self::OTHER, $submission));
    }

    // ---- notifications only -----------------------------------------------------------------

    public function test_reminders_write_neither_the_account_nor_the_request(): void
    {
        $submission = $this->fileStop();
        $this->approve($submission);
        $account = (array) DB::table('starlink_accounts')->where('id', $this->account->id)->first();
        $request = (array) DB::table('intake_submissions')->where('id', $submission->id)->first();

        foreach (['2026-10-18 16:00', '2026-10-18 22:00', '2026-10-19 04:00'] as $at) {
            $this->travelTo($this->at($at));
            $this->sweep();
        }

        $this->assertCount(4, $this->warningsTo(self::OWNER));
        $this->assertSame($account, (array) DB::table('starlink_accounts')->where('id', $this->account->id)->first());
        $this->assertSame($request, (array) DB::table('intake_submissions')->where('id', $submission->id)->first());
    }

    /** @return list<array{string,?int}> each delivery row's status and Operator, oldest first */
    private function deliveries(IntakeStopDueReminder $reminder): array
    {
        return IntakeStopDueReminderDelivery::query()->where('reminder_id', $reminder->id)->orderBy('id')->get()
            ->map(fn (IntakeStopDueReminderDelivery $d): array => [$d->status, $d->operator_id])->all();
    }

    private function audits(string $action): int
    {
        return AuditEvent::query()->where('action', $action)->count();
    }

    /** @return array<string,mixed> */
    private function lastAudit(string $action): array
    {
        return (array) (AuditEvent::query()->where('action', $action)->latest('id')->first()?->metadata ?? []);
    }
}
