---
description: Quick audit-log discipline check — ensure state-changing actions write the right audit_events rows with the right metadata
---

# Audit Log Review

Use after a change that adds or modifies a state-changing admin action. The audit log is the platform's forensic capability; missing or wrong rows mean we lose the ability to investigate later.

## Process

### Step 1 — List the state changes the diff produces
- For each new endpoint or modified service method, what state does it change?
- Sample: "user.is_admin: false → true", "user.disabled_at: null → now()", "extension_tokens: 0 → 1 row inserted".

### Step 2 — Verify each has an audit row
For each state change:
- [ ] `AuditLogger::success()` is called after the change is committed
- [ ] On rejection / authorisation failure, `AuditLogger::denied()` is called
- [ ] On unexpected failure, `AuditLogger::failure()` is called

The `AuditLogger` lives at `app/Platform/Audit/AuditLogger.php`. **Don't bypass it** with raw `audit_events` inserts — the deny-list is in the logger, not in the table.

### Step 3 — Verify the action name
- Action names are dot-separated, scoped (`platform.<noun>.<verb>`, `<module>.<noun>.<verb>`).
- Stable across time. The admin UI filters on these strings; renaming a live action breaks dashboards and may invalidate forensic queries.
- Examples in use:
  - `platform.user.invited`
  - `platform.user.disabled` / `enabled` / `deleted`
  - `platform.user.password.reset_by_admin`
  - `platform.user.2fa.reset_by_admin`
  - `platform.user.tokens.revoked_by_admin`
  - `platform.user.email.changed`
  - `platform.user.role.changed`
  - `platform.user.telegram.linked` / `unlinked`
  - `platform.user.profile.updated`
  - `platform.extension.created` / `updated` / `deleted` / `enabled` / `disabled`
  - `pairing.started` / `completed` / `failed`
  - `starlink.account_access.granted` / `revoked`

### Step 4 — Verify the metadata
For each audit row metadata payload:
- [ ] Contains the target identifier(s) (`target_user_id`, `target_email`, `extension_id`, etc.)
- [ ] Contains enough context to reconstruct the action (old / new value where it makes sense — e.g. `old_email` + `new_email` on `user.email.changed`)
- [ ] Does NOT contain: passwords, plaintext tokens, OTP raw values, recovery codes, IMAP plaintext, 2FA TOTP secrets, the `manifest.key` private PEM
- [ ] Does NOT contain massive blobs (cap metadata size — the deny-list is the floor, not the ceiling)

### Step 5 — Verify a test asserts the row
Each new audit-emitting action should have a feature test asserting:
- [ ] `assertDatabaseHas('audit_events', ['action' => '...', 'result' => 'success', 'actor_user_id' => $admin->id])`
- [ ] On the rejection path, the same with `'result' => 'denied'`

## Output

```
## Audit Log Review

### State changes in diff
1. [change] → audit action `[name]` ✓/✗
2. ...

### Action names
- `account.fixed_plan_bound_from_provider_read`: transactional reviewed fixed plan/price binding; account ID, prior/applied pair, mapping ID, snapshot digest and observation provenance, never credentials or invoice rewrites.
- New: [list, or "None"]
- Renamed: [list — flag any rename of a live action]

### Metadata sanity
- [Each new action: target id present, no secrets, size sane]

### Tests
- Each new action covered by `assertDatabaseHas('audit_events', ...)` ✓/✗

### Verdict: [Clean | Needs fixes]
```

## Rule
A state-changing admin action without an audit row is a **defect**. Investigations are how trust is rebuilt after an incident; we don't get to skip them because we forgot to log.
