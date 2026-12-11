# Accounts, imports and master data

The account record and the ways it is written — the account edit, the bulk
edit of selected rows, `ameen_code`,
the workbook's row sync and the reference data it creates on confirmation —
and the master-data reads of a Distribution Place. Routes under
`/api/accounts/*`, except account access
([PLATFORM_AUTH_ACCESS.md](PLATFORM_AUTH_ACCESS.md)), provider billing
([PROVIDER_BILLING.md](PROVIDER_BILLING.md)) and the Starlink operations log
([STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md)).

The workbook ↔ server field mapping is
[EXCEL_ROW_SYNC_CONTRACT.md](../unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md);
Smart Import's refusals are registered in [ERROR_CODES.md](ERROR_CODES.md); the
account table's rules are [ARCHITECTURE.md](../project/ARCHITECTURE.md) § 3.

## One account edit is one transaction — `PATCH /api/accounts/starlink-accounts/{id}`

An edit can touch three domains at once: where the account is filed
(`classification_id` / `entity_id` / `distribution_place_id`), its
`service_status`, and its ordinary columns. Each is a separate act with its own
permission, its own validation and its own audit action — and all of them commit
together or none of them does.

`UnifiedAccountService::applyEdit()` owns that; the controller only hands over
the validated body. Authorization is taken BEFORE the transaction opens, so a
denial is audited outside it and survives the rollback that refuses the writes.

Inside the transaction, the ordinary columns are applied before the service
status transition. Its guard therefore sees the identifiers the submitted
edit will leave: clearing a serial and entering ready stock can succeed when
the other stock rules allow it; adding a serial with that transition refuses
the entire edit. Clearing a serial does not erase activation history or an
active activation job. A status refusal rolls back the columns, location and
their audits together.

Omitting the status, or echoing its unchanged value, cannot add or replace a
serial while leaving the account ready. That check applies only when the
normalised serial actually changes to a nonempty value on the locked row.
Unrelated corrections to legacy inconsistent rows, an unchanged serial
echo, and clearing a serial remain allowed under their existing permissions.

The drawer uses the separate `can_update_service_status` capability for the
status control, and `can_update_location` enables saving a location-only
edit. Every field refusal is shown by field name in Arabic, including a
single error; status refusals explain the active-job, serial or prior-
activation restriction instead of showing a raw exception code.

**The Place is optional** (2026-11): a create (`POST /api/accounts/starlink-accounts`)
or a move may name a Classification and an Entity with `distribution_place_id:
null`, filing the account at the Entity as a whole. `HierarchyValidator` still
requires the Classification and the Entity (`hierarchy_incomplete`), and the
destination must be one its author can see afterwards
(`AccountScopeResolver::wouldSee()`, the same OR as the row filter): a user who
holds only a Place of that Entity is refused `distribution_place_required`, and
a sibling Place they do not hold `hierarchy_outside_scope`. A detach (three
`null`s) is refused `hierarchy_outside_scope` unless the actor sees the whole
estate, since nobody scoped could see the detached account. Smart Import and
the Excel sync already accepted a blank Place and are unchanged — an absent
column keeps the value, a present blank cell clears it, clearing a parent
clears what hangs under it even when the child's column is absent, and a named
child under an explicitly blank parent is refused `contradictory_hierarchy`
(held at the Place level by `SmartImportPartialHierarchyTest` and
`ExcelAccountSyncTest`); their
authority is the explicit import keys (estate-wide) or a Classification
assignment, and neither asks the destination-visibility question.

The create request folds Arabic-Indic (٠-٩) and Persian (۰-۹) digits in
`account_number` to ASCII before validation, so «١٢٣٤» is account `1234` and
collides with it (`account_number_taken`). Only digits are folded: «م» is never
read as the Mini prefix. The drawer also sets the device type from the number
as it is typed (`M…` Mini, a digit Standard); the server still validates both.

`GET /api/accounts/master-data/entities/options` adds `requires_place: bool` to
each option — true when this reader reaches the Entity only through a Place
grant, so the form can say before Save that a Place must be chosen.
`…/distribution-places/options` offers a Place-scoped reader their own Places
only, not the sibling Places of their Entity.

They used to be three separate transactions orchestrated by the controller, in
that order, so a request that moved an account and then failed on a duplicate
serial committed the move, refused the rest, and left `account.location_changed`
in the log describing a move the operator never got.

## A bulk edit of selected rows — `POST /api/accounts/starlink-accounts/bulk/{preview,apply}`

One change to 1–100 accounts the employee chose — kept by the page across
searches, filters, sorting and pages (DECISIONS.md, 2026-11-15) — all of it or
none of it. `preview` is `auth + 2fa.verified`; `apply` adds
`2fa.fresh:15`, as the one-row edit's sensitive writes do.

```json
{ "ids": [12, 13, 40], "operation": "location",
  "value": { "classification_id": 1, "entity_id": 4, "distribution_place_id": 9 } }
```

| `operation` | `value` | Permission (with `starlink-accounts.view`) |
|---|---|---|
| `service_status` | an approved status or a known alias; never cleared | `starlink-accounts.service-status.update` |
| `location` | `classification_id` and `entity_id`; `distribution_place_id` must be present and may be `null` (the Entity as a whole) — a missing key is refused, never read as "no Place" | `starlink-accounts.update.location` |
| `ownership_type` | text ≤ 120, or `null` / blank to clear | `starlink-accounts.update` |
| `account_type` | the `type` column («النوع», never the device type): text ≤ 120, or `null` / blank to clear | `starlink-accounts.update` |
| `financial_status` | text ≤ 120, or `null` / blank to clear | `starlink-accounts.update` **and** `starlink-accounts.sensitive-fields.view` |
| `notes` | `{mode: "append" \| "replace", text}` (text ≤ 5,000, not blank) or `{mode: "clear"}` (no `text`) | `starlink-accounts.notes.update` |
| `due_date` | `"YYYY-MM-DD"`, a date that exists (`invalid_due_date` otherwise); `payment_date` becomes its day | `starlink-accounts.update` |
| `billing_account` | a mailbox the allocator's grammar reads, `bg.D` or `bg.D.NN` in either separator (`invalid_billing_account` otherwise), stored in its one spelling; never null | `starlink-accounts.update` **and** `starlink-accounts.sensitive-fields.view` |
| `plan` | a fixed commercial plan's id with a current USD price (`commercial_plan_unavailable` otherwise) | `starlink-accounts.update`, `starlink-accounts.sensitive-fields.view` **and** `starlink-plans.manage` (EXPLICIT_ONLY) — `AccountCapabilities::canChangeCommercialPlan()` |

`notes`: `append` puts the text on a new line under each row's notes (trailing
blank space trimmed; on an empty row it is the whole note) and refuses a row it
would take past 5,000 characters (`notes_too_long`); `replace` sets it; `clear`
empties it. A blank text in `append`/`replace` is `notes_text_required`, never
read as a clear; `text` beside `clear` is `validation_error`. Each row is
written by the one-row notes writer (`account.notes_changed`, before and
after).

**An append is applied once.** Every other bulk edit sets a target, so applying
it again finds the rows there. An append adds — and when the server committed
one and the answer was lost, retrying the same preview appended the line again
on every row. So an `append` preview returns `preview_token` — opaque, signed,
bound to the actor, the selection and the exact text, expiring after a day —
carrying an **operation id** (random, 128 bits) and, for each selected row, a
keyed hash of the notes it read (never the note). Its apply must send it back.
Under the row locks (taken in id order, so two applies of one token queue):

| Found | Answer |
|---|---|
| the operation already recorded — a retry after a lost answer | `200 {…, changed: 0, unchanged: 0, already_applied: N}`; nothing written, whatever the notes hold now; audited `account.bulk_edit_already_applied` |
| every row as previewed | the ordinary apply; the operation is recorded (`account_bulk_applications`, unique, with its `operation`) in the same transaction |
| any row written since the preview | `bulk_rows_refused`, naming each such row `notes_changed_since_preview` |

The identity, not the notes, answers "was this done": a later edit that put the
notes back as the preview read them does not make the retry look new (an
earlier version compared the notes alone, and re-appended). No text is
deduplicated: the same line written again on purpose is a new preview — a new
operation — which reads the notes with the line in them. A missing token on an
append's apply, or a `preview_token` anywhere else (a preview, any other
operation), is `validation_error`; a token for another person, selection or
text, one older than a day, or one that is not the server's, is
`bulk_preview_invalid`. The permission is asked before the token is read.
Records are pruned after two days by the scheduled `model:prune`
(`AccountBulkApplication`), when no token can match them. A `plan` change is
bound the same way (below).

**The due date** (owner, 2026-11-15) writes `payment_due_date` and
`payment_date` (that date's day) together through the one-row writer; the
billing account is never touched with them. The preview adds
`due_date: {date, payment_day, this_month, moves_at_refresh, short_months,
billing_day_changes, billing_review: {other_day_mailbox, no_mailbox}, timezone}`:
what the daily refresh makes it (`this_month` — the billing day in the CURRENT
month, application timezone, clamped to a short month's last day — so a date
in another month holds only until the next refresh, and the day holds), and how
many changed rows have a mailbox for another billing day or none, to review.
`billing_review` is counted from `billing_account`, a sensitive column, so it is
present only for a person who also holds `starlink-accounts.sensitive-fields.view`
and **omitted** for anybody else — the due date itself asks only
`starlink-accounts.update`, and counted for an ordinary employee a one-row
preview per day answered whether that account has a mailbox and its billing
day (review 2026-11-19). Provider Sync writes both fields again from Starlink
when the line is next synced: the change is not permanent.

**The billing account** (owner, 2026-11-15) is set even past the 75 per mailbox
`BillingAccountAllocator` keeps. The preview adds `billing_account: {mailbox,
mailbox_day, joining, capacity, other_day, count_visible}` and, for somebody
whose scope is the whole estate (`count_visible: true`), `{current, resulting,
over_capacity}` — the allocator's own count (accounts plus holding
reservations), estate-wide, so never given to a scoped reader. Not a refusal:
`over_capacity` is said, and applied. A row the allocator is reserving a
mailbox for refuses by row (`billing_account_reservation_holding`). Starlink is
not written, and a mismatch with its billing contact refuses nothing.

**The plan** (owner, 2026-11-15) is set through `AccountCommercialPlanChange`
on every row — its holds (`account_plan_configuration_owned`,
`account_plan_change_busy` by row), the current USD price, history from now
(source `account_bulk_edit`, never backdated), audit
`account.commercial_plan_set_from_edit` with `channel: account_bulk_edit`.
What Starlink last read refuses nothing. The preview adds `plan: {target,
sync_mode, outcomes: {matches_target, differs_from_target, reading_unmatched,
no_reading, provider_change_pending}, rows[] {account_id, account_number,
current_plan, outcome, read_plan_name, observed_at}, billing: {ledger_visible,
business_month, issued_payments, unissued_payments}}` (the ledger counts only
for a ledger reader) and a `preview_token` (AccountBulkPlanBasis: the
operation id, the price shown, each row's plan fields as read; a day's life).
Apply requires it: a retry of an applied operation writes nothing
(`already_applied`); a row whose plan fields moved since is refused by row
(`account_plan_change_stale`); a price that moved refuses the whole change
(`account_plan_change_stale`). Starlink is not written; a later sync may bind a
line back to the plan it reads.

Nothing else is a bulk edit: not an identifier (account number, name, serial,
KIT, UT, ACC), the device type, `ameen_code`, activation data, archive or
delete; the billing day only with the due date (`AccountBulkOperation`;
DECISIONS.md, 2026-10-17 and 2026-11-15).

**Shape.** `ids` is 1–100 positive integers, **distinct** — a duplicate is
refused (`validation_error`), not folded, so a selection is exactly the rows it
names. An unknown `operation`, or a value of the wrong shape, is
`validation_error`; a status that is not approved is
`service_status_not_approved`. `row_color` was a fourth operation until
2026-11-14 and is an unknown one now (`validation_error` on `operation`): nobody
sets a row's colour by hand, and `PATCH …/starlink-accounts/{id}/row-color` is
gone too. A colour already stored is kept and still sent as `row_color`.

**Who and which rows, every call.** The actor is re-read from the database
(disabled or deleted: `permission_denied`, 403) and must hold view plus the
operation's own key — a per-person deny row withholds it here as on one row.
A reader on the restricted projection (a Sender, a Classification Supervisor)
runs no bulk edit whatever they hold, `permission_denied`: the preview's
counts and refusal reasons would describe columns that table does not show.
Every id goes through `AccountScopeResolver`: one missing or out-of-scope id
refuses the request `account_not_found` (404), the identical body either way.
A move's destination answers the one-row edit's codes, scope included
(`hierarchy_outside_scope` 403, `entity_outside_classification` /
`place_outside_entity` 422, `*_not_found` 404).

**Rows that cannot take it.** A status the transition rules refuse on that row
(`ServiceStatusTransitionService`), or a move `AccountRelocationPolicy`
refuses (a reservation, an active activation job), refuses the WHOLE request
`bulk_rows_refused` (422) with `rows[] {account_id, account_number, code}`.
The one-row admin move does not consult the relocation policy; a mass move
does, as the Excel sync does.

**Preview** writes and audits nothing and authorises nothing:

```json
{ "operation": "service_status", "selected": 10, "changes": 8, "unchanged": 2,
  "target": { "service_status": "إيقاف مؤقت" },
  "before": [ { "value": "فعال", "count": 8 }, { "value": "إيقاف مؤقت", "count": 2 } ],
  "blocked": [], "can_apply": true }
```

`target` names a move's destination (`{classification, entity,
distribution_place}`, each `{id, name}`), a notes change as `{notes: {mode,
text}}`, and a financial status as `{financial_status, free}` — `free` by the
invoice's own rule (`InvoicePopulation::isFree()`). `before` groups the rows'
current values (a move's by the three names; notes only as `{notes: "written"
| "empty"}`, never quoted), most frequent first, in at most eight entries —
past that the eighth is `{other: true, count}` for the rest. A financial status
preview adds `billing: {becomes_free, stops_free}`, counted over the rows it
changes: «مجاني» is the one value the invoice reads, so a row entering it is
priced 0.00 (and filed in مجاني.xlsx) and a row leaving it is priced on its
plan again, for every payment no issued invoice holds yet; an issued invoice
keeps its amounts and bucket (DECISIONS.md, 2026-10-31). `can_apply` is false
while anything is blocked or nothing would change.

**Apply** re-does every check above inside one transaction, locking the
selected ids by primary key in ascending order before the scope is asked — two
bulk edits over overlapping selections queue on the first shared row rather
than deadlock — and decides every row again as it is now. Each changed row is written by the one-row edit's own
`UnifiedAccountService` method, with its own audit row; a refusal on any row,
or any failure, rolls back every row and every audit row with it. Rows already
at the target are left alone. It answers
`{operation, selected, changed, unchanged}` (and `already_applied` for a
retried append, above).

**A kept selection, read back** — `POST …/bulk/selection` `{ "ids": [...] }`
(`auth + 2fa.verified`, reads only). Because the page keeps a selection across
searches and pages, a chosen account can be deleted, or leave the employee's
scope, before the edit; the preview then refuses the whole selection
`account_not_found` without saying which. This says which:

```json
{ "accounts": [ { "id": 12, "account_number": "ST-12", "account_name": "…" } ],
  "unavailable": [40] }
```

`accounts` are the ids the preview would take now (archived rows included, as
the preview includes them), sorted by id, named as the table names them;
`unavailable` is every other id, deleted and out of scope in one list without a
reason — the same answer the preview's refusal gives, so nothing is probed. The
same shape rules as a bulk edit (1–100 distinct ids, `validation_error`), and
only for somebody offered a bulk edit (`AccountCapabilities::bulkOperationsFor()`
non-empty — view, the full projection, an operation's keys), else
`permission_denied`. No audit row: it writes nothing. The page marks the
unavailable accounts and removes them only when the employee does.

**Audit.** Besides the per-row actions, one `account.bulk_edited` (success,
inside the transaction) or `account.bulk_edit_refused` (denied, outside it, so
it survives the rollback) with the operation, the target, the sorted
`account_ids` and, on a refusal, its `reason` and `refused_rows[] {account_id,
reason}`. No account field values.

**Who may filter on what.** A filter discloses the fields its predicate reads,
row by row, so a person may supply a filter only when their account projection
carries every one of those fields (`AccountListFilters::READS`, the same rule
for the list and the export). On the restricted projection (a Sender or a
Classification Supervisor, whatever permission rows they hold) that refuses
`origin`, `device_type`, `allocation_status`, `availability_status`,
`is_active`, `has_unresolved_hierarchy`, `has_row_color`, `has_active_job`,
`missing_inventory_data`, `missing_allocation_order`, `missing_device_type`,
`pending_classification_key` and `financial_status` — the last even with a
sensitive-fields grant. On the full projection only `financial_status` waits on
`starlink-accounts.sensitive-fields.view`. A refused filter is `validation_error`
(422) naming the key, the same answer whatever value was asked; it used to be
accepted (or, for `financial_status`, silently skipped, which answered every row
in scope). A null value (including an empty string normalised to null) is no
filter at all.
Boolean filters retain their type validation even when prohibited: an empty
JSON array is rejected with 422, never interpreted as false. For `is_active`
and `has_active_job`, an authorised reader can still supply false, 0 or "0" to
select the negative predicate. The sort keys follow the same
rule (`sortable_columns`), and the free-text search matches the pending import
name only on the full projection (review of #144, 2026-11-14).

**The filter options** on `GET /api/accounts/starlink-accounts/filters` are
computed inside the reader's scope. `filters` lists the keys this person may
supply, for the page to draw only those. `ownership_types` and `payment_dates`
(the billing day as stored, `'18'`, in day order; added 2026-11-14) are trimmed,
because the `ownership_type` and `payment_date` filters compare `TRIM(column)`;
`payment_due_dates` are `Y-m-d`. All three columns are in the restricted
projection, so every reader is offered them. `financial_statuses` is filled only
for a person who may filter on it.

**The table's hint.** `GET /api/accounts/starlink-accounts/filters` carries
`bulk_operations` (the operations this person holds, in the bar's order; `[]`
draws no checkboxes, and is all a restricted-projection reader gets) and `bulk_max_rows` (100). A hint for drawing the table —
every call above decides again.

## `ameen_code` — رمز الأمين

Finance metadata: the account's identifier in `الأمين`, their external
accounting program. LEVANT does not integrate with it and stores only the code.

Free-form **text**, always. No grammar, no uniqueness, no range, no generation,
and never modelled as a number — `00012345` is not `12345`, and a code past
fifteen digits does not survive a float. The 255-character bound is the
platform's ordinary text-column boundary, inherited, not a rule about Ameen
codes.

Sensitive, on the existing financial boundary rather than a new permission: it
is in `StarlinkAccount::SENSITIVE_FIELDS` and `CATEGORY_FINANCIAL`, so writing it
needs `starlink-accounts.sensitive-fields.view` exactly as `billing_account`
does — on the account page, and in Smart Import, which withholds all four
financial columns (`StarlinkAccount::sensitiveColumns()`) from an importer
without the key and reports `sensitive_permission_missing` in the preview's
and the result's `withheld` counts. It is omitted (not nulled) from the
payload without it, it is absent from
the restricted projection and the scoped export, and it is in
`AccountCardFormatter::NEVER_SENT` so it never reaches Telegram.

It replaced `temp_need` (مؤقت للحاجة) by rename, so existing values carried
across. `temp_need` no longer exists.

## The account export — `GET /api/accounts/starlink-accounts-export`

`?format=xlsx|csv` (default `xlsx`) plus the list's own filters, so the file is
what the person was looking at. Both endpoints validate one filter list, for
this person (`AccountListFilters::rulesFor()`): the export used to keep a shorter
one, and a filter missing from it — ownership, due date, billing day, origin,
the inventory filters — was dropped, so the file held every row in scope
(fixed 2026-11-14; `AccountFilterExportParityTest`). Either `starlink-accounts.export` or
`starlink-accounts.export.scoped` may invoke it; neither decides what is in the
file. The rows are `AccountScopeResolver`'s, in `account_number` order.

**The columns are the table's.** A column the person's table shows is in their
file unless `AccountExportService::NOT_EXPORTED` names it and why: the live
activation badge and the retired Intake Party name. The restricted projection
(a Classification Supervisor or a Sender) gets exactly its eighteen table
columns, «حالة الخدمة», «الباقة» and «تاريخ التفعيل» included, and never a
sensitive one, whatever permission rows the person holds. The full file adds
four columns the table no longer draws (`EXPORT_ONLY`), and the sensitive
`financial_status`, `billing_account`, `ameen_code` and «القيمة المالية» (the
table's `financial_value`, the stored `financial_value_amount` as the table
prints it) only behind `starlink-accounts.sensitive-fields.view`, last in the
file. The CSV reader takes «القيمة المالية» back, where an empty cell clears
the price; a file without the column leaves it alone. `ExportColumnParityTest` holds the
file and the table to each other. `activated_at` and `updated_at` are
`Y-m-d H:i:s` on the application clock (UTC), whose date is the one the table
shows; `package` is the table's label, and an unknown package an empty cell.

**Both formats stream.** A value is never a formula: XLSX writes every value as
a text cell, unchanged — an inline string (`t="inlineStr"`), so the file has no
shared-string table — and CSV prefixes one apostrophe to a value starting with
`=`, `+`, `-`, `@`, a tab or a carriage return. XLSX keeps the right-to-left
sheet and the owner's status colours on the account-number and status cells.

**Limits** are per format and sent as `export_limits` by
`GET /api/accounts/starlink-accounts/filters`: 10,000 rows for CSV, 7,500 for
XLSX (`accounts.export`, where the measurements are). Above its format's limit
the export is refused with `export_too_large` (422) before anything is written.

## Per-row reasons — `POST /api/accounts/excel-sync/rows`

This endpoint answers `200` with a result per row; a row's `reason` is not an
HTTP status. The response is `{results:[…], synced, failed}` and each entry is
`{row, account_number, status: 'synced'|'unchanged'|'failed', changed?, warnings?, reason?}`.

There is no `withheld` key: this surface has no partial outcome. A row either
applied completely or was refused by name — see `activation_in_progress`.

Reasons reuse the codes in [ERROR_CODES.md](ERROR_CODES.md) wherever one already means the thing —
`account_not_found`, `invalid_account_number`, `account_outside_scope`,
`permission_denied`, `account_identifier_conflict`, `hierarchy_not_found`, the
`HierarchyResolution` blocked reasons (`contradictory_hierarchy`,
`ambiguous_exact_match`, `inactive_hierarchy`,
`requires_admin_hierarchy_creation`, `classification_scope_violation`,
`distribution_place_scope_violation`, `distribution_place_not_found`,
`malformed_row`) and the `ServiceStatusTransitionService` refusals
(`service_status_not_approved`, `service_status_blocked_active_job`,
`service_status_blocked_serial_present`, `service_status_blocked_activated`).
Three are specific to this surface: `missing_account_number`,
`no_writable_fields`, and `activation_in_progress` — an activation job is open
*right now* on that account and the row would change a column the job also
writes, so the whole row is refused rather than half-applied. A finished
activation (`activated` / `failed` / `cancelled`) holds nothing and never
produces this. Plus `invalid_payment_due_date` for a cell that is not a calendar
date.

The full field mapping and blank-cell semantics live in
`docs/unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md`. Keep the VBA field map, the
service allow-list and that document in step — they are one contract in three
files.

## Reference data from the workbook — `POST /api/accounts/reference-data/{preview,apply}`

The branches a workbook selection names, created on confirmation.

Data Entry receives rows naming a تصنيف / جهة / جهة فرعية that does not exist
yet — ordinary business additions, arriving constantly — and the row sync
refuses such a row until somebody types the same three names into the website by
hand. These two routes remove that without letting a sync create master data on
sight: `شركة الشمأل` is a typo, and a Classification is what every account,
export and report is filed under.

**Preview writes nothing.** It answers `{actions, existing, blocked, summary}`,
deduplicated: fifty rows naming one new entity is one action. **Apply** creates
exactly what a preview of the same selection listed, in ONE transaction, and
answers `{applied, created, blocked, summary}` — `200` when applied, `422` when
the plan carried refusals, in which case nothing at all was created.

Actions are `create_classification`, `create_entity`, `create_place` and
`assign_place`. A Distribution Place that exists in the classification but is
not linked to the named entity produces `assign_place` against
`entity_distribution_place_assignments` — never a second place with the same
name. `distribution_places.entity_id` is origin, never current ownership.

The preview asks the apply's questions, so it never promises a write the apply
refuses. An own-Classification key (`…manage.own-classification`) plans only
inside the holder's assigned Classification. And a Place found in the
Classification only through a link, but CREATED in another, is `assign_place`
only for a global place manager (`master-data.distribution-places.manage`):
for the narrow key or an own-Classification key the row is `permission_denied`,
the origin rule `link()` enforces (`EntityPlaceAssignmentService::mayLinkAcrossOrigin()`).

Per-row refusals carry a `reason`: `entity_without_classification`,
`place_without_entity` (a child is never given an inferred parent),
`ambiguous_existing_name`, `inactive_hierarchy`, and `permission_denied`.

The routes carry the Excel-sync ABILITY and not its authority: the planner
requires `master-data.reference-data.create` — or one of the broader
`master-data.*.manage` keys — on the person behind the token, per level. "May
sync accounts" is not "may invent a branch".

`master-data.reference-data.create` is EXPLICIT_ONLY and means CREATE only:
a Classification, an Entity, a Distribution Place, and a Place-to-Entity link.
It does not rename, retire or resolve anything, and its holder is non-global for
linking, so a Place cannot be attached across Classifications. It exists because
the intended operator is an `employee`, and an `employee` holds none of the
`…manage` keys — the workflow refused them at every level before it.

Applying twice is a no-op, and a record created between preview and apply by
somebody else's confirmation is adopted rather than duplicated.

## Classification settings — `PATCH /api/accounts/master-data/admin/classifications/{id}`

Besides `name`, `short_name` and `code`, a Classification carries two
booleans, both NOT NULL and default `false`, both reported on the
Classification's record and nowhere else, and both written only through this
update (`MasterDataService::update()`: the `master-data.classifications.manage`
scope check, the row lock and the `master-data.classification.updated` audit
entry with `before` / `after`):

- `telegram_show_entity_names` — its Entities may be named in Telegram.
- `new_activation_book_number_enabled` — its New Activations ask «رقم الكتاب»
  (2026-10-14).

Either key sent for an Entity or a Distribution Place is refused with
`validation_error`, never ignored.

## Distribution Place master-data reads

`GET /api/accounts/master-data/admin/distribution-places` and
`GET /api/accounts/master-data/admin/distribution-places/{id}` expose current
membership through `entities_count`. On the list, `assigned_entities[]` is a
bounded preview of at most three current relationships; on detail it includes
current and retired relationship history. Each entry is
`{id, name, is_active, assignment_is_active}`. Consumers use `entities_count`
for the active total and `assignment_is_active === true` for current rows. The older `entity_id`,
`entity_name` and classification fields remain compatibility-only origin data;
clients must not infer current ownership from them. Entity and Classification
filters resolve through active `entity_distribution_place_assignments` rows.

**A scoped viewer sees their own side of a shared Place** (2026-09-29). For a
Classification Supervisor bound to one Classification, `assigned_entities` and
`entities_count` — list, detail and write responses alike — cover only
relationships to Entities of THEIR Classification, and the origin fields are
`null` when the Place was created in another one. A global manager's view is
unchanged. Before this, a depot a global manager shared across companies
showed the scoped Supervisor the other company's branch names and origin.

**The Place page manages its Entity links** through the same Entity routes the
Entity page uses (`POST/DELETE /master-data/admin/entities/{id}/places`) — one
write path, `EntityPlaceAssignmentService`, two ends. The Place detail carries
`linkable_entities: [{id, name, classification_name}]`, always a list, built by
`EntityPlaceAssignmentService::linkableEntitiesFor()` from the same rule
`link()` enforces: every active Entity for a global place manager, their own
Classification's for a scoped one (and none for a Place from another
Classification, which `link()` would refuse them), none without a
place-management permission or for a retired Place. Already-related Entities,
active or retired, are never candidates — a retired link is restored from its
own row.
The commercial-plan administration endpoints, including `POST /api/accounts/provider-products/{product}/classification`, use the existing `starlink-plans.manage` permission and fresh 2FA for writes. The classification endpoint reviews an already captured provider SKU; it accepts only subscription plan, access fee, Standby, data block, data-block base (`data_block_base`, the subscription of a data-block plan — a Priority line's terminal access fee) or one-time top-up (`data_top_up`). A subscription classification requires an allowance (or the explicit unlimited flag); no other type takes one. Invalid class/allowance combinations return `provider_product_classification_invalid`; legacy write-allowlist products and the Priority products the server recognises (`ProviderDataBlockProducts`) cannot be reclassified through this route (`provider_product_classification_protected`). Every decision is audited. Capturing a SKU never changes a person's classification of an id the server does not recognise. A recognised id holds the type a real read showed: the capture sets it over an earlier type or classification and the audit (`provider.products.catalog_captured`) records `recognized_type_set` with what it was; only that type approves it. A block's read size and role (`data_amount_bytes`, `data_role`) are kept in `metadata` as evidence; the first value stands, and a later different one is audited as `evidence_conflicts`. A fixed plan maps only to an approved subscription product, a data-block plan only to an approved `data_block_base` (`mapping_product_not_subscription`, `mapping_product_not_data_block_base`). Each provider product in the admin catalogue carries `approved_subscription`, `approved_data_block_base`, `approved_data_block`, `recognized` and `block_size_gb` (from the recognised id, else a whole number of GB the capture read).

Every route below is cookie session + `2fa.verified`; every write is also
`2fa.fresh:15`. Each plan service checks `starlink-plans.manage` (EXPLICIT_ONLY)
before anything is read or written and audits a denial; without it the answer
is `403 plan_forbidden`. Refusals are `{code}` with the statuses in
`ERROR_CODES.md` (plan, price and mapping rows); a refusal changes nothing.

| Route | Body | Success | Refusals |
|---|---|---|---|
| `GET /api/accounts/commercial-plans` | — | `{plans: [plan], provider_products: [product]}` — `plan` is `{id, key, name_ar, description, data_allowance_gb, is_unlimited, status, visible_in_new_activation, visible_in_plan_change, plan_change_timing_options, plan_change_immediate_enabled, plan_change_next_cycle_enabled, sort_order, prices: [price], mappings: [mapping], sync_recognition}`; internal cost and tax are on this protected surface only. `sync_recognition` (2026-11-12, read-only, also on every `{plan}` a write returns) is `{read_maps: [{id, base_product_id, family, blocks: [{product_id, units, unit_bytes}], price_id, price_sell_minor, approved_currency, state, duplicate_of: [id]}], active_count, needs_update_count, duplicate_count, legacy_write_mapping}`: the reviewed read signatures the provider sync binds this plan by (`provider_fixed_plan_read_maps`); `blocks` are the canonical blocks the sync compares. `state` is, in the resolver's own order, `signature_unreadable` (the stored blocks form no signature a read could carry, so no line matches it), `duplicate_signature` (another row — disabled, or another plan's, counts — carries the same signature, so the sync binds no line on either: `ambiguous` / `duplicate_signature`; `duplicate_of` names the other rows), `active`, `inactive` (disabled, unreviewed or outside its window — the sync holds it `mapping_not_active`), `price_needs_update` (its pinned price no longer bills — the sync holds it `approved_price_invalid`; re-run `accounts:provision-fixed-plan-read-maps`) or `target_not_bindable`, judged by the binding's own rules (`ProviderFixedPlanResolver::candidateMaps` / `matchingMaps`, `isUsableAt`, `targetRefusal`). `legacy_write_mapping` is `present` (a `mappings[]` row exists), `not_applicable` (every read signature is a data-pool — Priority — family, which the legacy map cannot hold) or `absent`. Nothing on this surface writes a signature | `plan_forbidden` |
| `POST /api/accounts/commercial-plans` | `key`, `name_ar`, `description?`, `data_allowance_gb?` or `is_unlimited?`, `visible_in_new_activation?`, `visible_in_plan_change?`, `plan_change_immediate_enabled?`, `plan_change_next_cycle_enabled?`, `sort_order?`, `service_type?`, `eligibility?` | `201 {plan}` (status `draft`) | `plan_key_taken`, `plan_key_invalid`, `plan_name_required`, `validation_error` |
| `PATCH /api/accounts/commercial-plans/{plan}` | the same fields but `key`, each optional | `{plan}` | `plan_archived`, `plan_name_required`, `validation_error` |
| `POST /api/accounts/commercial-plans/{plan}/prices` | `currency`, `sell_price` (decimal string), `supplier_price?` (decimal string — the supplier baseline B, DISTINCT from `cost`), `cost?`, `billing_cycle?`, `fees?`, `tax_rate_bp?`, `tax?`, `effective_from?` | `201 {price}` — `{id, currency, minor_unit_exponent, sell_price_minor, supplier_price_minor, cost_minor, tax_rate_bp, tax_minor, fees, billing_cycle, effective_from, effective_to}`, the shape `plan.prices[]` lists; a new version, never an edit | `price_overlap`, `price_open_conflict`, `price_*_invalid`/`_negative` (incl. `price_supplier_invalid`/`price_supplier_negative`), `price_currency_required`, `price_tax_rate_invalid`, `price_billing_cycle_invalid`, `plan_archived` |
| `POST /api/accounts/commercial-plans/{plan}/{activate\|disable\|archive}` | — | `{plan}` | `plan_archived` |
| `POST /api/accounts/commercial-plans/{plan}/mappings` | `provider_product_id`, `direction` (`plan_change`, `new_activation`, `both`), `account_constraint?`, `service_type?` | `201 {mapping}` — `{id, direction, region_code, service_type, account_constraint, product}`, the shape `plan.mappings[]` lists | `mapping_product_not_subscription`, `mapping_duplicate`, `mapping_ambiguous`, `mapping_region_required`, `mapping_region_mismatch`, `mapping_direction_invalid` |
| `DELETE /api/accounts/commercial-plan-mappings/{mapping}` | — | `{ok: true}` | `plan_forbidden` |

**Data-block plans (2026-10-30).** `POST /api/accounts/commercial-plans` also
takes `configuration_kind` (`fixed` default, or `data_blocks`), and for
`data_blocks` a `pricing_method` (`fixed` | `component`) and `min_total_blocks`
(at least 1 — Starlink takes no Priority line without a recurring block; 0 is
`plan_min_total_blocks_invalid`);
a data-block plan carries no allowance or unlimited flag of its own
(`plan_data_blocks_allowance_invalid`), and a fixed plan carries no block field
(`plan_block_fields_not_applicable`). `PATCH` may change the method and minimum;
the kind never changes (`plan_configuration_kind_immutable`, 409). Each plan's
read gains `configuration_kind` and `data_blocks` (null for a fixed plan): the
rules, the block price versions, and every configuration with its fixed price
versions and a `usd_preview` — the final price with its basis and components,
or the `unavailable_reason` code. The components appear on this protected
surface only. Six writes, all fresh-2FA and `starlink-plans.manage`, audited
success and denial (`plan.block_rule_set`, `plan.block_rule_removed`,
`plan.configuration_created`, `plan.configuration_updated`,
`plan.block_price_versioned`, `plan.configuration_price_versioned`):

| Route | Body | Answers |
|---|---|---|
| `POST /api/accounts/commercial-plans/{plan}/block-rules` | `block_size_gb`, `min_quantity`, `max_quantity`, `provider_product_id?` (an approved recurring `data_block` SKU a real read recognised — a classified one whose Priority family no read showed is `block_product_family_unknown` — of the rule's own size where a read showed it, of the plan's Priority family and in the region of every base the plan maps) | `{block_rule}`; `block_quantity_limits_invalid`, `block_product_not_data_block`, `block_product_size_mismatch`, `block_product_region_mismatch`, `block_product_family_mismatch`, `block_product_family_unknown`, `block_product_base_unmapped` |
| `DELETE /api/accounts/commercial-plan-block-rules/{rule}` | — | `{ok}`; `block_rule_in_use` (409) while a configuration carries that size |
| `POST /api/accounts/commercial-plans/{plan}/configurations` | `blocks: [{block_size_gb, quantity}]`, `sort_order?` | `{configuration}` (201, unpublished); `configuration_duplicate` (409), `block_quantities_invalid`, `configuration_quantity_below_minimum`, `configuration_quantity_above_maximum`, `configuration_total_below_minimum`, `configuration_block_size_unknown`, `configuration_rules_incomplete` |
| `PATCH /api/accounts/commercial-plan-configurations/{configuration}` | `published_new_activation?`, `published_plan_change?`, `sort_order?` | `{configuration}`; publishing re-checks today's rules, withdrawing never refuses |
| `POST /api/accounts/commercial-plans/{plan}/block-prices` | `block_size_gb`, `currency`, `unit_sell_price` (major-unit decimal), `effective_from?` | `{block_price}` (201); `block_price_size_unknown`, `price_overlap`, `price_open_conflict` |
| `POST /api/accounts/commercial-plan-configurations/{configuration}/prices` | `currency`, `sell_price`, `effective_from?` | `{configuration}` (201); the fixed FINAL price |

Prices are LEVANT selling prices only — there is no cost, tax or provider field
— and every version is append-only. Configurations are never deleted.

## Linked account-plan presentation

Account list and detail responses keep the raw `package` compatibility value,
and add `package_label` plus `commercial_plan: {id, key, name_ar} | null` in both
full and restricted projections. A linked catalog plan owns the displayed name;
a configuration uses its matching frozen quote label. An unresolved link is
unknown, never rescued by an old package or a financial amount. Unlinked rows
retain the existing legacy labels. These fields contain no prices, supplier
baselines, provider products or permissions. The displayed name is the plan's
`name_ar` (or a configuration's `name_snapshot`), both free admin text that
reaches restricted readers, the export and the Telegram card — so a catalog name
must never carry a price or an internal cost, the way every other value on these
surfaces is withheld from a scoped reader.

The account table and CSV/XLSX export use that same label. `commercial_plan_id`
is an optional positive-integer filter on list and export: a non-integer or
non-positive value answers `validation_error` (422), and a well-formed id that
is unknown or out of scope answers 200 with no rows (never a probe of a foreign
plan). Filter metadata returns `commercial_plans: [{id, name_ar}]` only for
plans attached to accounts inside the reader's existing scope, including retired
plans still referenced; the key is always present and is `[]` when the reader's
`column_order` does not include `package` (the same way every other options list
follows the reader's columns). Text search also matches a linked plan's name/key
and its matching frozen configuration label, inside that same row scope.
This read-only presentation grants no ability to change an account's plan; that is the edit form's own reviewed action (below).

## Changing an account's plan from its edit form (2026-11-14)

```
GET /api/accounts/starlink-accounts/{id}/commercial-plan/options
GET /api/accounts/starlink-accounts/{id}/commercial-plan/preview?commercial_plan_id=N
PUT /api/accounts/starlink-accounts/{id}/commercial-plan            (fresh 2FA)
```

**Who.** The account is resolved through `AccountScopeResolver` first — out of
scope and missing are the same `account_not_found` (404). Then
`AccountCapabilities::canChangeCommercialPlan()` on every call:
`starlink-accounts.update`, the EXPLICIT_ONLY `starlink-plans.manage`, the
financial fields, the unrestricted projection — else `permission_denied` (403),
audited on the write as `account.commercial_plan_change_denied`. The flag
`can_change_commercial_plan` in `capabilities` only draws the section.

**Options** `{options: [{plan_id, plan_name, price_id, sell_price, currency,
supplier_baseline_set}]}`: active fixed plans with a current USD price version.

**Preview** `{preview: {account, current, target, expected, effective_from,
billing, sync}}` — the facts the warning is written from, read-only:
`expected` is the account's three plan fields to send back; `billing` is
`{business_month, ledger_visible: true, month_revision|null, issued_payments,
unissued_payments, unissued_paid_on[≤12]}` for this account's payments in the
current business month (resolved the way the invoice resolves them) — only for a
person who may read the supplier ledger (`provider-billing.view`); anyone else
gets `{business_month, ledger_visible: false}` and the rule without the facts; `sync` is `{mode,
outcome, observed_at|null, read_plan_name|null}` with `outcome` one of
`no_reading`, `matches_target`, `differs_from_target`, `reading_unmatched`,
`provider_change_pending`, from Starlink's last recorded reading mapped through
the reviewed catalogue (`ProviderFixedPlanBindingReport::forAccount()`).

**Change** body `{commercial_plan_id, commercial_plan_price_id,
expected_commercial_plan_id|null, expected_commercial_plan_price_id|null,
expected_commercial_price_quote_id|null}`; `effective_from` / `effective_at` are
refused by name (`validation_error`) — the change takes effect when it is
written, never earlier. Under the account row lock: the plan fields must still
equal `expected` and the target's current USD price must still be
`commercial_plan_price_id`, else `account_plan_change_stale` (409). Refused
whole, nothing written: `commercial_plan_unavailable` (422 — not an active fixed
plan with a current USD price), `account_plan_unchanged` (422),
`account_plan_configuration_owned` (422 — a data-block plan or quote prices it),
`account_plan_change_busy` (409 — a pending plan-change request, an
execution still in flight — granted, scheduled or of unknown outcome; a verified
one is finished — an activation in progress or a reservation holds it). Every refusal
of the write, the 404 and the 403 included, is audited as
`account.commercial_plan_change_denied` with its reason, after the rollback.
Success writes
the plan and price version (quote cleared), a plan-history row
(`account_edit`) and `account.commercial_plan_set_from_edit`
(`verification: operator_confirmed`); answers `{account: {id,
commercial_plan_id, commercial_plan_price_id}}`. Nothing reaches Starlink; a live
fixed-plan sync that later reads another plan binds the account back.

The warning the SPA writes from the preview (`planChangeWarnings()`) states only
what the server can establish: this month's unissued payments move to the new
plan; an issued revision keeps its file and amounts, and an issued payment keeps
its frozen plan and supplier prices in later revisions of its month (its amount
moves only with a correction of the supplier amount, and a deleted payment
leaves the next revision); and the product issues the current month only. It
says nothing about the plan of a month that has closed — plan history is
evidence only from when it was recorded.

### Sensitive frozen plan-price display (2026-11-11)

The full account API adds `plan_sell_price: {amount: decimal-string, currency: ISO-code}|null` only inside the existing sensitive-money permission. Restricted/unauthorized readers receive no key. It resolves the explicitly linked price version, even if closed, or a matching frozen quote's final selling amount; missing/unlinked/mismatched references return null. A data-block configuration without its frozen quote is unknown: its base price is never presented as the total. It is a catalogue selling price, not an invoice amount or a statement that a free account owes money. Raw `financial_value_amount`, edit/import and CSV/XLSX round-trip semantics remain unchanged. The accounts grid labels the projection «سعر الباقة», shows «غير محدد» without it, and disables its legacy-money column sort. Exports remain historical raw financial data, not this new projection. No invoice or stored price is changed.

### Provider service-end schedule display

The full authorized `StarlinkAccountResource` includes `service_end_schedule` as
an object or null. Its shape is `state`, `kind: provider_service_end`, UTC
`effective_at`, UTC `observed_at`, and nullable UTC `confirmed_at`; states are
`scheduled`, `due_unverified`, `cancelled`, `fulfilled`. This is separate operational
metadata, not a replacement for `service_status`, allocation eligibility or finance.
The account table shows pending scheduled/due-unverified states only.

The restricted projection omits the field entirely. The full projection returns
null when no meaningful schedule exists, the account identity no longer matches,
or the relationship was not loaded. The scoped account controller eager-loads
`providerServiceSchedule`; serialization never lazily queries it. Null here is a
presentation result, not an instruction to cancel a schedule. Provider-sync
cancellation requires an explicitly present null from a newer accepted provider
snapshot; absent/failed reads cannot cancel it. Scheduler execution evidence is
CLI-only metadata, not exposed by this account resource.
