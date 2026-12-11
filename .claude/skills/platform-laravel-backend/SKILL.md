---
description: Use this skill when touching backend PHP — specifically controllers in `app/Platform/*` and `app/Modules/*`, services, Form Requests, API Resources / shaped JSON responses, Eloquent models, custom exceptions, policies, middleware (`auth`, `2fa.verified`, `2fa.fresh`, `admin`, `token.ability`, `telegram.secret`), migrations in `database/migrations/`, seeders, factories, or PHPUnit / Pest tests in `tests/`. Also use when wiring rate limiters in `AppServiceProvider`, debugging Eloquent queries, N+1 issues, the `audit_events` write path, or `route:cache` compatibility. Do NOT use for the HTTP contract surface itself — endpoint shape, error codes, versioning (use `.claude/rules/api-contract.md`); trust-sensitive flows — auth / 2FA / RBAC / pairing / Telegram-link / extension auth (use `platform-trust-sensitive`); the SPA (use `platform-react-spa`); Chrome extension code (use `platform-chrome-extensions`); Telegram webhook semantics (use `platform-telegram-bot`).
---

# platform-laravel-backend

## Scope

Everything inside `app/Platform/*`, `app/Modules/<Name>/*`, `routes/*.php`, `database/migrations/`, `database/seeders/`, `tests/Feature/`, `tests/Unit/` that isn't already owned by a more specific sibling skill. Default home for backend tasks. New endpoint, new service method, new test → here.

## Key conventions

### Module split
- `app/Platform/*` is generic infrastructure (auth, RBAC, audit, tokens, admin, web, console).
- `app/Modules/<Name>/*` is per-tool product code, mounted at `/api/<key>/*` and `/tools/<key>/*` via `ModuleRegistry`.
- Resist drifting tool-specific code into `Platform`. New tool → new module.

### Routes
- `routes/web.php` carries `/api/platform/*` (cookie-session) plus the SPA shell catch-all.
- `routes/api.php` carries the pairing exchange leg only — that's the one route the extension reaches without cookies.
- Per-module routes live in `app/Modules/<Name>/routes/web.php` (mounted at `/tools/<key>/*`) and `app/Modules/<Name>/routes/api.php` (mounted at `/api/<key>/*`).
- **No closure-based route handlers.** `RouteCacheCompatibilityTest` enforces this. Always class-based.

### Sensitive write gating
The middleware `2fa.fresh:15` requires the session's `2fa_verified_at` to be within the last 15 minutes. Routes that need it:
- Disable / enable / delete user
- Reset password / 2FA, revoke all tokens
- Invite user, link/unlink Telegram, grant/revoke Starlink-account
- Pairing start (mints a future bearer-token grant)
- Self password change, extension-token revoke, 2FA disable / regenerate-recovery
- All admin Extension CRUD writes

### Controllers
Thin. Inject services. Validate via Form Request or `$request->validate()`. Return JSON / Resources. Audit through `AuditLogger`.

```php
public function destroy(Request $request, int $id): JsonResponse
{
    $actor = $request->user();
    $user  = User::find($id);
    if (!$user) {
        return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
    }
    if ($user->id === $actor->id) {
        return $this->json('cannot_self', 422, __('platform.admin.cannot_self'));
    }
    if ($user->disabled_at === null) {
        return $this->json('must_disable_first', 422, __('platform.admin.delete_must_disable'));
    }

    $email = $user->email;
    DB::transaction(function () use ($user, $actor): void {
        $user->tokens()->delete();
        if ($user->telegram_chat_id !== null) {
            $this->telegramLinks->unlink($actor, $user);
        }
        UserStarlinkAccount::where('user_id', $user->id)->delete();
        $user->delete();
    });

    $this->audit->success('platform', 'user.deleted', $actor, [
        'target_user_id' => $id,
        'target_email'   => $email,
    ]);

    return response()->json(['ok' => true]);
}
```

### Services
One service per concern. Wrap multi-step writes in `DB::transaction`. Throw typed exceptions for known failures. Examples in the codebase:
- `App\Platform\Auth\Services\TelegramLinkService` — link / unlink with audit + duplicate guard
- `App\Platform\Auth\Services\TwoFactorService` — TOTP enrolment, challenge, recovery
- `App\Platform\Tokens\Services\PairingService` — pairing code mint + exchange
- `App\Modules\StarlinkHelper\Services\StarlinkAccountAccessService` — per-user allow-list
- `App\Modules\StarlinkHelper\Services\MailCodeService` — IMAP fetch
- `App\Modules\StarlinkHelper\Services\PasswordResetMailService` — IMAP for reset link

### Form Requests
Used for non-trivial validation. Inline `$request->validate([...])` is acceptable for simple endpoints.
- `authorize()` returns coarse yes/no — resource-level checks live in the service.
- Arabic error messages where they reach the user directly.

### API Resources / shaped JSON
Most admin endpoints return shaped JSON via a private `shape()` method on the controller. Resources are used when the shape is reused across endpoints. Either way:
- No raw model returned.
- No internal columns leaked (`password`, `remember_token`).
- No trust-sensitive fields leaked unless the caller is authorised for that resource.

### Sensitive fields out of `$fillable`
Never mass-assignable. Set via service methods using `forceFill`:
- `is_admin`, `role`
- `disabled_at`, `password_set_at`, `last_login_at`
- `email_verified_at`
- `telegram_chat_id`, `telegram_linked_at`, `telegram_linked_by_user_id`
- `allowed_aliases` (legacy)

### Audit log
- Write through `AuditLogger::success()` / `denied()` / `failure()` — never raw `audit_events` insert.
- Action names: dot-separated, scoped (`platform.user.invited`, `starlink.account_access.granted`).
- Metadata: target ids + relevant context. NEVER passwords, tokens, OTPs, recovery codes, IMAP plaintext, 2FA secrets — the deny-list enforces this; don't bypass.

### Migrations
- Date-prefixed filenames matching the existing pattern.
- New columns on existing tables: nullable or with defaults.
- Indexes on every column used in `WHERE` or `ORDER BY`.
- Foreign keys explicit (`->constrained()->cascadeOnDelete()` or `restrictOnDelete()`).
- Working `down()` or document rollback in the commit body.

### Testing
- PHPUnit + Pest are both available; PHPUnit is dominant.
- `RefreshDatabase` for feature tests. SQLite in-memory.
- `Sanctum::actingAs($user, ['*'])` — note `['*']`. Sanctum's default abilities is `[]`; without `['*']` the bearer-token-ability checks fail.
- `Mockery` for IMAP / Telegram / external boundaries.
- For trust-sensitive endpoints, write the failure-path test BEFORE the implementation.
- Minimum per new endpoint: one happy-path, one auth-failure, one validation-failure.

## Common tasks

### Adding a new admin write endpoint
1. Decide if it's `Platform` or a module. New tool-specific concept → module.
2. Add the route in the right file with the right middleware stack (auth + 2fa.verified + admin + 2fa.fresh:15 if sensitive).
3. Add a controller method (thin), inject the service.
4. Validate input via Form Request or `$request->validate()`.
5. Service implements the change in a transaction; writes audit.
6. Return shaped JSON via a private `shape()` or a Resource.
7. Tests: happy path, auth failure (employee can't), self-action refused (if applicable), `assertDatabaseHas('audit_events', [...])`.

### Adding a new module
1. Create `app/Modules/<Name>/` with `Manifest.php`, `ModuleServiceProvider.php`, `routes/web.php`, `routes/api.php`.
2. Register the provider in `bootstrap/providers.php`.
3. The `ModuleRegistry` discovers the manifest at boot and mounts routes.
4. Module migrations go in `app/Modules/<Name>/Database/migrations/` — automatically loaded by the registry.
5. Per-module config in `app/Modules/<Name>/config/<key>.php`, merged via the service provider.

### Adding a migration
- Filename prefix: `YYYY_MM_DD_NNNNNN_<description>.php`.
- New column on existing table: nullable or with default. Index every queried column.
- FKs explicit. Working `down()`.

## Gotchas

- **`env()` outside `config/`** returns null in production (config is cached). Always read via `config('...')`.
- **Sanctum default abilities is `[]`.** `Sanctum::actingAs($user)` in tests fails token-ability gates unless you pass `['*']`.
- **`Resource::toArray` already wraps in `data`.** Don't double-wrap.
- **Sensitive fields in `$fillable`** are a critical bug — a crafted request can override a state-machine gate.
- **Closure-based routes** break `route:cache` and fail `RouteCacheCompatibilityTest`. Always class-based handlers.
- **`AuditLogger` deny-list** lives inside the logger, not the table. Direct `audit_events` insert bypasses it. Don't.
- **`2fa.fresh:15` middleware** reads `session('2fa_verified_at')`. Tests must `$this->withSession(['2fa_verified_at' => time()])` to pass it; older timestamp tests the failure path.

## Related files

- `app/Platform/Audit/AuditLogger.php` — the only legitimate audit write path
- `app/Platform/Auth/Services/` — authentication-shaped services (TelegramLink, TwoFactor)
- `app/Platform/Tokens/Services/PairingService.php` — pairing code mint + exchange
- `app/Platform/Admin/UsersController.php` — reference implementation of the controller pattern
- `app/Platform/Modules/ModuleRegistry.php` — module mount mechanism
- `routes/web.php` — `/api/platform/*` routes + SPA catch-all
- `routes/api.php` — pairing exchange + legacy redirects
- `app/Modules/StarlinkHelper/` — the canonical module example
- `tests/Feature/Admin/` — admin endpoint tests
- `tests/Feature/RouteCacheCompatibilityTest.php` — closure detector

## Out of scope (redirect)

- HTTP contract surface (envelope, codes, versioning) → `.claude/rules/api-contract.md`; each endpoint's contract and the code registry → `docs/contracts/`
- Trust-sensitive areas (auth, 2FA, RBAC, pairing, Telegram-link, extension auth) → `platform-trust-sensitive`
- SPA / React → `platform-react-spa`
- Chrome extension code → `platform-chrome-extensions`
- Telegram webhook semantics → `platform-telegram-bot`
