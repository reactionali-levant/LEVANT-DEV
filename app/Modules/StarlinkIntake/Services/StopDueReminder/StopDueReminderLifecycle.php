<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder as Reminder;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Arms, carries and ends a near-due stop reminder — always inside the
 * transaction that changed the request, so the reminder and the request
 * commit together or not at all.
 *
 * ## Armed when a stop obligation begins
 *
 * A stop is evaluated once, when the request becomes a stop: when it is
 * filed, or when a Supervisor approves an Operator's conversion into a stop
 * from another family of request. The account's `payment_due_date` that day
 * is the snapshot. Approval is not waited for — a request filed two days
 * before its due date qualified on the day it was filed, whenever the
 * Supervisor gets to it — but nothing is sent to anybody until it is Operator
 * work (`StopDueReminderService`).
 *
 * ## Carried, never re-evaluated, while the stop obligation lasts
 *
 * «إيقاف» and «إيقاف مؤقت» are one obligation: the device has to be stopped
 * before the date the request qualified against (owner ruling, 2026-10-18).
 * An approved conversion from one to the other changes the type, not the
 * obligation, so the reminder moves onto the new revision and type with its
 * snapshot, schedule and history unchanged. A rejected conversion puts the
 * request back exactly as it was, at a new revision, and its reminder goes
 * back with it the same way. Re-evaluating either on the day of the decision
 * would let a due date that has meanwhile passed — or the account's monthly
 * rollover — silently end a reminder whose request is still open; and a stop
 * that did not qualify gains no reminder from either, for the same reason.
 *
 * Carrying rewrites the one row in place: `UNIQUE (submission_id,
 * command_revision)` holds because the revision it moves to is new — created
 * by the conversion being approved, or by the rejection restoring the request
 * — and nothing was ever armed for it. Its delivery rows are left exactly as
 * they were written.
 *
 * ## Ended
 *
 * When the request closes, is deleted, or is approved into a type that is not
 * a stop. The delivery service also ends a reminder it finds out of date;
 * this is where both write it, once, with the audit row.
 */
final readonly class StopDueReminderLifecycle
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * A stop request was written — inside the transaction that wrote it.
     *
     * `SenderRequestSubmissionService` is the only writer of a stop, for the
     * bot and the web alike: the bot's legacy finalize never receives one,
     * because every existing-account request is refused at
     * `DeviceIdentifierStep` while the entity-bound flow is off.
     */
    public function armForNewRequestLocked(IntakeSubmission $submission): ?Reminder
    {
        $this->assertInTransaction();

        return $this->arm($submission, 'filed');
    }

    /**
     * A Supervisor approved a conversion — inside the approval transaction,
     * the request locked and already saved at its new type and revision.
     *
     *  - stop ↔ temporary stop: the reminder is carried onto the new type, and
     *    a stop that had none gains none;
     *  - into a stop from anything else: evaluated today, on today's due date;
     *  - out of a stop into anything else: it ends.
     */
    public function applyApprovedConversionLocked(IntakeSubmission $locked, IntakeSubmissionConversion $conversion): ?Reminder
    {
        $this->assertInTransaction();

        $reminder = $this->activeWhereProposed($locked, $conversion);
        if (StopDueReminderRule::appliesTo((string) $conversion->from_command)
            && StopDueReminderRule::appliesTo((string) $locked->command)) {
            return $reminder === null ? null : $this->carry($reminder, $locked, $conversion, 'conversion_approved');
        }
        if ($reminder !== null) {
            $this->endLocked($reminder, Reminder::ENDED_CONVERTED);
        }

        return $this->arm($locked, 'conversion_approved');
    }

    /**
     * A rejected conversion restored the request — inside the rejection
     * transaction, the request locked and saved at its restored revision and
     * type, which is the type the reminder was armed or carried with at the
     * revision the conversion was proposed from.
     */
    public function carryForRestoredLocked(IntakeSubmission $locked, IntakeSubmissionConversion $conversion): void
    {
        $this->assertInTransaction();

        $reminder = $this->activeWhereProposed($locked, $conversion);
        if ($reminder !== null) {
            $this->carry($reminder, $locked, $conversion, 'conversion_rejected');
        }
    }

    /** Close it, once, with the reason — the caller holds the request's lock. */
    public function endLocked(Reminder $reminder, string $reason): void
    {
        if (! $reminder->isActive()) {
            return;
        }
        $reminder->forceFill([
            'status' => Reminder::STATUS_ENDED,
            'ended_reason' => $reason,
            'ended_at' => now(),
            'claimed_at' => null,
            'claim_cycle' => null,
        ])->save();

        $this->audit->success('starlink-intake', 'intake.stop_due_reminder.ended', null, [
            'reminder_id' => $reminder->id,
            'submission_id' => $reminder->submission_id,
            'revision' => $reminder->command_revision,
            'reason' => $reason,
            'delivered_count' => $reminder->delivered_count,
        ]);
    }

    private function arm(IntakeSubmission $submission, string $trigger): ?Reminder
    {
        if (! StopDueReminderRule::appliesTo((string) $submission->command)
            || $submission->status !== IntakeSubmission::STATUS_PENDING) {
            return null;
        }
        $account = $this->accountFor($submission);
        if ($account === null) {
            return null;
        }

        $day = StopDueReminderRule::businessDay(now());
        $rule = StopDueReminderRule::decide($day, $account->payment_due_date);
        if ($rule['decision'] !== StopDueReminderRule::QUALIFIES) {
            return null;
        }

        $revision = (int) $submission->command_revision;
        $armed = Reminder::query()->where('submission_id', $submission->id)->where('command_revision', $revision)->exists();
        if ($armed) {
            return null;
        }

        $reminder = new Reminder;
        $reminder->forceFill([
            'submission_id' => $submission->id,
            'command_revision' => $revision,
            'command' => (string) $submission->command,
            'starlink_account_id' => (int) $account->id,
            'account_number' => (string) $account->account_number,
            'payment_due_date' => $rule['payment_due_date'],
            'qualified_on' => $day,
            'days_until_due' => $rule['days_until_due'],
            'business_timezone' => StopDueReminderRule::zone(),
            'status' => Reminder::STATUS_ACTIVE,
        ])->save();

        $this->audit->success('starlink-intake', 'intake.stop_due_reminder.armed', null, $this->facts($reminder, $submission) + [
            'trigger' => $trigger,
            'payment_due_date' => $rule['payment_due_date'],
            'qualified_on' => $day,
            'days_until_due' => $rule['days_until_due'],
        ]);

        return $reminder;
    }

    /**
     * The account the request names, matched exactly on the number it was
     * filed under — the match the completion uses. Read raw, because the due
     * date is judged as stored: a value the model's date cast cannot parse is
     * "unreadable", not an exception in the middle of somebody's request.
     */
    private function accountFor(IntakeSubmission $submission): ?object
    {
        $number = trim((string) $submission->identifier_value);
        if ($submission->identifier_type !== 'account_number' || $number === '') {
            return null;
        }

        return DB::table('starlink_accounts')
            ->where('account_number', $number)
            ->first(['id', 'account_number', 'payment_due_date']);
    }

    /**
     * The same reminder, now naming the request as it stands: its revision and
     * type, and nothing else — not the snapshot, not the schedule, not the
     * history. Never an `armed` event: nothing qualified.
     */
    private function carry(Reminder $reminder, IntakeSubmission $locked, IntakeSubmissionConversion $conversion, string $trigger): Reminder
    {
        $fromCommand = $reminder->command;
        $fromRevision = (int) $reminder->command_revision;
        $reminder->forceFill([
            'command_revision' => (int) $locked->command_revision,
            'command' => (string) $locked->command,
        ])->save();

        $this->audit->success('starlink-intake', 'intake.stop_due_reminder.carried', null, [
            'reminder_id' => $reminder->id,
            'submission_id' => $locked->id,
            'reference' => $locked->reference,
            'trigger' => $trigger,
            'conversion_id' => $conversion->id,
            'from_command' => $fromCommand,
            'to_command' => $reminder->command,
            'from_revision' => $fromRevision,
            'to_revision' => (int) $reminder->command_revision,
        ]);

        return $reminder;
    }

    /**
     * The request's reminder, if it has one: while a conversion waits, its
     * reminder stays on the revision the conversion was proposed from — one
     * before the conversion's own, since a conversion always moves the request
     * exactly one revision on.
     */
    private function activeWhereProposed(IntakeSubmission $locked, IntakeSubmissionConversion $conversion): ?Reminder
    {
        return Reminder::query()
            ->where('submission_id', $locked->id)
            ->where('command_revision', (int) $conversion->revision - 1)
            ->where('status', Reminder::STATUS_ACTIVE)
            ->lockForUpdate()
            ->first();
    }

    /** @return array<string,mixed> */
    private function facts(Reminder $reminder, IntakeSubmission $submission): array
    {
        return [
            'reminder_id' => $reminder->id,
            'submission_id' => $submission->id,
            'reference' => $submission->reference,
            'command' => $reminder->command,
            'revision' => (int) $reminder->command_revision,
        ];
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A stop reminder is armed or carried only inside the transaction that changes its request.');
        }
    }
}
