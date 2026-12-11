---
description: Laravel conventions for this project
globs: ["app/**/*.php", "routes/**/*.php", "config/**/*.php", "database/**/*.php", "tests/**/*.php"]
---

# Laravel conventions

These rules complement — they do not replace — `.claude/rules/api-contract.md` and `.claude/skills/platform-laravel-backend/SKILL.md`. When they disagree with those, those win.

## 1. Module split

```
app/Platform/*    — generic platform (auth, RBAC, audit, tokens, admin, web, console)
app/Modules/*     — per-tool product code, mounted by ModuleRegistry
```

Today: one module (`StarlinkHelper`) plus three browser extensions. New tools land as new modules under `app/Modules/<Name>/`. Resist drifting tool-specific code into `Platform`.

## 2. Routes

| File | Purpose |
|---|---|
| `routes/web.php` | SPA + cookie-session API (`/api/platform/*`), SPA shell catch-all (`/{any?}`) |
| `routes/api.php` | Pairing exchange + legacy v1 redirects |
| `app/Modules/<Name>/routes/web.php` | Per-module web routes (mounted at `/tools/<key>/*`) |
| `app/Modules/<Name>/routes/api.php` | Per-module API routes (mounted at `/api/<key>/*`) |

Sensitive write paths require `2fa.fresh:15`. Read paths use `auth + 2fa.verified` (+ `admin` if admin-scoped).

Routes must be `route:cache`-compatible — no closure-based handlers. `RouteCacheCompatibilityTest` catches violations.

## 3. Controllers

Thin. Inject services. Accept Form Requests. Return JSON / Resources. Example:

```php
public function linkTelegram(Request $request, int $id): JsonResponse
{
    $actor = $request->user();
    $user  = User::find($id);
    if (!$user) {
        return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
    }
    $data = $request->validate(['telegram_chat_id' => ['required', 'string', 'max:32']]);
    try {
        $user = $this->telegramLinks->link($actor, $user, $data['telegram_chat_id']);
    } catch (InvalidArgumentException $e) {
        return $this->json($e->getMessage(), 422, __("platform.admin.{$e->getMessage()}"));
    }
    return response()->json(['user' => $this->shape($user)]);
}
```

- Inject services via constructor.
- No `$request->all()` — `$request->validate()` or explicit Form Request only.
- No inline `DB::transaction` — that belongs in the service.
- Audit writes through `AuditLogger` (see `app/Platform/Audit/`).

## 4. Services

One service per concern: `TelegramLinkService`, `PairingService`, `TwoFactorService`, `StarlinkAccountAccessService`, `MailCodeService`, etc.

Rules:
- Business logic, multi-step workflows, side effects live here.
- Wrap multi-step mutations in `DB::transaction(fn () => …)`.
- Throw typed exceptions for known failures; let the central handler map them.
- Audit row written on every state transition.

## 5. Form Requests / validation

Every write endpoint validates input. Either a dedicated `FormRequest` (preferred for non-trivial endpoints) or `$request->validate([...])` inline (acceptable for the simple ones).

- Arabic error messages — surfaced directly when no `code` branch applies.
- `authorize()` returns the coarse yes/no. Resource-level authorization belongs in the service.

## 6. Audit log (`audit_events`)

- Module string + dot-separated action (`platform.user.invited`, `starlink.account_access.granted`, `pairing.completed`).
- Result: `success` / `failure` / `denied`.
- Metadata: NEVER passwords, tokens, OTPs, recovery codes, IMAP plaintext, 2FA secrets. The `AuditLogger` deny-list enforces this — don't bypass.
- Write through `AuditLogger::success()` / `denied()` / `failure()`. Never insert directly.

## 7. Sensitive fields

These columns are NOT in `$fillable`. Set via service methods using `forceFill`:
- `is_admin`, `role`
- `disabled_at`, `password_set_at`, `last_login_at`
- `email_verified_at`
- `telegram_chat_id`, `telegram_linked_at`, `telegram_linked_by_user_id`
- `allowed_aliases` (legacy)

## 8. Migrations

- Date-prefixed filenames matching the existing pattern.
- New columns on existing tables: nullable or with defaults.
- Indexes on every column used in `WHERE` or `ORDER BY`.
- Foreign keys explicit (`->constrained()->cascadeOnDelete()` or `restrictOnDelete()` — pick deliberately).
- Working `down()` or document rollback in the PR.

## 9. Testing

- PHPUnit + Pest are both used; PHPUnit is the dominant style here.
- Feature tests cover HTTP. Unit tests cover pure logic.
- `RefreshDatabase` for feature tests. SQLite in-memory.
- `Sanctum::actingAs($user, ['*'])` for authenticated tests — note the `['*']` — Sanctum default abilities is `[]`.
- `Mockery` for mailbox / IMAP / Telegram / external boundaries.
- For trust-sensitive endpoints, the test is written **before** the implementation.

## 10. Anti-patterns to refuse
- Business logic in a controller.
- Raw `$request->all()` feeding into a mutation.
- Raw model instance returned from a controller for an admin endpoint.
- Closure-based routes (breaks `route:cache`).
- New endpoint without auth middleware.
- Sensitive field in `$fillable`.
- Migration with no `down()` and no rollback note.
- New module bypassing `ModuleRegistry`.
- Direct `audit_events` insert (skips deny-list).
- `env()` outside `config/*.php`.
