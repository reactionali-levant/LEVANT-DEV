---
description: Manual + automated QA pass before saying a non-trivial change is done
---

# QA Check

Run after a non-trivial change, before saying "done". The goal is to catch what your tests don't.

## Phase 1: Self-review the diff
- [ ] Read your own diff line by line. Does each line have a reason?
- [ ] No `console.log`, `console.warn`, `console.error`, `debugger;` left over from debugging
- [ ] No `dd()`, `dump()`, `var_dump()`
- [ ] No commented-out code blocks
- [ ] No hard-coded secrets, URLs, or IDs
- [ ] No `env()` outside `config/*.php`
- [ ] No new dependencies you didn't justify
- [ ] No drive-by edits to files unrelated to the task

## Phase 2: Run the things that exist

```bash
# Backend
vendor/bin/phpunit --no-coverage

# SPA
npm run build       # tsc -b && vite build

# Route cache compatibility (closure detection)
php artisan route:cache && php artisan route:clear

# If you touched a migration:
php artisan migrate:status

# If you touched the extension:
node -c extension/content.js && node -c extension/background.js
```

Report the actual output. Do not invent test results.

## Phase 3: Walk the user flow (SPA)

For SPA changes:
- [ ] Initial render: what does the user see first?
- [ ] Loading state: appears and disappears correctly?
- [ ] Empty state: what does an empty list look like?
- [ ] Error state: what happens when the API returns 4xx / 5xx?
- [ ] Success state: what's shown after a successful action?
- [ ] RTL: text right-aligned, icons handled with logical edges?
- [ ] No infinite spinner if the call fails
- [ ] No raw English error messages reaching the user (everything mapped via `friendlyMessage`)

## Phase 4: Walk the API flow (backend)

For each new / modified endpoint:
- [ ] Happy path: correct status, correct shape
- [ ] Unauthenticated: 401 `unauthenticated`
- [ ] Wrong role: 403 `not_admin` / `forbidden`
- [ ] Stale 2FA on a sensitive write: 403 `2fa_fresh_required`
- [ ] Validation failure: 422 `validation_error` with field-level details
- [ ] Self-action where refused: 422 `cannot_self`
- [ ] State conflict: 409 `state_conflict`
- [ ] Audit row written for state changes (visible in `audit_events`)
- [ ] No secrets in the response body

## Phase 5: Trust-sensitive verification (if applicable)

If the change touched any item in `CLAUDE.md` § 4:
- [ ] Walked through every failure path listed in `.claude/skills/platform-trust-sensitive/SKILL.md`
- [ ] `audit_events` deny-list still effective (no password / token / OTP / recovery / 2FA secret in metadata)
- [ ] Authorisation enforced at the service layer, not just middleware
- [ ] No new way to bypass 2FA-fresh, RBAC, ownership

## Phase 6: Extension regression (if applicable)

For extension changes:
- [ ] `manifest.json` version bumped
- [ ] `manifest.key` unchanged (mail helper)
- [ ] No `<all_urls>` host permissions added
- [ ] `node -c` syntax-checks cleanly
- [ ] If shipping: `php artisan platform:build-extension-release --force` (or `--key=levant-report-helper`) after merge

## Output

```
## QA Report

### Diff self-review: [Pass / Issues found]
[Issues, if any]

### Tooling
- PHPUnit: [Pass / Fail / Not run] — [counts]
- npm run build: [Pass / Fail / Not run]
- route:cache: [Pass / Fail]

### Manual walkthrough
[Summary per affected flow]

### Trust checks (if applicable)
[Each failure path: defended / not defended]

### Extension (if applicable)
[Manifest version, lint, ZIP rebuild status]

### Verdict: [Done | Needs fixes | Blocked]
```

## Rule
Do not claim "QA passed" if you didn't actually run the tools and walk the flow. "Tests would pass" is not the same as running them.
