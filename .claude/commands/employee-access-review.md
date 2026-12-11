---
description: Focused trust audit when changing how an employee can access platform / Starlink / Telegram surfaces
---

# Employee Access Review

Use this when a change affects how an employee gains, loses, or expresses access:
- Login / 2FA / RBAC (`is_admin`)
- Pairing / extension token issuance
- `users.telegram_chat_id` link or unlink
- Starlink-account access list (`user_starlink_accounts`)
- Disable / enable / delete user
- Reset password / reset 2FA / revoke all tokens

This is **not** the general code-review command. It's the focused trust audit for changes where a regression has real-world security consequences.

## Process

### Step 1 — Identify the area
State which items above the change touches. If the answer is "none", use `/qa-check` instead.

### Step 2 — Re-read the discipline
Open `.claude/skills/platform-trust-sensitive/SKILL.md` and re-read the section for each touched area, even if you read it earlier in the session.

### Step 3 — List failure paths
For each touched area, list failure paths the implementation must defend against. Sample:

```
Area: Telegram link
Failure paths:
1. Two users linked to the same chat ID (data corruption)
2. Bot honours a chat ID that's been unlinked (lingering access)
3. Disabled user's chat ID still authorises (unrevoked access)
4. Link operation succeeds without 2FA-fresh (sensitive write bypass)
5. Audit row missing on link/unlink (no forensic trail)
6. Bridge table (legacy telegram_users) drifts from users.telegram_chat_id (split-brain)
```

### Step 4 — Walk each failure path against the diff
For each failure path:
- Where in the diff (or surrounding code) is it defended?
- Cite the file and line.
- Note the mechanism (unique index, transaction, policy check, fresh-2FA gate, audit write, etc.).
- If undefended → mark as **blocker**.

### Step 5 — Run the security-review agent
Invoke the `security-review` agent on the diff. Treat its output as a second opinion, not a replacement for your walk.

### Step 6 — Standard checklist (none of these are optional)

- [ ] Authorisation checked at the **service / policy** layer in addition to middleware
- [ ] Sensitive writes gated by `2fa.fresh:15`
- [ ] Multi-step state changes wrapped in a `DB::transaction`
- [ ] Sensitive fields (`is_admin`, `role`, `disabled_at`, `email_verified_at`, `telegram_chat_id`, `allowed_aliases`) NOT in `$fillable`
- [ ] State transitions go through service methods, not raw `$user->is_admin = true; save()`
- [ ] `audit_events` row written for every state transition (success AND denial)
- [ ] No secrets in audit metadata — passwords, tokens, OTPs, recovery codes, IMAP plaintext, 2FA secrets
- [ ] Self-action refused where it's a foot-gun: `cannot_self` for self-disable, self-delete, self-role-change, self-2FA-reset, self-email-change
- [ ] Disabled users (`disabled_at IS NOT NULL`) refused authorisation everywhere they shouldn't have it
- [ ] Bot path enforces `disabled_at IS NULL` on the user lookup
- [ ] Tests cover happy path AND at least one rejection / failure path

### Step 7 — Categorise findings

- **Blocker** — fix before merge
- **High** — fix before merge; document if deferred
- **Medium** — follow-up
- **Low** — note in commit body

### Step 8 — Update the discipline doc if needed
If you discovered a failure path not covered in `.claude/skills/platform-trust-sensitive/SKILL.md`, add it. The doc must reflect reality.

## Output

```
## Employee Access Review: [change description]

### Areas touched
- [list]

### Failure paths walked
1. [path] → [defended at file:line via mechanism] OR [BLOCKER: undefended]
2. ...

### Standard checks
- Service-layer authorisation: ✓/✗
- Fresh-2FA on sensitive writes: ✓/✗
- Transactional state change: ✓/✗
- Sensitive fields out of $fillable: ✓/✗
- Audit row written: ✓/✗
- No secrets in audit metadata: ✓/✗
- Self-action refused where appropriate: ✓/✗
- Disabled users blocked: ✓/✗
- Tests cover happy + failure: ✓/✗

### security-review agent verdict
[Clean / Issues addressed / Issues outstanding]

### Findings
- **Blockers**: [list, or "None"]
- **High**: [list, or "None"]
- **Medium**: [list, or "None"]
- **Low**: [list, or "None"]

### Doc updates
[None / Updated platform-trust-sensitive SKILL with new failure mode: ...]

### Verdict
[APPROVED FOR MERGE | BLOCKED — fix blockers above | NEEDS REWORK]
```

## Rule
If any blocker is unresolved, the verdict is **BLOCKED**. There's no "we'll fix it after launch" for trust-sensitive code.
