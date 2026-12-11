<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\TelegramAccountLookup\Models\TelegramLookupConversation;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The lookup bot's whole conversation.
 *
 * Order of business for every message, and none of it is optional:
 * identity → rate limit → input bounds → command → pending selection → search.
 *
 * The reply for "no such account" and "not in your scope" is the same string.
 * That is the one deliberate loss of helpfulness in the design: distinguishing
 * them would confirm an account number exists, and confirming existence is all
 * an enumeration attempt needs.
 */
final readonly class AccountLookupBotService
{
    private const CANCEL = ['/cancel', '/الغاء', 'الغاء', 'إلغاء'];

    private const HELP = ['/help', '/مساعدة', 'مساعدة'];

    private const START = ['/start', '/بداية'];

    public function __construct(
        private LookupIdentityResolver $identity,
        private AccountSearchService $search,
        private AccountCardFormatter $format,
        private AccountCapabilities $capabilities,
        private LookupTelegramClient $telegram,
        private LookupAudit $audit,
        private PlatformPermissionService $permissions,
        private array $config,
    ) {}

    /**
     * Handles one Telegram update.
     *
     * Returns silently for anything that is not a text message in a chat —
     * edited messages, joins, stickers, channel posts. Unsupported update types
     * are not errors; they are simply not lookups.
     *
     * @param  array<string,mixed>  $update
     */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;
        if (! is_array($message) || ! isset($message['chat']['id'], $message['text'])) {
            return;
        }
        if (! is_scalar($message['text'])) {
            return;
        }

        $chatId = (string) $message['chat']['id'];
        $raw = (string) $message['text'];
        $text = $this->normalize($raw);

        if ($text === '') {
            return;
        }

        $started = microtime(true);

        // -- Identity ------------------------------------------------------
        ['user' => $user, 'reason' => $reason] = $this->identity->resolve($chatId);
        if ($user === null) {
            // The chat is told it is not authorised and nothing else. In
            // particular it is not told whether the chat is unknown, the user is
            // disabled, or a permission is missing — that difference is for the
            // audit trail, not for whoever is holding the phone.
            $this->audit->denied(LookupAudit::DENIED, null, [
                'chat_id' => $chatId,
                'reason' => $reason,
            ]);
            $this->send($chatId, $this->format->unauthorized(), null);

            return;
        }

        // Scope is memoised per resolver instance; drop it so this message is
        // answered against the grants the user holds right now.
        $this->search->forgetScope($user);

        // -- Rate limit ----------------------------------------------------
        $key = 'tg-lookup:'.$chatId;
        $perMinute = (int) ($this->config['search']['per_chat_per_minute'] ?? 20);
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            $availableIn = RateLimiter::availableIn($key);
            // Audited once per window rather than per blocked message, so a
            // hammering chat leaves one legible row instead of flooding the log
            // it is supposed to make visible.
            if (RateLimiter::attempts($key) === $perMinute) {
                $this->audit->denied(LookupAudit::RATE_LIMITED, $user, [
                    'chat_id' => $chatId,
                    'per_minute' => $perMinute,
                ]);
            }
            RateLimiter::hit($key, 60);
            $this->send($chatId, $this->format->rateLimited($availableIn), $user);

            return;
        }
        RateLimiter::hit($key, 60);

        // -- Commands ------------------------------------------------------
        $lower = mb_strtolower($text);
        if (in_array($lower, self::START, true)) {
            $this->send($chatId, $this->format->start(), $user);

            return;
        }
        if (in_array($lower, self::HELP, true)) {
            $this->send($chatId, $this->format->help(), $user);

            return;
        }
        if (in_array($lower, self::CANCEL, true)) {
            $deleted = TelegramLookupConversation::query()->where('chat_id', $chatId)->delete();
            $this->send($chatId, $deleted > 0 ? $this->format->cancelled() : $this->format->nothingToCancel(), $user);

            return;
        }

        // -- Input bounds --------------------------------------------------
        $maxLength = (int) ($this->config['search']['max_input_length'] ?? 64);
        if (mb_strlen($text) > $maxLength) {
            $this->send($chatId, $this->format->inputTooLong($maxLength), $user);

            return;
        }

        // -- Pending selection ---------------------------------------------
        $conversation = TelegramLookupConversation::query()->where('chat_id', $chatId)->first();
        if ($conversation !== null) {
            if ($conversation->hasExpired()) {
                $conversation->delete();
                // Fall through: the text is treated as a fresh search rather
                // than discarded, which is what the sender meant anyway.
            } elseif ($this->looksLikeSelection($text, count($conversation->ids()))) {
                $this->answerSelection($conversation, $user, $chatId, $text, $started);

                return;
            }
        }

        $this->performSearch($user, $chatId, $text, $started);
    }

    private function performSearch(User $user, string $chatId, string $query, float $started): void
    {
        $this->audit->success(LookupAudit::ATTEMPT, $user, [
            'chat_id' => $chatId,
            'query_length' => mb_strlen($query),
        ]);

        ['accounts' => $accounts, 'truncated' => $truncated, 'kind' => $kind] = $this->search->search($user, $query);

        if ($truncated) {
            $cap = (int) ($this->config['search']['max_results'] ?? 10);
            $this->audit->success(LookupAudit::MULTIPLE, $user, [
                'chat_id' => $chatId,
                'search_type' => $kind,
                'result_count' => $cap,
                'truncated' => true,
                'duration_ms' => $this->elapsed($started),
            ]);
            $this->send($chatId, $this->format->tooManyResults($cap), $user);

            return;
        }

        if ($accounts->isEmpty()) {
            $this->audit->success(LookupAudit::NOT_FOUND, $user, [
                'chat_id' => $chatId,
                'search_type' => 'none',
                'result_count' => 0,
                'duration_ms' => $this->elapsed($started),
            ]);
            // A list left open is worth mentioning: the sender may have typed a
            // menu position outside its range, which is read as a search.
            $stillPending = TelegramLookupConversation::query()->where('chat_id', $chatId)->exists();
            $this->send($chatId, $this->format->notFound($stillPending), $user);

            return;
        }

        if ($accounts->count() === 1) {
            $this->deliverCard($accounts->first(), $user, $chatId, $kind, $started);

            return;
        }

        $conversation = TelegramLookupConversation::query()->updateOrCreate(
            ['chat_id' => $chatId],
            [
                'user_id' => $user->id,
                'query' => mb_substr($query, 0, 128),
                'account_ids' => $accounts->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'page' => 0,
                'expires_at' => now()->addSeconds((int) ($this->config['conversation']['ttl_seconds'] ?? 300)),
            ],
        );

        $this->audit->success(LookupAudit::MULTIPLE, $user, [
            'chat_id' => $chatId,
            'search_type' => $kind,
            'result_count' => $accounts->count(),
            'duration_ms' => $this->elapsed($started),
        ]);

        $this->sendPage($conversation, $user, $chatId, $accounts);
    }

    private function answerSelection(
        TelegramLookupConversation $conversation,
        User $user,
        string $chatId,
        string $text,
        float $started,
    ): void {
        $ids = $conversation->ids();
        $pageSize = (int) ($this->config['search']['page_size'] ?? 5);

        // Paging controls, mirroring the intake wizard's: 0 forward, # back.
        if ($text === '0' || $text === '#') {
            $pageCount = max(1, (int) ceil(count($ids) / $pageSize));
            $page = $text === '0'
                ? ($conversation->page + 1) % $pageCount
                : ($conversation->page - 1 + $pageCount) % $pageCount;
            $conversation->forceFill(['page' => $page])->save();
            $this->sendPage($conversation->fresh(), $user, $chatId, null);

            return;
        }

        $choice = (int) $text;
        $index = $choice - 1;
        if ($choice < 1 || ! array_key_exists($index, $ids)) {
            // Defensive only: the caller already range-checked. Reachable solely
            // if the list changed underneath us, and answered like any other
            // fruitless lookup.
            $this->send($chatId, $this->format->notFound(true), $user);

            return;
        }

        // The list held ids, not rows. Re-reading through the scoped query is
        // what makes a grant revoked since the list was built take effect now,
        // and it is why an out-of-scope choice is indistinguishable from a
        // nonexistent one.
        $account = $this->search->findInScope($user, $ids[$index]);
        if ($account === null) {
            $conversation->delete();
            $this->audit->success(LookupAudit::NOT_FOUND, $user, [
                'chat_id' => $chatId,
                'search_type' => 'selection_revalidation',
                'result_count' => 0,
                'duration_ms' => $this->elapsed($started),
            ]);
            $this->send($chatId, $this->format->notFound(), $user);

            return;
        }

        $conversation->delete();
        $this->deliverCard($account, $user, $chatId, 'selection', $started);
    }

    /** @param Collection<int,StarlinkAccount>|null $preloaded */
    private function sendPage(
        TelegramLookupConversation $conversation,
        User $user,
        string $chatId,
        ?Collection $preloaded,
    ): void {
        $ids = $conversation->ids();
        $pageSize = (int) ($this->config['search']['page_size'] ?? 5);
        $pageCount = max(1, (int) ceil(count($ids) / $pageSize));
        $page = max(0, min($conversation->page, $pageCount - 1));
        $offset = $page * $pageSize;
        $pageIds = array_slice($ids, $offset, $pageSize);

        if ($preloaded !== null) {
            $accounts = $preloaded->whereIn('id', $pageIds)->values();
        } else {
            // Re-read rather than cache: the page a sender scrolls to must obey
            // the scope they hold now.
            $accounts = new Collection(array_values(array_filter(array_map(
                fn (int $id): ?StarlinkAccount => $this->search->findInScope($user, $id),
                $pageIds,
            ))));
        }

        if ($accounts->isEmpty()) {
            $conversation->delete();
            $this->send($chatId, $this->format->selectionExpired(), $user);

            return;
        }

        $this->send($chatId, $this->format->selectionList(
            $accounts,
            $page,
            $pageCount,
            count($ids),
            $offset,
        ), $user);
    }

    private function deliverCard(
        StarlinkAccount $account,
        User $user,
        string $chatId,
        string $kind,
        float $started,
    ): void {
        /*
         * Who may see money over Telegram, decided once and audited.
         *
         * The effective `starlink-accounts.sensitive-fields.view` decision —
         * the same `canViewSensitive()` the web projection uses — so a role or
         * a per-person allow grants the block and a per-person deny removes
         * it, exactly as on the page. It used to also require the admin ROLE;
         * under RBAC v2 that made the bot contradict the roles page, which
         * would show a custom role holding sensitive-field visibility that the
         * bot then silently refused, and it let the role name rather than the
         * permission decide. `admin` gets the block because the role carries
         * the permission, not because it is `admin`.
         *
         * Scope is a separate question, already answered: this account was
         * found through AccountScopeResolver. The permission decides WHAT is
         * shown, never WHICH account.
         *
         * A restricted (sender / supervisor) reader is never cleared, whatever
         * their permission rows say. The formatter refuses the block on that
         * card regardless; deciding it here as well keeps
         * `financial_included` in the audit trail true to what was sent.
         *
         * The formula lives in `AccountCapabilities::canViewLookupFinancial()`
         * so the lookup users page badges exactly this answer.
         *
         * `financial_included` is recorded on every successful lookup, so the
         * audit trail can answer "who read a billing account from the bot, and
         * when".
         */
        $restricted = $this->capabilities->isRestricted($user);
        $canViewFinancial = $this->capabilities->canViewLookupFinancial($user);

        $this->audit->success(LookupAudit::SUCCEEDED, $user, [
            'chat_id' => $chatId,
            'search_type' => $kind,
            'result_count' => 1,
            'account_id' => $account->id,
            'sensitive_included' => $canViewFinancial,
            'financial_included' => $canViewFinancial,
            'duration_ms' => $this->elapsed($started),
        ]);

        $this->send($chatId, $this->format->card(
            $account,
            $canViewFinancial,
            $restricted,
            // The account is already inside this person's scope — it was found
            // through AccountScopeResolver — so this only decides whether its
            // notes travel to Telegram for them.
            $this->permissions->allows($user, PlatformPermissionService::TELEGRAM_LOOKUP_NOTES_VIEW),
        ), $user);
    }

    private function send(string $chatId, string $text, ?User $user): void
    {
        $result = $this->telegram->sendMessage($chatId, $text);
        if ($result->ok) {
            return;
        }

        // An outbound failure is recorded and then dropped. Re-raising it would
        // fail the webhook, and a failed webhook is a Telegram retry — which
        // replays the same update and, once dedup lets it through, sends the
        // same message again. The trade is a lost reply over a retry storm.
        $this->audit->error(LookupAudit::SEND_FAILED, $user, [
            'chat_id' => $chatId,
            'error_code' => $result->errorCode,
            'uncertain' => $result->uncertain,
            'attempts' => $result->attempts,
        ]);
        Log::warning('telegram_lookup.reply_undelivered', [
            'chat_id' => LookupAudit::safeChatId($chatId),
            'error_code' => $result->errorCode,
            'uncertain' => $result->uncertain,
        ]);
    }

    /**
     * Whether a reply answers the pending list rather than starting a new search.
     *
     * Only a number **within the list's range** counts. Account numbers here are
     * routinely three digits — `500` is a real account — so treating any short
     * number as a menu choice meant an employee who pasted an account number
     * while a list was open got "invalid choice" and a dead end. Resolving the
     * ambiguity by range means the only overlap left is a number that is both a
     * valid menu position and an account number, where choosing from the list
     * the sender is looking at is the better reading.
     */
    private function looksLikeSelection(string $text, int $optionCount): bool
    {
        if ($text === '#' || $text === '0') {
            return true; // paging keys
        }
        if (preg_match('/^\d{1,3}$/', $text) !== 1) {
            return false;
        }

        return (int) $text >= 1 && (int) $text <= $optionCount;
    }

    /**
     * Trim, collapse internal whitespace, and drop the zero-width characters
     * that arrive when a value is copied out of a spreadsheet or a chat.
     */
    private function normalize(string $text): string
    {
        $clean = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text);
        $clean = preg_replace('/\s+/u', ' ', (string) $clean);

        return trim((string) $clean);
    }

    private function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
