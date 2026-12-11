<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Jobs\SendIntakeAnnouncementJob;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncement;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementDelivery;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementRun;
use App\Modules\StarlinkIntake\Services\Announcements\AnnouncementAudience;
use App\Modules\StarlinkIntake\Services\Announcements\AnnouncementAudienceResolver;
use App\Modules\StarlinkIntake\Services\Announcements\ResolvedAnnouncementAudience;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Announcements: message content with a saved audience, sent in runs.
 *
 * An announcement used to be one send attempt — a delivery was unique per
 * (announcement, recipient), so it could reach a person once, ever, and only
 * active Senders at that. Now every send (`send()`) or test (`sendTest()`) is a
 * run that resolves the audience as it stands, snapshots its recipients and its
 * text, and is processed on its own; earlier runs are history and are never
 * rewritten (2026-10-16).
 */
final class IntakeAnnouncementService
{
    public const MAX_TEXT_LENGTH = 4000;

    /**
     * A send run with no delivery attempted for this long is dead, not slow:
     * its job either never ran or was killed, and nothing would ever settle it.
     * A live run attempts a delivery every few seconds, and a job is killed at
     * the worker's 600-second timeout, so a quarter of an hour is never a run
     * still sending. A run queued behind a long job is caught too — it is
     * closed, and its job, when it does run, finds nothing left to send.
     */
    public const RUN_STALE_MINUTES = 15;

    public function __construct(
        private readonly IntakeTelegramClient $telegram,
        private readonly AnnouncementAudienceResolver $audiences,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string,mixed>|null  $audience  null: every active Sender the actor may address
     *
     * @throws InvalidArgumentException invalid_announcement_text | invalid_audience | audience_outside_scope
     */
    public function createDraft(User $actor, string $text, ?array $audience = null): IntakeAnnouncement
    {
        $this->assertValidText($text);
        $definition = $audience === null ? AnnouncementAudience::legacyDefault() : AnnouncementAudience::fromArray($audience);
        // Refused now, not at the first send, if it reaches outside the actor.
        $this->audiences->resolve($actor, $definition);

        $announcement = IntakeAnnouncement::create([
            'created_by_user_id' => $actor->id,
            'text' => $text,
            'audience' => $definition->toArray(),
            'status' => IntakeAnnouncement::STATUS_DRAFT,
        ]);
        $this->audit->success('starlink-intake', 'intake.announcement.created', $actor, [
            'announcement_id' => $announcement->id,
        ]);

        return $announcement;
    }

    /**
     * Change the content or the audience. Runs already made keep what they
     * sent — they hold their own copy of both.
     *
     * @param  array<string,mixed>|null  $audience
     */
    public function update(User $actor, IntakeAnnouncement $announcement, ?string $text, ?array $audience): IntakeAnnouncement
    {
        $changes = [];
        if ($text !== null) {
            $this->assertValidText($text);
            $changes['text'] = $text;
        }
        if ($audience !== null) {
            $definition = AnnouncementAudience::fromArray($audience);
            $this->audiences->resolve($actor, $definition);
            $changes['audience'] = $definition->toArray();
        }
        if ($changes === []) {
            return $announcement;
        }
        $announcement->forceFill($changes)->save();

        $this->audit->success('starlink-intake', 'intake.announcement.updated', $actor, [
            'announcement_id' => $announcement->id,
            'fields' => array_keys($changes),
        ]);

        return $announcement->fresh();
    }

    /**
     * Who an audience reaches now, in counts.
     *
     * @param  array<string,mixed>  $audience
     * @return array{total:int, by_type:array<string,int>, skipped:int}
     */
    public function preview(User $actor, array $audience): array
    {
        return $this->audiences->resolve($actor, AnnouncementAudience::fromArray($audience))->summary();
    }

    /**
     * Send, or send again: a new run to the audience as it resolves now.
     *
     * One run at a time per announcement — a second press while the first is
     * still sending would message everybody twice. A run that went quiet
     * (`RUN_STALE_MINUTES`) is not in progress: it is closed, and the new run
     * starts, so a killed job cannot block an announcement for ever.
     *
     * @throws InvalidArgumentException run_in_progress | audience_empty | audience_outside_scope
     */
    public function send(User $actor, IntakeAnnouncement $announcement): IntakeAnnouncementRun
    {
        $this->assertValidText($announcement->text);
        $definition = $this->definitionOf($announcement);

        $run = DB::transaction(function () use ($actor, $announcement, $definition): IntakeAnnouncementRun {
            $locked = IntakeAnnouncement::query()->whereKey($announcement->id)->lockForUpdate()->firstOrFail();
            $sending = IntakeAnnouncementRun::query()
                ->where('announcement_id', $locked->id)
                ->where('kind', IntakeAnnouncementRun::KIND_SEND)
                ->where('status', IntakeAnnouncementRun::STATUS_SENDING)
                ->lockForUpdate()
                ->first();
            if ($sending !== null) {
                if (! $this->isStale($sending)) {
                    throw new InvalidArgumentException('run_in_progress');
                }
                $this->abandon($sending, $actor);
            }

            $resolved = $this->audiences->resolve($actor, $definition);
            if ($resolved->isEmpty()) {
                throw new InvalidArgumentException('audience_empty');
            }

            $run = $this->startRun($locked, $actor, IntakeAnnouncementRun::KIND_SEND, $definition->toArray(), $resolved);
            $locked->forceFill(['status' => IntakeAnnouncement::STATUS_SENDING])->save();

            return $run;
        }, 3);

        $this->audit->success('starlink-intake', 'intake.announcement.run_started', $actor, [
            'announcement_id' => $announcement->id,
            'run_id' => $run->id,
            'recipient_count' => $run->recipient_count,
            'skipped_count' => $run->skipped_count,
        ]);

        SendIntakeAnnouncementJob::dispatch($announcement->id, $run->id);

        return $run->fresh();
    }

    /** A run of one: the actor's own chat, sent now. */
    public function sendTest(IntakeAnnouncement $announcement, User $actor): IntakeAnnouncementRun
    {
        $this->assertValidText($announcement->text);
        $chat = (string) ($actor->telegram_chat_id ?? '');
        $resolved = preg_match('/^\d{1,32}$/', $chat) === 1
            ? new ResolvedAnnouncementAudience([['type' => IntakeAnnouncementDelivery::RECIPIENT_ADMIN_USER, 'id' => (int) $actor->id, 'chat' => $chat]], [])
            : new ResolvedAnnouncementAudience([], [['type' => IntakeAnnouncementDelivery::RECIPIENT_ADMIN_USER, 'id' => (int) $actor->id, 'chat' => null]]);

        $run = DB::transaction(fn (): IntakeAnnouncementRun => $this->startRun(
            $announcement, $actor, IntakeAnnouncementRun::KIND_TEST, ['test' => true], $resolved,
        ));
        $run = $this->processRun($run);

        $this->audit->success('starlink-intake', 'intake.announcement.test_sent', $actor, [
            'announcement_id' => $announcement->id,
            'run_id' => $run->id,
            'status' => $run->status,
        ]);

        return $run;
    }

    /** Send what a run still owes, then settle its counts. A closed run owes nothing. */
    public function processRun(IntakeAnnouncementRun $run): IntakeAnnouncementRun
    {
        $run->deliveries()
            ->where('status', IntakeAnnouncementDelivery::STATUS_PENDING)
            ->orderBy('id')
            ->chunkById(100, function ($deliveries) use ($run): void {
                foreach ($deliveries as $delivery) {
                    $this->sendDelivery($delivery, (string) $run->text_snapshot);
                }
            });

        return $this->settle($run);
    }

    public function list(int $perPage = 20): LengthAwarePaginator
    {
        return IntakeAnnouncement::with(['creator'])
            ->withCount('runs')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function assertValidText(string $text): void
    {
        if (trim($text) === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            throw new InvalidArgumentException('invalid_announcement_text');
        }
    }

    /** The saved audience, or what an announcement made before audiences meant. */
    public function definitionOf(IntakeAnnouncement $announcement): AnnouncementAudience
    {
        return $announcement->audience === null
            ? AnnouncementAudience::legacyDefault()
            : AnnouncementAudience::fromArray($announcement->audience);
    }

    /** @param array<string,mixed> $audienceSnapshot */
    private function startRun(IntakeAnnouncement $announcement, User $actor, string $kind, array $audienceSnapshot, ResolvedAnnouncementAudience $resolved): IntakeAnnouncementRun
    {
        $run = IntakeAnnouncementRun::create([
            'announcement_id' => $announcement->id,
            'started_by_user_id' => $actor->id,
            'kind' => $kind,
            'text_snapshot' => $announcement->text,
            'audience_snapshot' => $audienceSnapshot,
            'status' => IntakeAnnouncementRun::STATUS_SENDING,
            'started_at' => now(),
        ]);

        foreach ($resolved->reachable as $recipient) {
            $run->deliveries()->create([
                'announcement_id' => $announcement->id,
                'recipient_type' => $recipient['type'],
                'recipient_id' => $recipient['id'],
                'telegram_id' => $recipient['chat'],
                'status' => IntakeAnnouncementDelivery::STATUS_PENDING,
            ]);
        }
        foreach ($resolved->skipped as $recipient) {
            $run->deliveries()->create([
                'announcement_id' => $announcement->id,
                'recipient_type' => $recipient['type'],
                'recipient_id' => $recipient['id'],
                'telegram_id' => '',
                'status' => IntakeAnnouncementDelivery::STATUS_SKIPPED,
                'error_code' => 'no_telegram_chat',
                'error_description' => 'Recipient has no Telegram chat its person holds now.',
                'attempted_at' => now(),
            ]);
        }

        return $this->counted($run);
    }

    /** The run's counts from its deliveries; final status once nothing is pending. */
    private function settle(IntakeAnnouncementRun $run): IntakeAnnouncementRun
    {
        $run = $this->counted($run);
        $pending = $run->deliveries()->where('status', IntakeAnnouncementDelivery::STATUS_PENDING)->exists();
        if (! $pending) {
            $run->forceFill([
                'status' => match (true) {
                    $run->recipient_count === 0 || ($run->sent_count === 0 && ($run->failed_count + $run->skipped_count) > 0) => IntakeAnnouncementRun::STATUS_FAILED,
                    $run->failed_count > 0 || $run->skipped_count > 0 => IntakeAnnouncementRun::STATUS_PARTIAL_FAILED,
                    default => IntakeAnnouncementRun::STATUS_SENT,
                },
                'finished_at' => now(),
            ])->save();
        }

        // The announcement's own columns describe its latest send, for the list
        // — never an older run settling late.
        $latestSend = $run->announcement->runs()->where('kind', IntakeAnnouncementRun::KIND_SEND)->value('id');
        if ($run->kind === IntakeAnnouncementRun::KIND_SEND && (int) $latestSend === (int) $run->id) {
            $run->announcement->forceFill([
                'status' => $run->status,
                'total_recipients' => $run->recipient_count,
                'success_count' => $run->sent_count,
                'failed_count' => $run->failed_count,
                'sent_at' => $run->finished_at,
            ])->save();
        }

        return $run->fresh();
    }

    private function counted(IntakeAnnouncementRun $run): IntakeAnnouncementRun
    {
        $counts = $run->deliveries()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $sent = (int) ($counts[IntakeAnnouncementDelivery::STATUS_SENT] ?? 0);
        $failed = (int) ($counts[IntakeAnnouncementDelivery::STATUS_FAILED] ?? 0);
        $skipped = (int) ($counts[IntakeAnnouncementDelivery::STATUS_SKIPPED] ?? 0);
        $pending = (int) ($counts[IntakeAnnouncementDelivery::STATUS_PENDING] ?? 0);

        $run->forceFill([
            'recipient_count' => $sent + $failed + $skipped + $pending,
            'sent_count' => $sent,
            'failed_count' => $failed,
            'skipped_count' => $skipped,
        ])->save();

        return $run;
    }

    /** No delivery attempted for `RUN_STALE_MINUTES`, counting from the run's start. */
    private function isStale(IntakeAnnouncementRun $run): bool
    {
        $lastAttempt = $run->deliveries()->max('attempted_at');
        $lastActivity = max(
            $run->started_at?->getTimestamp() ?? 0,
            $lastAttempt === null ? 0 : Carbon::parse($lastAttempt)->getTimestamp(),
        );

        return $lastActivity <= now()->subMinutes(self::RUN_STALE_MINUTES)->getTimestamp();
    }

    /**
     * Close a dead run: what it still owed is `failed` (`run_abandoned`) —
     * never confirmed, never re-sent by this run — and the run is settled.
     */
    private function abandon(IntakeAnnouncementRun $run, User $actor): void
    {
        $owed = $run->deliveries()
            ->where('status', IntakeAnnouncementDelivery::STATUS_PENDING)
            ->update([
                'status' => IntakeAnnouncementDelivery::STATUS_FAILED,
                'error_code' => 'run_abandoned',
                'attempted_at' => now(),
                'updated_at' => now(),
            ]);
        $this->settle($run);

        $this->audit->error('starlink-intake', 'intake.announcement.run_abandoned', $actor, [
            'announcement_id' => $run->announcement_id,
            'run_id' => $run->id,
            'unsent' => $owed,
        ]);
    }

    private function sendDelivery(IntakeAnnouncementDelivery $delivery, string $text): void
    {
        try {
            $result = $this->telegram->sendMessageDetailed($delivery->telegram_id, $text);
        } catch (Throwable $e) {
            // One recipient's failure is recorded, never a reason to strand the run.
            report($e);
            $result = TelegramSendResult::failure('application_exception');
        }
        $delivery->forceFill([
            'status' => $result->ok ? IntakeAnnouncementDelivery::STATUS_SENT : IntakeAnnouncementDelivery::STATUS_FAILED,
            'telegram_message_id' => $result->messageId,
            'error_code' => $result->ok ? null : $result->errorCode,
            'error_description' => $result->ok ? null : $this->safeError($result->errorDescription),
            'attempted_at' => now(),
        ])->save();
    }

    private function safeError(?string $description): ?string
    {
        return $description === null ? null : mb_substr($description, 0, 500);
    }
}
