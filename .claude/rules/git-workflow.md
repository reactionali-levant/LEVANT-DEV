---
description: Git rules for this repo
globs: ["**/*"]
---

# Git workflow

## Commits
- **Only commit when the user explicitly asks.** "Save this", "commit", "push" — those are the green light. "Looks good" is not.
- Imperative, present tense ("add Telegram link admin endpoint")
- Subject ≤ 72 chars
- Body explains the **why** + summarizes per-area changes
- **No `Co-Authored-By` trailer.** Explicit owner rule since 2026-09-22; it replaces the earlier AI-assisted trailer.

## Staging
- Stage by name. Avoid `git add .` / `git add -A` (sweeps in unrelated edits and gitignored escape hatches).
- Never stage `.env`, `vendor/`, `node_modules/`, `public/build/` (vite output is rebuilt on the server), `storage/app/private/extensions/*.zip`.
- Run `git status` and `git diff --staged` before committing — read the actual diff.

## Branches
- `main` is always shippable.
- Every workstream starts fresh: `git fetch origin`, then branch from the current `origin/main`. Never continue new work on an old feature branch.
- Branch names: `feat/<slug>` (older branches used `feature/`), `fix/<slug>`, `chore/<slug>`, `perf/<slug>`, `test/<slug>`, `refactor/<slug>`, `trust/<slug>`, `hotfix/<slug>`.
- Never force-push to `main`.
- Never use `--no-verify` to skip pre-commit hooks.

## Pre-commit
- Build + tests must pass locally before commit (`npm run build`, `vendor/bin/phpunit --no-coverage`).
- No `console.log`, `dd()`, `var_dump()`, `debugger;` in committed code (`.claude/settings.json` warns).
- No `*.pem` writes anywhere in the repo (`.claude/settings.json` blocks).

## Pushing
- **Never push without explicit approval.** "Push" / "Yalla push" / "ارفع" — that's the green light.
- Work lands through PRs from feature branches (PR #5 onward), and `pre-merge-check` runs before one is opened. The owner or another reviewer reviews and merges — **never merge a PR yourself**, and never push directly to `main`.

## Secrets in history
- If a secret was committed by accident: STOP, tell the user. Do not just delete-and-recommit; the value is in the reflog. The user decides whether to rotate, scrub, or both.
