<?php

declare(strict_types=1);

/*
| Account-lookup bot config.
|
| A DIFFERENT bot from Starlink Intake: different token, different webhook
| secret, different rate limits. Nothing here is shared with
| starlink_intake.* — that separation is the point, so that an outage or a
| revoked token on one bot cannot affect the other.
|
| Env vars the owner sets at deploy (placeholders only in .env.example):
|   TELEGRAM_ACCOUNT_LOOKUP_BOT_TOKEN        — this bot's Telegram token
|   TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_SECRET   — secret_token given to setWebhook
|   TELEGRAM_ACCOUNT_LOOKUP_ENABLED          — kill switch, default false
|   TELEGRAM_ACCOUNT_LOOKUP_MAINTENANCE_ENABLED — maintenance override for THIS bot
|   TELEGRAM_ACCOUNT_LOOKUP_CONNECT_TIMEOUT  — seconds to establish a connection
|   TELEGRAM_ACCOUNT_LOOKUP_REQUEST_TIMEOUT  — seconds for the whole request
|
| TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_URL is deliberately NOT read here: nothing in
| the application calls setWebhook. Registering the webhook is a deploy step
| performed by hand, documented in docs/project/OPERATIONS.md.
*/

return [
    'api_base_url' => env('TELEGRAM_ACCOUNT_LOOKUP_API_BASE_URL', 'https://api.telegram.org'),
    'bot_token' => env('TELEGRAM_ACCOUNT_LOOKUP_BOT_TOKEN', ''),
    'webhook_secret' => env('TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_SECRET', ''),

    // Ships inert. Until this is explicitly enabled the webhook accepts the
    // request, records nothing, and answers nobody — so deploying the code is
    // not the same act as turning the bot on.
    'enabled' => filter_var(env('TELEGRAM_ACCOUNT_LOOKUP_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
    | Maintenance mode for the lookup bot.
    |
    | A different switch from `enabled` above, and deliberately so. `enabled`
    | is the rollout gate: off means the webhook records nothing and answers
    | nobody. Maintenance means the bot is live but temporarily refusing work,
    | tells the sender so in Arabic, and still lets a linked platform admin
    | through for testing.
    |
    | Overrides the platform-wide TELEGRAM_MAINTENANCE_ENABLED when present at
    | all — including when set to an empty value, which explicitly means "off".
    | Leave unset to inherit.
    |
    | Accepted (case-insensitive, trimmed): true|1|yes|on / false|0|no|off|empty.
    | Stored raw so "absent" stays distinguishable from "empty" after
    | config:cache — see App\Platform\Telegram\BotMaintenanceGuard.
    |
    | Changing this does NOT touch the webhook, the token or the secret.
    */
    'maintenance' => [
        'enabled' => env('TELEGRAM_ACCOUNT_LOOKUP_MAINTENANCE_ENABLED'),
    ],

    'http' => [
        // Two separate limits on purpose. A Telegram outage that accepts the
        // TCP connection but never answers is what held Levant Link's workers
        // for 30 seconds a request; the total timeout is the one that caps that.
        'connect_timeout' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_CONNECT_TIMEOUT', 3)),
        'request_timeout' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_REQUEST_TIMEOUT', 6)),
        // Retries are for transient transport failures only, never for a
        // Telegram error code — resending on a 400 just repeats the mistake.
        'retry_attempts' => max(0, (int) env('TELEGRAM_ACCOUNT_LOOKUP_RETRY_ATTEMPTS', 1)),
        'retry_delay_ms' => max(0, (int) env('TELEGRAM_ACCOUNT_LOOKUP_RETRY_DELAY_MS', 300)),
    ],

    'webhook' => [
        // Telegram updates are small. Anything larger is not a lookup.
        'max_body_bytes' => max(1024, (int) env('TELEGRAM_ACCOUNT_LOOKUP_MAX_BODY_BYTES', 65536)),
        // Coarse endpoint throttle, per IP, as a floor under the per-chat limit.
        'throttle_per_minute' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_THROTTLE_PER_MINUTE', 120)),
        // How long a processed update_id is remembered for deduplication.
        'update_retention_hours' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_UPDATE_RETENTION_HOURS', 24)),
    ],

    'search' => [
        // Per-chat lookups per minute. Low enough that account numbers cannot
        // be walked, high enough for genuine work.
        'per_chat_per_minute' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_PER_CHAT_PER_MINUTE', 20)),
        // Longest accepted search text. No identifier comes close.
        'max_input_length' => max(8, (int) env('TELEGRAM_ACCOUNT_LOOKUP_MAX_INPUT', 64)),
        // Results shown before the bot asks for a narrower search.
        'max_results' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_MAX_RESULTS', 10)),
        'page_size' => max(1, (int) env('TELEGRAM_ACCOUNT_LOOKUP_PAGE_SIZE', 5)),
        // No UT suffix setting: a UT matches only as a complete terminal id
        // (owner, 2026-10-17). `ut_suffix_min_length` and
        // TELEGRAM_ACCOUNT_LOOKUP_UT_SUFFIX_MIN were removed rather than left
        // to suggest a partial search still exists.
        // Partial account-NAME search is off by default: account_name holds
        // customer names, so a substring search over it is a directory of
        // people, not an identifier lookup. Enable only with a business reason.
        'account_name_search' => filter_var(env('TELEGRAM_ACCOUNT_LOOKUP_NAME_SEARCH', false), FILTER_VALIDATE_BOOL),
        'account_name_min_length' => max(3, (int) env('TELEGRAM_ACCOUNT_LOOKUP_NAME_MIN', 3)),
    ],

    'conversation' => [
        // A pending "choose one of these" selection expires quickly; a stale
        // list is a list whose scope may no longer hold.
        'ttl_seconds' => max(30, (int) env('TELEGRAM_ACCOUNT_LOOKUP_CONVERSATION_TTL', 300)),
    ],

    // Whether notes reach a lookup card is the permission
    // `telegram-account-lookup.notes.view`, decided per role and per person
    // from the roles page. The `expose_notes` switch that used to sit here was
    // never read by anything and was removed rather than left to look like the
    // control.
];
