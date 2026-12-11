<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeTelegramUpdate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes each intake-bot update_id exactly once.
 *
 * The claim is a unique insert, so two concurrent deliveries of the same retry
 * cannot both win; a check-then-insert would leave that gap open. The same
 * pattern as the lookup bot's LookupUpdateGuard, on this bot's own table.
 */
final readonly class IntakeUpdateGuard
{
    /**
     * @return bool true when this caller owns the update, false when it was
     *              already processed (a retry, or a duplicate delivery)
     */
    public function claim(mixed $updateId): bool
    {
        // An update with no id cannot be deduplicated. Refusing it would drop
        // a real message, so it is let through.
        if (! is_scalar($updateId) || (string) $updateId === '') {
            return true;
        }

        try {
            IntakeTelegramUpdate::create([
                'update_id' => mb_substr((string) $updateId, 0, 32),
                'processed_at' => now(),
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            Log::info('intake.telegram.webhook.duplicate_update', ['update_id' => (string) $updateId]);

            return false;
        } catch (Throwable $e) {
            // A storage failure must not silence the bot; answering twice is
            // better than not answering. Recorded so it is not invisible.
            Log::error('intake.telegram.webhook.claim_failed', [
                'update_id' => (string) $updateId,
                'exception_class' => $e::class,
            ]);

            return true;
        }
    }

    /** Drops claims older than the retention window. */
    public function prune(): int
    {
        $hours = max(1, (int) config('starlink_intake.webhook_update_retention_hours', 24));

        return IntakeTelegramUpdate::query()
            ->where('processed_at', '<', now()->subHours($hours))
            ->delete();
    }
}
