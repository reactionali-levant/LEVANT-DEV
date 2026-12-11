---
description: Use this skill when touching auth (Sanctum cookie + bearer), 2FA enrolment / challenge / `2fa.fresh:15`, RBAC (`is_admin`, `EnsureAdmin` middleware), pairing code mint and exchange, extension token-ability gate, `users.telegram_chat_id` link / unlink, the Telegram webhook secret-token gate, the per-user Starlink-account allow-list (`user_starlink_accounts`), the `audit_events` write path, or any admin write that mutates user state (disable/enable, delete, reset password, reset 2FA, revoke all tokens, change role, change email, invite). Covers the failure paths each of these flows must defend against. Do NOT use for: general backend conventions (use `platform-laravel-backend`); HTTP contract surface (use `.claude/rules/api-contract.md`); content-script / manifest specifics (use `platform-chrome-extensions`); the Telegram bot's IMAP and reply formatting (use `platform-telegram-bot`).
---

# platform-trust-sensitive

## Scope

The flows where a regression has real-world consequences for employees and customer mailboxes:

- Sanctum auth (cookie-session for SPA + bearer with abilities for extension)
- 2FA enrolment, challenge, recovery codes, `2fa.fresh:15` gate
- RBAC (`is_admin`, `EnsureAdmin` middleware, layered policy checks)
- Pairing code mint and exchange
- Extension token-ability gate (`token.ability:module.starlink.code.request`)
- `users.telegram_chat_id` link / unlink
- Telegram webhook secret-token gate
- Per-user Starlink-account allow-list (`user_starlink_accounts`)
- `audit_events` writes
- Admin user lifecycle: disable/enable/delete/reset/invite/role-change/email-change

## Standing rules (always)

- Authorization layered: middleware **and** service-layer / policy check.
- Sensitive writes gated by `2fa.fresh:15` (15-minute fresh window).
- Sensitive fields out of `$fillable`. Set via service methods using `forceFill`.
- State changes audited through `AuditLogger`. Never raw `audit_events` inserts.
- Audit metadata never carries: passwords, tokens, OTPs, recovery codes, IMAP plaintext, 2FA TOTP secrets, the `manifest.key` PEM.
- Self-action refused where it's a foot-gun: self-disable, self-delete, self-role-change, self-2FA-reset, self-email-change-via-admin-endpoint.
- Disabled users (`disabled_at IS NOT NULL`) refused authorisation everywhere they shouldn't have it — including the Telegram bot lookup.
- Tests cover the happy path AND at least one rejection / failure path.

## Failure paths by area

### Auth (Sanctum)

| Failure | Defence |
|---|---|
| Cookie session hijacked over HTTP | `secure`, `httpOnly`, `sameSite` cookie attrs in production |
| Session fixation | `$request->session()->regenerate()` on login |
| Stale session attempts a sensitive write | `2fa.fresh:15` middleware |
| Bearer token leaked | Tokens scoped to `module.<name>.<ability>`; per-user cap enforced; revocable from the user-detail page |
| Token used after user disabled | `disabled_at` checked at the controller layer for protected reads |

### 2FA

| Failure | Defence |
|---|---|
| TOTP secret leaked from logs | Secrets stored hashed-or-encrypted; never logged; AuditLogger deny-list on `secret` keys |
| Recovery code reused | Hashed at rest, deletion-on-use |
| Brute-force TOTP | Per-user rate limit on the challenge endpoint |
| 2FA reset by attacker | `reset-2fa` endpoint requires fresh-2FA AND `cannot_self` |
| Stale 2FA verification used for sensitive write | `2fa.fresh:15` on every sensitive admin write |

### RBAC

| Failure | Defence |
|---|---|
| Admin demotes themselves accidentally | `cannot_self` on role-change in `UsersController::update` |
| A role confers an EXPLICIT_ONLY key | `decide()` never reads the role table for those keys; `PlatformRoleService` refuses them |
| A deny row is read as a grant | `hasExplicitPermission()` and every reader filter `effect = allow` |
| The last permission manager is disabled | `PermissionManagerGuard` in the disable transaction |
| Two admins overwrite one role's edit | optimistic `lock_version`, `409 role_version_conflict` |
| Employee promotes themselves via mass-assignment | `is_admin` and `role` NOT in `$fillable` |
| Privilege escalation via API | Middleware (`admin`) + service-layer check |
| Admin section visible to employees | `RequireAdmin` in SPA + `admin` middleware on all `/api/platform/admin/*` |

### Pairing

| Failure | Defence |
|---|---|
| Pairing code brute-forced | 5-minute TTL, hashed at rest, per-IP rate limit (10 / 5 min) |
| Pairing code replayed | One-time-use under DB row lock |
| User pairs unlimited devices | Per-user paired-token cap (5) |
| Generic error reveals which case hit | Single `invalid_pairing_code` response for all failure modes |
| Audit log misses failed exchanges | `AuditLogger::denied()` on every miss with sanitised IP/UA |

### Extension token-ability

| Failure | Defence |
|---|---|
| Token without ability calls module endpoint | `token.ability:module.starlink.code.request` middleware |
| Legacy token without ability still valid | Friendly `token_legacy` code; SPA tells user to re-pair |
| Expired token still accepted | `token.ability` middleware enforces TTL |

### Telegram link

| Failure | Defence |
|---|---|
| Two users linked to one chat ID | UNIQUE index on `users.telegram_chat_id` |
| Bot honours unlinked chat ID | Bot lookup goes through `users.telegram_chat_id` (single source of truth) |
| Disabled user's chat ID still authorises | `whereNull('disabled_at')` in `TelegramWebhookController` |
| Link without fresh-2FA | `2fa.fresh:15` on link/unlink endpoints |
| Audit row missing | `TelegramLinkService::link/unlink` writes through `AuditLogger` |
| Bridge table (legacy `telegram_users`) drifts from `users.telegram_chat_id` | `TelegramLinkService` keeps both in sync within a transaction |

### Per-user Starlink-account access (`user_starlink_accounts`)

| Failure | Defence |
|---|---|
| User queries a mailbox they shouldn't | `User::canAccessAccount` checked in `CodeRequestService` AND `ResetLinkController` |
| Domain-wide grant given accidentally via wildcard typo | `*@domain` rejected at validation; only explicit `@domain` form accepted |
| Wildcard with too-short prefix matches everything | Prefix must be ≥ 2 characters |
| Grant without fresh-2FA | `2fa.fresh:15` on grant / revoke endpoints |
| Audit row missing | `StarlinkAccountAccessService::grant/revoke` writes through `AuditLogger` |

### Telegram webhook

| Failure | Defence |
|---|---|
| Public POST to webhook | `telegram.secret` middleware verifies `X-Telegram-Bot-Api-Secret-Token` |
| Bot auto-creates a fake user for unknown chat ID | `TelegramWebhookController` REFUSES to insert into `users`; replies "unauthorized" with chat ID surfaced |
| Bot leaks codes / passwords in replies or logs | Reply formatter only uses safe statuses; `AuditLogger` deny-list on metadata |
| Bot accepts a chat ID linked to a disabled user | `whereNull('disabled_at')` on the user lookup |

### User deletion

| Failure | Defence |
|---|---|
| Admin deletes themselves | `cannot_self` |
| Active user deleted (no warning) | `must_disable_first` 422 |
| Tokens dangling after delete | `$user->tokens()->delete()` in the same transaction |
| Telegram link orphaned | `TelegramLinkService::unlink` called inside the delete transaction |
| Per-user Starlink grants orphaned | `UserStarlinkAccount::where('user_id', $id)->delete()` in the same transaction |
| Audit row written (with previous Telegram chat ID retained for forensics) | Audit metadata records `telegram_chat_id` of the deleted user |

## Common tasks

### Adding a new sensitive admin write
1. Plan via `/plan-feature`. List failure paths for each touched area.
2. Route in `routes/web.php` under `admin` middleware + `2fa.fresh:15`.
3. Service implements the change in a transaction.
4. Audit through `AuditLogger`.
5. Self-action refused where it's a foot-gun (`cannot_self`).
6. Tests:
   - Happy path
   - 401 unauthenticated
   - 403 not_admin (employee tries)
   - 403 2fa_fresh_required (stale session)
   - 422 cannot_self (if applicable)
   - `assertDatabaseHas('audit_events', ['action' => '...', 'result' => 'success'])`
   - No-secret-leak assertion (search the response and audit metadata for password / token / OTP / recovery / secret patterns)

### Adding a new audit action
- Action name: dot-separated, scoped (`platform.user.<verb>` or `<module>.<noun>.<verb>`).
- Stable across time. The admin UI filters on these strings.
- Document in `.claude/commands/audit-log-review.md` § Action names.

### Adding a new role / permission
Roles are records (`platform_roles`) and an administrator creates them from
`/admin/access` — no code change. A new PERMISSION is still a code change:
1. Plan it. Decide its tier: role-grantable, `PER_USER_GRANTABLE`, or
   `EXPLICIT_ONLY` (no role may ever confer it). Anything that writes money or
   rewrites history defaults to EXPLICIT_ONLY.
2. Add the constant to `PlatformPermissionService` and to `KNOWN` (and the tier
   list), and seed any role default in a migration.
3. Add an Arabic label, description and group to `PermissionCatalog::ENTRIES` —
   `PermissionPrecedenceTest` fails if a known key is unlabelled.
4. If `billing` must hold it, add it to `BILLING_ALLOWED` deliberately.
5. Check authorization with `allows()` in the service; never re-implement the
   precedence. Precedence and the access model: `docs/project/ARCHITECTURE.md` § 4.

## Gotchas

- **`$fillable` is the bypass surface.** Adding `is_admin` or `role` to `$fillable` means a crafted `update()` request can promote anyone. Keep them out.
- **`AuditLogger` deny-list lives in the logger, not the table.** Direct `audit_events` insert bypasses it. Always go through the service.
- **`Sanctum::actingAs($user)` in tests has empty abilities.** Pass `['*']` to allow ability-gated endpoints.
- **`2fa_verified_at` session key naming.** It's `2fa_verified_at` (with underscores). Tests need to write it explicitly.
- **`disabled_at` check missing on a single endpoint** = active vector. The bot lookup is one of these — the rest of the app respects `disabled_at` via middleware, the bot lookup is bespoke and must check explicitly.
- **`telegram_users` legacy table.** It exists but is no longer the source of truth — `users.telegram_chat_id` is. The link service keeps both in sync inside a transaction; a future cleanup migration drops the legacy table once production traffic confirms the new path.

## Related files

- `app/Platform/Audit/AuditLogger.php` — the only legitimate audit write path
- `app/Platform/Auth/Services/TelegramLinkService.php` — link / unlink with audit + duplicate guard
- `app/Platform/Auth/Services/TwoFactorService.php` — TOTP enrolment + challenge
- `app/Platform/Auth/Middleware/EnsureTwoFactorVerified.php` — `2fa.verified`
- `app/Platform/Auth/Middleware/EnsureFreshTwoFactor.php` — `2fa.fresh:15`
- `app/Platform/Auth/Middleware/EnsureAdmin.php` — `admin`
- `app/Platform/Tokens/Services/PairingService.php` — pairing code mint + exchange
- `app/Modules/StarlinkHelper/Services/StarlinkAccountAccessService.php` — per-user allow-list
- `app/Models/User.php` — sensitive fields out of `$fillable`; `canAccessAccount`, `isAdmin`, `isDisabled`
- `app/Modules/StarlinkHelper/Http/Controllers/TelegramWebhookController.php` — bot lookup with `disabled_at` check

## Out of scope (redirect)

- General backend conventions → `platform-laravel-backend`
- HTTP contract surface → `.claude/rules/api-contract.md` (cross-cutting) and `docs/contracts/` (per endpoint)
- Content-script / manifest specifics → `platform-chrome-extensions`
- Bot reply formatting and IMAP → `platform-telegram-bot`
