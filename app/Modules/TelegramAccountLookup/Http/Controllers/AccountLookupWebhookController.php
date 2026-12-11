<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Modules\TelegramAccountLookup\Services\LookupUpdateGuard;
use App\Modules\TelegramAccountLookup\Services\MarkdownV2;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use App\Platform\Telegram\BotMaintenanceGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook for the account-lookup bot. Transport is verified by
 * AccountLookupWebhookSecret before this runs.
 *
 * Always answers 200 {ok:true} once the secret has been accepted, including
 * when processing throws. Telegram retries anything that is not 2xx, and a
 * retry replays the same update — so surfacing an internal failure as a 5xx
 * converts one broken lookup into a repeating one. The failure goes to the log
 * and the audit trail, where it can be acted on, instead of into a loop.
 */
final class AccountLookupWebhookController extends Controller
{
    public function __construct(
        private readonly AccountLookupBotService $bot,
        private readonly LookupUpdateGuard $guard,
        private readonly BotMaintenanceGuard $maintenance,
        private readonly LookupTelegramClient $telegram,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        // The kill switch is checked here rather than on the route so that
        // deploying the code and turning the bot on stay two separate acts.
        if (config('telegram_account_lookup.enabled') !== true) {
            return response()->json(['ok' => true]);
        }

        $updateId = null;

        try {
            $update = $request->all();
            $updateId = isset($update['update_id']) && is_scalar($update['update_id'])
                ? (string) $update['update_id']
                : null;

            if (! $this->guard->claim($updateId)) {
                // A duplicate delivery. Returning ok without sending anything is
                // what stops a Telegram retry from producing a second reply.
                return response()->json(['ok' => true]);
            }

            // Maintenance is checked after the claim and before the bot, on
            // purpose. After, because a Telegram retry of the same update must
            // not produce a second notice — the dedup table is what guarantees
            // that, and skipping it for maintenance replies would undo it.
            // Before, because nothing may reach the search service.
            if ($this->blockedForMaintenance($update)) {
                return response()->json(['ok' => true]);
            }

            $this->bot->handle($update);
        } catch (Throwable $e) {
            Log::error('telegram_lookup.webhook.exception', [
                'update_id' => $updateId,
                'exception_class' => $e::class,
                'error_code' => 'internal_processing_failure',
            ]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Refuse this update while the lookup bot is under maintenance.
     *
     * The actor is `message.chat.id` — the same identity LookupIdentityResolver
     * treats as the only acceptable one, matched against `users.telegram_chat_id`.
     * This bot only ever answers private chats, so the chat is the person.
     *
     * An update with no usable chat is still blocked; it simply has nowhere to
     * be told, which is the same outcome the bot service would reach anyway.
     *
     * @param  array<string,mixed>  $update
     * @return bool true when the update was consumed and must not be handled
     */
    private function blockedForMaintenance(array $update): bool
    {
        if (! $this->maintenance->isEnabledFor(BotMaintenanceGuard::BOT_LOOKUP)) {
            return false;
        }

        $message = is_array($update['message'] ?? null) ? $update['message'] : [];
        $chatId = isset($message['chat']['id']) && is_scalar($message['chat']['id'])
            ? (string) $message['chat']['id']
            : '';

        if (! $this->maintenance->shouldBlock($chatId, BotMaintenanceGuard::BOT_LOOKUP)) {
            return false;
        }

        $noticeSent = false;
        if ($chatId !== '' && $this->maintenance->shouldSendNotice($chatId, BotMaintenanceGuard::BOT_LOOKUP)) {
            // This client always sends MarkdownV2 — the tap-to-copy code spans
            // are why. Escaping the notice through the module's own helper is
            // how it arrives looking exactly like the plain text it is, rather
            // than being rejected by Telegram for an unescaped '.'.
            $this->telegram->sendMessage($chatId, MarkdownV2::text($this->maintenance->notice()));
            $noticeSent = true;
        }

        $this->maintenance->recordBlocked(BotMaintenanceGuard::BOT_LOOKUP, $chatId, $noticeSent);

        return true;
    }
}
