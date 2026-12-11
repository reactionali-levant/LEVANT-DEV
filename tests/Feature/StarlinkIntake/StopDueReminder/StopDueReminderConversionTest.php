<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminderDelivery;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Intake\StopDueReminderFixture;
use Tests\TestCase;

/**
 * What an Operator's conversion does to a near-due reminder (owner ruling,
 * 2026-10-18), through the real conversion, approval and rejection flows.
 *
 *  - Between «إيقاف» and «إيقاف مؤقت», approved: one stop obligation, so the
 *    reminder is carried onto the new revision and type with its snapshot,
 *    schedule and history unchanged — and a stop that never qualified gains
 *    none.
 *  - Into a stop from another type, approved: a new obligation, evaluated on
 *    the day it is approved (here and in `StopDueReminderQualificationTest`).
 *  - Out of a stop into another type, approved: it ends.
 *  - Rejected, whatever was proposed: the request and its reminder come back
 *    as they were.
 *
 * The device is due on 2026-10-20. A stop filed and approved on 2026-10-18 at
 * 10:00 is warned then, and owes its next warning at 16:00.
 */
final class StopDueReminderConversionTest extends TestCase
{
    use RefreshDatabase;
    use StopDueReminderFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStopDueFixture();
    }

    /** @return iterable<string,array{string,string,string,string}> menu, from, conversion code, to */
    public static function betweenTheStopTypes(): iterable
    {
        yield 'stop → temporary stop' => ['menu:stop', 'device_stop', 't', 'device_temporary_stop'];
        yield 'temporary stop → stop' => ['menu:tempstop', 'device_temporary_stop', 's', 'device_stop'];
    }

    /** @return iterable<string,array{string,string,string,string,string}> the same, and how a repeat names the new type */
    public static function betweenTheStopTypesWithTheirWording(): iterable
    {
        $subjects = ['device_temporary_stop' => 'طلب الإيقاف المؤقت للجهاز 1300', 'device_stop' => 'طلب إيقاف الجهاز 1300'];
        foreach (self::betweenTheStopTypes() as $name => $case) {
            yield $name => [...$case, $subjects[$case[3]]];
        }
    }

    // ---- between the stop types: carried ---------------------------------------------------

    #[DataProvider('betweenTheStopTypesWithTheirWording')]
    public function test_an_approved_conversion_between_the_stop_types_carries_the_reminder(string $menu, string $from, string $code, string $to, string $subject): void
    {
        $submission = $this->fileAndApprove($menu);
        $before = $this->reminderFor($submission);
        $this->assertSame($from, $before->command);
        $this->assertNotNull($before->first_sent_at);
        $this->assertNotNull($before->last_sent_at);
        $this->assertSame('2026-10-18 16:00:00', $before->next_reminder_at->format('Y-m-d H:i:s'));
        // The account's own date moves meanwhile, as the monthly rollover moves it.
        $this->dueOn('2026-11-20');

        $this->travelTo($this->at('2026-10-18 11:00'));
        $this->convert($submission, $code, $this->owner);
        $this->approve($submission);

        $request = $submission->fresh();
        $this->assertSame($to, $request->command);
        $this->assertSame(1, (int) $request->command_revision);
        $this->assertSame(1, IntakeStopDueReminder::query()->count(), 'the same stop was given a second reminder');
        $after = $this->reminderFor($submission);
        $this->assertSame($to, $after->command);
        $this->assertSame(1, $after->command_revision);
        $this->assertSame($this->progress($before), $this->progress($after), 'the type changed and so did the snapshot or the progress');

        // Carried — neither qualified again nor ended — and audited as such.
        $this->assertSame(1, $this->audits('intake.stop_due_reminder.armed'));
        $this->assertSame(0, $this->audits('intake.stop_due_reminder.ended'));
        $this->assertSame([
            'reminder_id' => $after->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'trigger' => 'conversion_approved',
            'conversion_id' => IntakeSubmissionConversion::query()->where('submission_id', $submission->id)->sole()->id,
            'from_command' => $from,
            'to_command' => $to,
            'from_revision' => 0,
            'to_revision' => 1,
        ], $this->lastAudit('intake.stop_due_reminder.carried'));

        // A warning already went out and the next is not owed: the approval's
        // message reaches the Operator plain — no new first warning.
        $this->assertCount(1, $this->warningsTo(self::OWNER), 'the type change was sent as a new warning');
        $last = (string) $this->telegram->lastRenderedText(self::OWNER);
        $this->assertStringContainsString((string) $submission->reference, $last);
        $this->assertStringNotContainsString('⚠️', $last);

        // Six hours from the warning that was sent, not from the approval —
        // named as the request is now, with the buttons of its current revision.
        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(2, $warnings);
        $this->assertStringStartsWith("⚠️ تذكير: {$subject} ما زال مفتوحاً، وتاريخ الاستحقاق 2026-10-20 قريب.", $warnings[1]);
        $this->assertContains("st:done:{$submission->id}:1", $this->telegram->lastRenderedCallbacks(self::OWNER));
        $this->assertSame(2, $after->fresh()->delivered_count);
    }

    /**
     * The owner's example: filed on the 18th against the 20th, the conversion
     * approved on the 21st. Judged again that day it would not qualify — the
     * date has passed, and the account has rolled on to November — and an
     * open request would silently stop being chased.
     */
    public function test_a_conversion_approved_after_the_due_date_keeps_chasing_the_open_request(): void
    {
        $submission = $this->fileAndApprove('menu:stop');
        $this->travelTo($this->at('2026-10-18 11:00'));
        $this->convert($submission, 't', $this->owner);

        $this->travelTo($this->at('2026-10-21 09:00'));
        $this->dueOn('2026-11-20');
        $this->approve($submission);

        $reminder = $this->reminderFor($submission);
        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $reminder->status);
        $this->assertSame('device_temporary_stop', $reminder->command);
        $this->assertSame('2026-10-20', $reminder->payment_due_date->format('Y-m-d'));
        $this->assertSame('2026-10-18', $reminder->qualified_on->format('Y-m-d'));

        // Owed since 16:00 on the 18th and waiting on the Supervisor since: it
        // rides on the approval's own message, a repeat saying the date passed.
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(2, $warnings);
        $this->assertStringStartsWith('⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً، وقد مضى تاريخ استحقاقه 2026-10-20.', $warnings[1]);
        $this->assertStringContainsString('المتبقي: مضى يوم واحد على الاستحقاق', $warnings[1]);
        $this->assertStringContainsString((string) $submission->reference, $warnings[1]);
        $this->assertSame('2026-10-21 15:00:00', $reminder->next_reminder_at->format('Y-m-d H:i:s'));

        // Every six hours after it, until the request is closed.
        $this->travelTo($this->at('2026-10-21 15:00'));
        $this->sweep();
        $this->assertCount(3, $this->warningsTo(self::OWNER));

        $this->finish($submission, $this->owner);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->travelTo($this->at('2026-10-21 21:00'));
        $this->sweep();
        $this->assertCount(3, $this->warningsTo(self::OWNER));
        $this->assertSame(IntakeStopDueReminder::ENDED_DONE, $reminder->fresh()->ended_reason);
    }

    /** A failed repeat's backoff is progress too: the conversion neither forgets nor restarts it. */
    public function test_a_retry_owed_across_the_conversion_keeps_its_backoff(): void
    {
        $submission = $this->fileAndApprove('menu:stop');
        $this->telegram->failSendsWhen(fn (string $chat, string $text): bool => str_starts_with($text, '⚠️ تذكير'));
        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $this->telegram->stopFailing();
        $before = $this->reminderFor($submission);
        $this->assertSame([1, 1, '2026-10-18 16:05:00'], [$before->delivered_count, $before->consecutive_failures, $before->next_reminder_at->format('Y-m-d H:i:s')]);

        $this->travelTo($this->at('2026-10-18 16:01'));
        $this->convert($submission, 't', $this->owner);
        $this->approve($submission);
        $this->assertSame($this->progress($before), $this->progress($this->reminderFor($submission)));

        $this->travelTo($this->at('2026-10-18 16:05'));
        $this->sweep();
        $after = $this->reminderFor($submission);
        $this->assertSame([2, 0, '2026-10-18 22:05:00'], [$after->delivered_count, $after->consecutive_failures, $after->next_reminder_at->format('Y-m-d H:i:s')]);
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertStringStartsWith('⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً', end($warnings));
    }

    /**
     * Seven days ahead when it was filed, so no reminder; two days ahead when
     * the conversion is approved, which a fresh evaluation would arm. Between
     * the stop types it is the same stop, not a new chance to qualify.
     */
    #[DataProvider('betweenTheStopTypes')]
    public function test_a_stop_that_never_qualified_gains_no_reminder_from_the_other_stop_type(string $menu, string $from, string $code, string $to): void
    {
        $this->dueOn('2026-10-25');
        $submission = $this->fileStop($menu);
        $this->approve($submission);
        $this->assertNull($this->reminderFor($submission));

        $this->travelTo($this->at('2026-10-23 09:00'));
        $this->convert($submission, $code, $this->owner);
        $this->approve($submission);

        $this->assertSame($to, $submission->fresh()->command);
        $this->assertSame(0, IntakeStopDueReminder::query()->count(), 'a change between the stop types was judged as a new stop');
        $this->assertSame(0, $this->audits('intake.stop_due_reminder.armed'));
        $this->assertSame([], $this->warningsTo(self::OWNER));

        // The control: that same day, the same request becoming a stop from
        // another type is a new obligation, and qualifies.
        $this->convert($submission, 'f', $this->owner);
        $this->approve($submission);
        $this->convert($submission, $code === 't' ? 's' : 't', $this->owner);
        $this->approve($submission);
        $reminder = $this->reminderFor($submission);
        $this->assertNotNull($reminder, 'a fault converted into a stop two days before its due date was not armed');
        $this->assertSame([$from, 3, '2026-10-23', 2], [$reminder->command, $reminder->command_revision, $reminder->qualified_on->format('Y-m-d'), $reminder->days_until_due]);
    }

    /** The warnings sent before the conversion carry the old revision's buttons, refused like any stale card. */
    public function test_a_button_from_before_the_conversion_cannot_act_on_the_carried_request(): void
    {
        $submission = $this->fileAndApprove('menu:stop');
        $this->assertContains("st:done:{$submission->id}:0", $this->telegram->lastRenderedCallbacks(self::OWNER));
        $this->convert($submission, 't', $this->owner);
        $this->approve($submission);

        $this->pressAs(self::OWNER, "st:done:{$submission->id}:0");

        $this->assertSame(0, IntakeCompletionDraft::query()->count(), "a button from the stop's warning opened a completion of the temporary stop");
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $submission->fresh()->status);

        // The control: the current revision's button works.
        $this->pressAs(self::OWNER, "st:done:{$submission->id}:1");
        $this->assertSame(1, IntakeCompletionDraft::query()->count());
    }

    // ---- into a stop: fresh; out of one: ended --------------------------------------------

    /** Into a stop from another type: judged on the day it is approved, against the account's date that day. */
    public function test_a_fault_approved_into_a_temporary_stop_is_evaluated_fresh(): void
    {
        $this->travelTo($this->at('2026-10-10 09:00'));
        $fault = $this->fileStop('menu:fault');
        $this->assertNull($this->reminderFor($fault));

        $this->travelTo($this->at('2026-10-19 09:00'));
        $this->convert($fault, 't', $this->owner);
        $this->approve($fault);

        $reminder = $this->reminderFor($fault);
        $this->assertNotNull($reminder);
        $this->assertSame(
            ['device_temporary_stop', 1, '2026-10-20', '2026-10-19', 1],
            [$reminder->command, $reminder->command_revision, $reminder->payment_due_date->format('Y-m-d'), $reminder->qualified_on->format('Y-m-d'), $reminder->days_until_due],
        );
        $this->assertSame('conversion_approved', $this->lastAudit('intake.stop_due_reminder.armed')['trigger'] ?? null);
        $this->assertSame(0, $this->audits('intake.stop_due_reminder.carried'));

        // Never warned before, so its first warning rides on the approval's message.
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('⚠️ تاريخ استحقاق هذا الجهاز قريب جداً.', $warnings[0]);
        $this->assertStringContainsString('نوع الطلب: إيقاف مؤقت', $warnings[0]);
        $this->assertStringContainsString((string) $fault->reference, $warnings[0]);
    }

    public function test_a_temporary_stop_approved_into_a_fault_ends_its_reminder(): void
    {
        $submission = $this->fileAndApprove('menu:tempstop');
        $this->convert($submission, 'f', $this->owner);
        $this->approve($submission);

        $this->assertSame('fault', $submission->fresh()->command);
        $reminder = $this->reminderFor($submission);
        $this->assertSame([IntakeStopDueReminder::STATUS_ENDED, IntakeStopDueReminder::ENDED_CONVERTED, 0], [$reminder->status, $reminder->ended_reason, $reminder->command_revision]);
        $this->assertSame(1, IntakeStopDueReminder::query()->count());
        $this->assertSame(0, $this->audits('intake.stop_due_reminder.carried'));

        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $this->assertCount(1, $this->warningsTo(self::OWNER), 'a fault was chased as a stop');
    }

    // ---- rejected: back as it was ---------------------------------------------------------

    /** Proposed between the stop types and rejected: the request comes back as it was, and so does its reminder. */
    public function test_a_rejected_conversion_between_the_stop_types_brings_the_reminder_back_unchanged(): void
    {
        $submission = $this->fileAndApprove('menu:stop');
        $before = $this->reminderFor($submission);
        $this->dueOn('2026-11-20');

        $this->travelTo($this->at('2026-10-18 11:00'));
        $this->convert($submission, 't', $this->owner);
        $waiting = $this->reminderFor($submission);
        $this->assertSame([0, 'device_stop', IntakeStopDueReminder::STATUS_ACTIVE], [$waiting->command_revision, $waiting->command, $waiting->status]);

        $this->travelTo($this->at('2026-10-18 11:30'));
        $this->reject($submission);

        $request = $submission->fresh();
        $this->assertSame(['device_stop', 2], [$request->command, (int) $request->command_revision]);
        $this->assertSame(1, IntakeStopDueReminder::query()->count());
        $after = $this->reminderFor($submission);
        $this->assertSame(['device_stop', 2], [$after->command, $after->command_revision]);
        $this->assertSame($this->progress($before), $this->progress($after));
        $this->assertSame(1, $this->audits('intake.stop_due_reminder.armed'));
        $carried = $this->lastAudit('intake.stop_due_reminder.carried');
        $this->assertSame(
            ['conversion_rejected', 'device_stop', 'device_stop', 0, 2],
            [$carried['trigger'] ?? null, $carried['from_command'] ?? null, $carried['to_command'] ?? null, $carried['from_revision'] ?? null, $carried['to_revision'] ?? null],
        );

        // Named as the stop it still is, at its restored revision.
        $this->travelTo($this->at('2026-10-18 16:00'));
        $this->sweep();
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(2, $warnings);
        $this->assertStringStartsWith('⚠️ تذكير: طلب إيقاف الجهاز 1300 ما زال مفتوحاً', $warnings[1]);
        $this->assertContains("st:done:{$submission->id}:2", $this->telegram->lastRenderedCallbacks(self::OWNER));
    }

    private function fileAndApprove(string $menu): IntakeSubmission
    {
        $submission = $this->fileStop($menu);
        $this->approve($submission);
        $this->assertCount(1, $this->warningsTo(self::OWNER), 'the approval did not send the first warning');

        return $submission;
    }

    /** @return array<string,mixed> everything a carry must leave exactly as it was */
    private function progress(IntakeStopDueReminder $reminder): array
    {
        $at = fn ($value): ?string => $value?->format('Y-m-d H:i:s');

        return [
            'id' => $reminder->id,
            'status' => $reminder->status,
            'starlink_account_id' => $reminder->starlink_account_id,
            'account_number' => $reminder->account_number,
            'payment_due_date' => $reminder->payment_due_date->format('Y-m-d'),
            'qualified_on' => $reminder->qualified_on->format('Y-m-d'),
            'days_until_due' => $reminder->days_until_due,
            'business_timezone' => $reminder->business_timezone,
            'next_reminder_at' => $at($reminder->next_reminder_at),
            'first_sent_at' => $at($reminder->first_sent_at),
            'last_sent_at' => $at($reminder->last_sent_at),
            'delivered_count' => $reminder->delivered_count,
            'cycle' => $reminder->cycle,
            'consecutive_failures' => $reminder->consecutive_failures,
            'claimed_at' => $at($reminder->claimed_at),
            'claim_cycle' => $reminder->claim_cycle,
            'unreachable_since' => $at($reminder->unreachable_since),
            // Delivery history is never rewritten.
            'deliveries' => IntakeStopDueReminderDelivery::query()->where('reminder_id', $reminder->id)->orderBy('id')
                ->get(['id', 'cycle', 'operator_id', 'telegram_chat_id', 'status', 'telegram_message_id', 'error_code'])->toArray(),
        ];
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
