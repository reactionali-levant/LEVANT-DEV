# Hermes agent — LEVANT client

The Hermes operational agent (Nous Hermes, profile `starlink-ops` on the ops VPS)
is a **separate runtime** from this Laravel app. This directory is the
**version-controlled source** for the Hermes-side pieces that talk to LEVANT, so
they survive a profile reinstall and stay in sync across machines. The agent's
own runtime config, memories and credentials live only on the VPS and are **never**
kept here.

## What's here

```
hermes/skills/levant-operator/
  SKILL.md                 the operator-lifecycle skill (what Hermes knows/does)
  scripts/levant-api.sh    the tool: curl wrappers onto LEVANT's operator API
```

`levant-operator` gives Hermes the LEVANT **operator** lifecycle — read / claim /
convert / escalate / withdraw / complete an approved intake request — over the
bearer API this repo added (`/api/starlink/intake/*`, abilities
`module.starlink.intake.read` / `.operate`, docs in
`docs/contracts/STARLINK_OPERATIONS_PROVIDER_SYNC.md`). It reuses LEVANT's own
services, locks, authorization and audit; Hermes never approves (a Supervisor
does) and never writes to Starlink directly.

`levant-api.sh` runs from the agent's `terminal` — **no browser**, so it never
touches the running inventory. Without a token every call is `--dry-run` by
construction. It needs curl 7.55 or later: the token is handed to curl on stdin
(`-H @-`), never as a command-line argument any user on the VPS could read from
the process list. Ids, revisions and filter values are refused unless they are
plain numbers or words, so a crafted id cannot steer the token to another path.
Request bodies are typed by the script, never guessed from the value: ids and
revisions are JSON numbers, and every text field (a conversion `reason` of
`007` or `123` included) is a JSON string with `"`, `\` and every control
character escaped; text that is not valid UTF-8 is refused before any request
(`tests/Unit/HermesLevantApiScriptTest.php`, with a stand-in curl, under every
bash found on the machine).

## Install / reinstall into a Hermes profile

From this repo, copy the skill into the profile's `skills/` directory on the VPS
(path for the `starlink-ops` profile shown):

```bash
P=~/.hermes/profiles/starlink-ops/skills/levant-operator
mkdir -p "$P/scripts"
scp hermes/skills/levant-operator/SKILL.md            <vps>:"$P/SKILL.md"
scp hermes/skills/levant-operator/scripts/levant-api.sh <vps>:"$P/scripts/levant-api.sh"
ssh <vps> 'chmod +x '"$P"'/scripts/levant-api.sh'
```

Confirm the agent discovered it (read-only, no chat/browser):

```bash
hermes skills list --profile starlink-ops | grep levant-operator   # → local / enabled
```

Custom profile skills are dir-scanned at session load; no manifest edit is needed.

## Credentials — never in this repo

The scoped bearer token is **not** here and must never be committed or synced.
It lives only in the profile `.env` on the VPS:

```
# ~/.hermes/profiles/starlink-ops/.env   (owner-managed, never committed)
LEVANT_AGENT_TOKEN=...          # pasted by the owner after provisioning
LEVANT_BASE_URL=https://sl-helper.levant-link.com   # optional override
```

## Provisioning the Hermes operator identity (owner, on LEVANT)

The identity and token are minted by the audited command this repo ships,
`intake:hermes-operator` (`app/Modules/StarlinkIntake/Console/Commands/HermesOperatorCommand.php`).
Preconditions it enforces: a **dedicated** user that is **not an admin** and
**non-interactive** (no web password, no 2FA, no linked Telegram chat, never
signed in). The command makes the identity non-interactive by construction and
sets the org-wide `operates_all_classifications` scope.

The operator row needs **no Telegram chat**: `--create-operator` creates a
dedicated non-interactive SERVICE operator whose `telegram_id` is the platform's
existing chat-less placeholder `pending:<id>` — the same value an unlinked human
operator ends up with. The bearer API works off the org-wide flag, while every
bot send gate (`^\d{1,32}$`) rejects the placeholder, so the service operator is
excluded from every bot message. No real chat is ever linked.

- **Read-only first (recommended start):**
  `php artisan intake:hermes-operator <hermes-email> --abilities=read --create-operator --ttl-hours=<n>`
  → creates the service operator (if needed) and mints a token that can only LIST
  and READ requests. No write endpoint is reachable with it (the `,strict`
  ability gate refuses). Paste it into the profile `.env`.
- Later, after end-to-end validation and explicit approval, add `operate`.
- Kill switch: `intake:hermes-operator <email> --revoke` (deletes the agent
  tokens, clears the flag, releases owned work). The operator row itself is
  left in place (active, chat-less, unflagged); `intake:verify-identities` will
  then list it as chat-unlinked, which is expected for a retired Hermes identity
  — re-provisioning re-flags it, or delete it deliberately through «إدارة
  الاستقبال».

Autonomous mode stays OFF (`hermes_autonomous_enabled`), and the Starlink
**execute** write (the deterministic worker + extension on the separate
`module.starlink.operations` ability) is not wired to this skill — it is dry-run
until the owner authorizes it.
