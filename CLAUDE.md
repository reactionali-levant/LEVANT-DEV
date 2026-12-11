# Internal Tools Platform — Engineering Operating Manual

> ## ⚠️ Security is the dominant constraint
>
> **Every change on this platform is held to a security-first bar.** This codebase issues bearer tokens, holds an IMAP credential, brokers Telegram bot identity, and exposes audit data to admins — trust failures have real consequences (account takeover, mailbox exposure, audit trail gaps).
>
> Before writing code on any non-trivial change, walk the trust map in § 4 below. When in doubt whether something is sensitive, treat it as sensitive. Adding `2fa.fresh:15` "just in case" is cheap; missing it is a CVE.
>
> Speed and polish come second. There is no "we'll fix it after launch" for trust-sensitive code.

This document is the AI and engineering operating manual: how to work in this repository safely. It complements — does not replace — the rules in `.claude/rules/` and the skills in `.claude/skills/`.

**What the system IS lives in [`docs/project/`](docs/project/README.md), and each endpoint's exact contract in [`docs/contracts/`](docs/contracts/README.md), not here.** Before any substantial work, read [`docs/project/README.md`](docs/project/README.md) and the canonical document for the area you are changing:

| Document | Read it for |
|---|---|
| [`docs/project/README.md`](docs/project/README.md) | what LEVANT is, its surfaces, responsibilities and boundaries |
| [`docs/project/ARCHITECTURE.md`](docs/project/ARCHITECTURE.md) | modules, data ownership, access control, trust boundaries, the extension, the Excel bridge |
| [`docs/project/WORKFLOWS.md`](docs/project/WORKFLOWS.md) | intake, activation, stop/reactivation, plan change, supplier handoff and tasks, provider sync, Data Entry, billing |
| [`docs/project/DECISIONS.md`](docs/project/DECISIONS.md) | owner rulings not to reverse by accident, and open decisions |
| [`docs/project/OPERATIONS.md`](docs/project/OPERATIONS.md) | deploy, scheduler and queue, rollout flags, extension release order, recovery |
| [`docs/contracts/README.md`](docs/contracts/README.md) | which document holds an endpoint's exact contract — shapes, refusals, error codes. Read it before changing an endpoint, the refusals behind it or a client that calls it |

When a document disagrees with the code, current code and tests win — and the document is what gets fixed.

## 1. What this project is

LEVANT: the internal operations platform for a Starlink device estate — one Laravel application, a React dashboard, Chrome extensions (two in use — the unified employee extension and the supplier's billing extension — plus two retired report extensions, disabled and not a working rollback), three Telegram bots and a transitional Excel integration. Code is GENERIC ("internal tools platform"); **per-extension display copy avoids naming third-party services** so installed extensions don't expose internal tooling externally.

- **Backend:** Laravel 13 / PHP 8.4 / Sanctum / PHPUnit (+ Pest) / MySQL in production, SQLite in tests
- **Frontend:** React 18 + Vite 5 + TypeScript 5 (strict) / react-router-dom 6 / axios with cookie session — Arabic-first, forced RTL
- **Extensions:** Chrome MV3, sideload-only — pinned `manifest.key` for a stable id
- **Integrations:** three Telegram bots via webhook (secret-token gated); IMAP through native `ext-imap` (required in production, never needed by the test suite)
- **Auth:** Sanctum cookie session for the SPA, Sanctum bearer tokens with abilities for the extensions

## 2. Platform vs. Modules

`app/Platform/*` is generic infrastructure (auth, RBAC, audit, tokens, admin, web); `app/Modules/*` is per-tool product code mounted by `ModuleRegistry` at `/api/<key>/*` and `/tools/<key>/*`. **New tools land as new modules**, not as platform additions — resist drifting tool-specific concerns into `app/Platform/*`. The modules and what each owns: [ARCHITECTURE.md § 1](docs/project/ARCHITECTURE.md).

## 3. Always-on rules

- **Arabic + forced RTL is the UI baseline.** All employee-facing strings are Arabic. The SPA mounts under `<html dir="rtl" lang="ar">`. Use logical edges (`marginInlineStart`/`marginInlineEnd`, `start`/`end`), never `left`/`right`.
- **Auth is layered, always.** Middleware (`auth`, `2fa.verified`, `admin`) **plus** a service-layer / policy check on every protected mutation. Never rely on middleware alone for resource-level authorization. Hiding navigation is not security.
- **Sensitive write paths require `2fa.fresh:15`.** Disable / enable / delete / reset / invite / pair / Telegram-link / Starlink-account-grant / extension CRUD. Routes that mutate trust state are gated.
- **State changes are audited.** Any platform action that matters in an investigation writes to `audit_events` through `AuditLogger`. Action names are stable strings; metadata never carries passwords, tokens, OTP values, recovery codes, IMAP plaintext, or 2FA secrets.
- **Telegram bots are never merged.** Each bot (mail codes, intake, account lookup, and the outbound ops-report relay) owns its token, webhook route and secret, outbound client, rate limits and audit actions; nothing is shared. Intake identities and lookup users are different identity models and one never confers the other.
- **Telegram is a third party.** A distribution place name never reaches Telegram, and a classification name only as a button caption on an Operator's own Classifications in the New Activation Classification chooser (`ClassificationChooserNamePolicy`); an entity name only through `EntityTelegramNamePolicy` where its classification opted in, and never to the supplier's activation dispatch or the Data Entry group. Destinations are named by public codes. The financial block appears only on the full lookup card behind the effective sensitive-field permission. A requester never hears of supplier work or payments. Details: [ARCHITECTURE.md § 5](docs/project/ARCHITECTURE.md). Boundary tests: `LookupChannelBoundaryTest`, `TelegramCarriesNoHierarchyTest`, `ClassificationEntityNameDisplayTest`, `EntityNameTelegramExceptionsTest`, `EntityNamePresentationMatrixTest`, `OperatorChoosesClassificationTest`.
- **The lookup bot reads, and only reads**, through `AccountScopeResolver`; "no such account" and "outside your scope" are the same reply.
- **A Telegram webhook returns 200 once its secret is accepted**, even when processing fails — a non-2xx is a retry, and a retry replays the update. Log, audit, answer ok. Deduplicate by `update_id` with a unique insert.
- **Bots never auto-create users or master data.** A chat id maps to at most one `users` row via `users.telegram_chat_id`; an unknown or out-of-scope code gets the same reply as an unknown one; ambiguity is refused, not guessed.
- **The destination is the pair `(entity_id, distribution_place_id)`, never the place alone.** Never infer an entity from a place.
- **The Starlink Extension is not account-scoped** — decided in `OperationsAuthorizer` alone; website, bot and export scope stay `AccountScopeResolver`'s. See [ARCHITECTURE.md § 2](docs/project/ARCHITECTURE.md).
- **Permissions have one precedence**, `PlatformPermissionService::decide()`. Every reader of `platform_user_permissions` must filter on `effect` — a deny row read as a grant is an escalation. `EXPLICIT_ONLY` keys are never conferred by a role, not even `admin` (grant with `php artisan platform:grant-explicit-permission <email|id> <key>`); moving a key to `PER_USER_GRANTABLE` widens who can hold it — never for a key that writes money. Roles are workspaces and bundles, not authorities. See [ARCHITECTURE.md § 4](docs/project/ARCHITECTURE.md).
- **Every Intake role follows its user's chat.** `users.telegram_chat_id` is the person's one chat and the only writable one: relinking it moves every linked Sender, Supervisor and Operator row in the same transaction (`IntakeIdentityLinkGuard::followUserChat()`), a chat another identity answers to is refused (`intake_chat_in_use`), and a linked row answers only while its user holds that chat (`answeringTo()`). A row's `telegram_id` is a mirror: an Operator is created from its user's chat, and no Operator endpoint takes one. A role change under an active row is refused by name. Identities are administered on the platform («إدارة الاستقبال»), never from the bot. Drift from before is diagnosed with `php artisan intake:verify-identities` and repaired deliberately, never by migration.
- **New Activation is not Operator work** (`IntakeSubmission::NOT_OPERATOR_WORK`, `scopeOperatorWork()`): no Operator owns it, is sent it, lists it, acts on it or is notified about it, on any surface. A known-serial hold, which needs a person, is the `known_serial_hold` operational alert (`ActivationOperationalNotifier`); a rollover tells nobody.
- **Activation concurrency is locks plus unique indexes, not a queue**, and Billing's New Activation decision is terminal for the request. See [WORKFLOWS.md § 2](docs/project/WORKFLOWS.md).
- **A provider write needs a product id the server knows** (`ProviderPlanValue::classify()`); Starlink's words never authorise one. See [ARCHITECTURE.md § 6](docs/project/ARCHITECTURE.md).
- **Pinned `manifest.key`.** The mail helper's RSA-2048 public key in `extension/manifest.json` produces the stable extension ID `fhkdgaoppgkccolanmbiifjhfehneihb`. **Never regenerate** — that breaks every employee's pairing.
- **Per-extension display copy stays vague.** Manifest `name` / `description` and Hub catalog rows do not mention third-party services by name. Code (host_permissions, API URLs) does what it must to function — that's unavoidable.
- **No new top-level dependencies without asking.** Justify each one against the current stack.
- **Every route carries a recorded authorization decision.** `RouteAuthorizationClassificationTest` fails if a route exists without an entry in its `CLASSIFIED` map, and it asserts the exact route count; add a note in `docs/security/ROUTE_AUTHORIZATION_AUDIT.md` saying where the decision is made. Add all three in the same commit.
- **A check that cannot fail is worse than no check.** Two defect families recur here: a guard or assertion that passes whether or not the code works, and two guards where one silently covers the other. After writing a test, break the code it covers, confirm it fails, confirm your edit landed, and confirm the runner actually produced a result. Where a test asserts absence, add a control asserting a legitimate case still succeeds — otherwise a blanket refusal reads as the rule working.
- **When behaviour changes, update the test that asserted the old rule — don't delete it.** State the new boundary and why it replaced the old one. A deleted test takes the reasoning with it.
- **Comments explain why, and often name the defect that motivated the line.** Do not strip them. If you change behaviour a comment describes, update the comment in the same edit — a stale comment here is worse than none, because these are trusted.
- **Verify before saying "done".** Build + tests + route cache must actually run, not "would pass". See `.claude/commands/qa-check.md`. A harness that produces no output is not a pass. Use the natural commands (`php vendor/bin/phpunit`, `composer test`, `npm run build`); the whole default suite runs in one process in a few minutes. Split a run only on observed resource trouble, never out of habit. When reporting a run, give the test and assertion counts and the mutation result.
- **Formatting is scoped to the change.** Some older files are not Pint-clean. Before running Pint on an existing file, check it was clean at `HEAD`, so a five-line fix does not become a 600-line formatting diff. Always run `git diff --check` before handing work over.

## 4. Trust-sensitive areas

A change touching ANY of these gets the full disciplined flow (see § 5) and `/employee-access-review` before merge:

| Area | Why it's load-bearing |
|---|---|
| Login / Sanctum auth | Every authenticated surface depends on it |
| 2FA enrolment + challenge | Account compromise without it = full bypass |
| `2fa.fresh:15` gate | Stale-session attack surface for sensitive admin actions |
| RBAC (admin / employee) | Privilege escalation = total compromise |
| Pairing flow | Mints bearer tokens with module abilities |
| Extension token validation | Module access uses these |
| `users.telegram_chat_id` | Bot identity binding |
| `audit_events` writes | Forensic capability |
| Starlink account-access list (per-user allow-list) | Determines which mailboxes a user may query |
| Code-request log (`code_request_logs`) | Privacy of who asked for what |
| `user_scope_grants` + `AccountScopeResolver` | The single authority for which rows anyone sees |
| `EXPLICIT_ONLY` permission list | Roles must not be able to confer these |
| Anything a Telegram message renders | The channel rule (§ 3) — a leak here is unrecallable |
| `RequestDestinationService` / the routing state machine | Decides which branch a request is filed against |
| `ActivationSerialResolver` + the two active-slot unique indexes | The serial decision table; a loosened rule double-issues a device or leaks another Entity's data |
| `ServiceStatusTransitionService` pool rules | `جاهز للتفعيل` on a serial-bearing or activated row is inventory that lies |
| `ActivationRolloverService` («خذ التالي») | Blocks an account and binds another to a live request in one move; a loosened order double-issues an account or serial, a loosened prompt binding lets a stale button roll somebody else's attempt — and a failure reason that closes a question it does not name (`ActivationWorkflowService::answeredPrompt()`, one open question per supplier) fails somebody else's request, a known serial that rolls over instead of holding moves a device's identity, and a failure path here tells a requester their device failed |
| `ConversionApprovalDeliveryService` + `ActivationOperatorNoticeService` | The owed Telegram messages behind every conversion, and the retirement of the «الايميل مستخدم» notices once owed to Operators; an unlocked claim sends one twice, a missing stale check puts an actionable card for a decided conversion on a phone, a lost obligation leaves a conversion nobody was asked about, a retry that does more than re-send repeats a business change, and a retired notice that is sent after all tells an Operator about a New Activation |
| `ProviderDetailsWriter` | The only write that must not move allocation |
| `AccountRowDiff::IMPORTABLE` + `HierarchyResolutionService` + `SmartImportScope` | One file rewrites the estate; a widened whitelist or a loosened match is a bulk data loss, and a dropped column gate (notes; the financial columns, `StarlinkAccount::sensitiveColumns()`) is a bulk edit of what the account page refuses that person |
| `ProviderInvoiceAttributionResolver` | The server's only check on which invoice a payment settled; a loosened match attributes a real payment to somebody else's invoice, permanently and invisibly |
| `provider_billing_entries` + `ProviderBillingAuthorizer` | An external party writes financial history here; a loosened mailbox gate books another supplier's cost, and a widened read is a cross-supplier financial oracle |
| `PlatformPermissionService::decide()` + `platform_user_permissions.effect` | The one precedence for every permission check; a reader that ignores `effect` hands a withheld permission to the person it was withheld from |
| `PlatformRoleService` / `UserPermissionOverrideService` / `PermissionManagerGuard` | Role definitions change what every member may do; EXPLICIT_ONLY and `BILLING_ALLOWED` must hold whatever a role says, and the last manager must survive |
| `AccountScopeModeResolver` + account-level `user_scope_grants` | "Unrestricted" is decided here; a restricted person read as unrestricted sees the whole estate |
| `InvoicePopulation` + `CustomerDueAmount` + `InvoiceFingerprint` | Decides what a classification is billed; a moved boundary or a changed branch order silently re-prices issued invoices |
| `EntityTelegramNamePolicy` / `TelegramEntityContext` | The one place an Entity name is allowed onto Telegram; a new context that honours the flag can leak names to the supplier or the Data Entry group |
| `RequestApprovalPolicy` via `CommandRegistry` | Decides whether an Operator may act before a Supervisor approved; a missing gate on one surface is unapproved work |
| `SupervisorApprovalAuthority` + `ApprovalCallback` + `ConversionDecisionService` / `IntakeSubmission::pendingConversion()` | Who may approve the CURRENT command, and whether a card still describes it; a loosened self-check is self-approval, a dropped revision approves a command nobody was shown, a conversion that skips the Supervisor puts an Operator's type change into effect on their word alone, and a rejection that closes instead of restoring loses a customer's request |
| `RequestClaimService` + `IntakeAuthorizationService::operatorMayWork()` + `RequestOwnershipReleaseService` + `RequestOfferCards` | Who works a request when several Operators could; a claim decided outside the row lock gives one request two owners, a work action that skips `operatorMayWork()` acts on somebody else's claim or on an unclaimed request, an owner check without the live Classification lets a revoked Operator keep working, a release that reassigns hands work to somebody nobody chose, and a claim card left with its details on another phone shows a request to somebody who no longer has it |
| `IntakeIdentityLinkGuard` + `OperatorTelegramBinding` | Keeps an Intake row and its user describing one person; a bypass is a Supervisor row answering to somebody else's chat, or an Operator's old phone still pressing buttons |
| `IntakeIdentityManagementAuthorizer` + the delegated `/admin/intake/{operators,supervisor-identities}` routes | Who may mint Operator request authority, Supervisor approval authority and bot identities; a key that implies another (record → branches, chat without the type's record key) or a route back on a role check hands delegates more than they were given, and an unbounded selector turns the create picker into the user directory |
| `DashboardAnalyticsService` + `RequestAnalyticsScopeResolver` | A count over rows somebody may not open is those rows, leaked one digit at a time; every section must stay inside the scope its own page applies |
| `ReactivationPaymentFollowUpService` + `ReactivationPaymentRule` + `ReactivationStopEvidence` + `ReactivationPaymentDeliveryService` | Turns provider evidence into money the supplier pays; an uncertain write accepted as proof, a return paid without a stop a sync actually read (a pause still pending, merely past its date, or a cancellation nobody can order), a loosened rule or a guessed due date books a payment nobody owes, a lost pairing or index owes one reactivation twice, an observer recorded as performer blames an employee, and a notice beyond the request's own Operator leaks internal finance |
| `SupplierHandoffService` + `SupplierHandoffEligibility` + `OperatorSupplierHandoffFlow` + `isOperatorActionable()` | Hands a customer's request to an external party and takes it out of the Operator's hands; a loosened owner check hands off somebody else's request, a dropped token/`activations.process` check lets anyone answer for the supplier, a hierarchy name on the card leaks the estate, and a Telegram prompt that opens beside another question files its words as somebody else's answer |
| `PlanChangeIntentResolver` + the plan-change preview binding (`cvp:`) | Decides which package change a request asks for; a client-supplied target, a stale review filed, or a preview whose plan moved converted, puts a change nobody confirmed in front of a Supervisor and an Operator |
| `IntakeRoutingService::routableGroupFor()` / `relayDestinationsFor()` + `RelayBotService` | Decides which Telegram group sees a customer's request (the Classification's Intake Group) and a Sender's conversation (the Relay Groups of the Operators serving their current Classification); a fallback between the two, or a stored mapping or a revoked Operator treated as a destination, posts one business's customers into another's chat |
| `NativeImapMailboxReader` (`FT_PEEK`) + mailbox-access checks | Reading must never consume mail, and must never open IMAP for a mailbox the user may not access |
| `extension/ops/reactivation.js` + `ops/reactivation-flow.js` + `ops/plan-change.js` + `ops/plan-change-flow.js` + their adapters in `ops.js` | The only code that writes a subscription on a customer's Starlink line; a loosened state rule, a guessed product, a scheduled variant, a misread credit, a write on a stale confirmation, a plan change without its approved request (or on a line that moved since it), a plan change sent without LEVANT's granted claim, or a retry after an unconfirmed write changes somebody's service and bill |
| `ProviderPlanValue::classify()` + `KNOWN_PRODUCT_IDS` + `ProviderPlanClassification` | The provider-write allow-list; an id added without a read-only capture, or a description promoted to `known_product_id` (by the server or by trusting a client's word), lets a write reach a product nobody proved is the plan LEVANT sells |
| `PlanChangeExecutionService` + `intake_plan_change_executions` (`UNIQUE (submission_id, active_slot)`) + the claim/result routes | The one authority on whether a «تغيير الباقة» write may be sent; a decision before the request lock grants a write for a request finished or converted meanwhile, a lost index or a released unknown lets two browsers or two Operators change one line twice, a client-trusted pair or account grants a change nobody approved, and a result from anybody but the claimant — or a downgrade from verified or unknown — reopens a request that must stay held; the first turn to verified queues the Data Entry item in its own transaction, and a report that takes the execution before the account deadlocks with the sync |
| `extension/inject.js` observer + `OPS_OPERATION_EVENTS.fromObserved` | Runs inside Starlink's page; a widened allow-list is generic interception of a session carrying the company's credentials, a URL-only classifier labels a plan change a reactivation, a change-options read posted whole carries prices and account fields out of the page world, one line's products classifying another line's update — or an unknown target treated as normal — logs a plan change nobody made |
| `StarlinkOperationEventRecorder` + `ExternalChangeObserver` + `ProviderStopReading` + `OperationEventFingerprint` + `ClientOperationTime` | Who did what to which line, and when; a loosened performer/observer rule blames an employee for an external change, a loosened explanation hides one, a stop reading kept for a line nobody read stopped invents the evidence a supplier payment rests on, a weak replay check silently drops a real event, and a trusted wrong clock reorders one browser's operation against another's |
| `ProviderCurrentCycleUpgradeProof` + a `data_block_change` event's details | The only thing that binds a Priority line's new plan and price NOW rather than after the next cycle; a loosened match (another line, the monthly path, an untrusted time, a one-off bought before or after the operation, an operation a newer one cancelled or one older than what renews now, capacity that merely adds up) bills a customer's top-up as an upgrade, and a detail dropped on the way (observer, worker, outbox, fingerprint) holds a real upgrade for review or lets a replay change its target |
| `extension/auto-sync-queue.js` + `extension/ops/post-operation-sync.js` + their call sites in `background.js` / `ops.js` | Decides when LEVANT is synced after an operation, and as whom; a dropped pairing check runs one employee's kept sync under the next employee's token, a second writer of the queue loses another tab's sync, a report without its lease deletes a newer operation, a sync before its event is recorded logs the employee's own change as nobody's, an unpinned retry syncs the wrong line or account, an invented effective time syncs a stop that never happened, a sync on a read Starlink has not caught up with (or a newer wait that overwrites a scheduled stop) leaves LEVANT on the old state, and a broken retry leaves LEVANT wrong until somebody presses a button |
| `extension/ops/action-registry.js` + `ops/shortcuts.js` + `ops/overlay.js` + `ops/workspace-controller.js` + `ops/provider-reads.js` + `queryTelemetry` in `ops.js` + `POST …/operations/account-context` | Every surface's way into a Starlink write, and what the panel shows inside Starlink's page; a second path around the registry skips its lock and execution-time check, an untrusted event accepted lets the page operate a line, a shortcut that fires while typing or on `key` instead of `code` sends the wrong operation, a panel read outside `canSee()` or without the sensitive gate shows LEVANT's records to somebody the website would not, an unbounded start-up retry becomes a poll of the customer's Starlink, a parser widened past presence shows card details, and a workspace request that is not a GET — beyond the one proven telemetry-cache query, through its one door — is a write nobody pressed |
| `extension/event-outbox.js` + its wiring in `background.js` (`settingsForPairing`, `endPairing`, `pairingMutation`, `isOptionsPage`) | Holds operation events until LEVANT has them; a rebuilt body on retry is a refused event, a dropped pairing check — at the flush OR at the request, where a second token lookup lets a re-pair slip in — files one person's operation under another, an old token's late expiry unpairs the next person, a token or marker written outside `pairingMutation` (or a pairing message a content script can send) lets a check and a write be split by a new pairing — or a Starlink page swap the bearer token — and a widened `keepable()` persists what the page handed it |

## 5. Discipline ladder

### Lightweight (no plan needed)
- ≤3 files
- No new endpoint / no schema change / no new module
- No trust-sensitive area touched
- Pure refactor / typo / copy fix / one-page UI tweak
→ Just make the change. Run `/qa-check` if non-trivial. Open a PR.

### Full disciplined flow (planning required)
- Trust-sensitive (§ 4)
- New endpoint, new model, new migration, new module
- > 3 files modified or any cross-cutting change
- Architectural shift, dependency added, contract change
- New permission / new role / new audit action
→ Run `/plan-feature`. Wait for approval. Implement to plan. `/pre-merge-check` before opening a PR.

## 6. Extending the platform, and keeping the docs true

Before adding a doc, rule, skill, or command:
1. State the concrete recurring problem it solves.
2. Show why an existing piece can't be extended.
3. Default to extending. Default to deleting things that stop being used.

Fewer strong files beat many weak files.

**Always-loaded instructions are budgeted.** This file and every file under `.claude/rules/` load into every session — the rules' `globs:` key does not scope them. Together they stay at or under 100,000 characters, and no one file over 40,000 (`InstructionBudgetTest`). Reference material — an endpoint's contract, how a workflow runs — goes in `docs/` and is linked, never imported with `@`.

**Knowledge placement.** Every fact has one canonical home; everywhere else points to it instead of copying it.

| Knowledge | Its home |
|---|---|
| What the system actually does | the code and its tests — executable truth, above every document |
| An owner ruling, or a decision still open | [`DECISIONS.md`](docs/project/DECISIONS.md) |
| Architecture and source-of-truth ownership | [`ARCHITECTURE.md`](docs/project/ARCHITECTURE.md) |
| A workflow or business process | [`WORKFLOWS.md`](docs/project/WORKFLOWS.md) |
| A deploy or runtime requirement | [`OPERATIONS.md`](docs/project/OPERATIONS.md) |
| An endpoint's exact wire contract | its document under [`docs/contracts/`](docs/contracts/README.md) |
| A stable repository-wide operating rule, and navigation | this file — never a subsystem encyclopedia |
| A concise cross-cutting rule worth loading every session | `.claude/rules/` |
| Current state: the active PR, SHA and next step, decisions awaiting implementation, pointers into the docs | Claude's project memory — local, so never the only home of a business rule, architecture rule, security invariant or API contract |
| Implementation reasoning, plans, handoffs and test evidence | the pull request and its commits, not a new Markdown file |

At the end of substantial work, run a **knowledge placement review**: put each new fact in its row's home, once. When a fact moves from memory into the docs, memory keeps only a pointer and a status line, so a stale copy cannot override the repository.

**Documentation is part of the change.** A pull request that changes product behaviour, architecture, source-of-truth ownership, permissions or roles, a major workflow, an integration contract, or deployment / operational requirements updates, in the same pull request, its home above and any specialized document it touches — and [`docs/project/README.md`](docs/project/README.md) when the project's high-level description is affected. A bug fix that changes no observable or project-level behaviour needs none. A superseded document is deleted, not archived.

## 7. Reference docs

- [`docs/project/`](docs/project/README.md) — the canonical description of the system (start here)
- [`docs/contracts/`](docs/contracts/README.md) — every endpoint's contract and error code, one document per domain
- `.claude/rules/api-contract.md` — the cross-cutting API rules every endpoint keeps, and the map into `docs/contracts/`
- `docs/security/ROUTE_AUTHORIZATION_AUDIT.md` — every route and where its decision is made
- `docs/architecture/OPERATIONS_DASHBOARD.md` — every dashboard number: definition, source, timestamp, who sees it
- `docs/unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md` — the workbook ↔ server field contract
- `docs/unified-accounts/TELEGRAM_LOOKUP_ARCHITECTURE.md` — the lookup bot's search, limits and retries
- `extension/README.md` — Chrome extension internals
- `.claude/skills/` — narrow-domain knowledge
- `.claude/rules/` — rules loaded into every session, budgeted with this file (§ 6)
- `.claude/agents/` — specialist review agents
- `.claude/commands/` — slash-command workflows

## 8. Communication conventions

- Default to Arabic with the owner unless the owner explicitly requests English. Keep responses tight; reserve verbosity for genuinely complex explanations.
- For file references in conversation, use `path:line` format so they're clickable in the user's terminal.
- Don't commit unless explicitly asked. Never push to a branch without explicit approval. Never force-push to `main`. Never merge a PR — the owner or another reviewer reviews and merges.
- **No `Co-Authored-By` trailer on commits.** Explicit owner rule since 2026-09-22; it replaces the earlier trailer convention.
- One workstream, one branch: `git fetch origin`, then branch from the current `origin/main` — never continue new work on an old feature branch. Use cohesive commits, don't rewrite unrelated history, and report the exact base and HEAD SHAs.
- `origin/main`, the current code and the current tests outrank memory, old branches and pasted reports. Branches that exist only as history (`backup/dedicated-entity-inventory`, `chore/excel-vba-manual-import`, `test/readiness-alert-carries-no-hierarchy`) are not resurrected or merged without an explicit request.

## 9. Production authority and the local environment

- **Claude has no production authority.** No deploying, no SSH that changes state, no production migrations, seeds, resets or imports, no generating production invoices, no Cloudflare/DNS, no touching live queues or restarting services — unless the owner explicitly asks for that specific action. The default loop is investigate → implement locally → test → commit/push only when asked → report.
- **Prove a database is local before any destructive command.** Before `migrate`, `migrate:fresh`, `db:seed`, a reset or any other destructive Artisan database command, inspect the resolved `APP_ENV`, `DB_CONNECTION`, `DB_HOST`, `DB_PORT` and `DB_DATABASE` — without printing secrets — and prove the target is a local development database. If there is any doubt, stop. Without a `.env`, Laravel's defaults resolve to `APP_ENV=production` and MySQL `127.0.0.1:3306/forge`: running on a laptop does not make an environment local.
- **Never rotate `APP_KEY`.** Run `php artisan key:generate` only when `APP_KEY` is genuinely empty, never as a setup reflex.
- **The default suite is sealed; the MySQL suite is not.** `phpunit.xml` pins SQLite `:memory:`, so `composer test` never reaches a real database. `composer test:mysql` (`phpunit.mysql.xml`) pins only the database name (`starlink_helper_concurrency`) and takes `DB_HOST` and the credentials from `.env`, and every test truncates. Check where `.env` points before running it.
- **Known macOS-only test failures.** macOS libc's `iscntrl()` under PHP's forced `C.UTF-8` classifies bytes 0x80–0x9F as control characters, so `parse_url()` rewrites them to `_`. A test that puts un-encoded Arabic in a URL (`?search=الزهور`) then searches for mangled text. Production is unaffected: real clients percent-encode, and Linux glibc does not classify those bytes as control characters. `urlencode()` the term in the test. Separately, `phpunit.xml` does not pin `STARLINK_INTAKE_WEBHOOK_SECRET`, so a webhook test that reads it passes only where a `.env` supplies it.
