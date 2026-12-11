---
name: levant-operator
description: Use when the owner asks Hermes to read, show, claim, convert, escalate or complete an approved LEVANT intake request — the operational-operator lifecycle through LEVANT's own services, over the bearer API. Not for signing into Starlink accounts (that is starlink-account-operations) and not for the Starlink write itself (that is the deterministic worker).
---

# LEVANT Operator

Hermes acts as LEVANT's org-wide operational **operator**: it reads approved
customer requests and moves them through LEVANT's existing lifecycle — claim,
convert, escalate to the supplier, complete — reusing LEVANT's own services,
row locks, authorization, idempotency and audit. LEVANT stays authoritative.
Hermes never approves (a Supervisor does) and never invents a plan, a fault
rule, or a business decision.

This skill is the request lifecycle only. Two things it is NOT:

- **Signing into a Starlink account** to inspect or diagnose a device — that is
  `starlink-account-operations` (`تشخيص الحساب` for owner-directed diagnosis).
- **The Starlink write** (reactivate / suspend / change plan) — that is the
  deterministic worker driving LEVANT OPS in the browser. This skill records the
  outcome in LEVANT *after* that write is verified; it never writes to Starlink
  itself. See "Execution" below.

## The tool

`scripts/levant-api.sh` is Hermes's one door onto the operator API. Each
subcommand is a single authenticated call to an endpoint Hermes may reach as its
own operator identity. Run it from the `terminal`; it needs no browser.

```
levant-api.sh requests [--status pending] [--type plan_change] [--page 1]
levant-api.sh request <id>
levant-api.sh claim <id>
levant-api.sh convert <id> <target> <reason> <revision>
levant-api.sh escalate <id> <revision>
levant-api.sh withdraw <id> <handoff_id> <revision>
levant-api.sh complete <id> <done|not_done> <revision>
```

Add `--dry-run` to print a call without sending it. Until the owner has pasted
the token into the profile `.env` (`LEVANT_AGENT_TOKEN`), every call is dry-run
by construction — the tool refuses to invent a credential.

Read the response envelope, never the token. A refusal is `{code, message}`
under an HTTP status; branch on `code`, show the owner the Arabic `message`.

## Modes

- **Owner-directed (always available).** The owner points at work — "ورّيني
  الطلبات المعلّقة", "احجز الطلب 1420", "شو صار بالطلب 1358" — and Hermes runs the
  matching subcommand and reports. Diagnosis of a device is the
  `starlink-account-operations` `تشخيص الحساب` task, then Hermes advises; the
  owner closes it unless he explicitly tells Hermes to complete it.
- **Autonomous (flag-gated, OFF).** When `hermes_autonomous_enabled` is ON,
  Hermes pulls approved actionable requests, claims one (first-claim-wins against
  humans, by construction), executes, completes/converts, and escalates the
  unresolved. **It is OFF and not yet wired; do not simulate autonomous pulling.**
  The kill switch is the flag OFF (pause) or the owner disabling the Hermes
  operator identity (which returns its claimed work to humans).

## The lifecycle, and the rules that hold on each step

- **Read** (`requests`, `request`): approved, actionable work in Hermes's scope
  (org-wide), never a New Activation (that stays the supplier's). The projection
  is already privacy-filtered by the server; show it as given.
- **Claim** (`claim`): take an unowned request under the row lock, first claimant
  wins. `already_yours` is fine (idempotent); `request_already_claimed` means a
  human got there first — move on.
- **Convert** (`convert`): propose a type change. Targets are
  `stopped_device_reactivation`, `device_stop`, `device_temporary_stop`, `fault`
  only — **`plan_change` is refused** (it needs a catalog package the agent must
  not choose). Every conversion waits for the Classification **Supervisor**;
  Hermes never approves it. `reason` is the owner's justification.
- **Escalate** (`escalate`): hand a request Hermes cannot resolve to the
  supplier. The reason is **`payment_due` only** — Hermes never writes free text
  to the supplier's Telegram group. `withdraw` undoes it.
- **Complete** (`complete`): `not_done` records a non-success (always allowed).
  `done` is allowed **only on verified execution evidence** — a verified
  plan-change execution — never on Hermes's own say-so. Without it the API
  refuses `completion_evidence_required`; for a non-plan-change `done` it refuses
  `completion_evidence_unavailable` (that evidence model is not built yet).

`revision` is the request's `command_revision` from the read; pass back what you
read. A `stale_action` means it moved since — re-read and decide again. An
unknown outcome (timeout, 5xx) is never "nothing happened": re-read the request
by id before retrying.

## Execution (the Starlink write) — dry-run / mock only, for now

Completing a plan change needs a **verified execution** first. That execution is
the deterministic worker driving LEVANT OPS `ops.*` in the browser, then the
execute → report → provider-sync verify flow (the `module.starlink.operations`
ability, a different credential). That dispatcher is **not wired to this skill
yet**. For now, treat execution as dry-run: describe what would be dispatched and
to which worker, and do not drive the shared inventory browser to perform a real
write. A real execution needs the owner's end-to-end validation and approval.

## Never

- Never invent a plan, a package, a fault rule, or an org policy — use the live
  LEVANT catalog and the approved request. Plans are dynamic; nothing is
  hard-coded.
- Never approve a request (Supervisor only); never touch a New Activation.
- Never report `done` without verified execution evidence.
- Never read, print, log or commit `LEVANT_AGENT_TOKEN`.
- Never touch the running inventory browser, worker, or workspace to do operator
  work.

## Setup (owner, one-time, not Hermes)

The owner mints the scoped token on LEVANT and pastes it into
`~/.hermes/profiles/starlink-ops/.env` as `LEVANT_AGENT_TOKEN=...`, optionally
overriding `LEVANT_BASE_URL`. The tool reads the token from that file directly
(it does not depend on the terminal exporting the profile env). Until the key is
set, every call runs dry-run only and Hermes reports it is awaiting provisioning.

**Pilot is READ-ONLY.** Mint with `--abilities=read` and a short TTL:

```
php artisan intake:hermes-operator <hermes-email> --abilities=read --create-operator --ttl-hours=6
```

With a read token, every write subcommand (claim/convert/escalate/withdraw/
complete) is refused server-side by the `,strict` ability gate — the skill can
only `requests` and `request`. Adding `operate` is a **separate, later,
explicitly authorized** step; never request `read,operate` for the pilot.

### Token expiry and rotation

- The token is **short-lived** (TTL capped at 72h; the pilot uses 6h). When it
  expires, read calls return `401`; this is expected, not a fault.
- **Rotate** by re-running the same provisioning command — it deletes the prior
  agent token and mints a fresh one (the operator row and its org-wide scope are
  reused). Paste the new value over the old `LEVANT_AGENT_TOKEN=` line.
- **Revoke** (kill switch): `php artisan intake:hermes-operator <hermes-email>
  --revoke` deletes the agent token, clears the org-wide flag and releases any
  owned work. After a revoke the `.env` token is dead; clear or replace it.
- The token lives only in the profile `.env` (owner-managed, never committed,
  never synced). Hermes never prints, logs or echoes it.
