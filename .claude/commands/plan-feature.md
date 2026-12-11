---
description: Convert a feature idea into a structured implementation plan. Use only for changes that match the "full disciplined flow" in CLAUDE.md § 5.
---

# Plan Feature

Use this command **only** when the change qualifies for the full disciplined flow per `CLAUDE.md` § 5 (trust-sensitive, schema-changing, > 3 files, new module / endpoint, dependency-adding, contract-changing).

For lightweight changes, **don't use this command** — make the change and run `/qa-check` if non-trivial.

You are planning a feature. **Do not write code yet.** Produce a plan and wait for approval.

## Required reading first
- `CLAUDE.md` (full)
- `.claude/rules/laravel-api.md` (if backend-side)
- `.claude/rules/react-vite.md` (if SPA-side)
- `.claude/rules/chrome-extension.md` (if extension-side)
- `.claude/skills/platform-trust-sensitive/SKILL.md` (if touching auth / RBAC / audit / pairing / Telegram-link / extension auth)

## Process

### Step 1: Restate the request
Restate in your own words. List anything ambiguous and ask the user before continuing.

### Step 2: Surface scope
Which surfaces does this touch?
- Backend (Platform / Module / both)
- SPA
- Mail helper extension
- Levant report extension
- Telegram bot path
- Database schema

### Step 3: Trust impact
Walk the trust map (CLAUDE.md § 4). For each item touched, list the failure paths the implementation must defend against.

### Step 4: Impact analysis
List every file, model, endpoint, route, page, component, migration, test you expect to touch. Honest count — if it's > 5 files the feature might need to be split.

### Step 5: Plan output

```
## Feature: [Name]

### Why
[1–2 sentences on the problem]

### What (user perspective)
[Step-by-step user experience]

### Surfaces touched
[Backend / SPA / Mail extension / Report extension / Telegram bot / Schema]

### Trust-sensitive areas touched
[List from CLAUDE.md § 4, or "None"]

### API contract (if backend or both)
For each new / changed endpoint:
- Method + path: `POST /api/platform/...`
- File: `routes/web.php` or `app/Modules/<x>/routes/api.php`
- Middleware stack: `auth, 2fa.verified, [2fa.fresh:15], [admin]`
- Resource-level check: [policy / service guard]
- Request body: [...]
- Success response: [...]
- Error responses: [...]
- Side effects (state changes, audit writes, token mints): [...]
- Rate limit: [...]

### Backend changes (if applicable)
- Migration: [tables / columns / indexes / FKs]
- Model: [new / modified, sensitive fields out of $fillable]
- Service: [where the logic lives]
- Controller: [thin]
- Form Request: [validation]
- Resource: [response shape]
- Audit actions: [list]
- Tests: [happy path + failure paths]

### Frontend changes (if applicable)
- Page / component: [...]
- API client function in `auth.ts`: [...]
- i18n strings: [list]
- Loading / empty / error states: [...]
- Routing: [...]

### Extension changes (if applicable)
- Mail helper / report helper / both
- Manifest version bump: [from x.y.z to x.y.z]
- Background SW handler: [...]
- Content script: [...]
- Storage / messaging: [...]

### Failure paths to defend against
1. [Failure mode] → [How the implementation handles it]
2. ...

### Tests / verification plan
- [Automated test or manual verification step]

### Risks
1. [Risk + mitigation]

### Out of scope (explicit boundary)
- [Things deliberately NOT in this PR]

### Server steps after merge
- [Any non-default deploy step — run migration, rebuild ZIP, etc.]
```

### Step 6: Wait
Present the plan. Ask for approval. **Do not start coding until the user approves.**

If the plan turns out wrong mid-implementation, stop and revise the plan, don't improvise.
