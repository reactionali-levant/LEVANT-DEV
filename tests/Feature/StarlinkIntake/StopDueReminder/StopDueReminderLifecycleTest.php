<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Intake\StopDueReminderFixture;
use Tests\TestCase;

/**
 * When a near-due reminder ends, when it only waits, and what a conversion
 * does to it — through the real completion, conversion and approval flows.
 *
 * Every request is filed and approved on 2026-10-18 at 10:00 (first warning
 * sent); the next is owed at 16:00.
 */
final class StopDueReminderLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use StopDueReminderFixture;

    private IntakeSubmission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStopDueFixture();

        $this->submission = $this->fileStop();
        $this->approve($this->submission);
        $this->assertCount(1, $this->warningsTo(self::OWNER));
    }

    // ---- E: closed for good -----------------------------------------------------------------

    public function test_done_ends_it_for_good(): void
    {
        $this->finish($this->submission, $this->owner);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->submission->fresh()->status);

        foreach (['2026-10-18 16:00', '2026-10-19 10:00', '2026-10-25 10:00'] as $at) {
            $this->travelTo($this->at($at));
            $this->sweep();
        }

        $this->assertCount(1, $this->warningsTo(self::OWNER), 'a finished request was still chased');
        $this->assertEnded(IntakeStopDueReminder::ENDED_DONE);
    }

    public function test_not_done_ends_it_for_good(): void
    {
        $revision = (int) $this->submission->command_revision;
        $this->pressAs(self::OWNER, "st:notdone:{$this->submission->id}:{$revision}");
        $this->pressAs(self::OWNER, "cf:done:{$this->submission->id}");
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $this->submission->fresh()->status);

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();

        $this->assertCount(1, $this->warningsTo(self::OWNER));
        $this->assertEnded(IntakeStopDueReminder::ENDED_NOT_DONE);
    }

    /** A closed request ends its reminder on the next run, not at its next due time. */
    public function test_a_closed_request_ends_its_reminder_before_the_next_warning_is_due(): void
    {
        $this->finish($this->submission, $this->owner);

        $this->travelTo($this->at('2026-10-18 11:00'));
        $this->sweep();

        $this->assertEnded(IntakeStopDueReminder::ENDED_DONE);
    }

    public function test_a_deleted_request_sends_nothing(): void
    {
        $this->submission->fresh()->delete();

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();

        $this->assertCount(1, $this->warningsTo(self::OWNER));
        $this->assertEnded(IntakeStopDueReminder::ENDED_DELETED);
    }

    public function test_a_reminder_for_a_revision_the_request_has_left_does_nothing(): void
    {
        // Moved on without a conversion this reminder could come back from.
        IntakeSubmission::query()->whereKey($this->submission->id)->update(['command_revision' => 3]);
        $this->travelTo($this->at('2026-10-18 16:00'));

        $outcome = $this->remind($this->reminderFor($this->submission));

        $this->assertSame('ended', $outcome->status);
        $this->assertCount(1, $this->warningsTo(self::OWNER));
        $this->assertEnded(IntakeStopDueReminder::ENDED_REVISION_CHANGED);
    }

    // ---- conversions ------------------------------------------------------------------------

    public function test_a_conversion_away_waits_and_then_ends_the_old_revision(): void
    {
        $this->convert($this->submission, 'f', $this->owner);
        $this->assertSame('fault', $this->submission->fresh()->command);

        // Proposed, not decided: the reminder waits — a rejection would put it back.
        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $this->assertCount(1, $this->warningsTo(self::OWNER));
        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $this->reminderFor($this->submission)->status);

        $this->approve($this->submission);
        $this->assertEnded(IntakeStopDueReminder::ENDED_CONVERTED);

        $this->travelTo($this->at('2026-10-19 10:00'));
        $this->sweep();
        $this->assertCount(1, $this->warningsTo(self::OWNER), 'a fault was chased as a stop');
        $this->assertSame(1, IntakeStopDueReminder::query()->count());
    }

    public function test_a_rejected_conversion_carries_the_reminder_back_unchanged(): void
    {
        $before = $this->reminderFor($this->submission);
        $this->convert($this->submission, 'f', $this->owner);
        $this->reject($this->submission);

        $restored = $this->submission->fresh();
        $this->assertSame('device_stop', $restored->command);
        $this->assertSame(2, (int) $restored->command_revision);
        $reminder = $this->reminderFor($this->submission);
        $this->assertSame($before->id, $reminder->id, 'a restored request got a new reminder instead of its own');
        $this->assertSame(2, $reminder->command_revision);
        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $reminder->status);
        $this->assertSame($before->payment_due_date->format('Y-m-d'), $reminder->payment_due_date->format('Y-m-d'));
        $this->assertSame($before->next_reminder_at->toIso8601String(), $reminder->next_reminder_at->toIso8601String());
        $this->assertSame(1, AuditEvent::query()->where('action', 'intake.stop_due_reminder.carried')->count());

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $this->assertCount(2, $this->warningsTo(self::OWNER));
        // Drawn for the revision the request is at now.
        $this->assertContains("st:done:{$this->submission->id}:2", $this->telegram->lastRenderedCallbacks(self::OWNER));
    }

    /** The first warning's buttons are the card's own: once stale, a press is refused like any other. */
    public function test_a_stale_reminder_button_is_still_refused(): void
    {
        $this->convert($this->submission, 'f', $this->owner);
        $this->reject($this->submission);

        $this->pressAs(self::OWNER, "st:done:{$this->submission->id}:0");

        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'a stale button from the warning opened a completion');
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->submission->fresh()->status);

        // The control: the current button works.
        $this->pressAs(self::OWNER, "st:done:{$this->submission->id}:2");
        $this->assertSame(1, IntakeCompletionDraft::query()->count());
    }

    public function test_a_press_from_somebody_who_may_not_manage_the_request_is_refused(): void
    {
        $outsider = $this->operator('790500');
        $outsider->assignedClassifications()->sync([]);

        $this->pressAs('790500', "st:done:{$this->submission->id}:0");

        $this->assertSame(0, IntakeCompletionDraft::query()->count());
    }

    /**
     * Stop → temporary stop keeps the stop's reminder (owner ruling, 2026-10-18).
     *
     * Until then this test asserted the opposite: the stop's reminder ended as
     * `converted` and the temporary stop was judged again on its approval day,
     * against the account's due date that day — so a due date that had passed
     * meanwhile silently ended the chasing of a request that was still open.
     * The two types are one stop obligation: the type changes, the snapshot,
     * schedule and history do not. The whole matrix is
     * `StopDueReminderConversionTest`.
     */
    public function test_a_stop_approved_into_a_temporary_stop_keeps_its_reminder(): void
    {
        $before = $this->reminderFor($this->submission);
        $this->convert($this->submission, 't', $this->owner);
        $this->travelTo($this->at('2026-10-19 09:00'));

        $this->approve($this->submission);

        $this->assertSame(1, IntakeStopDueReminder::query()->count(), 'the temporary stop was armed as a new request');
        $kept = $this->reminderFor($this->submission);
        $this->assertSame($before->id, $kept->id);
        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $kept->status);
        $this->assertSame('device_temporary_stop', $kept->command);
        $this->assertSame(1, $kept->command_revision);
        $this->assertSame('2026-10-18', $kept->qualified_on->format('Y-m-d'));
        $this->assertSame(2, $kept->days_until_due);

        // Owed since 16:00 yesterday and waiting on the Supervisor: it travels
        // on the conversion-approved message — as the repeat it is, not a new
        // first warning, worded for the type the request is now.
        $last = (string) $this->telegram->lastRenderedText(self::OWNER);
        $this->assertStringStartsWith('⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً', $last);
        $this->assertStringNotContainsString('⚠️ تاريخ استحقاق هذا الجهاز', $last);
        $this->assertSame(2, $kept->fresh()->delivered_count);
    }

    // ---- pause and resume -------------------------------------------------------------------

    public function test_a_supplier_handoff_pauses_it_and_its_end_resumes_the_same_reminder(): void
    {
        $reminder = $this->reminderFor($this->submission);
        DB::table('intake_supplier_handoffs')->insert([
            'submission_id' => $this->submission->id,
            'command_revision' => 0,
            'reason_code' => 'payment',
            'status' => 'active',
            'active_slot' => 1,
            'action_token_hash' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $this->assertSame('paused', $this->remind($reminder)->status);
        $this->assertCount(1, $this->warningsTo(self::OWNER), 'the supplier held it and the Operator was chased');

        DB::table('intake_supplier_handoffs')->update(['status' => 'withdrawn', 'active_slot' => null]);
        $this->travelTo($this->at('2026-10-18 17:00'));
        $this->sweep();

        $this->assertCount(2, $this->warningsTo(self::OWNER));
        $fresh = $this->reminderFor($this->submission);
        $this->assertSame($reminder->id, $fresh->id);
        $this->assertSame('2026-10-20', $fresh->payment_due_date->format('Y-m-d'));
        $this->assertSame('2026-10-18', $fresh->qualified_on->format('Y-m-d'));
    }

    private function assertEnded(string $reason): void
    {
        $reminder = IntakeStopDueReminder::query()->where('submission_id', $this->submission->id)->orderBy('id')->firstOrFail();
        $this->assertSame(IntakeStopDueReminder::STATUS_ENDED, $reminder->status);
        $this->assertSame($reason, $reminder->ended_reason);
        $this->assertNotNull($reminder->ended_at);
        $this->assertSame(1, AuditEvent::query()->where('action', 'intake.stop_due_reminder.ended')->count(), 'ended more than once');
    }
}
