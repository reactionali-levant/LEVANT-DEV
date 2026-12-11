# LEVANT — project overview

This is the authoritative high-level description of the current system. Read
it before substantial work; when it disagrees with older material, current
code and tests win, and this document is what gets fixed.

## What LEVANT is

LEVANT is the internal operations platform of a company that runs a large
estate of Starlink devices for its business customers. It keeps the record of
every account and device, files and routes customers' requests, drives
activation with the external supplier, lets employees operate Starlink
accounts safely from inside Starlink's own website, records what the supplier
paid Starlink, and bills each customer branch.

It is one Laravel application with a React dashboard, Chrome extensions,
three Telegram bots and an Excel workbook integration. Two extensions are in
use — the unified employee extension and the supplier's billing extension;
two older report extensions stay in the repository, disabled, and are not a
working rollback (see Surfaces). The code is generic
("internal tools platform"); user-facing copy is Arabic, right-to-left, and
deliberately avoids naming third-party services in installed extensions.

## Surfaces

| Surface | Who uses it | What it does |
|---|---|---|
| Web dashboard (`resources/js`) | employees, Finance, Supervisors, Senders | accounts, hierarchy, Request Center, supplier ledger, invoices, dashboard, access administration |
| Unified Starlink extension (`extension/`) | employees | verification codes and password-reset links; the full-screen LEVANT workspace inside Starlink: live reads, provider sync, plan and device comparison, guarded provider actions |
| Supplier billing extension (`extensions/levant-supplier-billing/`) | the external supplier | records what the supplier paid Starlink per account; sent to the supplier directly, never listed in the Hub |
| Retired report extensions (`extensions/levant-ops-report/`, `extensions/levant-report-helper/`) | nobody | superseded by the unified extension; their Hub catalog rows are `disabled` (downloads refused). Kept in the repository but not a working rollback: the ops-report send was removed with its leaked bot token, and its billing flow picks the mailbox in the browser instead of the server allocator. Deleting them (recipes, catalog rows, server ZIPs) is an open owner decision. Never run beside the unified extension |
| Intake bot | Senders, Supervisors, Operators, the supplier | filing requests, approvals, Operator work, activation dispatch, supplier handoffs and tasks |
| Mail-code bot | employees | verification codes over Telegram |
| Account lookup bot | linked platform users | read-only account cards within the user's scope |
| Excel workbook sync (`integrations/levent-excel-sync/`) | Data Entry | transitional: syncs workbook rows and Data Entry follow-ups |

## Responsibilities

- **Account estate:** one account table (`starlink_accounts`) holding identity,
  hierarchy, status and LEVANT's financial view; the hierarchy
  Classification → Entity → «الجهة الفرعية» (Distribution Place).
- **Intake:** Sender requests, Classification Supervisor approval where
  required, Operator work, request conversion, plan-change requests, Supplier
  Handoff, standalone Supplier Tasks — with requester payment privacy.
- **Commercial plans:** administrator-published offers, request-time customer
  price snapshots and ID-based Plan Change across web, Telegram and the guarded
  extension. Both dynamic rollout gates default OFF; real scheduled provider
  behavior remains unverified (see OPERATIONS). Priority-style plans sell
  published data-block configurations at a LEVANT fixed final price or base +
  per-block price, frozen into an immutable quote at filing; they are never
  written to Starlink until the block write is captured (ARCHITECTURE § 6).
- **Fixed-plan sync:** separately reviewed provider read signatures can propose
  an exact fixed plan and frozen price binding; automatic application is a
  separate default-off rollout, never a Starlink write.
- **Activation:** stock and serial decisions, the supplier's activation, and
  Billing's terminal decision.
- **Starlink operations:** provider sync (Starlink → LEVANT), reactivation
  (ended line and Standby), pause, approved plan changes, billing contacts,
  with an append-only operation log.
  Provider service-end schedules are tracked separately in UTC: a due date
  marks a local unverified state, never a confirmed provider stop or billable
  event. Fresh provider reads import explicit cancellation or confirm a stop.
- **Money:** the supplier ledger (what the supplier was charged), day
  settlement, and customer invoices per classification.
- **Access:** roles, per-person permissions and account scope, administered in
  one place.

## Boundaries

| System | Owns | LEVANT's stance |
|---|---|---|
| Starlink | the live service line, products, billing | read through the employee's own session; LEVANT writes only through guarded extension actions; a sync makes Starlink authoritative for line status |
| The supplier | paying Starlink, activating devices, payment tasks | evidence, never authority; acts through Telegram buttons and its own extension |
| Telegram | message transport | a third-party channel: no classification or place names, no internal finance, no requester payment talk |
| The Excel workbook | Data Entry's working file | a transitional dependency, still in production use; LEVANT intends to retire it but the cutover is not done |
| Customers' branches | their own requests | see only their own scope and their request's ordinary outcome |

## Where to start

1. This page.
2. [ARCHITECTURE.md](ARCHITECTURE.md) — modules, data ownership, access
   control, trust boundaries, the extension and the Excel bridge.
3. [WORKFLOWS.md](WORKFLOWS.md) — intake, activation, stop/reactivation, plan
   change, supplier handoff and tasks, provider sync, Data Entry, billing.
4. [DECISIONS.md](DECISIONS.md) — owner rulings not to reverse by accident,
   and open decisions.
5. [OPERATIONS.md](OPERATIONS.md) — deploy, scheduler and queue, rollout flags,
   extension release order, health checks, recovery, backups.
6. [CLAUDE.md](../../CLAUDE.md) — the engineering operating manual (safety,
   testing, git), and `.claude/rules/` for file-specific rules, including the
   cross-cutting API rules (`.claude/rules/api-contract.md`).
7. [`docs/contracts/`](../contracts/README.md) — the exact API contract of every
   endpoint, one document per domain.

Local setup: the root [README.md](../../README.md).

## Specialized documents

Kept beside their subject because their detail would make this set worse:

| Document | Purpose |
|---|---|
| [`docs/contracts/README.md`](../contracts/README.md) | every endpoint's contract and error code, mapped by task and by route |
| [`docs/security/ROUTE_AUTHORIZATION_AUDIT.md`](../security/ROUTE_AUTHORIZATION_AUDIT.md) | where each route's authorization decision is made (required for every new route) |
| [`docs/architecture/OPERATIONS_DASHBOARD.md`](../architecture/OPERATIONS_DASHBOARD.md) | definition, source and audience of every dashboard number |
| [`docs/unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md`](../unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md) | the workbook ↔ server field contract |
| [`docs/unified-accounts/TELEGRAM_LOOKUP_ARCHITECTURE.md`](../unified-accounts/TELEGRAM_LOOKUP_ARCHITECTURE.md) | the lookup bot's search, limits and retries |
| [`docs/request-process-flow.md`](../request-process-flow.md) | Arabic brief of request flow for the infrastructure / WAF team |
| [`extension/README.md`](../../extension/README.md) | the unified extension's internals |
| [`integrations/levent-excel-sync/INSTALL.md`](../../integrations/levent-excel-sync/INSTALL.md) | installing the workbook's VBA pack |
| [`tools/telegram-sender-import/README.md`](../../tools/telegram-sender-import/README.md) | bulk-importing intake Senders |
| [`app/Modules/ExcelLab/Services/Templates/README.md`](../../app/Modules/ExcelLab/Services/Templates/README.md) | ExcelLab workbook templates (module currently unmounted) |
| [`.impeccable.md`](../../.impeccable.md) | the visual design brief |

## Keeping this documentation true

This set is a living contract, not a history. Every meaningful change that
alters product behaviour, architecture, source-of-truth ownership, permissions
or roles, a major workflow, an integration contract, or deployment and
operational requirements must, in the same pull request:

- update this README when the project's high-level description is affected;
- update the relevant supporting document (ARCHITECTURE, WORKFLOWS, OPERATIONS
  or DECISIONS) and any specialized document it touches.

A bug fix that changes no observable or project-level behaviour needs no
documentation change. Plans, handoffs and progress notes belong in pull
requests, not in new files here; superseded documents are deleted, not
archived.
