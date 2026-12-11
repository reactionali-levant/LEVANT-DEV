<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\DataEntryTelegramDestination;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeUpdateGuard;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use App\Platform\Telegram\BotMaintenanceGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Intake bot webhook. Transport (HTTPS + secret header) is verified by the
 * IntakeWebhookSecret middleware before this runs. Always returns 200 {ok:true}
 * so Telegram does not retry-storm; failures are logged, not surfaced.
 *
 * This controller is the intake bot's only entry point — IntakeBotService and
 * RelayBotService are called from nowhere else in the application — which is
 * why the maintenance gate lives here. Guarding at the single choke point puts
 * the check ahead of every handler, ahead of the per-chat rate limiter, and
 * therefore ahead of any conversation, submission, activation job or account a
 * blocked update could otherwise touch.
 */
final class IntakeWebhookController extends Controller
{
    public function __construct(
        private readonly IntakeBotService $bot,
        private readonly RelayBotService $relay,
        private readonly BotMaintenanceGuard $maintenance,
        private readonly IntakeTelegramClient $telegram,
        private readonly IntakeUpdateGuard $updates,
        private readonly DataEntryTelegramDestination $dataEntryDestination,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        try {
            $update = $request->all();

            // A re-delivery of an update already handled changes nothing.
            // Claimed before anything else reads or writes, and answered 200
            // like every other update, so Telegram stops retrying it.
            if (! $this->updates->claim($update['update_id'] ?? null)) {
                return response()->json(['ok' => true]);
            }

            // Maintenance first: before the relay branch, before the bot
            // service, before anything reads or writes a business record.
            if ($this->blockedForMaintenance($update)) {
                return response()->json(['ok' => true]);
            }

            $message = $update['message'] ?? null;
            // The saved Data Entry topic and explicit legacy room belong to
            // the bot even inside a forum. Other topics remain relay traffic.
            if (is_array($message) && ! $this->dataEntryDestination->matches($message) && $this->relay->isRelayGroupMessage($message)) {
                $this->relay->handleRelayGroupMessage($message);

                return response()->json(['ok' => true]);
            }

            $this->bot->handle($update);
        } catch (Throwable $e) {
            $update = isset($update) && is_array($update) ? $update : $request->all();
            $message = is_array($update['message'] ?? null) ? $update['message'] : [];
            /*
             * A callback query carries none of the fields this line used to
             * read, so an inline button that blew up logged `message_id=null,
             * chat_id=null` and left nothing to correlate against. That is
             * exactly what the intake confirm failure looked like in
             * production, and it cost a round of guessing.
             */
            $callback = is_array($update['callback_query'] ?? null) ? $update['callback_query'] : [];
            Log::error('intake.telegram.webhook_exception', [
                'update_id' => isset($update['update_id']) ? (string) $update['update_id'] : null,
                'update_kind' => $callback !== [] ? 'callback_query' : 'message',
                'message_id' => isset($message['message_id']) && is_numeric($message['message_id']) ? (int) $message['message_id'] : null,
                'chat_id' => $this->replyChatId($callback ?: null, $message ?: null) ?: null,
                'callback_kind' => $this->callbackKind($callback),
                'exception_class' => $e::class,
                'error_code' => 'internal_processing_failure',
            ]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Refuse this update, and tell whoever sent it — once per ten minutes.
     *
     * Covers all three shapes the intake bot handles: a private message, an
     * inline-button callback, and a relay-group message. The actor is always
     * the human who acted (`from.id`), never `chat.id`: in a group those differ,
     * and treating a group id as a person would let anyone posting in a
     * bypassing admin's group inherit that bypass.
     *
     * @param  array<string,mixed>  $update
     * @return bool true when the update was consumed and must not be handled
     */
    private function blockedForMaintenance(array $update): bool
    {
        if (! $this->maintenance->isEnabledFor(BotMaintenanceGuard::BOT_INTAKE)) {
            return false;
        }

        $callback = is_array($update['callback_query'] ?? null) ? $update['callback_query'] : null;
        $message = is_array($update['message'] ?? null) ? $update['message'] : null;
        $source = $callback ?? $message ?? [];
        $from = is_array($source['from'] ?? null) ? $source['from'] : [];

        $actorId = isset($from['id']) && is_scalar($from['id']) ? (string) $from['id'] : '';
        if (! $this->maintenance->shouldBlock($actorId, BotMaintenanceGuard::BOT_INTAKE)) {
            return false;
        }

        // Dismiss the button's loading spinner. Empty text on purpose: the
        // notice is four lines and a callback answer is a short toast, so the
        // explanation arrives as a message instead of being truncated.
        if ($callback !== null && isset($callback['id']) && is_scalar($callback['id'])) {
            $this->telegram->answerCallbackQuery((string) $callback['id']);
        }

        $chatId = $this->replyChatId($callback, $message);
        $fromBot = (bool) ($from['is_bot'] ?? false);

        $noticeSent = false;
        // Nothing is claimed from the throttle unless a reply can actually be
        // delivered, so an undeliverable update cannot silence the next one.
        if ($chatId !== '' && ! $fromBot
            && $this->maintenance->shouldSendNotice($actorId, BotMaintenanceGuard::BOT_INTAKE)) {
            $this->telegram->sendMessage($chatId, $this->maintenance->notice());
            $noticeSent = true;
        }

        $this->maintenance->recordBlocked(BotMaintenanceGuard::BOT_INTAKE, $actorId, $noticeSent);

        return true;
    }

    /**
     * Which button was pressed, with nothing identifying attached.
     *
     * `callback_data` is our own string, but not all of it is safe to keep: the
     * approval and activation prefixes append a submission id (`apkg:select:91:…`),
     * and a log line is not the place to accumulate which requests a person
     * touched. Only the leading alphabetic segments are kept, so `rv:send`
     * survives whole and `apkg:select:91:unlimited` becomes `apkg:select`.
     *
     * @param  array<string,mixed>  $callback
     */
    private function callbackKind(array $callback): ?string
    {
        $data = isset($callback['data']) && is_scalar($callback['data']) ? (string) $callback['data'] : '';
        if ($data === '') {
            return null;
        }

        $kept = [];
        foreach (explode(':', $data) as $segment) {
            if (preg_match('/^[a-z_]+$/', $segment) !== 1) {
                break;
            }
            $kept[] = $segment;
        }

        return $kept === [] ? null : implode(':', $kept);
    }

    /**
     * Where the notice goes.
     *
     * For a callback that is the chat the button lives in; for a message, its
     * own chat — including a relay group, where the operators who posted are
     * exactly the people who need to know the bot is down.
     *
     * @param  array<string,mixed>|null  $callback
     * @param  array<string,mixed>|null  $message
     */
    private function replyChatId(?array $callback, ?array $message): string
    {
        $candidates = [
            $callback['message']['chat']['id'] ?? null,
            $message['chat']['id'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && (string) $candidate !== '') {
                return (string) $candidate;
            }
        }

        return '';
    }
}
