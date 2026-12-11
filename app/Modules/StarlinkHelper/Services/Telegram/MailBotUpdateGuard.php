<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Telegram;

use App\Modules\StarlinkHelper\Models\MailBotTelegramUpdate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes each mail-code-bot update_id exactly once — a unique insert, so two
 * concurrent re-deliveries cannot both win. Same pattern as the lookup bot's
 * LookupUpdateGuard, on this bot's own table.
 */
final readonly class MailBotUpdateGuard
{
    public function claim(mixed $updateId): bool
    {
        // No id, no deduplication; refusing would drop a real message.
        if (! is_scalar($updateId) || (string) $updateId === '') {
            return true;
        }

        try {
            MailBotTelegramUpdate::create([
                'update_id' => mb_substr((string) $updateId, 0, 32),
                'processed_at' => now(),
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            Log::info('telegram.webhook.duplicate_update', ['update_id' => (string) $updateId]);

            return false;
        } catch (Throwable $e) {
            // Answering twice beats not answering; recorded so it is visible.
            Log::error('telegram.webhook.claim_failed', [
                'update_id' => (string) $updateId,
                'exception_class' => $e::class,
            ]);

            return true;
        }
    }

    public function prune(): int
    {
        $hours = max(1, (int) config('starlink_helper.telegram.update_retention_hours', 24));

        return MailBotTelegramUpdate::query()
            ->where('processed_at', '<', now()->subHours($hours))
            ->delete();
    }
}
