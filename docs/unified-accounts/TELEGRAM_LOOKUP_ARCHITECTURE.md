# Telegram account-lookup bot — architecture

Module: `app/Modules/TelegramAccountLookup` (key `telegram-account-lookup`).
Ships **inert** unless enabled — see the kill switch below.

## Separate bots, and why they stay separate

The platform runs three bots — the mail-code bot (`StarlinkHelper`), the intake
bot and this one — and none shares anything with another (CLAUDE.md § 3). The
comparison that matters here is with the intake bot, the other one that knows
about accounts:

| | Starlink Intake | Account lookup |
|---|---|---|
| Purpose | file and process activation requests (writes) | look up accounts (reads only) |
| Token | `STARLINK_INTAKE_BOT_TOKEN` | `TELEGRAM_ACCOUNT_LOOKUP_BOT_TOKEN` |
| Webhook | `POST /api/starlink-intake/telegram/webhook` | `POST /api/telegram-account-lookup/webhook` |
| Secret | `STARLINK_INTAKE_WEBHOOK_SECRET` | `TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_SECRET` |
| Config namespace | `starlink_intake.*` | `telegram_account_lookup.*` |
| Outbound client | `IntakeTelegramClient` | `LookupTelegramClient` |
| Identity | `intake_senders` (chat identities) | `users.telegram_chat_id` (platform users) |
| Conversation state | `intake_conversations` | `telegram_lookup_conversations` |
| Update dedup | none | `telegram_lookup_updates` |
| Rate limits | intake's own | `telegram_account_lookup.search.*` |
| Audit module | `starlink-intake` | `telegram-lookup` |

Nothing in that table is shared. A revoked token, an outage, a flood or a
malformed update on either bot cannot affect the other. Commands are not merged:
the lookup bot has no `/جديد`, and the intake bot has no account search.

## Identity: platform user, not intake sender

These are **separate identity models** and the distinction is load-bearing.

- An **intake sender** is an `intake_senders` row: a Telegram chat identity the
  intake bot recognises. It may be linked to a platform user, and the branches
  it files into are that Sender's Entity assignment, written only by the Sender
  management flow (`SenderIdentityService`).
- A **lookup user** is a real `users` row, found by `users.telegram_chat_id`
  (unique, admin-set). Its row visibility is `AccountScopeResolver` — the same
  path the web page uses: a Sender's or Supervisor's intake assignment, else the
  person's effective scope mode and grants.

An intake sender row confers nothing on the lookup bot, and vice versa: being
recognised by one bot is never permission to use the other.

`LookupIdentityResolver` refuses, in this order, recording the reason for audit:

| Reason | Meaning |
|---|---|
| `unknown_chat` | no user carries this `telegram_chat_id` |
| `user_disabled` | `disabled_at` is set |
| `missing_lookup_permission` | lacks `telegram-account-lookup.use` |
| `missing_account_view` | lacks `starlink-accounts.view` |
| `assignment_unusable` | a Sender or Supervisor whose assignment is missing, at the wrong level, points at a deactivated record, or (for a Supervisor) names more than one Classification |

Both permissions are required. Holding the bot key is not permission to read
accounts, so withdrawing account access removes the bot too without anyone
having to remember a second revocation.

Every check reads live state on every message. There is no cached
authorisation: revoking a permission, deleting a grant or disabling the user
takes effect on the sender's next message. `AccountSearchService::forgetScope`
drops the resolver's per-user memo at the start of each update so a long-lived
process cannot answer from a stale scope.

**Never** auto-created and **never** inferred: no user is created from a chat, and
no chat is linked from a Telegram display name or username. A username is chosen
by its owner and is not evidence of anything.

## Row scope: identical to the web

`AccountSearchService` builds every query as a plain `StarlinkAccount` query with
`AccountScopeResolver::apply()` on it. There is no second scope implementation —
a duplicate is exactly how a bot ends up returning another branch's accounts.

Scope is applied **inside** the query, not by filtering loaded rows. A
post-filter still reveals the total count, and a capped query would fetch
someone else's rows and then drop them, changing which of your own rows you get.

`LookupScopeTest` compares the account-id set the bot resolves against the set
the web list resolves, for six grant shapes including none and view-all. Any
divergence fails the suite.

Telegram may show *fewer* fields than the web. It must never show *more rows*.

## Search

Narrowest first; the first tier that matches wins.

1. **Exact identifier** — `account_number`, `serial_number`, `kit_number`,
   `acc_number`, case-insensitive; and `ut_number`, only when the input is a
   **complete** terminal id (below).
2. **Account name** — substring, **off by default**. `account_name` holds
   customer names, so a substring search over it is a directory of people rather
   than an identifier lookup. `TELEGRAM_ACCOUNT_LOOKUP_NAME_SEARCH=true` enables
   it with LIKE metacharacters escaped.

There is deliberately no `%input%` search over identifiers: a substring search on
an account number turns the bot into an enumeration oracle.

### A UT is complete or it is not a UT lookup

A UT matches only as the whole id `UserTerminalId` defines: three dash-joined
groups of exactly eight hex digits, with or without the `ut` prefix, anchored at
both ends. `ut2130880c-80616403-d992e656` and `2130880c-80616403-d992e656` are
the same terminal; case does not matter; a row stored with or without the prefix
is found by either spelling (`LOWER(ut_number) IN (…)` over both forms), and no
stored value is rewritten to make that work.

Anything less finds nothing through the UT: `d992e656`, `80616403-d992e656`,
`0880c-80616403-d992e656`, `utd992e656`, a value one character short or long,
a non-hex digit. The proof of completeness is `UserTerminalId::canonical()`, not
`lookupForms()` — the latter hands back a value outside the grammar as typed,
for readers that must still find a historic row by its own spelling, and taking
that for a UT here would bring the partial match back. A stored `ut_number`
outside the grammar is therefore not reachable through the UT at all; the
account is still found by its account number, serial, KIT or ACC.

Until 2026-10-17 a second tier searched `LIKE '%input'` on `ut_number` from five
characters up ("the last 5 digits or more", as Levant Link documented). The owner
retired it, with its `ut_suffix_min_length` setting and
`TELEGRAM_ACCOUNT_LOOKUP_UT_SUFFIX_MIN`; nothing reads either any more.

Input is trimmed, inner whitespace collapsed, and zero-width / bidi control
characters stripped — those arrive whenever a value is copied out of a
spreadsheet or another chat.

LIKE escaping uses `!` as the escape character, not a backslash: MySQL needs
`ESCAPE '\\'` and SQLite needs `ESCAPE '\'`, and each errors on the other's form.

### Result handling

| Matches | Behaviour |
|---|---|
| 0 | `notFound()` |
| 1 | the account card |
| 2 … `max_results` | a numbered, paged chooser; ids stored in `telegram_lookup_conversations` |
| > `max_results` | "too many — narrow your search"; no list is stored |

A pending chooser stores **account ids only**, never a copy of the row. When the
sender answers, the chosen id is re-read through the scoped query
(`findInScope`), so a grant revoked between the list and the answer takes effect
on the answer. A choice that is now out of scope returns `notFound()`.

Paging mirrors the intake wizard: `0` forward, `#` back. A bare number while a
list is pending is an answer; anything else is a new search, so an employee who
pastes an account number instead of choosing still gets what they asked for.

## The identical "not found"

**"No such account" and "not in your scope" return byte-identical replies.**

This is the one deliberate loss of helpfulness in the design. A distinct "you may
not see this one" confirms the account number exists, and confirming existence is
all an enumeration attempt needs. `LookupSearchTest` asserts the two strings are
the same with `assertSame`, not merely similar.

## Response format

Sections: account · identifiers · payment dates · operational state ·
financial (permitted only) · notes (permitted only). No hierarchy section: the
Classification and Distribution Place names are never sent, and the Entity name
only where its Classification opted in (`EntityTelegramNamePolicy`). Badges above the body: `غير متاح`,
`مؤرشف / غير نشط`, `قيمة مستوردة غير مربوطة`.

Two details carried over from the Levant Link bot, because they are what made it
usable rather than merely correct:

- **Bidi isolation.** An Arabic message containing an LTR value renders with its
  parts reordered unless the value is wrapped in a directional isolate. RLM/LRI/
  PDI are what stop an account number appearing back to front.
- **Copyable identifiers.** Each identifier is a `code` span, so one tap copies
  it. This is why the bot sends MarkdownV2 rather than plain text.

MarkdownV2 makes escaping mandatory, not optional. Every interpolated value goes
through `MarkdownV2::text()` or `::code()`. An unescaped `_` in an operator-typed
account name makes Telegram reject the entire message with a parse error, and a
crafted value could restyle the reply.

Foreign-key ids, internal row ids, permission names, tokens, stack traces and
audit metadata never appear in a reply.

## Sensitive fields

`financial_status` and `billing_account` — the financial block — are included
on the FULL card only when the linked user holds the effective
`starlink-accounts.sensitive-fields.view`, checked through
`AccountCapabilities::canViewSensitive()` — the same call the web resource
makes, so a role grant, a person-level allow and a person-level deny all mean
here exactly what they mean on the page. `ameen_code` is never sent
(`NEVER_SENT`).

- **The permission decides, not the role.** Until the RBAC v2 review the bot
  also required the admin ROLE. That made it contradict the roles page — a
  custom role granted sensitive-field visibility saw the money on the web and
  not in the bot — and an administrator reaches the block now only because
  `admin` carries the permission.
- **Scope is independent.** The account was already found through
  `AccountScopeResolver`; the permission decides WHAT the card shows, never
  WHICH account it may be about.
- **The restricted card never carries it.** A Sender or Classification
  Supervisor gets the restricted projection whatever permission rows they hold;
  the bot does not clear them, and `restrictedCard()` would refuse the block
  anyway.
- **One decision, two readers.** `AccountCapabilities::canViewLookupFinancial()`
  — not restricted AND the effective permission — is what the bot sends and
  what the lookup users page badges as «يرى البيانات المالية»
  (`can_view_sensitive`). The page used to report the raw permission and
  badged a sender holding an allow row for money their card never carries.
- Every successful lookup audits `financial_included`.

They are **omitted**, not blanked, so their absence carries no information.

This replaces the Levant Link bot's approach of gating on role names
(`Admin`/`Moderator`/`super_admin`), which meant the chat and the web could
disagree about who counts as privileged.

Payment dates are **not** sensitive — Levant Link surfaced them to every
authorised user and nothing about them is confidential. They are on every
card (the `الدفع` section); the financial block that remains behind the
sensitive permission is the billing account and the financial status.

> **Note on the seeded roles.** `sensitive-fields.view` is seeded to `admin`
> and `finance`. `finance` holds neither `telegram-account-lookup.use` nor
> `starlink-accounts.view`, and `billing` can never hold the key
> (`BILLING_ALLOWED`), so by seed only `admin` can both use the bot and see
> the block — the same people as before the RBAC v2 change. Anybody else gets
> it only when a role or a person is granted the key on «إدارة الأدوار
> والصلاحيات».

## Notes policy

**Notes reach a card only with `telegram-account-lookup.notes.view`.** That is
the explicit permission key this section always said notes would need — the
owner has now made the decision it was waiting for (the detailed lookup card).

- It is a permission about the CHANNEL. The web shows notes to every reader of
  an account; Telegram is a third party, so whether notes travel there is
  decided per role and per person from «إدارة الأدوار والصلاحيات».
- Seeded to `classification_supervisor` and `sender`, whose card already
  carried notes, and to nobody else — deploying it changed nothing anybody saw.
- Only the account's own `notes` column, and only for an account the reader
  reached through `AccountScopeResolver`. Out of scope still answers exactly
  like "no such account", so a note can never describe an account the reader
  cannot see.
- Without the permission the row is omitted, not shown empty.

The old `expose_notes` config switch was never read by anything and has been
removed rather than left looking like the control.

## The detailed card (sender and supervisor)

رقم الحساب · النوع (`device_type`: ميني / ستاندرد) · اسم الحساب · السيريال · KIT ·
UT · ACC · تاريخ الاستحقاق · تاريخ الدفع · نوع الملكية · ملاحظات (with the
permission) · حالة الخدمة · الباقة · تاريخ التفعيل. «النوع» used to print the
legacy `type` text and now prints the device type, as the owner specified.

**الباقة** (owner, 2026-10-14, for this card): the `package` the activation
workflow recorded, when it names a package we sell; otherwise the plan value
Provider Sync writes into `financial_value_amount`, read strictly through
`ProviderPlanValue::packageFor()` (65 → 100 GB, 130 → غير محدود, anything else
unknown); otherwise «—». Labelled by `AccountPackage`. Reading `package` alone
printed «—» for nearly the whole estate, which predates the workflow that
writes it. Only the plan's NAME is printed — never the amount, which stays a
sensitive field — so a restricted card carries the label and no money.

This is the card's own order and deliberately not `StoredPlan`'s. Plan change
and the Extension's panel read `StoredPlan`, where the synced value comes first
(DECISIONS, 2026-10-03), and that is unchanged.

**No allocation state on either card** (owner, 2026-10-14): «الإتاحة»,
«حالة المخزون», «حالة المخزون التقنية» and the «غير متاح» badge were removed.
They described the FIFO allocation queue Activation V2 retired, nothing writes
them, and they contradicted each other on the same card. The columns and APIs
are unchanged; «حالة الخدمة» is the state the card shows. The full card keeps
«نوع الجهاز», a live activation job and the money block.

**Hierarchy widening — OWNER DECISION PENDING.** The Classification and
Distribution Place names remain in `AccountCardFormatter::NEVER_SENT`; the Entity
follows `EntityTelegramNamePolicy` exactly as before. The card is built from an
ordered field list (`RESTRICTED_KEYS`) so the rows can be added at one place if
the owner decides to.

## Webhook, idempotency and retries

Telegram retries any response that is not 2xx, and a retry carries the same
`update_id`. Everything below follows from that.

`AccountLookupWebhookSecret` (transport):

- constant-time comparison of `X-Telegram-Bot-Api-Secret-Token`;
- an unset secret returns **503** — a misconfigured webhook that answers is worse
  than one that does not;
- a wrong or missing secret returns **403**. That is not Telegram, so it cannot
  cause a retry storm from Telegram;
- a body over `max_body_bytes` (default 64 KiB) returns **413**;
- neither the expected nor the provided secret is ever logged — a near-miss is
  still someone's guess at ours.

`AccountLookupWebhookController`:

- returns `200 {ok:true}` for everything once the secret is accepted, **including
  when processing throws**. A 5xx would make Telegram retry, converting one
  broken lookup into a repeating one. The failure goes to the log and the audit
  trail instead;
- claims the `update_id` through `LookupUpdateGuard` before doing any work. The
  claim is a **unique insert**, so two concurrent deliveries of the same retry
  cannot both win — a check-then-insert would leave that race open. A duplicate
  returns ok and sends nothing, which is what stops a retry producing a second
  reply;
- an update with no `update_id` is processed rather than dropped: it cannot be
  deduplicated, and dropping it would silently lose a real message;
- unsupported update types (edited messages, stickers, joins, channel posts) are
  ignored silently. They are not lookups and not failures.

No queue is involved. A lookup is a single read and a single send; adding a queue
would add infrastructure and a delivery-tracking problem without removing any.

## Outbound client

`LookupTelegramClient` — this bot's token only.

- **connect timeout** (default 3s) bounds "cannot reach Telegram";
- **request timeout** (default 6s) bounds "Telegram accepted the connection and
  went quiet". Levant Link's client set neither, and that second case held a
  PHP-FPM worker for the full 30-second default on every message;
- retries only transport-level trouble — a 429, a 5xx, or a dropped connection —
  never a Telegram error code, because resending a rejected request repeats the
  mistake. Bounded by `retry_attempts` (default 1 extra attempt);
- returns a structured `LookupSendResult` with `ok` / `uncertain` / `errorCode` /
  `attempts`. `uncertain` is its own state: the message may or may not have been
  delivered;
- logs the chat id, HTTP status, Telegram error code and attempt number. Never
  the token — exception **class names** only, because an exception message can
  quote the request URL, which carries the token. Error descriptions are
  truncated to 200 characters;
- never throws. An escaping exception would fail the webhook, and a failed
  webhook is a retry.

A retried dropped connection may duplicate a reply, and that is an accepted
trade: this bot only sends read-only replies, so the worst case is an employee
seeing the same card twice, against the alternative of not being answered. **A
bot with write side effects must not copy this policy.**

## Rate limiting

| Layer | Default | Where |
|---|---|---|
| per chat, per minute | 20 | `search.per_chat_per_minute` |
| endpoint, per minute per IP | 120 | `webhook.throttle_per_minute` |
| max results per search | 10 | `search.max_results` |
| max input length | 64 chars | `search.max_input_length` |
| pending selection lifetime | 300 s | `conversation.ttl_seconds` |
| dedup claim retention | 24 h | `webhook.update_retention_hours` |

A limited chat gets a friendly Arabic wait message. The rate-limit **audit** row
is written once per window rather than per blocked message, so a hammering chat
leaves one legible row instead of flooding the trail it is meant to make visible.

`telegram-lookup:prune` runs hourly and clears expired claims and selections.

## Audit and observability

Module `telegram-lookup`, written through the platform `AuditLogger` — not a
second audit store, which would drift and give two answers to "what happened".

| Action | Result |
|---|---|
| `lookup.attempt` | success |
| `lookup.succeeded` | success |
| `lookup.multiple_matches` | success |
| `lookup.not_found` | success |
| `lookup.denied` | denied |
| `lookup.rate_limited` | denied |
| `lookup.send_failed` | error |
| `lookup.duplicate_update` | success |
| `lookup.chat_link.set` / `.removed` | success |

Metadata is limited to: platform user id (as the audit actor), chat id, search
type, result count, selected account id, whether sensitive fields were included,
duration in ms, and a denial reason or Telegram error code. No Telegram payload,
no account field values, no permission names, no token or secret.

Structured logs carry the `update_id` for correlation and a shortened chat id
(`LookupAudit::safeChatId`) rather than the whole one.

## Admin pages

`/admin/telegram-lookup/users` — platform user, linked chat id, role,
active/disabled, both permission booleans, sensitive-view, the resolved scope
summary, and last successful lookup (read from the audit trail, not a duplicate
"last seen" column that could disagree with it). Link, change and remove all
delegate to the platform's existing `TelegramLinkService`, which owns the
uniqueness pre-check, the legacy-table mirror and the audit record.

Both mutations require **admin + fresh 2FA**: binding a chat to an employee
decides whose scope that chat speaks with. One chat id can never belong to two
users — enforced by the `users.telegram_chat_id` unique index, surfaced as
`409 telegram_id_taken`.

Chat ids appear only on this admin page, never in employee-facing UI.

`/admin/telegram-lookup/audit` — the trail above, filtered by action, result and
date, server-paginated. Rows are **projections the server chose**, so a field
added to an audit payload later cannot appear here by accident.

## Configuration

Set by the owner at deploy. `.env.example` is **not** updated: a repo hook
hard-blocks writes to `.env*`, which is why `starlink_intake`'s vars are
documented in its config header too. The authoritative list lives in
`app/Modules/TelegramAccountLookup/config/telegram_account_lookup.php`.

```
TELEGRAM_ACCOUNT_LOOKUP_BOT_TOKEN=
TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_SECRET=
TELEGRAM_ACCOUNT_LOOKUP_ENABLED=false
TELEGRAM_ACCOUNT_LOOKUP_CONNECT_TIMEOUT=3
TELEGRAM_ACCOUNT_LOOKUP_REQUEST_TIMEOUT=6
TELEGRAM_ACCOUNT_LOOKUP_RETRY_ATTEMPTS=1
TELEGRAM_ACCOUNT_LOOKUP_PER_CHAT_PER_MINUTE=20
TELEGRAM_ACCOUNT_LOOKUP_THROTTLE_PER_MINUTE=120
TELEGRAM_ACCOUNT_LOOKUP_MAX_RESULTS=10
TELEGRAM_ACCOUNT_LOOKUP_NAME_SEARCH=false
TELEGRAM_ACCOUNT_LOOKUP_CONVERSATION_TTL=300
```

`TELEGRAM_ACCOUNT_LOOKUP_WEBHOOK_URL` is deliberately absent: nothing in the
application calls `setWebhook`. Registering the webhook is a manual deploy step —
see `docs/project/OPERATIONS.md` § 2.

### The kill switch

`TELEGRAM_ACCOUNT_LOOKUP_ENABLED` defaults to **false**. While it is false the
webhook accepts the request, records nothing and answers nobody. Deploying the
code and turning the bot on are two separate acts.

Linked commercial plans take precedence for the lookup card's package label,
using the same read-only presentation as the account table. Only the plan name
is rendered, with no price, supplier baseline or provider SKU. For unlinked
accounts the existing package-first, synced-value fallback is unchanged.
