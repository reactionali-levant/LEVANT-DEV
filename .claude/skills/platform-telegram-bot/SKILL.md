---
description: Use this skill when touching the Telegram bot path — the webhook controller `app/Modules/StarlinkHelper/Http/Controllers/TelegramWebhookController.php`, the secret-token middleware `telegram.secret`, the message formatter `app/Modules/StarlinkHelper/Services/Telegram/TelegramMessageFormatter.php`, the HTTP client `TelegramClient.php`, the per-chat-ID rate limit, the alias resolver, the `users.telegram_chat_id` lookup, retry behaviour for transient IMAP outcomes (NOT_FOUND / EMPTY), and `setWebhook` operational concerns. Do NOT use for: trust-sensitive identity binding (link / unlink endpoints, fresh-2FA gate) — use `platform-trust-sensitive`; backend conventions in general (use `platform-laravel-backend`); IMAP fetch internals or code extraction (use `.claude/skills/platform-laravel-backend/SKILL.md` plus `app/Modules/StarlinkHelper/Services/MailCodeService.php` directly); HTTP contract / error codes (use `.claude/rules/api-contract.md`).
---

# platform-telegram-bot

## Scope

The Telegram bot path: how a Telegram update arrives at the platform, gets authenticated, gets rate-limited, gets resolved to a real user, gets routed to `CodeRequestService::handleWithRetry`, and gets a reply.

## Always-on rules

- **Webhook gated by `telegram.secret`** middleware — verifies `X-Telegram-Bot-Api-Secret-Token` matches `config('starlink_helper.telegram.webhook_secret')`. Without this, anyone POSTing to the webhook URL would trigger the bot.
- **User identity resolved from `users.telegram_chat_id`** (UNIQUE column). One chat ID maps to at most one real platform user.
- **Bot NEVER auto-creates users.** If a chat ID is unknown, the bot replies with the chat ID surfaced so an admin can link it manually via the admin UI.
- **Disabled users (`disabled_at IS NOT NULL`) are refused authorisation** — the lookup includes `whereNull('disabled_at')`.
- **Per-chat-ID rate limit** — `RateLimiter::tooManyAttempts('tg-code:<chat_id>', N)` with N from `config('starlink_helper.rate_limit.telegram_per_minute')`.
- **Bot replies and logs contain no full passwords, no OTP raw values, no recovery codes, no IMAP plaintext.** Reply formatter only uses safe statuses.

## Path

```
Telegram → POST <APP_URL>/api/starlink/telegram/webhook
  └─ middleware telegram.secret (secret-token header check)
     └─ TelegramWebhookController::handle
        ├─ extract chat_id and text
        ├─ lookup users WHERE telegram_chat_id = chat_id AND disabled_at IS NULL
        │   └─ none → reply unauthorized + chat_id; return
        ├─ rate-limit (per chat_id)
        ├─ help command? → reply help; return
        ├─ resolve alias to email (AccountAliasResolver)
        │   └─ invalid → reply invalidInput; return
        ├─ reply "scanning <email>"
        ├─ CodeRequestService::handleWithRetry(user, alias, source=telegram, retries=2, delay=1500ms)
        │   ├─ canAccessAccount check (per-user allow-list) → reply forbidden; return
        │   └─ MailCodeService::fetchLatest (IMAP)
        ├─ reply with the result (found / not_found / auth_error / service_error)
        └─ writes code_request_logs row
```

## Reply formatter

`TelegramMessageFormatter` produces Arabic strings for each outcome. Don't put raw codes / tokens / OTPs into replies. The status-to-string mapping is the contract.

## Retry behaviour

Telegram users often request a code immediately after triggering the email send — the mailbox may not have it yet. Retry-eligible statuses (transient):

- `NOT_FOUND` — mailbox accessible, scanned, no Starlink email yet
- `EMPTY` — mailbox accessible, 0 messages so far

Non-retryable (deterministic):

- `FOUND` — return immediately
- `AUTH_ERROR` — mailbox credentials wrong
- `SERVICE_ERROR` — upstream broken

`config('starlink_helper.telegram.retry_attempts')` and `retry_delay_ms` tune the loop.

## `setWebhook` operations

After deploy:

```bash
curl -X POST "https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/setWebhook" \
  -d "url=${APP_URL}/api/starlink/telegram/webhook" \
  -d "secret_token=${TELEGRAM_WEBHOOK_SECRET}"
```

The `secret_token` here MUST match `TELEGRAM_WEBHOOK_SECRET` in the server `.env`. If they drift, the middleware returns 403 on every update and the bot goes silent.

To check current state:
```bash
curl "https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/getWebhookInfo"
```

## Common tasks

### Linking a chat ID to a real employee
- Admin path: `POST /api/platform/admin/users/{id}/telegram` (fresh-2FA). See `platform-trust-sensitive`.
- The legacy CLI `php artisan starlink:grant-telegram <chat_id> --user-email=<email>` still exists for ops convenience but goes through the same `TelegramLinkService`.

### Unlinking
- Admin UI on the user-detail page. Or `DELETE /api/platform/admin/users/{id}/telegram` (fresh-2FA).
- Idempotent — calling on an already-unlinked user is a no-op.

### Adding a new bot command
The bot accepts `/help`, `/start`, "مساعدة", "كيف" as help triggers. To add a new command:
1. Add the trigger to `HELP_TRIGGERS` (or a new constant for a new command class).
2. Branch on the trigger in `TelegramWebhookController::handle` BEFORE the alias resolver.
3. Add a formatter method on `TelegramMessageFormatter`.
4. Tests in `tests/Feature/TelegramWebhookTest.php`.

### Rate-limit tuning
`config/starlink_helper.php` (the module-local config, not the global one) exposes `rate_limit.telegram_per_minute`. Default 10. Tighter when bot abuse is detected.

## Gotchas

- **Webhook secret out of sync.** If you rotate `TELEGRAM_WEBHOOK_SECRET` in `.env`, you must re-run `setWebhook` with the new value. Until you do, every update returns 403.
- **`Sanctum::actingAs` doesn't apply.** The webhook isn't an authenticated SPA request — auth is "you have the secret token". Don't try to test with `Sanctum::actingAs`.
- **`$tgUser->user` is null for orphaned legacy rows.** The bot lookup now reads `users.telegram_chat_id` directly, not the `telegram_users` table — orphan rows in the legacy table are inert.
- **Disabled users still own their chat ID.** Don't unlink on disable; that loses the audit trail. The bot's `whereNull('disabled_at')` filter handles authorisation; the binding remains.
- **Long messages.** Telegram has a 4096-char limit. If the formatter ever grows long, split before sending.
- **Test fixtures.** Tests create the binding via `User::factory()->create(['telegram_chat_id' => '111'])`, NOT by inserting into `telegram_users` — that's the legacy path and the bot doesn't read it.

## Related files

- `app/Modules/StarlinkHelper/Http/Controllers/TelegramWebhookController.php` — the webhook controller
- `app/Modules/StarlinkHelper/Http/Middleware/VerifyTelegramSecret.php` — `telegram.secret` middleware (registered in the module service provider as the alias)
- `app/Modules/StarlinkHelper/Services/Telegram/TelegramClient.php` — outbound HTTP to api.telegram.org
- `app/Modules/StarlinkHelper/Services/Telegram/TelegramMessageFormatter.php` — Arabic strings per outcome
- `app/Modules/StarlinkHelper/Services/AccountAliasResolver.php` — alias → email
- `app/Modules/StarlinkHelper/Services/CodeRequestService.php` — orchestration + audit log
- `app/Modules/StarlinkHelper/config/starlink_helper.php` — telegram + rate-limit config
- `tests/Feature/TelegramWebhookTest.php` — bot behaviour tests
- `tests/Feature/TelegramRetryTest.php` — retry logic tests
- `tests/Feature/TelegramContractTest.php` — payload-shape regression tests

## Out of scope (redirect)

- Trust-sensitive link / unlink endpoints, fresh-2FA gate, audit discipline → `platform-trust-sensitive`
- General backend conventions → `platform-laravel-backend`
- IMAP fetch internals → read `MailCodeService.php` directly; mailbox access goes through `app/Modules/StarlinkHelper/Mailbox/Contracts/MailboxReaderContract.php`, default impl `app/Modules/StarlinkHelper/Mailbox/Native/NativeImapMailboxReader.php`
- HTTP contract surface → `.claude/rules/api-contract.md` (cross-cutting) and `docs/contracts/` (per endpoint)
