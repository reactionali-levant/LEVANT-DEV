<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeLookupPrompt;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;

/**
 * Owns the lifecycle of a wizard conversation: one active row per Telegram
 * sender, identified by telegram_id. Expired rows are treated as absent and
 * cleaned up by PruneIntakeConversationsCommand.
 *
 * A lookup's open question lives beside the row (`IntakeLookupPrompt`), so
 * that asking one keeps a request draft. Whichever was asked last answers the
 * next message, so every question a conversation asks — a new one, a step
 * forward — closes a lookup still waiting: otherwise a supervisor's rejection
 * reason or a draft's next answer, asked after it, would be read as the
 * device number it was waiting for.
 */
final class ConversationService
{
    public const FIRST_STEP = 'ask_identifier';

    public function __construct(
        private readonly Config $config,
        private readonly IntakeLookupPrompt $lookups,
        private readonly CommandRegistry $registry,
    ) {}

    public function start(string $telegramId, string $command, bool $relaySuppressed = false): IntakeConversation
    {
        $this->lookups->forget($telegramId);

        return IntakeConversation::updateOrCreate(
            ['telegram_id' => $telegramId],
            [
                'command' => $command,
                'step' => self::FIRST_STEP,
                'collected' => [],
                'expires_at' => $this->newExpiry(),
                'relay_suppressed' => $relaySuppressed,
            ],
        );
    }

    /**
     * Start a conversation at an explicit step with seeded data — used by flows
     * that don't begin at FIRST_STEP (e.g. the operator note capture).
     *
     * @param  array<string,mixed>  $collected
     */
    public function startWith(string $telegramId, string $command, string $step, array $collected = []): IntakeConversation
    {
        $this->lookups->forget($telegramId);

        $values = [
            'command' => $command,
            'step' => $step,
            'collected' => $collected,
            'expires_at' => $this->newExpiry(),
        ];

        // A request step keeps its draft relay marker; any non-request
        // conversation replaces the draft and releases the relay hold.
        if ($this->registry->handlerFor($command) === null) {
            $values['relay_suppressed'] = false;
        }

        return IntakeConversation::updateOrCreate(['telegram_id' => $telegramId], $values);
    }

    public function current(string $telegramId): ?IntakeConversation
    {
        return IntakeConversation::where('telegram_id', $telegramId)
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * The chat's conversation row, expired or not.
     *
     * `current()` hides an expired row, which is right for answering a
     * message: an expired question is no longer open. Starting a request over
     * one is different. The row stays until the hourly prune, and with it the
     * message its wizard was drawn on — which `start()` keeps, so the new
     * request's first question would be edited into that old screen far up
     * the chat.
     */
    public function stored(string $telegramId): ?IntakeConversation
    {
        return IntakeConversation::where('telegram_id', $telegramId)->first();
    }

    /** Hold this request draft out of the support relay until it ends. */
    public function suppressRelay(IntakeConversation $conversation): void
    {
        $conversation->forceFill(['relay_suppressed' => true])->save();
    }

    /** @param array<string,mixed> $patch */
    public function advance(IntakeConversation $c, array $patch, string $nextStep): IntakeConversation
    {
        $this->lookups->forget((string) $c->telegram_id);
        $c->collected = array_merge($c->collected, $patch);
        $c->step = $nextStep;
        $c->expires_at = $this->newExpiry();
        $c->save();

        return $c;
    }

    /**
     * Move the conversation to its next interaction revision, and say which.
     *
     * Called once per screen the sender is shown, immediately before its buttons
     * are drawn, so the number a button carries is the number that is current
     * the moment it appears. Everything drawn at an earlier revision is stale by
     * definition — including a keyboard for the *same* step, which is the case a
     * step-based check misses: page 1 and page 2 of a branch list are one step
     * and two different sets of valid buttons.
     *
     * Written as a SQL increment rather than read-modify-write. Two updates for
     * the same chat arriving together would otherwise compute the same next
     * value and the older screen would stay valid.
     *
     * This is not a concurrency control. Two taps that both arrive at the
     * current revision are both current; what stops the second one committing a
     * duplicate request is the atomic `review -> submitting` claim, which is a
     * different mechanism answering a different question.
     */
    public function nextRevision(IntakeConversation $c): int
    {
        $c->increment('state_version');

        return (int) $c->state_version;
    }

    /**
     * End the conversation, and hand back the message its wizard was drawn on.
     *
     * The caller needs it because the row is gone by the time the closing
     * message is sent, and that ordering is deliberate — a completed
     * conversation must not be reusable. Without the id the flow would finish
     * with its Confirm button still on screen underneath a fresh success
     * message, which is the exact stale keyboard the single-message wizard
     * exists to remove.
     */
    public function cancel(string $telegramId): ?int
    {
        return $this->endConversation($telegramId);
    }

    /** @see cancel() — same removal, and the same reason it reports the message id. */
    public function complete(string $telegramId): ?int
    {
        return $this->endConversation($telegramId);
    }

    private function endConversation(string $telegramId): ?int
    {
        $messageId = IntakeConversation::where('telegram_id', $telegramId)->value('telegram_wizard_message_id');
        IntakeConversation::where('telegram_id', $telegramId)->delete();

        return $messageId === null ? null : (int) $messageId;
    }

    private function newExpiry(): Carbon
    {
        $minutes = (int) $this->config->get('starlink_intake.conversation_ttl_minutes', 15);

        return now()->addMinutes($minutes);
    }
}
