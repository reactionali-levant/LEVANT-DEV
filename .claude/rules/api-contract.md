---
description: API contract rules — the invariants every endpoint keeps, and where each endpoint's exact contract lives (docs/contracts/)
globs: ["app/**/*", "routes/**/*", "resources/js/api/**/*", "tests/Feature/**/*"]
---

# API contract rules

The HTTP API serves three audiences: the SPA (cookie-session), the Chrome extensions (bearer tokens with abilities), and the Telegram webhook (secret-token middleware). One contract; three transports.

**This file holds only what every endpoint keeps.** Each endpoint's exact
contract — request and response shapes, refusals, who may call it and what it
never says — lives in [`docs/contracts/`](../../docs/contracts/README.md), one
document per domain, and is not loaded into a session on its own. **Read the
document for the subsystem before you change its routes, the refusals its
services raise, or a client that calls it** (the SPA, an extension, a bot),
and update it in the same change:

| When the change touches… | Read first |
|---|---|
| an error `code`: its meaning, its HTTP status, or a new one | [`ERROR_CODES.md`](../../docs/contracts/ERROR_CODES.md) |
| roles, permissions, person-level overrides, account scope | [`PLATFORM_AUTH_ACCESS.md`](../../docs/contracts/PLATFORM_AUTH_ACCESS.md) |
| the account edit, `ameen_code`, the workbook row sync, reference data, master-data reads | [`ACCOUNTS_IMPORTS_MASTER_DATA.md`](../../docs/contracts/ACCOUNTS_IMPORTS_MASTER_DATA.md) |
| the Request Center: approvals and conversions, a trusted initiator's package, plan-change rows, supplier handoff and tasks; Operator, Supervisor and Sender administration | [`INTAKE_REQUEST_CENTER.md`](../../docs/contracts/INTAKE_REQUEST_CENTER.md) |
| the Extension's `/api/starlink/*`: device identity, billing reservations, the LEVANT panel, plan-change executions, provider sync, the operations log, the reset link | [`STARLINK_OPERATIONS_PROVIDER_SYNC.md`](../../docs/contracts/STARLINK_OPERATIONS_PROVIDER_SYNC.md) |
| the supplier ledger: capture, corrections, the billing cycle, the daily breakdown, settlement, the export, evidence | [`PROVIDER_BILLING.md`](../../docs/contracts/PROVIDER_BILLING.md) |
| the home dashboard, its drill-down and its files | [`DASHBOARD.md`](../../docs/contracts/DASHBOARD.md) |

The full map, by task and by route, is
[`docs/contracts/README.md`](../../docs/contracts/README.md). What the system
does and why is [`docs/project/`](../../docs/project/README.md). Current code
and tests outrank every one of these documents; where they disagree, the
document is what gets fixed.

## Route prefixes

| Prefix | Audience | Auth |
|---|---|---|
| `/api/platform/*` (in `routes/web.php`) | SPA (cookie-session) | Sanctum stateful + 2FA |
| `/api/platform/admin/*` | Admin SPA | + `admin` middleware |
| `/api/platform/pairing/exchange` (in `routes/api.php`) | Extension cold start | none — gated by short-lived hashed code |
| `/api/<module>/*` (e.g. `/api/starlink/*`) | Extension + Telegram + legacy | bearer token with module ability OR `telegram.secret` |
| `/healthz` | Probes | none |

The pairing exchange leg is the only `routes/api.php` route the SPA-extension flow uses, and only because it must be reachable from `chrome-extension://` origin without session cookies.

## HTTP semantics
- `GET` — read, no side effects.
- `POST` — create / action.
- `PATCH` — partial update.
- `PUT` — replace a complete assignment/resource representation.
- `DELETE` — remove.
- Status codes used semantically. Never `200 { success: false }`.

## Standard error envelope

```json
{
  "code": "machine_readable",
  "message": "Arabic human-readable",
  "errors": { "field": ["…"] }
}
```

The framework's own refusals on `/api/*` carry the same envelope, in Arabic:
`ApiErrorEnvelope` (registered in `bootstrap/app.php`) answers an expired
session `unauthenticated`, a failed `validate()` `validation_error` (with
`errors`, worded by `lang/ar/validation.php`), a throttle `rate_limited` (with
`Retry-After`), an unknown route or record `not_found` (never a model class
name), a wrong verb `method_not_allowed`, an expired CSRF token
`csrf_token_mismatch`, and — outside debug — any unexpected failure
`internal_error`. A controller's own `{code, message}` is never rewritten. The
SPA shows a server `message` only when it is written in Arabic; anything else
is worded by its status, and the code stays on the error for diagnosis.

Some endpoints additionally return their own status field for the SPA to branch on (e.g. the code-fetch path uses `status: 'found' | 'not_found' | 'auth_error' | …`). That's a per-endpoint shape, not a replacement for HTTP status.

## Cross-cutting invariants

Every endpoint keeps these, whatever its domain document adds.

- **The envelope and its codes are stable.** A refusal is the envelope above,
  under an HTTP status that means what it says; clients branch on the status
  and `code`, never on `message`. A shipped code keeps its meaning and its
  status on every surface that answers it. Add a code only when no existing one
  fits, and register it in
  [`ERROR_CODES.md`](../../docs/contracts/ERROR_CODES.md).
- **What a person reads is Arabic, and never a raw backend value.** A
  `message` is written for an employee, in Arabic. The SPA shows a server
  `message` only when it is Arabic prose; a `code`, a code-shaped `message` or
  a framework English default never reaches the screen — the failure is worded
  by its code, or else by its kind (`describeError()` in
  `resources/js/api/errors.ts`, behind `friendlyMessage()`). No form falls
  back to printing the code.
- **An unknown outcome is not a failure.** No response, a timeout or a 5xx can
  follow a write that committed or a provider call that went out. Neither the
  copy nor the client may claim that nothing was saved, or retry blind: re-read
  the state first, or replay the SAME idempotency key or id the contract
  defines. Only a refusal that KNOWS nothing changed says so.
- **Authentication is not authorization.** A session, a token's ability, the
  `admin` middleware or `2fa.fresh:15` admit a caller to a route; the service
  decides, on the named permission and the resource's scope, on every write —
  and again under the row lock where the state can move. A `can_*` flag in a
  response is a hint for drawing a button; the write asks again.
- **Privacy is a server-side projection.** What a reader may not see is not
  sent — omitted, nulled or `values_hidden` exactly as the domain contract says
  — and never merely hidden by React. Where a contract collapses "does not
  exist" and "not yours" into one answer, every path gives that answer
  identically, so a reference cannot be probed for.
- **What the server decides, a client does not say.** Where a contract lists
  server-derived keys, a client sending one is refused by name
  (`validation_error`), never silently ignored; a new endpoint that owns such a
  decision does the same.
- **A refusal is whole.** A refused request changes nothing, and a per-row
  surface applies a row completely or refuses it by name — never half of it.

## Authorization documentation

Every endpoint definition states explicitly:
- Required auth state (anonymous / cookie-session / bearer-with-ability / telegram-secret).
- The policy check (e.g., "user is admin", "user.canAccessAccount(email)").

## Idempotency

State-changing endpoints that the extension may retry on flaky networks should accept `Idempotency-Key`. Mandatory for the pairing exchange leg.

## Backend rules
- Every write endpoint has a Form Request — no raw `$request->all()` feeding into a mutation.
- Every response goes through an API Resource — never raw model instances.
- Authorization checked in the service / policy layer, not only at middleware.
- Error envelope produced by a single mapping point (the central exception handler) — never echoed by individual controllers.

## Frontend (SPA) rules
- All HTTP goes through `resources/js/api/client.ts` (CSRF, base URL, error normalisation).
- Branch on `error.response.status` + `error.response.data.code`, never on `error.message`.
- Map known codes to friendly Arabic via `friendlyMessage(err, ar.<key>)`.

## When the contract changes
1. Update the contract surface (route file + Resource + test).
2. Update the endpoint's domain document under `docs/contracts/` in the same change (the map: `docs/contracts/README.md`), and register a new error code in `docs/contracts/ERROR_CODES.md`.
3. Update the SPA's API client / error mapping in lockstep.
4. Run `/api-contract-review` agent on the diff.
