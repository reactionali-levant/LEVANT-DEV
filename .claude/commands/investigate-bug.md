---
description: Structured root-cause investigation for bugs across the platform / SPA / extension / bot
---

# Investigate Bug

You are investigating a bug. The goal is the **root cause**, not a patch over the symptom.

## Process

### Step 1: Reproduce understanding
- What is the expected behaviour?
- What is the actual behaviour?
- What surface is affected? (Backend / SPA / Mail extension / Report extension / Telegram bot / All)
- Can you reproduce it? If not, ask the user for steps before guessing.

### Step 2: Trace the data flow
Read the actual code at each step — do not infer.

**Backend:**
```
Route → Middleware → Controller → Form Request → Service → Model → DB
                                       ↓
                                   Audit log write
                                       ↓
                                   API Resource (response)
```

**SPA:**
```
Page → API client (resources/js/api/client.ts) → HTTP → Response → State → Render
```

**Extension (mail helper):**
```
Content script (extension/content.js) → background SW (extension/background.js) → fetch → backend
```

**Telegram bot:**
```
Telegram → webhook (telegram.secret middleware) → TelegramWebhookController → CodeRequestService → MailCodeService (IMAP) → reply
```

For each step note: input, transformation, output. The bug is at the step where expected and actual diverge.

### Step 3: Identify the break point
Pick exactly one and justify:
- **Data**: wrong query, missing relation, stale data
- **Contract mismatch**: backend returns X, frontend expects Y (or extension expects Z)
- **State**: stale `useState`, stale `chrome.storage.session`, race
- **Authorization**: middleware passed but service-layer check missing
- **Validation**: input not constrained or over-constrained
- **Concurrency**: race, lost update, double-decrement (e.g. token mint over the cap)
- **Caching**: `route:cache` or `config:cache` holding stale state

### Step 4: Verify the root cause
Before proposing a fix:
- Does the bug reproduce consistently with the suspected cause?
- Is the same pattern repeated elsewhere in the codebase? (`grep` for it)
- Is this the root cause or a symptom of something deeper?

### Step 5: Propose the fix
```
## Bug: [Description]

### Reproduction
[Exact steps]

### Root cause
[Precise explanation, citing file:line]

### Affected files
- [file:line] — [what's wrong]

### Proposed fix
[Exact change — minimal, targeted. Not a rewrite.]

### Why this fix and not [alternative]
[1–2 sentences on the trade-off]

### Regression risk
[What this fix could break + how to verify it doesn't]

### Same pattern elsewhere?
[Other places that may have the same bug, or "checked, none found"]

### Trust-sensitive?
[If yes: link to the relevant section of CLAUDE.md § 4]
```

## Rules
- Read the code. Do not guess.
- Fix the root, not the symptom. If asked to patch the symptom for now, say so explicitly and create a follow-up note.
- Minimal change. Don't refactor unrelated code.
- For trust-sensitive bugs, treat this as a security incident: write the failure-path test FIRST, then the fix.
- Don't say "fixed" until you've verified the fix changes the observed behaviour.
