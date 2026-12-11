---
description: Security baseline — every change is held to these
globs: ["**/*"]
---

# Security baseline

Always-on. For trust-sensitive flows (auth, 2FA, RBAC, pairing, audit, Telegram-link, extension auth) the additional rules in `.claude/skills/platform-trust-sensitive/SKILL.md` apply.

## Backend
- ALWAYS validate user input at the boundary (Form Request / FormRequest-like). Never trust raw `$request->all()`.
- ALWAYS check authorization at the **service / policy** layer, not only at middleware.
- ALWAYS use parameterised queries / Eloquent — never concatenate user input into SQL.
- NEVER mass-assign sensitive fields: `is_admin`, `role`, `disabled_at`, `password_set_at`, `last_login_at`, `email_verified_at`, `telegram_chat_id`, `allowed_aliases`. Set them via services with `forceFill`.
- NEVER expose internal IDs, framework artifacts, stack traces, or SQL errors in production responses.
- NEVER store secrets in code — environment variables only.
- ALWAYS rate-limit: auth, OTP-equivalents, code-request, password-reset endpoints.
- ALWAYS write `audit_events` rows for trust-relevant state transitions (see `platform-trust-sensitive`).

## Frontend (SPA)
- NEVER store auth tokens client-side — Sanctum cookies are httpOnly + secure + samesite.
- NEVER trust client-side state for authorization — the server is authoritative.
- NEVER inject untrusted HTML into the DOM. Build UI through React's escaping default; do not bypass it for user-supplied content.
- ALWAYS handle the failure path of every API call. Map known status codes to friendly Arabic messages (see `friendlyMessage` in `resources/js/api/client.ts`).
- ALWAYS use logical RTL edges in CSS — see `platform-rtl-arabic`.

## Chrome extensions
- NEVER store the Sanctum bearer token outside `chrome.storage.local` of the extension's own context.
- NEVER expose the token to a content script or page DOM.
- NEVER use `<all_urls>` host permissions. Only the narrowest paths needed (`/auth/*`, `/account/*`).
- NEVER auto-fill or auto-submit forms with side effects. The extension surfaces UI; the user clicks Submit.
- ALWAYS validate the message origin in the background service worker (`isAllowedTabUrl`).
- ALWAYS pin `manifest.key` for the mail helper. Regenerating breaks every paired extension.

## Telegram bot
- ALWAYS gate the webhook with `X-Telegram-Bot-Api-Secret-Token` middleware (`telegram.secret`).
- ALWAYS resolve user identity from `users.telegram_chat_id` (unique). NEVER auto-create users.
- ALWAYS rate-limit the bot path per chat ID.
- NEVER include OTPs, full passwords, or recovery codes in any bot reply or log line.

## Logging
- Structured logs only. JSON output via Laravel's stack channel.
- NEVER log: passwords, tokens, OTP raw values, IMAP plaintext, recovery codes, 2FA TOTP secrets, the `manifest.key` private PEM.
- Audit metadata gets the same treatment — `AuditLogger` already deny-lists those keys; don't bypass it.

## Files
- NEVER read, write, or commit `.env` files (a hook blocks this).
- NEVER write to `*.pem` files (a hook blocks this — extension signing keys live OUTSIDE the repo).
- NEVER commit anything under `storage/app/private/extensions/` (already gitignored — the ZIPs are build artifacts).

## Secrets
- Production secrets live in environment variables, not in the repo.
- Local dev secrets in a personal `.env` (git-ignored).
- Rotating a secret is a normal operation. Code must not assume any specific secret value.

## Dependencies
- Don't add a dependency to do something the standard library or framework handles.
- Pin versions in production lockfiles (composer.lock, package-lock.json).
- Justify new top-level dependencies in the PR description — what existing tool can't do this?
