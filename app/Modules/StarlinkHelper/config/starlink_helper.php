<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Starlink Mail Helper configuration
|--------------------------------------------------------------------------
|
| All operational knobs for the helper live here. Anything sensitive must
| come from the environment — never commit real values.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | IMAP connection (shared mailbox infrastructure)
    |--------------------------------------------------------------------------
    */
    'imap' => [
        'host'              => env('IMAP_HOST'),
        'port'              => (int) env('IMAP_PORT', 993),
        'encryption'        => env('IMAP_ENCRYPTION', 'ssl'),
        'mailbox'           => env('IMAP_MAILBOX', 'INBOX'),
        'fixed_password'    => env('IMAP_FIXED_PASSWORD'),
        'open_timeout'      => (int) env('IMAP_OPEN_TIMEOUT', 5),
        'read_timeout'      => (int) env('IMAP_READ_TIMEOUT', 5),
        'scan_recent_count' => (int) env('IMAP_SCAN_RECENT_COUNT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Account alias resolution
    |--------------------------------------------------------------------------
    |
    | The bot accepts short aliases that get expanded into full email addresses.
    | Each pattern is `<regex>=<template>` separated by `|` in env. The
    | template can reference numbered capture groups ({1}, {2}, …) and the
    | placeholder {domain}. The first matching pattern wins.
    |
    | Example .env:
    |   ACCOUNT_DEFAULT_DOMAIN=example.test
    |   ACCOUNT_ALIAS_PATTERNS=^m(\d+)$=prefix1{1}@{domain}|^a(\d+)$=prefix2{1}@{domain}
    |
    | When no pattern matches, ACCOUNT_DEFAULT_TEMPLATE is used. {0} is the
    | full sanitized input.
    |
    */
    'aliases' => [
        'default_domain'   => env('ACCOUNT_DEFAULT_DOMAIN', 'example.test'),
        'patterns'         => array_values(array_filter(array_map(static function (string $entry): ?array {
            $entry = trim($entry);
            if ($entry === '' || !str_contains($entry, '=')) {
                return null;
            }
            [$regex, $template] = explode('=', $entry, 2);
            $regex    = trim($regex);
            $template = trim($template);
            if ($regex === '' || $template === '') {
                return null;
            }
            // Env values are bare patterns (no //, no flags). Wrap in #
            // delimiters — # is unlikely to appear in a mailbox prefix and
            // saves the operator from having to escape forward slashes.
            // If the user already supplied a delimited regex, leave it alone.
            $first = $regex[0];
            if (!in_array($first, ['/', '#', '~', '@'], true)) {
                $regex = '#' . $regex . '#';
            }
            return ['regex' => $regex, 'template' => $template];
        }, explode('|', (string) env('ACCOUNT_ALIAS_PATTERNS', ''))))),
        'default_template' => env('ACCOUNT_DEFAULT_TEMPLATE', '{0}@{domain}'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Verification email detection & code extraction
    |--------------------------------------------------------------------------
    */
    'verification' => [
        'sender_keywords'  => ['starlink'],
        'subject_keywords' => ['starlink', 'verification', 'رمز'],
        'code_pattern'     => '/\b(\d{6})\b/',
    ],

    /*
    |--------------------------------------------------------------------------
    | Password-reset link extraction
    |--------------------------------------------------------------------------
    |
    | Used by `POST /api/starlink/fetch-reset-link`. The platform does NOT
    | submit the forgot-password form server-side — captcha tokens are
    | bound to the browser session that solved them. The user submits the
    | form themselves on the Starlink page; this configuration only governs
    | how the resulting reset email is recognised in the company mailbox.
    |
    */
    'password_reset' => [
        'sender_keywords'  => ['starlink'],
        'subject_keywords' => ['reset', 'password', 'تعيين', 'كلمة المرور'],

        /*
         * The link allow-list, replacing a single regex over the raw body.
         *
         * The regex could only ever answer yes or no, so "the email never
         * arrived", "the email is unreadable" and "Starlink moved the reset
         * page" were one indistinguishable timeout. Host and path are separate
         * now because the difference between them is the whole diagnosis.
         *
         * Hosts are matched WHOLE, not by suffix: `starlink.com.example.net`
         * ends with the right name and belongs to somebody else. The mailbox
         * accepts mail from anyone, so this list is a security boundary and
         * not a convenience.
         *
         * Both are env-overridable so a link change can be answered without a
         * deploy — narrowly. Never widen either to cover a redirect service.
         */
        'link_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            explode(',', (string) env('PASSWORD_RESET_LINK_HOSTS', 'starlink.com,www.starlink.com')),
        ))),
        /*
         * Two trusted CTA shapes, each with its own evidence — see
         * ResetLinkRoute. Production sends a first-party notification wrapper
         * that carries its opaque state in the PATH, so a single path list
         * with one required query key cannot describe both: widening the list
         * would have refused the wrapper for lacking a `code` it never had.
         *
         * Only the path prefixes are configurable. The evidence each route
         * demands is not: an operator may point a route at a new path, and may
         * not remove the requirement that a direct reset carry a code or that
         * a wrapper carry an identifier.
         */
        'link_path_direct'  => env('PASSWORD_RESET_LINK_PATH_DIRECT', '/auth/set-password'),
        'link_path_wrapper' => env('PASSWORD_RESET_LINK_PATH_WRAPPER', '/api/notifications'),

        /*
         * How far back a reset email may have arrived and still count as the
         * answer to the request being served.
         *
         * There was no such rule: the scan returned the newest reset email
         * among the last five messages whenever it had arrived, so a reset
         * from last week was a perfectly plausible answer to a click today.
         * Generous enough for a user who opens the tab, submits, and comes
         * back a few minutes later.
         */
        'freshness_window_seconds' => (int) env('PASSWORD_RESET_FRESHNESS_SECONDS', 900),
        // Reset emails take longer to arrive than 2FA codes (the latter are
        // typically <1s; reset emails route through Starlink's queue and
        // can take 10–30s). Defaults are tuned for that window.
        'retry_attempts'   => (int) env('PASSWORD_RESET_RETRY_ATTEMPTS', 5),
        'retry_delay_ms'   => (int) env('PASSWORD_RESET_RETRY_DELAY_MS', 3000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Telegram bot
    |--------------------------------------------------------------------------
    |
    | TELEGRAM_ALLOWED_IDS is only read by the seeder; live authorization is
    | always enforced by the telegram_users table.
    |
    */
    'telegram' => [
        'bot_token'       => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret'  => env('TELEGRAM_WEBHOOK_SECRET'),
        'allowed_ids'     => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TELEGRAM_ALLOWED_IDS', ''))
        ))),
        'parse_mode'      => 'Markdown',
        'request_timeout' => (int) env('TELEGRAM_REQUEST_TIMEOUT', 5),
        'api_base_url'    => 'https://api.telegram.org',

        // Retry only transient outcomes (`not_found`, `empty`) — the email
        // may simply not have arrived yet. Auth/service errors are
        // deterministic; retrying them just delays the user.
        'retry_attempts'  => (int) env('TELEGRAM_RETRY_ATTEMPTS', 2),
        'retry_delay_ms'  => (int) env('TELEGRAM_RETRY_DELAY_MS', 1500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Operations report relay
    |--------------------------------------------------------------------------
    |
    | The credential the unified extension is NOT allowed to hold.
    |
    | levant-ops-report shipped this token as a literal in content.js, in a
    | folder every employee unzips (the rule since: .claude/rules/chrome-extension.md,
    | "No secrets in a sideloaded client"; revoking the leaked tokens is an open
    | item in docs/project/OPERATIONS.md). It lives here now, and the extension
    | calls us instead.
    |
    | A FOURTH bot, deliberately, not a reuse of one of the three. CLAUDE.md's
    | rule is that each bot owns a token, a client and a rate limit and that
    | nothing is shared, so an outage or a bad update on one cannot affect
    | another. This one is the same kind of thing and gets the same treatment.
    |
    | chat_id and thread_id are configuration and are never request parameters:
    | a caller able to choose the destination could post company operations
    | into any chat this bot can reach.
    */
    'ops_report' => [
        'bot_token'       => env('OPS_REPORT_TELEGRAM_BOT_TOKEN'),
        'chat_id'         => env('OPS_REPORT_TELEGRAM_CHAT_ID'),
        'thread_id'       => env('OPS_REPORT_TELEGRAM_THREAD_ID'),
        'api_base_url'    => env('OPS_REPORT_TELEGRAM_API_BASE_URL', 'https://api.telegram.org'),
        'request_timeout' => (int) env('OPS_REPORT_TELEGRAM_TIMEOUT', 10),

        // Telegram's own limit is 4096. The margin is for the header the relay
        // adds, and an oversize report is REFUSED rather than truncated: half
        // an operations report reads like a whole one, and nobody would know
        // which half was missing.
        'max_length'      => (int) env('OPS_REPORT_MAX_LENGTH', 3900),

        'per_minute'      => (int) env('OPS_REPORT_RATE_LIMIT', 6),

        // Whether the extension still sends the full legacy report after a
        // run. On by default: direct sync replaces the report as LEVANT's
        // data-entry source, but the report stays as rollout and fallback
        // visibility until it is switched off here, deliberately.
        'full_telegram'   => (bool) env('OPS_REPORT_FULL_TELEGRAM', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Direct Starlink -> LEVANT sync
    |--------------------------------------------------------------------------
    |
    | `mode` is the rollout switch, and it FAILS CLOSED: anything but exactly
    | `shadow` or `live` is `off` (`ProviderSyncMode`).
    |
    |   off     the endpoint answers that sync is disabled; nothing is read
    |   shadow  evaluated and recorded; no account field, no work item changes
    |   live    the approved write happens
    |
    | `alerts` posts a short notice of a finding that needs review — never a
    | field value, never a hierarchy name — through the operations-report bot,
    | after the sync has committed. Off by default.
    */
    'provider_sync' => [
        'mode'   => env('PROVIDER_SYNC_MODE', 'off'),
        'alerts' => (bool) env('PROVIDER_SYNC_ALERTS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    */
    'rate_limit' => [
        'api_per_minute'      => (int) env('CODE_REQUEST_RATE_LIMIT', 10),
        'telegram_per_minute' => (int) env('TELEGRAM_RATE_LIMIT', 10),
    ],

];
