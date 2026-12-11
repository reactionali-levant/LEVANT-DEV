# API contracts

Each endpoint's exact contract: what it takes, what it answers, every refusal,
who may call it, and what it must never say. One endpoint is described in ONE
document, and every document uses the codes registered in
[ERROR_CODES.md](ERROR_CODES.md) rather than redefining them.

- **Read the document for your subsystem before changing it** — its routes, the
  refusals its services raise, or a client that calls it (the SPA, an
  extension, a bot) — and update it in the same change. These documents are not
  loaded into a Claude session on their own; only the cross-cutting rules are.
- **The rules every endpoint keeps** — the error envelope, Arabic wording,
  unknown outcomes, authorization at the service, server-side privacy — are
  [`.claude/rules/api-contract.md`](../../.claude/rules/api-contract.md).
- **What the system is and why** — modules, data ownership, workflows, owner
  rulings — is [`docs/project/`](../project/README.md). This directory is the
  wire contract only.
- **Current code and tests outrank these documents.** Where they disagree, the
  document is what gets fixed ([CLAUDE.md](../../CLAUDE.md) § 6).

## Which document

| You are changing… | Read |
|---|---|
| an error `code`: its meaning, its HTTP status, or a new one | [ERROR_CODES.md](ERROR_CODES.md) |
| platform roles, person-level permission overrides, the central access summary, account scope | [PLATFORM_AUTH_ACCESS.md](PLATFORM_AUTH_ACCESS.md) |
| one account edit (hierarchy, status and columns in one transaction), the bulk edit of selected rows, `ameen_code` | [ACCOUNTS_IMPORTS_MASTER_DATA.md](ACCOUNTS_IMPORTS_MASTER_DATA.md) |
| the workbook's row sync and its per-row reasons, reference data from the workbook, Distribution Place reads and links | [ACCOUNTS_IMPORTS_MASTER_DATA.md](ACCOUNTS_IMPORTS_MASTER_DATA.md) |
| a Supervisor's approve / reject, an Operator's conversion, a trusted initiator's own New Activation, the plan-change pair on a Request Center row | [INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md) |
| «إحالة للمورد» (supplier handoff) or «طلبات المورد» (supplier tasks), on the web or in the Operator bot | [INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md) |
| Operator Classifications, or Operator / Supervisor / Sender administration and its delegated keys | [INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md) |
| announcements: the audience, its preview, sending and re-sending, a run's history | [INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md) |
| how a Starlink page names an account (device identity, company login), billing-mailbox reservations, the operations report | [STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md) |
| the LEVANT panel (account-context), the «تغيير الباقة» execution claim, provider sync, the Starlink operations log | [STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md) |
| the mail helper's reset-link fetch and its reasons | [STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md) |
| the supplier ledger: capture, correction and deletion, whole-dollar amounts, the daily breakdown, invoice attribution | [PROVIDER_BILLING.md](PROVIDER_BILLING.md) |
| شهر الفوترة, تاريخ الاستحقاق, the manager's eleven columns, day settlement, filters, the export, الرقم, the supplier's note, invoice evidence | [PROVIDER_BILLING.md](PROVIDER_BILLING.md) |
| the home dashboard, the rows behind a card, the dashboard files | [DASHBOARD.md](DASHBOARD.md) |

## By route

| Route | Document |
|---|---|
| `/api/platform/admin/access/*`, `/api/accounts/access/*` | [PLATFORM_AUTH_ACCESS.md](PLATFORM_AUTH_ACCESS.md) |
| `/api/platform/requests/*`, `/api/platform/intake/*` | [INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md) |
| `/api/platform/admin/intake/*`, `/api/platform/admin/telegram/bots/*` (the Intake bot's status), and the classification page's `/api/accounts/master-data/admin/classifications/{id}/operators` | [INTAKE_REQUEST_CENTER.md](INTAKE_REQUEST_CENTER.md) |
| `/api/platform/dashboard/*` | [DASHBOARD.md](DASHBOARD.md) |
| `/api/accounts/starlink-accounts/*`, `/api/accounts/starlink-accounts-export`, `/api/accounts/excel-sync/rows`, `/api/accounts/reference-data/*`, `/api/accounts/master-data/admin/*`, `/api/accounts/commercial-plans/*`, `/api/accounts/commercial-plan-configurations/*`, `/api/accounts/commercial-plan-block-rules/*`, `/api/accounts/provider-products/*/classification` | [ACCOUNTS_IMPORTS_MASTER_DATA.md](ACCOUNTS_IMPORTS_MASTER_DATA.md) |
| `/api/starlink/operations/*`, `/api/starlink/billing-account/reservations`, `/api/starlink/fetch-reset-link` | [STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md) |
| `/api/accounts/starlink-operations/*` (the operations log page), `/api/accounts/activation-data-entry` (the history a sync closes) | [STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md) |
| `/api/starlink/provider-billing/*`, `/api/accounts/provider-billing/*` | [PROVIDER_BILLING.md](PROVIDER_BILLING.md) |

## Not here

- **Where each route's authorization decision is made** —
  [ROUTE_AUTHORIZATION_AUDIT.md](../security/ROUTE_AUTHORIZATION_AUDIT.md),
  required for every new route.
- **The workbook ↔ server field mapping** —
  [EXCEL_ROW_SYNC_CONTRACT.md](../unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md).
- **What each dashboard number means** —
  [OPERATIONS_DASHBOARD.md](../architecture/OPERATIONS_DASHBOARD.md).
- **Telegram callbacks and copy** live in code and tests; what may reach
  Telegram is [ARCHITECTURE.md](../project/ARCHITECTURE.md) § 5.
- **Login, two-factor and pairing** have no contract section yet.

## Adding to these documents

A new endpoint goes into the document whose routes it shares; a new error code
into [ERROR_CODES.md](ERROR_CODES.md). A new document is added only when an
endpoint fits none of these, and is listed in both tables above —
`ProjectDocumentationTest` fails on a contract document this map does not link.
None of these files is loaded into every session, so length here costs nothing
at startup; the always-loaded instructions are budgeted by
`InstructionBudgetTest`.
