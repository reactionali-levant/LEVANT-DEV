<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder as Reminder;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminderDelivery as Delivery;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestOfferCards;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\OperatorCardKeyboard;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends the near-due warnings an armed stop reminder owes: the first one with
 * the request card when the request becomes Operator work, then one every six
 * hours until the request is closed.
 *
 * Notifications only. Nothing here writes the account, Starlink, the request's
 * status or its revision, and the buttons under the card are the ordinary
 * Operator buttons — every press is decided by `operatorCanManage()` and the
 * revision and status checks behind them, never by this message.
 *
 * ## One cycle, claimed under the request's row lock
 *
 * The request row, then the reminder row: the order the completion, the
 * approval and the conversion take, so none of them can deadlock with a
 * reminder. Under that lock the claim asks everything again — still pending,
 * still this revision, still Operator work, owed now, nobody else's send in
 * flight — decides who is responsible NOW, writes one `sending` row per
 * recipient and marks the reminder claimed. The send happens after commit,
 * never inside it. So:
 *
 *  - two workers, an overlapping run and the approval's immediate send meet
 *    the lock; the second sees the claim (or the next interval) and sends
 *    nothing — and the deliveries' unique (cycle, chat) is the backstop;
 *  - a request completed before the claim is never warned again;
 *  - a request handed to another Operator before the claim warns the new one.
 *
 * ## Outcomes
 *
 * A confirmed send moves the next warning six hours on. A definite failure is
 * not a send: `last_sent_at` is untouched and the next cycle — addressed to
 * whoever is responsible then — is retried on a doubling backoff, capped at
 * the interval. An uncertain outcome may have been shown, so it is never
 * repeated within its interval; nor is a claim abandoned mid-send (its lease
 * runs out and it is settled as uncertain). Nobody reachable leaves the
 * reminder owed and audited once, for a later run to deliver.
 *
 * ## Paused, not ended
 *
 * Awaiting a Supervisor, held by the supplier, or waiting on a conversion
 * proposed FROM this revision (which a rejection puts back): the reminder
 * waits, its snapshot and schedule unchanged, and resumes when the request is
 * Operator work again. Closed, deleted, or moved to another revision: it ends.
 */
final readonly class StopDueReminderService
{
    public function __construct(
        private StopDueReminderLifecycle $lifecycle,
        private StopDueReminderRecipients $recipients,
        private StopDueReminderCopy $copy,
        private IntakeMessageCatalog $messages,
        private OperatorCardKeyboard $keyboards,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
        private RequestOfferCards $offers,
    ) {}

    /**
     * The request has just become Operator work. If its reminder is owed,
     * send it now, above `$body` (the request card unless the caller has its
     * own message) — and return who it went to.
     *
     * @return list<int> Operator ids this cycle was addressed to
     */
    public function remindWith(IntakeSubmission $submission, ?string $body = null): array
    {
        try {
            $id = Reminder::query()
                ->where('submission_id', $submission->getKey())
                ->where('command_revision', (int) $submission->command_revision)
                ->where('status', Reminder::STATUS_ACTIVE)
                ->value('id');

            return $id === null ? [] : $this->run((int) $id, $body, false)->operatorIds;
        } catch (Throwable $e) {
            // The request is already Operator work; the sweep delivers what is
            // still owed, and the caller still sends the ordinary card.
            report($e);

            return [];
        }
    }

    /** One reminder's pass — the sweep's unit. */
    public function remind(int $reminderId, bool $dryRun = false): StopDueReminderOutcome
    {
        return $this->run($reminderId, null, $dryRun);
    }

    /**
     * Every active reminder that may have something to do: owed now, claimed,
     * or whose request has closed or moved revision since — so a reminder
     * ends within a run of its request ending, not at its next due time.
     *
     * @return array<string,int>
     */
    public function sweep(int $limit, bool $dryRun = false): array
    {
        $now = now();
        $ids = Reminder::query()
            ->where('status', Reminder::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('next_reminder_at')
                ->orWhere('next_reminder_at', '<=', $now)
                ->orWhereNotNull('claimed_at')
                ->orWhereNotExists(fn (Builder $open): Builder => $open->from('intake_submissions')
                    ->whereColumn('intake_submissions.id', 'intake_stop_due_reminders.submission_id')
                    ->whereColumn('intake_submissions.command_revision', 'intake_stop_due_reminders.command_revision')
                    ->where('intake_submissions.status', IntakeSubmission::STATUS_PENDING)
                    ->whereNull('intake_submissions.deleted_at')))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $summary = ['examined' => 0, 'sent' => 0, 'failed' => 0, 'uncertain' => 0, 'ended' => 0, 'unreachable' => 0, 'waiting' => 0, 'errors' => 0];
        foreach ($ids as $id) {
            $summary['examined']++;
            try {
                $status = $this->run((int) $id, null, $dryRun)->status;
            } catch (Throwable $e) {
                report($e);
                $summary['errors']++;

                continue;
            }
            $key = match ($status) {
                'sent', 'would_send' => 'sent',
                'failed' => 'failed',
                'uncertain', 'marked_uncertain', 'would_mark_uncertain' => 'uncertain',
                'ended', 'would_end' => 'ended',
                'unreachable' => 'unreachable',
                default => 'waiting',
            };
            $summary[$key]++;
        }

        return $summary;
    }

    private function run(int $reminderId, ?string $body, bool $dryRun): StopDueReminderOutcome
    {
        $claim = $this->claim($reminderId, $body, $dryRun);
        if ($claim instanceof StopDueReminderOutcome) {
            return $claim;
        }

        $results = [];
        foreach ($claim['sends'] as $send) {
            try {
                $results[$send['delivery_id']] = $this->telegram->sendMessageDetailed($send['chat'], $send['text'], null, $send['keyboard']);
            } catch (Throwable $e) {
                report($e);
                $results[$send['delivery_id']] = TelegramSendResult::failure('application_exception');
            }
            // Unowned, its card carries «📌 حجز الطلب» (2026-10-22): recorded
            // like every claim card, so a claim takes it off this phone too.
            if ($send['claimable'] && $results[$send['delivery_id']]->ok) {
                $this->offers->record($claim['submission_id'], $send['operator_id'], $send['chat'], $results[$send['delivery_id']]->messageId);
            }
        }

        return $this->finish($claim, $results);
    }

    /**
     * @return StopDueReminderOutcome|array{reminder_id:int,submission_id:int,cycle:int,claimed_at:CarbonImmutable,first:bool,operator_ids:list<int>,sends:list<array{delivery_id:int,operator_id:int,chat:string,text:string,keyboard:array<int,array<int,array<string,mixed>>>,claimable:bool}>}
     */
    private function claim(int $reminderId, ?string $body, bool $dryRun): StopDueReminderOutcome|array
    {
        // Which request, read before any lock: a reminder's request never changes.
        $submissionId = Reminder::query()->whereKey($reminderId)->value('submission_id');
        if ($submissionId === null) {
            return new StopDueReminderOutcome('not_eligible');
        }

        $work = function () use ($reminderId, $submissionId, $body, $dryRun): StopDueReminderOutcome|array {
            // The request first, then the reminder: the completion's order.
            $submission = $this->lockedOrRead(IntakeSubmission::query(), $dryRun)->find($submissionId);
            $reminder = $this->lockedOrRead(Reminder::query(), $dryRun)->find($reminderId);
            if ($reminder === null || ! $reminder->isActive()) {
                return new StopDueReminderOutcome('not_eligible');
            }

            $ended = $this->endReason($reminder, $submission);
            if ($ended !== null) {
                if (! $dryRun) {
                    $this->lifecycle->endLocked($reminder, $ended);
                }

                return new StopDueReminderOutcome($dryRun ? 'would_end' : 'ended');
            }
            /** @var IntakeSubmission $submission */
            if ($reminder->claimed_at !== null) {
                if (! $this->leaseExpired($reminder)) {
                    return new StopDueReminderOutcome('in_flight');
                }
                if ($dryRun) {
                    return new StopDueReminderOutcome('would_mark_uncertain');
                }
                $this->settleAbandonedClaim($reminder);

                return new StopDueReminderOutcome('marked_uncertain');
            }
            // A revision the request has left survives `endReason()` only
            // while a conversion from it awaits its Supervisor — never
            // Operator work, so this one question covers it.
            if (! $submission->isOperatorActionable()) {
                return new StopDueReminderOutcome('paused');
            }
            if ($reminder->next_reminder_at !== null && $reminder->next_reminder_at->isAfter(now())) {
                return new StopDueReminderOutcome('not_due');
            }

            $recipients = $this->recipients->for($submission);
            if ($recipients->isEmpty()) {
                if (! $dryRun) {
                    $this->recordUnreachable($reminder, $submission);
                }

                return new StopDueReminderOutcome('unreachable');
            }
            if ($dryRun) {
                return new StopDueReminderOutcome('would_send', $recipients->pluck('id')->map(fn ($id): int => (int) $id)->all());
            }

            $claimedAt = CarbonImmutable::instance(now());
            $cycle = (int) $reminder->cycle + 1;
            $first = (int) $reminder->delivered_count === 0;
            $today = StopDueReminderRule::businessDay($claimedAt);
            $text = ($first ? $this->copy->first($reminder, $today) : $this->copy->repeat($reminder, $today))
                ."\n\n".($body ?? $this->messages->operatorCard($submission));

            $sends = [];
            foreach ($recipients as $operator) {
                $delivery = new Delivery;
                $delivery->forceFill([
                    'reminder_id' => $reminder->id,
                    'cycle' => $cycle,
                    'operator_id' => $operator->id,
                    'telegram_chat_id' => (string) $operator->telegram_id,
                    'status' => Delivery::STATUS_SENDING,
                    'attempted_at' => $claimedAt,
                ])->save();
                $sends[] = [
                    'delivery_id' => (int) $delivery->id,
                    'operator_id' => (int) $operator->id,
                    'chat' => (string) $operator->telegram_id,
                    'text' => $text,
                    // Drawn for this Operator: the same buttons their card always has.
                    'keyboard' => $this->keyboards->for($submission, $operator),
                    'claimable' => $submission->owner_operator_id === null,
                ];
            }
            $reminder->forceFill(['claimed_at' => $claimedAt, 'claim_cycle' => $cycle])->save();

            return [
                'reminder_id' => (int) $reminder->id,
                'submission_id' => (int) $submission->id,
                'cycle' => $cycle,
                'claimed_at' => $claimedAt,
                'first' => $first,
                'operator_ids' => $recipients->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'sends' => $sends,
            ];
        };

        return $dryRun ? $work() : DB::transaction($work, 3);
    }

    /**
     * @param  array{reminder_id:int,submission_id:int,cycle:int,claimed_at:CarbonImmutable,first:bool,operator_ids:list<int>,sends:list<array{delivery_id:int}>}  $claim
     * @param  array<int,TelegramSendResult>  $results
     */
    private function finish(array $claim, array $results): StopDueReminderOutcome
    {
        return DB::transaction(function () use ($claim, $results): StopDueReminderOutcome {
            $reminder = Reminder::query()->lockForUpdate()->find($claim['reminder_id']);

            $counts = [Delivery::STATUS_SENT => 0, Delivery::STATUS_FAILED => 0, Delivery::STATUS_UNCERTAIN => 0];
            $errors = [];
            foreach ($results as $deliveryId => $result) {
                $confirmed = $result->ok && $result->messageId !== null;
                $status = $confirmed ? Delivery::STATUS_SENT
                    : (($result->uncertain || $result->ok) ? Delivery::STATUS_UNCERTAIN : Delivery::STATUS_FAILED);
                $counts[$status]++;
                $error = $confirmed ? null : mb_substr((string) ($result->errorCode ?? 'missing_message_id'), 0, 64);
                if ($error !== null) {
                    $errors[] = $error;
                }
                Delivery::query()->whereKey($deliveryId)->update([
                    'status' => $status,
                    'telegram_message_id' => $result->messageId,
                    'error_code' => $error,
                    'updated_at' => now(),
                ]);
            }

            $outcome = match (true) {
                $counts[Delivery::STATUS_SENT] > 0 => 'sent',
                $counts[Delivery::STATUS_UNCERTAIN] > 0 => 'uncertain',
                default => 'failed',
            };

            // Ended while the message was in flight, or this claim's lease was
            // settled by somebody else: the deliveries are recorded, the
            // schedule is no longer this claim's to move.
            if ($reminder === null || ! $reminder->isActive() || (int) $reminder->claim_cycle !== $claim['cycle']) {
                return new StopDueReminderOutcome($outcome, $claim['operator_ids']);
            }

            $updates = ['claimed_at' => null, 'claim_cycle' => null, 'cycle' => $claim['cycle']];
            if ($outcome === 'sent') {
                $updates += [
                    'last_sent_at' => now(),
                    'first_sent_at' => $reminder->first_sent_at ?? now(),
                    'delivered_count' => (int) $reminder->delivered_count + 1,
                    'consecutive_failures' => 0,
                    'unreachable_since' => null,
                    'next_reminder_at' => StopDueReminderRule::nextAfter($claim['claimed_at']),
                ];
            } elseif ($outcome === 'uncertain') {
                // It may be on the phone: not again before the interval is up.
                $updates += [
                    'consecutive_failures' => 0,
                    'unreachable_since' => null,
                    'next_reminder_at' => StopDueReminderRule::nextAfter($claim['claimed_at']),
                ];
            } else {
                $failures = (int) $reminder->consecutive_failures + 1;
                $updates += [
                    'consecutive_failures' => $failures,
                    'next_reminder_at' => $this->retryAfter($failures),
                ];
            }
            $reminder->forceFill($updates)->save();

            $metadata = [
                'reminder_id' => $reminder->id,
                'submission_id' => $reminder->submission_id,
                'revision' => (int) $reminder->command_revision,
                'cycle' => $claim['cycle'],
                'kind' => $claim['first'] ? 'first' : 'repeat',
                'operator_ids' => $claim['operator_ids'],
                'sent' => $counts[Delivery::STATUS_SENT],
                'failed' => $counts[Delivery::STATUS_FAILED],
                'uncertain' => $counts[Delivery::STATUS_UNCERTAIN],
            ];
            match ($outcome) {
                'sent' => $this->audit->success('starlink-intake', 'intake.stop_due_reminder.sent', null, $metadata),
                'uncertain' => $this->audit->error('starlink-intake', 'intake.stop_due_reminder.delivery_uncertain', null, $metadata),
                default => $this->audit->error('starlink-intake', 'intake.stop_due_reminder.delivery_failed', null, $metadata + [
                    'error_codes' => array_values(array_unique($errors)),
                    'next_reminder_at' => $reminder->next_reminder_at?->toIso8601String(),
                ]),
            };

            return new StopDueReminderOutcome($outcome, $claim['operator_ids']);
        }, 3);
    }

    /** Why this reminder is over, or null while its request may still need it. */
    private function endReason(Reminder $reminder, ?IntakeSubmission $submission): ?string
    {
        if ($submission === null) {
            return Reminder::ENDED_DELETED;
        }
        if ($submission->status === IntakeSubmission::STATUS_DONE) {
            return Reminder::ENDED_DONE;
        }
        if ($submission->status === IntakeSubmission::STATUS_NOT_DONE) {
            return Reminder::ENDED_NOT_DONE;
        }
        if ((int) $submission->command_revision !== (int) $reminder->command_revision) {
            // A conversion proposed FROM this revision and still waiting: a
            // rejection puts the request — and this reminder — back.
            $pending = $submission->pendingConversion();

            return $pending !== null && (int) $pending->revision === (int) $reminder->command_revision + 1
                ? null
                : Reminder::ENDED_REVISION_CHANGED;
        }

        // Same revision, same type: a type changes only with a revision.
        return null;
    }

    private function recordUnreachable(Reminder $reminder, IntakeSubmission $submission): void
    {
        // Once per stretch of nobody: the hourly run asks again without
        // writing a row each time.
        if ($reminder->unreachable_since !== null) {
            return;
        }
        $reminder->forceFill(['unreachable_since' => now()])->save();
        $facts = [
            'reminder_id' => $reminder->id,
            'submission_id' => $submission->id,
            'revision' => (int) $reminder->command_revision,
            'classification_id' => $submission->classification_id,
            'owner_operator_id' => $submission->owner_operator_id,
        ];
        Log::warning('intake.stop_due_reminder.unreachable', $facts);
        $this->audit->error('starlink-intake', 'intake.stop_due_reminder.unreachable', null, $facts);
    }

    /**
     * A claim whose worker never finished: its messages may be on the phones,
     * so they are settled as uncertain and the interval runs from the claim.
     */
    private function settleAbandonedClaim(Reminder $reminder): void
    {
        $cycle = (int) $reminder->claim_cycle;
        Delivery::query()
            ->where('reminder_id', $reminder->id)
            ->where('cycle', $cycle)
            ->where('status', Delivery::STATUS_SENDING)
            ->update(['status' => Delivery::STATUS_UNCERTAIN, 'error_code' => 'stale_sending_lease', 'updated_at' => now()]);

        $reminder->forceFill([
            'claimed_at' => null,
            'claim_cycle' => null,
            'cycle' => max((int) $reminder->cycle, $cycle),
            'next_reminder_at' => StopDueReminderRule::nextAfter($reminder->claimed_at ?? now()),
        ])->save();

        $this->audit->error('starlink-intake', 'intake.stop_due_reminder.delivery_uncertain', null, [
            'reminder_id' => $reminder->id,
            'submission_id' => $reminder->submission_id,
            'revision' => (int) $reminder->command_revision,
            'cycle' => $cycle,
            'reason' => 'stale_sending_lease',
        ]);
    }

    private function leaseExpired(Reminder $reminder): bool
    {
        $timeout = (int) config('starlink_intake.activation_workflow.recovery.delivery_sending_timeout_minutes', 15);

        return $reminder->claimed_at === null || $reminder->claimed_at->lte(now()->subMinutes($timeout));
    }

    /** Doubling from the recovery backoff, never longer than the interval itself. */
    private function retryAfter(int $failures): CarbonImmutable
    {
        $base = (int) config('starlink_intake.activation_workflow.recovery.retry_backoff_minutes', 5);
        $minutes = min($base * (2 ** min($failures - 1, 10)), StopDueReminderRule::INTERVAL_HOURS * 60);

        return CarbonImmutable::instance(now())->startOfMinute()->addMinutes($minutes);
    }

    /**
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @return EloquentBuilder<TModel>
     */
    private function lockedOrRead(EloquentBuilder $query, bool $dryRun): EloquentBuilder
    {
        return $dryRun ? $query : $query->lockForUpdate();
    }
}
