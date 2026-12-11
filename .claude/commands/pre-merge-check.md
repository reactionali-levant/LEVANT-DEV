---
description: Final gate before pushing to main. Combines QA check with review-agent passes.
---

# Pre-Merge Check

Run immediately before pushing to `main`. It's the last gate.

## Step 1: Self-QA
Run `/qa-check` and confirm it passes. Don't skip.

## Step 2: Required review agents

Invoke the relevant review agents on the diff:

- `architecture-review` — always
- `api-contract-review` — if any endpoint was added or changed
- `security-review` — **always** if the change touches a trust-sensitive area (CLAUDE.md § 4); otherwise only if it touches auth, validation, file operations, rate limiting, audit logging, or external integrations

For each agent invoked: address blockers and high-severity findings before proceeding. Medium / low findings can be noted in the commit body.

## Step 3: Documentation sync

- [ ] If the API surface changed: the endpoint's document under `docs/contracts/` updated (new shapes, refusals, auth states), and any new error code in `docs/contracts/ERROR_CODES.md`
- [ ] If a trust-sensitive area changed: `.claude/skills/platform-trust-sensitive/SKILL.md` updated if a new failure mode was discovered
- [ ] If the deploy steps changed: `docs/project/OPERATIONS.md` updated
- [ ] If behaviour, architecture, ownership, permissions, a workflow, an integration contract or operations changed: `docs/project/README.md` and the relevant canonical doc updated (CLAUDE.md § 6)
- [ ] If a new engineering rule was introduced: `CLAUDE.md` updated
- [ ] If an extension changed: `manifest.json` version bumped

## Step 4: Commit message checklist

The commit body should explain:
- [ ] Why this change exists
- [ ] What changed (per-area bullet list)
- [ ] Trust-sensitive areas touched (or "None")
- [ ] How to verify (tests, manual steps)
- [ ] Server steps after pull (migrations, ZIP rebuilds, cache resets)

## Step 5: Final go/no-go

Answer in writing:
- Did all required agents return Clean or only Low-severity findings? **Yes / No**
- Did self-QA pass? **Yes / No**
- Are docs in sync? **Yes / No**
- For trust-sensitive: did you walk every failure path? **Yes / N/A**

If any answer is No → **don't push**. Fix and re-run.

## Output

```
## Pre-Merge Report

### QA: [Pass / Issues — see qa-check output]

### Agent reviews
- architecture-review: [Clean / Minor / Needs rework]
- api-contract-review: [Clean / Minor / Needs rework / N/A]
- security-review: [Clean / Minor / Needs rework / N/A]

### Docs sync: [Pass / Items updated]

### Verdict: [READY TO PUSH | HOLD]
```
