# Claude operating setup — Internal Tools Platform

This folder is the discipline layer that shapes how Claude works on this project. It is **not** application code.

## Folder map

```
.claude/
├── settings.json           # safety hooks (block .env writes, block secret patterns, warn on debug detritus)
├── agents/                 # specialist review agents — invoke on diffs
│   ├── security-review.md
│   ├── architecture-review.md
│   └── api-contract-review.md
├── commands/               # slash-command workflows
│   ├── plan-feature.md
│   ├── investigate-bug.md
│   ├── qa-check.md
│   ├── pre-merge-check.md
│   ├── deployment-check.md
│   ├── extension-release.md
│   ├── employee-access-review.md
│   └── audit-log-review.md
├── rules/                  # loaded into every session; budgeted by InstructionBudgetTest
│   ├── coding-style.md
│   ├── git-workflow.md
│   ├── security.md
│   ├── api-contract.md
│   ├── laravel-api.md
│   ├── react-vite.md
│   └── chrome-extension.md
└── skills/                 # narrow-domain skills (loaded conditionally)
    ├── README.md
    ├── platform-laravel-backend/SKILL.md
    ├── platform-react-spa/SKILL.md
    ├── platform-chrome-extensions/SKILL.md
    ├── platform-trust-sensitive/SKILL.md
    ├── platform-rtl-arabic/SKILL.md
    ├── platform-telegram-bot/SKILL.md
    └── platform-ui-design-system/SKILL.md
```

## Top-level documents

- `CLAUDE.md` — engineering operating manual (read at start of every conversation)
- `docs/contracts/README.md` — the exact API contracts, one document per domain
- `docs/project/README.md` — the canonical description of the system, with
  ARCHITECTURE, WORKFLOWS, OPERATIONS and DECISIONS beside it
- `extension/README.md` — Chrome extension internals (mail helper)

## How to use

### Starting a conversation
1. Read `CLAUDE.md` completely.
2. Read `docs/project/README.md` and the canonical document for the area your task touches; before changing an endpoint, its document under `docs/contracts/`.
3. The right skill loads itself when the task matches its description.

### Lightweight vs. full process
See `CLAUDE.md` § "Discipline ladder". Small low-risk changes (≤3 files, no auth/RBAC/audit/migration impact) just get done and verified. Trust-sensitive, schema-changing, or multi-module changes use the planning gate.

### Starting a non-trivial change
Run `/plan-feature` to produce a written plan. Wait for approval before coding.

### Touching auth / 2FA / RBAC / pairing / audit_events
Activate `platform-trust-sensitive` and run `/employee-access-review` before merging.

### Touching either Chrome extension
Activate `platform-chrome-extensions` and run `/extension-release` after merge to ship the new ZIP.

### Touching the Telegram webhook or bot
Activate `platform-telegram-bot`. Never auto-create users from chat IDs.

### Investigating a bug
Run `/investigate-bug`. Find the root cause; don't patch the symptom.

### Before opening a PR or saying "done"
Run `/pre-merge-check` (chains `/qa-check` + the relevant review agents).

### Before deploying to the server
Run `/deployment-check`. Confirm the server steps from `docs/project/OPERATIONS.md` apply.

## Maintenance

These files are living documents. When code changes invalidate a rule or skill, update it in the same PR. If code and docs disagree, fix the doc unless the code is the bug. Stale skills go to `.claude/archive/<date>/`.

The point of this setup is to make trust-sensitive internal tooling safer to evolve. If a rule causes more harm than help, change it — and document why.
