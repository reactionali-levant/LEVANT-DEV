# The LEVANT workbook row-sync contract

> **Spelling.** The product is LEVANT. The Excel pack still says «LEVENT» in
> the places quoted below — the button caption «مزامنة LEVENT», its dialog
> titles, and the identifiers `LEVENT/ExcelAccountSync` (the Windows
> credential name) and `LEVENT Sync` (the shape the installer repairs by
> name). Those are the pack's shipped, hash-pinned text: renaming them is a
> pack release the owner re-installs, not a copy edit, and the credential and
> shape names must never change without a migration of what is installed.

The authoritative statement of what one selected workbook row does to one
account. It is the contract three things must agree on, and the reason it is
written down once:

- `integrations/levent-excel-sync/modules/LeventAccountMapper.bas` — which
  worksheet column is which field, inside Excel;
- `integrations/levent-excel-sync/modules/LeventSync.bas` — workbook field to
  payload field, on the wire;
- `app/Modules/Accounts/Services/ExcelSync/ExcelAccountSyncService.php` — payload
  field to account column, on the server.

## The rule

> For the Data Entry workflow, the selected Excel row is the authoritative
> source for the account it names. Pressing **مزامنة LEVENT** replaces the
> account with what that row says, for every mapped column.

The account number selects the row. Every other mapped column is replaced:

| The cell | What happens |
|---|---|
| Has a value | That value becomes the account's value |
| Present and blank | The account's value is **cleared** |
| Not represented by the workbook at all | Outside this contract; never touched |

That last line is the distinction worth keeping straight. A blank cell is an
instruction; an absent field is silence. The workbook always sends all nineteen
columns, so its blanks always mean *clear*.

### What this replaced, and why

The first version of this endpoint assumed the workbook was a restricted client
that could patch twelve descriptive and financial columns. That was wrong about
the product, not merely narrow: an operator who typed a serial, a service status
or a branch into the sheet got a successful-looking sync that had silently
ignored exactly those cells. Smart Import already treats the very same file as
authoritative for the very same columns, so the two surfaces disagreed about
what one file meant.

## The mapping

Nineteen columns, A..S, in this order. The three headers carrying a trailing
space and the one with the historical Arabic typo are reproduced exactly —
matching is exact by design, and "nearly" matching is how a value lands in the
wrong column.

It was eighteen columns, A..R, until `رمز الأمين` was inserted at **B** in
2026-09. Everything to its right moved one letter, and nothing in the VBA
noticed: every column is found by its header text, never by its position. The
letters below are documentation, not addressing.

| Col | Workbook header | Payload field | Account column | Blank cell | Normalisation |
|---|---|---|---|---|---|
| A | `الرقم` | `account_number` | *(selector)* | — refuses the row | Trimmed, compared as a **string** so `000123` ≠ `123`; grammar `^\d+$` / `^M\d+$` |
| B | `رمز الأمين` | `ameen_code` | `ameen_code` | clears | Trimmed **text**. Finance's identifier for the account in their external accounting program: free-form, no grammar, no uniqueness, and never read as a number — `00012345` is not `12345`. The workbook column is formatted as Text and the VBA reads it through `ReadTextValue`, which converts nothing |
| C | `النوع` | `type` | `type` | clears | Trimmed text |
| D | `اسم الحساب ` | `account_name` | `account_name` | clears | Trimmed text |
| E | `S/N` | `serial_number` | `serial_number` | clears (to NULL) | `SerialNumber::normalize()`; UNIQUE; conflict refuses the row |
| F | `KIT` | `kit_number` | `kit_number` | clears (to NULL) | `AccountIdentifier::normalize()`; UNIQUE; conflict refuses the row |
| G | `UT` | `ut_number` | `ut_number` | clears (to NULL) | as KIT |
| H | `ACC` | `acc_number` | `acc_number` | clears (to NULL) | as KIT |
| I | `ملاحظات` | `notes` | `notes` | clears | Trimmed text; needs `starlink-accounts.notes.update` |
| J | `التصنيف` | `source_classification` | `classification_id` | clears the branch | Resolved by name, exact, `HierarchyResolutionService` |
| K | `الجهة` | `source_entity` | `entity_id` | clears | Resolved **inside** the resolved classification |
| L | `الجهة الفرعية` **or** `مكان التوزيع` | `source_distribution_place` | `distribution_place_id` | clears | Two headers, one field — see below. Resolved per classification; shared places are linked, never duplicated |
| M | `تاريح استحقاق الدفع` | `payment_due_date` | `payment_due_date` | clears | `yyyy-mm-dd` on the wire; four spellings accepted; a non-date refuses the row |
| N | `الحالة المالية` | `financial_status` | `financial_status` | clears | Trimmed text |
| O | `تاريخ الدفع` | `payment_date` | `payment_date` | clears | A **formula** (`=DAY($M)`); its evaluated value is sent |
| P | `نوع الملكية` | `ownership_type` | `ownership_type` | clears | Trimmed text |
| Q | `حساب الفوترة` | `billing_account` | `billing_account` | clears | Trimmed text |
| R | `القيمة المالية` | `financial_value_amount` | `financial_value_amount` | clears | A plain number. `130`, `95.50`. The VBA authors it as `financial_amount` and `LeventSync.FieldMap` translates the name; a legacy `130$` / `130 USD` still reads and the currency is discarded |
| S | `حالة الخدمة ` | `service_status` | `service_status` | clears | The canonical vocabulary; aliases canonicalise; pool rules apply |

`device_type` is derived from the account number's grammar and is never read
from the sheet — the one field with no column.

`payment_date` (column O) is still sent as the workbook computes it, and still
stored. LEVANT's column is Starlink's billing day, though (owner ruling,
2026-10-11): Provider Sync writes the day Starlink states, which `=DAY($M)`
does not reproduce in a short month — day 31 is the 30th in September. A
workbook value that differs is a divergence the Extension shows as «يحتاج
مزامنة», and the next Provider Sync restores Starlink's day.

Column R used to be the other asymmetry: one column producing
`financial_value_amount` **and** `financial_value_currency`, cleared together
because an amount with no currency was not a value. The account financial value
is a plain number now, so R is an ordinary one-to-one column.

### The accounts sheet has two accepted names

`الصفحة الرئيسية` is the current name; `عام` is the one the pack was first
built against. Either resolves, through a single function every caller shares,
and never by tab position — extra sheets before or after the data change
nothing. The web Smart Import resolves the sheet by the same rule
(`WorkbookContract::SHEETS`, `WorkbookReader`); it used to look only for `عام`
and refused the live workbook (ACC-04). `LeventVbaPackContractTest` keeps the
two lists of names the same.

| The workbook has | What happens |
|---|---|
| only `الصفحة الرئيسية` | resolves |
| only `عام` | resolves |
| both, one carrying the account table | the one with the table wins |
| both carrying a valid account table | refused: two account sheets is a question for a person |
| neither | refused with a LEVENT message naming both accepted names |

The last line is the fix for a real failure: resolving only the old name meant a
renamed workbook raised `Run-time error 9: Subscript out of range`, which names
neither the sheet that is missing nor the one that would have worked.

### The sub-entity column has two accepted headers

The business renamed this field. The workbook now heads column L
**`الجهة الفرعية`**, where it used to read **`مكان التوزيع`**. They are the same
field, they both resolve to the one payload key `source_distribution_place`, and
the server-side column (`distribution_place_id`) and every backend name are
unchanged.

Both spellings are accepted, so nobody has to rename a header in a live
workbook:

| The sheet carries | What happens |
|---|---|
| only `الجهة الفرعية` | resolves; this is the current, preferred spelling |
| only `مكان التوزيع` | resolves; supported as a backward-compatible alias |
| both, same value | one field, taken from `الجهة الفرعية` |
| both, one blank | one field, taken from whichever is filled |
| both, different non-blank values | **the row is refused by name** |

The last line is the only failure, and it is deliberate. Two different branch
names for one account is the operator saying two contradictory things, and
picking either would file the account under a branch nobody chose. It is a
per-row refusal, not a per-file one, so the rest of the selection still syncs.

A sheet carrying both columns is not refused outright, because that is exactly
what a workbook looks like mid-rename — refusing it would make the rename itself
the outage.

`LeventVerifyMapping` is satisfied by either header and reports which case it
found (`sub_entity=one` or `sub_entity=both`), so a rename is visible in the
mapping report rather than silent.

> **Both Excel surfaces now agree, and that is new.** `WorkbookContract` used to
> name only the legacy `مكان التوزيع`, so a workbook renamed to `الجهة الفرعية`
> synchronised through the button and was refused by the web importer as
> `workbook_structure_invalid` — the same physical file, two answers about
> whether it was the account workbook.
>
> `الجهة الفرعية` is the canonical heading now: it is what `headers()` names,
> what `FIELD_HEADERS` is keyed by, and what the installer writes. The older
> spelling is an explicit alias in `WorkbookContract::HEADER_ALIASES`, accepted
> at the same position and resolving to the same field, so nobody has to rename
> a header in a live workbook. `LeventVbaPackContractTest` asserts that every
> header row the VBA mapper resolves is a header row the importer accepts.

## What no cell can do

- **Move allocation machinery.** `allocation_status`, `allocation_order`,
  `inventory_service_status`, `availability_status` and `reserved_at` are retired
  under Activation V2 and have no key on either side of the wire.
- **Set `row_color`.** Nothing writes it since 2026-11-14 — not the web
  either (`AccountRowDiff::READ_NOT_WRITTEN`); colours already stored are kept.
- **Create an account.** An unknown account number is reported, never created.
- **Create master data.** An unresolved classification, entity or place name
  fails the row as `hierarchy_not_found`. Smart Import plans a creation here; a
  workbook token is the weakest credential that reaches account data, so a cell
  typo must not mint an access-control boundary. Create the record on the
  platform — or through the pack's reference-data button
  (`LeventCreateMissingReferenceData`, `POST /api/accounts/reference-data/{preview,apply}`),
  which shows what would be created and needs `master-data.reference-data.create`
  (or a broader `master-data.*.manage` key) on the person — then sync.
- **Rename the account it selected.** `account_number` is the immutable business
  key.

## Service status, specifically

`جاهز للتفعيل` in column S means the account **is** `جاهز للتفعيل` the moment
the sync succeeds — global ready stock a previously unknown serial may consume,
filtered by device type. It is not routed through the retired FIFO queue, and no
status is derived from `inventory_service_status` or `availability_status`.

It goes through `ServiceStatusTransitionService::applyLocked()` under the row's
lock, which is the same door the account page uses, so the pool rules still
decide. A row is refused — wholly, with every other column rolled back — when:

| Reason | Meaning |
|---|---|
| `service_status_blocked_serial_present` | An account holding a serial is not free stock |
| `service_status_blocked_activated` | An account with an activation history is not free stock |
| `service_status_blocked_active_job` | The activation workflow owns the status while a job holds the account |
| `service_status_not_approved` | The word is outside the canonical vocabulary and is not the account's own stored legacy value |

A blank S cell clears the status through the domain's own defined clear, not
around it.

## An activation that is open right now

A row is refused whole — `activation_in_progress` — when an activation job is
**currently open** on the account and the row would change a column that job
also writes. Nothing mutates; the operator retries once the job finishes and
gets the complete row.

"Open" is `ActivationStatus::isActive()`, mirrored into `active_slot`. So
`activated`, `failed` and `cancelled` release the account the moment they are
written, and the refusal never outlives the work it protects.

**A finished activation holds nothing.** This was a real defect: the rule also
treated `activated_at` as ownership, which never clears, so every account the
estate ever activated silently stopped syncing its serial, status, name and
hierarchy — for good — while the dialog still said the row synced. The
activation history rows stay exactly where they are; they are the record of
what was activated for whom, and releasing a column must not cost that.

There is **no partial outcome** on this surface any more. A result carries no
`withheld` key, because a row either applied completely or was refused by name:
an operator who selects a row and presses sync has declared that whole row true,
and "applied the parts we felt like, reported as success" is not an answer to
that instruction.

Smart Import asks the same question — `ActivationOwnedAccountFields::inFlight()`,
a job open right now — but answers it differently: `strip()` removes the
colliding columns and reports why, and the rest of the row applies. A bulk file
may be stale and may carry thousands of rows nobody looked at; a synced row is
one row an operator is looking at as they press the button, so it is all or
nothing. (A broader `holds()` that also treated activation history as ownership
is gone from both surfaces.)

## Which rows "selected" means

The rows the operator can **see** and selected: `Selection ∩ visible rows ∩ the
account data range`, de-duplicated by worksheet row number.

Hidden rows are excluded whatever the rectangle looks like. With a filter
applied, a selection that looks like five rows is a rectangle spanning every
hidden row between the first and the last — and syncing those overwrites
accounts the operator never looked at, from a workbook they filtered precisely
so they would not. This was the second real defect: ~40 rows filtered down to 5
sent all 40.

The rule covers a filtered row and a manually hidden one alike, because the
operator cannot see either. The header, anything outside the table, and repeated
cells on one row are excluded as before. **The filter is never changed** — the
collection is read-only.

## Hierarchy, specifically

The same semantics Smart Import established, because it is the same resolver:
exact controlled identity, no fuzzy matching, parent before child. A place is
identified by **(classification, name)** — one depot serving fifty branches is
one record and fifty `entity_distribution_place_assignments` rows, never fifty
depots.

| Situation | Outcome |
|---|---|
| All three name existing records | The account moves; the assignment is created if the branch was not linked yet |
| A blank cell | That level is cleared, and the levels beneath it follow — reported as the `hierarchy_cleared_by_blank` warning |
| Blank parent, named child | `contradictory_hierarchy` — no row can be both |
| A name matching two records | `ambiguous_exact_match` |
| A name matching nothing | `hierarchy_not_found` |
| An inactive record | `inactive_hierarchy` |
| Outside the actor's grants | `classification_scope_violation` / `distribution_place_scope_violation` |

Moving an account between branches additionally requires the `EXPLICIT_ONLY`
import authority. Restating where the account already sits is not a move and
needs nothing extra.

## The two data-integrity bugs this contract exists to prevent

Both were real, both were found in production data, and both are now covered by
tests on the server and by the COM harness in Excel.

**A date became `1970-01-01`.** A cell reading `2026-08-18` arrived as the
epoch. Excel stores a date as a serial number — `2026-08-18` is `46252` — and a
bare number handed to a `date` cast is read as a Unix timestamp. The workbook
now sends `yyyy-mm-dd` for anything VBA types as a date (`.Value`, never
`.Value2`, which returns the raw serial), and the server refuses a non-calendar
value as `invalid_payment_due_date` rather than storing something.

**A formula's source was sent.** A cell displaying `18` whose formula was
`=DAY($L2002)` arrived as the literal string `=DAY($L2002)`. Excel sync sends
the **evaluated** value of a cell, never `.Formula`, `.FormulaLocal` or formula
text. The same fault existed on the upload path — `WorkbookReader` called
`getValue()`, which returns formula *source*, under a comment claiming it
returned the cached value — and is fixed there too: the cached result Excel
stored, with the calculation engine as the fallback.

## Arabic in the workbook UI

A VBA code module is stored in the project's ANSI codepage, so Arabic written
into VBA source becomes literal `?`. Every Arabic runtime string in the pack is
therefore carried as `LeventU("<code points>")` and the `.bas` files are pure
ASCII.

That alone was not enough, and the second half is why the workbook still showed
`?????` after the encoding was fixed: **VBA's `MsgBox` is an ANSI API**. It
down-converts a perfectly correct Unicode string through the system codepage at
display time, so on a non-Arabic Windows locale every dialog painted question
marks. `LeventText.LeventMsg` calls `MessageBoxW` — the wide API — and every
user-facing dialog in the pack goes through it; nothing calls raw `MsgBox`.

Two surfaces keep an ASCII title deliberately: the message-box caption and the
UserForm's own `Caption`, both of which are drawn through an ANSI path. `LEVENT`
is a brand name and reads the same in either language; the Arabic lives in the
body and in the control captions, which are true Unicode surfaces.

`Install-LeventSync.ps1` fails the install if any pack module carries a `??` run
inside an executable string literal.

## How this is verified

Server-side, `tests/Feature/Accounts/ExcelAccountSyncTest.php` and
`SmartImportWorkbookTest.php`. In Excel, a COM harness builds a **synthetic**
workbook — no company file is ever opened — installs the pack, and asserts the
real dry-run payload: the date survives as `2026-08-18`, the `=DAY()` formula
sends `18`, `130$` becomes `130` (the currency is discarded), the serial, status and hierarchy
are all present, and no formula source, date serial or `?????` appears anywhere.
It then opens a real dialog through a real production path and reads the text
off the screen with the wide window API.
