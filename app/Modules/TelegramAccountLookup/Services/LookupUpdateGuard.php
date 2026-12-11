<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

use App\Modules\TelegramAccountLookup\Models\TelegramLookupUpdate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes each Telegram update_id exactly once.
 *
 * The claim is a unique insert, so two concurrent deliveries of the same retry
 * cannot both win: whichever loses the race hits the unique index and is told
 * the update is already claimed. A check-then-insert would leave that gap open.
 *
 * Namespaced to this bot's own table. Sharing an idempotency store with the
 * intake bot would mean one bot's update ids could collide with the other's —
 * they come from different Telegram bots and are independent sequences.
 */
final readonly class LookupUpdateGuard
{
    public function __construct(private LookupAudit $audit) {}

    /**
     * @return bool true when this caller owns the update, false when it was
     *              already processed (a retry, or a duplicate delivery)
     */
    public function claim(?string $updateId): bool
    {
        // An update with no id cannot be deduplicated. Rather than refuse it —
        // which would drop a real message — we let it through; every such
        // update is a message we would otherwise never answer.
        if ($updateId === null || $updateId === '') {
            return true;
        }

        try {
            TelegramLookupUpdate::create([
                'update_id' => mb_substr($updateId, 0, 32),
                'processed_at' => now(),
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            $this->audit->success(LookupAudit::DUPLICATE_UPDATE, null, ['update_id' => $updateId]);
            Log::info('telegram_lookup.webhook.duplicate_update', ['update_id' => $updateId]);

            return false;
        } catch (Throwable $e) {
            // A storage failure must not silence the bot; answering twice is
            // better than not answering. Recorded so it is not invisible.
            Log::error('telegram_lookup.webhook.claim_failed', [
                'update_id' => $updateId,
                'exception_class' => $e::class,
            ]);

            return true;
        }
    }

    /** Drops claims older than the retention window. */
    public function prune(): int
    {
        $hours = (int) config('telegram_account_lookup.webhook.update_retention_hours', 24);

        return TelegramLookupUpdate::query()
            ->where('processed_at', '<', now()->subHours($hours))
            ->delete();
    }
}
