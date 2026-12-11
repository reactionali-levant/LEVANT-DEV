<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Modules\StarlinkHelper\Services\AccountAliasResolver;
use App\Modules\StarlinkHelper\Services\CodeRequestService;
use App\Modules\StarlinkHelper\Services\RecentMailboxMessagesService;
use App\Modules\StarlinkHelper\Services\Telegram\MailBotUpdateGuard;
use App\Modules\StarlinkHelper\Services\Telegram\RecentMessagesPrompt;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramMessageFormatter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

/**
 * Telegram webhook entry point. The transport layer (HTTPS + secret-token
 * header) is verified by the TelegramWebhookSecret middleware before this
 * controller runs.
 *
 * The controller's only job is to translate a Telegram update into a single
 * call to CodeRequestService and post the formatted reply back to Telegram.
 * It does NOT shell out to a worker.php — Laravel queues are the right place
 * for any future async work.
 */
class TelegramWebhookController extends Controller
{
    /**
     * Public because the slash menu is checked against them: the menu
     * `starlink:set-telegram-commands` registers may only name a command one
     * of these lists answers.
     */
    public const HELP_TRIGGERS = ['/help', '/start', 'مساعدة', 'كيف'];

    /**
     * The recent-messages command, and its alias.
     *
     * `/emails` is in the bot's slash menu (`starlink:set-telegram-commands`).
     * It was not for a long time — this bot had no repo-controlled menu, so a
     * user had to remember the word — and `/messages` was accepted beside it
     * for that reason. It stays accepted; the menu shows one spelling.
     */
    public const MESSAGES_TRIGGERS = ['/emails', '/messages'];

    public function __construct(
        private readonly CodeRequestService $codeService,
        private readonly TelegramClient $telegram,
        private readonly TelegramMessageFormatter $formatter,
        private readonly AccountAliasResolver $resolver,
        private readonly RecentMailboxMessagesService $recentMessages,
        private readonly MailBotUpdateGuard $updates,
        private readonly RecentMessagesPrompt $prompt,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        // Each update once: a re-delivery used to scan the mailbox again and
        // send the code twice.
        if (! $this->updates->claim($request->input('update_id'))) {
            return response()->json(['ok' => true]);
        }

        // Once the secret is accepted the answer is 200 whatever happens: a
        // non-2xx is a Telegram retry, and a retry replays the same update.
        // An exception used to escape as a 500 and loop.
        try {
            return $this->process($request);
        } catch (Throwable $e) {
            Log::error('telegram.webhook.unhandled_exception', [
                'update_id' => is_scalar($request->input('update_id')) ? (string) $request->input('update_id') : null,
                'exception_class' => $e::class,
            ]);

            return response()->json(['ok' => true]);
        }
    }

    private function process(Request $request): JsonResponse
    {
        $message = $request->input('message');
        if (!is_array($message) || !isset($message['chat']['id'], $message['text'])) {
            return response()->json(['ok' => true]);
        }

        $chatId = (string) $message['chat']['id'];
        $text   = trim((string) $message['text']);

        if ($text === '') {
            return response()->json(['ok' => true]);
        }

        // -- Authorize ------------------------------------------------------
        // The canonical link is users.telegram_chat_id (unique). Disabled
        // accounts never authorize, even if the legacy telegram_users row
        // happens to be active — bot operators must use a real, enabled
        // employee account. We never auto-provision a placeholder user;
        // unknown chat IDs are surfaced back to the operator so an admin
        // can link them to a real employee through the UI.
        /** @var User|null $user */
        $user = User::where('telegram_chat_id', $chatId)
            ->whereNull('disabled_at')
            ->first();

        if (!$user) {
            $this->telegram->sendMessage($chatId, $this->formatter->unauthorized($chatId));

            return response()->json(['ok' => true]);
        }

        // -- Rate limit -----------------------------------------------------
        $rateKey   = 'tg-code:' . $chatId;
        $perMinute = (int) config('starlink_helper.rate_limit.telegram_per_minute', 10);
        if (RateLimiter::tooManyAttempts($rateKey, $perMinute)) {
            $this->telegram->sendMessage($chatId, $this->formatter->rateLimited(RateLimiter::availableIn($rateKey)));

            return response()->json(['ok' => true]);
        }
        RateLimiter::hit($rateKey, 60);

        // A bare `/emails` asked for a device number. Taken here, before help
        // and every command, so the question ends with whatever comes next —
        // the answer, or anything else.
        $answersEmailsPrompt = $this->prompt->take($chatId, (int) $user->id);

        // -- Help / commands ------------------------------------------------
        if (in_array(mb_strtolower($text), self::HELP_TRIGGERS, true)) {
            $this->telegram->sendMessage($chatId, $this->formatter->help());

            return response()->json(['ok' => true]);
        }

        // -- Recent messages ------------------------------------------------
        // Before the code path, because the command carries its own argument
        // and would otherwise be resolved as though "/emails m600" were an
        // alias.
        if (($argument = $this->messagesArgument($text)) !== null) {
            if ($argument === '') {
                $this->prompt->ask($chatId, (int) $user->id);
                $this->telegram->sendMessage($chatId, $this->formatter->askAccountForMessages());

                return response()->json(['ok' => true]);
            }

            return $this->sendRecentMessages($user, $chatId, $argument);
        }

        // The device number a bare `/emails` asked for. A slash command is
        // never that answer: "/m600" would otherwise be sanitized into an
        // alias and open a mailbox nobody named.
        if ($answersEmailsPrompt && ! str_starts_with($text, '/')) {
            return $this->sendRecentMessages($user, $chatId, $text);
        }

        // -- Resolve & validate input --------------------------------------
        try {
            $resolvedEmail = $this->resolver->resolveAny($text);
        } catch (InvalidArgumentException) {
            $this->telegram->sendMessage($chatId, $this->formatter->invalidInput());

            return response()->json(['ok' => true]);
        }

        // -- Tell the user we're working ----------------------------------
        $this->telegram->sendMessage($chatId, $this->formatter->scanning($resolvedEmail));

        // -- Fetch ----------------------------------------------------------
        $maxAttempts = 1 + max(0, (int) config('starlink_helper.telegram.retry_attempts', 2));
        $delayMs     = (int) config('starlink_helper.telegram.retry_delay_ms', 1500);

        try {
            $result = $this->codeService->handleWithRetry(
                user: $user,
                aliasOrEmail: $text,
                source: CodeRequestService::SOURCE_TELEGRAM,
                sourceIdentifier: $chatId,
                maxAttempts: $maxAttempts,
                delayMs: $delayMs,
            );
        } catch (AuthorizationException) {
            $this->telegram->sendMessage($chatId, $this->formatter->forbidden($resolvedEmail));

            return response()->json(['ok' => true]);
        } catch (Throwable $e) {
            Log::error('telegram.webhook.handler_error', [
                'chat_id' => $chatId,
                'message' => $e->getMessage(),
            ]);
            $this->telegram->sendMessage($chatId, $this->formatter->serviceError());

            return response()->json(['ok' => true]);
        }

        $this->telegram->sendMessage($chatId, $this->formatter->result($resolvedEmail, $result));

        return response()->json(['ok' => true]);
    }

    /**
     * The account named after `/emails`, or null when this is not that command.
     *
     * An empty string for a bare `/emails` — what the slash menu sends — and
     * the bot then asks for the number rather than answering «صيغة غير
     * مقبولة». Never null for it: routed into the code path, the command would
     * be resolved as an alias.
     */
    private function messagesArgument(string $text): ?string
    {
        $parts = preg_split('/\s+/', trim($text), 2) ?: [];
        $command = mb_strtolower((string) ($parts[0] ?? ''));

        if (! in_array($command, self::MESSAGES_TRIGGERS, true)) {
            return null;
        }

        return trim((string) ($parts[1] ?? ''));
    }

    /**
     * The newest few messages in one mailbox.
     *
     * ## Authorization happens before the mailbox is opened
     *
     * `canAccessAccount()` is asked first, and a refusal returns without an
     * IMAP login ever being attempted. That ordering is the whole control:
     * opening first and checking after would mean a person outside the
     * allow-list could tell an existing mailbox from a non-existent one by
     * how long the refusal took, and it would put another employee's mail in
     * this process's memory for no reason. It is the same ordering
     * CodeRequestService uses, for the same reason.
     *
     * ## And it is recorded
     *
     * Reading somebody's recent mail is exactly the act `code_request_logs`
     * exists to record -- who asked for what, and whether they were allowed.
     * The status says which command it was, so a mailbox read is never
     * mistaken for a code fetch when the log is read back.
     */
    private function sendRecentMessages(User $user, string $chatId, string $argument): JsonResponse
    {
        try {
            $email = $this->resolver->resolveAny($argument);
        } catch (InvalidArgumentException) {
            $this->telegram->sendMessage($chatId, $this->formatter->invalidInput());

            return response()->json(['ok' => true]);
        }

        if (! $user->canAccessAccount($email)) {
            $this->logMessagesRequest($user, $email, $argument, $chatId, false, 'forbidden_account');
            $this->telegram->sendMessage($chatId, $this->formatter->forbidden($email));

            return response()->json(['ok' => true]);
        }

        $this->telegram->sendMessage($chatId, $this->formatter->scanning($email));

        try {
            $result = $this->recentMessages->fetch($email);
        } catch (Throwable $e) {
            Log::error('telegram.webhook.recent_messages_error', [
                'chat_id' => $chatId,
                'message' => $e->getMessage(),
            ]);
            $this->telegram->sendMessage($chatId, $this->formatter->serviceError());

            return response()->json(['ok' => true]);
        }

        $this->logMessagesRequest($user, $email, $argument, $chatId, $result->isSuccess(), 'messages_'.$result->status);

        $this->telegram->sendMessage($chatId, $this->formatter->recentMessages($email, $result));

        return response()->json(['ok' => true]);
    }

    /**
     * The audit row for a recent-messages request.
     *
     * Written here rather than in the service, which knows nothing about who
     * is asking -- the same split CodeRequestService keeps. Subjects, previews
     * and message counts are deliberately NOT recorded: this log answers who
     * opened which mailbox, and the contents of somebody's mail are not part
     * of that question.
     *
     * `status` stays inside the archive column's 32 characters; the longest
     * value here is `messages_service_error`, at 22.
     */
    private function logMessagesRequest(
        User $user,
        string $email,
        string $input,
        string $chatId,
        bool $success,
        string $status,
    ): void {
        CodeRequestLog::create([
            'user_id' => $user->id,
            'email' => $email,
            'alias_input' => mb_substr($input, 0, 120),
            'source' => CodeRequestService::SOURCE_TELEGRAM,
            'source_identifier' => mb_substr($chatId, 0, 120),
            'success' => $success,
            'status' => $status,
        ]);
    }
}
