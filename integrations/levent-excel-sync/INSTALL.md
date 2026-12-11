# LEVENT sync — installation pack

Everything needed to put the LEVENT sync button into a workbook, and nothing
else. Built and validated on `LEVENT-owner-batch-v5-sync.xlsm`, a copy of the
Version 5 baseline; the owner's operational workbook was never opened.

## What the operator gets

Select one or more rows on the account sheet, click **مزامنة LEVENT**, read one
summary. No queue question, no preview screen, no review form, no confirmation
wizard, no upload step. One selected row is a batch of one.

## Manifest — import these nine modules

| Module | Kind | Why |
|---|---|---|
| `LeventText.bas` | standard | `LeventU()`, `LeventMsg()` and the install canary `LeventSelfCheck()` |
| `LeventJson.bas` | standard | JSON encode/decode |
| `LeventFinancial.bas` | standard | reads the amount out of the money column (a legacy currency is used to locate it, then discarded) |
| `LeventCredentialStore.bas` | standard | reads/writes the token in Windows Credential Manager |
| `LeventApiClient.bas` | standard | the one HTTPS call, bearer auth, error shaping |
| `LeventAccountMapper.bas` | standard | sheet/table/column resolution for this workbook |
| `LeventSync.bas` | standard | the button's command and the result summary |
| `LeventReport.bas` | standard | the pasted Levant OPS report, applied to the sheet |
| `LeventReferenceData.bas` | standard | creates the branches the selected rows name |

### The pasted-report macro is part of this pack now

Data Entry copies the report the Levant OPS extension puts on the clipboard,
presses **Alt+F8**, runs **`LeventReportShow`**, pastes it into the box and
presses the button.

That macro is the owner's and predates this pack by a long way. It lived inside
one workbook as `Module1` + `UserForm1` and was maintained nowhere. From 2026-09
it ships here, is installed by the same script, and is hashed in
`SHA256SUMS.txt` with everything else.

Two things changed when it was adopted, and only two:

* **The Alt+F8 name.** `LeventReportShow` is the canonical entry point. The old
  name **`ShowUserForm` still works** — it is a one-line public wrapper that
  calls `LeventReportShow` and contains no logic of its own, so Data Entry can
  keep typing what they have always typed. One implementation, two names. The
  dialog, the paste box and the button are unchanged.
* **How it finds a column.** It used to address cells by physical position —
  `Cells(row, 17)` for the financial value, 18 for the service status. That is
  exactly what breaks when a column is inserted, and one was: `رمز الأمين` went
  in at column B and moved everything to its right one place. Destinations now
  come from `LeventAccountMapper`, which finds every column by its header, so
  the sync and the report share one authority and the next inserted column costs
  nobody anything.

The parsing is untouched. Every report key still lands in the column it always
landed in, `LeventVbaPackContractTest` asserts that table field by field, and
`رمز الأمين` is deliberately not among the destinations — the report has no such
field, and Finance enters that code on the website or in the sheet.

| Component | Kind | Why |
|---|---|---|
| `LeventReport.bas` | standard | the parser, and the header-resolved destinations |
| `forms/LeventReportForm.frm` | UserForm | the code behind the paste dialog |
| `forms/LeventReportForm.frx` | UserForm resources | **the controls themselves** — the text box and the button |

`.frm` and `.frx` are one component in two files and are useless apart: a `.frm`
imported without its `.frx` is an empty dialog. Unlike
`LeventCredentialSetupForm`, this one carries **no Arabic**, so exporting and
re-importing it is safe — the ANSI-codepage problem that forced the credential
form to travel as a `.vba.txt` does not apply.

On a workbook that already runs the macro, the installer **renames** `UserForm1`
to `LeventReportForm` and refreshes only its code, so the owner's own designer
survives. The `.frm`/`.frx` pair is imported only when no such form exists.

### إنشاء البيانات المرجعية الناقصة

The second button, `LeventReferenceButton` at **T4**, running
`LeventCreateMissingReferenceData`.

Select the rows, press it. The server says what is missing, a dialog shows the
COUNTS and then the NAMES, and only pressing OK creates anything:

```
سيتم إنشاء:

التصنيفات: 2
الجهات: 5
الجهات الفرعية: 8
ربط جهات فرعية موجودة: 3

  + شركة الشمال
  + شركة الشمال / فرع حلب
  ~ فرع حلب / مستودع الشيخ نجار
```

`+` creates, `~` links an existing sub-entity to this entity. Names appear once
however many rows share them.

**Why it asks.** `شركة الشمأل` is a typo for `شركة الشمال`. A sync that created
every unknown name on sight would make it a permanent Classification and file
accounts under it, invisibly. The dialog is the whole safety of the design and
must never become a formality.

**The VBA decides nothing.** It reads three cells per selected row and posts
them; normalisation, matching, parents, permissions and duplicate-race handling
are all `ReferenceDataPlanner` on the server — the same domain Smart Import
uses. A second matching engine in the workbook is how the two would come to
disagree about whether two spellings are one branch.

**Syncing accounts is not creating branches.** The call carries the same Excel
token, and the server still requires the master-data create permissions on the
person holding it. A holder without them is told so in the preview and refused
by apply.

After a successful create the message says
«تم إنشاء البيانات الناقصة. يمكنك الآن تشغيل المزامنة» — the sync is NOT
chained automatically. Two multi-row operations in one press means a partial
failure has two half-states to explain in one message, about two different
things. One extra click, and nothing to misread.

### رمز الأمين is added to the sheet by the installer

The workbook and the server share one column contract: `WorkbookContract.php`
validates an uploaded file against exactly these headers in exactly this order,
so a workbook without this column is refused by Smart Import as structurally
wrong even though nothing else about it is.

`LeventEnsureAmeenColumn` inserts it at position 2 — immediately after `الرقم` —
and `LeventEnsureAmeenTextFormat` formats it as Text. Both are idempotent and
both are run by the installer, which reports which happened.

Text format is not cosmetic. Excel decides a cell's type on **entry**: type
`001234` into a General cell and the file stores the number `1234`. The zeros
are gone from the data, not merely from the display, and nothing downstream can
put them back.

**Optional**, and supported where it already exists:

* `LeventCredentialSetupForm` (UserForm) — the masked token entry. Its
  **designer** carries a `.frx` and cannot be re-imported from a text file, so
  the installer leaves the controls alone and replaces only its **code**,
  pushed through `CodeModule` from
  `modules/forms/LeventCredentialSetupForm.vba.txt`. That is not a detail: a
  `.frm` is written *and read* in the machine's ANSI codepage, so exporting one
  destroys its Arabic on the way out.

  **Nothing requires it.** It used to: `LeventSetupCredential` called
  `LeventCredentialSetupForm.Show`, and that single line made the entire
  project depend at compile time on a component this pack does not ship. On a
  workbook without the form the modules imported cleanly and then nothing ran
  at all, because VBA reports a project that will not compile as "macro not
  found" for every macro — a missing dialog presenting as a missing sync. That
  dependency is gone (`5d7167b`).

  Where the form is absent, `LeventSetupCredential` asks through Windows
  instead: `LeventCredentialStore.LeventPromptForCredential` calls
  `CredUIPromptForCredentialsW`, the **wide** entry point, so the Arabic prompt
  renders as Arabic on any locale — the same reason `LeventMsg` calls
  `MessageBoxW` — and Windows masks the field. `DO_NOT_PERSIST` is deliberate:
  Windows must not file the value under its own idea of a target. The token is
  written by `LeventStoreCredential`, to `LEVENT/ExcelAccountSync`, and nowhere
  else; cancelling stores nothing and leaves an existing credential untouched.

Remove if present, they are retired:

* `LeventBatch` — the queue question, Preview, review and two-phase apply.
* `LeventBatchReviewForm` — the review UserForm.
* `Module1` — the pasted-report macro before it was adopted. Two copies of the
  same procedures in one project is an ambiguous-name compile error, which VBA
  reports as "macro not found" for *every* macro in the workbook.

## Install

```powershell
.\Install-LeventSync.ps1 `
    -Source "<workbook>.xlsm" `
    -Pack   ".\modules" `
    -Target "<workbook>-sync.xlsm"
```

It works on a **copy**: the source workbook is never opened for writing. It
removes the retired modules, imports the nine above, runs `LeventSelfCheck` as
a compile canary (a project that will not compile reports "macro not found" on
whatever you run, which reads like a missing module rather than a syntax error
two files away), creates the button and saves.

`-SheetName` and `-ButtonCell` override placement; the defaults resolve the
sheet the mapper itself reads and anchor the button at `T2`, which is where V5
had it. `-SkipButton` installs the code only.

Requires **Excel → Trust Center → Macro Settings → Trust access to the VBA
project object model** to be on. It already is on this machine.

## Installing into a workbook that is already in use

`Install-LeventSync.ps1` above builds a *new* `-sync.xlsm` from a source file.
That is the wrong shape for a workbook somebody is already working in, so there
is a second entry point:

```powershell
.\Install-Into-Workbook-OWNER-ONLY.ps1        # asks for the workbook
```

It installs — or **repairs** — in place, and the owner runs it themselves. It
is the script shipped in the manual-transfer pack, version-controlled here so
the two cannot drift.

### Idempotent across every state

Safe to run against any of these, and they all converge to one correct
installation. Running it twice changes nothing the second time.

| State | What it does |
|---|---|
| untouched V5-compatible workbook | imports all seven modules |
| workbook carrying OLD LEVENT modules | removes and re-imports each one |
| **partially installed** — modules present, no form, no button | replaces the modules, creates the button, carries on without the form |
| already fully installed | replaces the modules, re-binds the button, nothing accumulates |

Modules are removed and re-imported every run rather than merged, which is the
only deterministic way to be sure an old one is gone. Verified on synthetic
workbooks: seven modules exactly once, one button, component count identical
across runs.

### The button

* An existing LEVENT button is **re-bound**, matched by name `LeventSyncButton*`
  *or* by any `OnAction` naming a Levent macro — so a renamed button is
  recognised rather than duplicated.
* If none exists, exactly **one** is created at `T2` on the sheet the mapping
  itself resolves, captioned `مزامنة LEVENT`. The caption is read back and
  falls back to `LEVENT Sync` if a locale mangles it.
* `OnAction` is always the **bare local** `LeventSyncSelection` — never
  `'Book.xlsm'!LeventSyncSelection`, which points at whichever file installed
  it and breaks on rename.

### Safety

* A **timestamped backup** is written beside the workbook before it is opened:
  `<name>-PRE-LEVENT-SYNC-BACKUP-<yyyyMMdd-HHmmss>.xlsm`.
* On any failure the workbook is closed **without saving**, so the file on disk
  is unchanged and a failed run cannot leave a half-installed state behind.
  Saving happens only after the compile canary, the Arabic scan and the button
  binding have all succeeded.
* **No workbook path and no token are hardcoded.** The path is asked for
  interactively and confirmed; the script never calls the credential store, and
  never reads, writes, displays or embeds a token.
* **No live sync.** It never runs `LeventSyncSelection`, so nothing reaches the
  server. `LeventSelfCheck` and `LeventVerifyMapping` are the only macros it
  runs, and both only read.
* Modules are imported through an **ASCII staging folder**. `VBComponents.Import`
  passes its path through a non-Unicode layer, so a pack kept on an
  Arabic-named Desktop arrives as `??? ??????` and fails with "Path/File access
  error" naming a folder that does not exist. Measured, not assumed. The script
  copies the `.bas` files to a temporary ASCII path and imports from there, so
  the pack can live anywhere. **The manual VBE route has no such staging** —
  copy the pack to `C:\LEVENT-pack\` before using *File → Import File…*.

## The button

* Caption: **مزامنة LEVENT**
* `OnAction`: `LeventSyncSelection` — the macro name **alone**.

That is deliberate. A binding written as `'SomeWorkbook.xlsm'!LeventSyncSelection`
points at whichever file installed it and breaks the moment either file is
renamed or moved. Verified after a close/reopen: the button still calls the
macro in its own workbook, with no dependency on the development copy.

## After importing into another workbook

1. **Check the mapping.** Run `LeventVerifyMapping` from the macro list. It
   answers `ok mapped_headers=… sub_entity=… rows=…` or names the header it
   could not find. `sub_entity` reports which sub-entity spelling was found —
   `one` for a sheet with a single header, `both` mid-rename.
   Matching is exact, including trailing spaces, because a header that nearly
   matches is how a value lands in the wrong column. If the target workbook's
   headers differ, adjust `LeventHeaderMap` in `LeventAccountMapper.bas` — that
   is the only workbook-specific code in the pack.
2. **Store the token.** Run `LeventSetupCredential` once. It opens a masked
   field and writes to Windows Credential Manager. The token is never in a
   cell, a workbook setting, VBA source, or a log line.
3. **Confirm what it would send.** Select a row and run `LeventSyncDryRun` — it
   returns the exact JSON body and sends nothing.

Nothing else needs configuring, and nothing points back at the development
workbook.

## Maintaining the modules

The `.bas` files under `modules/` **are** the source and are edited directly.
They are pure ASCII by rule: write an Arabic runtime string as
`LeventU("<code points>")`, never as a literal, and show it through `LeventMsg`,
never through `MsgBox`. Both rules are checked at install time.

There is no generator. A one-time `build_pack.py` migrated the recovered V5
sources into this shape and was deleted once that was done — it read from a
recovery directory that is not in this repository, so it could no longer run,
and re-running it would have silently reverted the pack to the old restricted
field map.

## Getting a token

On the server:

```bash
php artisan accounts:issue-excel-sync-token <email> --ttl-days=90
php artisan accounts:issue-excel-sync-token <email> --revoke
```

The token acts **as that person**: every row is scope-checked against their own
grants, so it can never write a row they could not see on the website. It
carries one ability, `module.accounts.excel.sync`, which reaches one endpoint
(`POST /api/accounts/excel-sync/rows`) and nothing else — no master data, no
activation, no export, no delete. Disabling the user revokes it like any other
token.

## What the workbook writes

**The selected row is authoritative.** Every mapped column of the nineteen is
sent and replaces what the account holds — the serial, the service status, the
hierarchy, the money, the dates, the notes. An emptied cell **clears** the
column. The full table, column by column, is
`docs/unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md`; the server enforces the same
list independently.

This corrected an earlier, narrower pack that sent only twelve descriptive
columns. An operator who typed a serial, a status or a branch into the sheet got
a successful-looking sync that had silently ignored exactly those cells.

**The accounts sheet answers to two names.** The workbook now heads it
`الصفحة الرئيسية`; it used to be `عام`. Both are accepted, resolved by one
function (`LeventMapperSheet` → `ResolveAccountsSheet`) that every caller shares
— the sync, the dry run, the mapping check and both installers. Never by tab
index, so helper sheets on either side do not matter. If a workbook somehow
carries both, whichever one actually holds the account table wins; if both do,
it refuses rather than guessing. If neither is present the operator gets a
LEVENT message naming both accepted names — the condition that used to surface
as `Run-time error 9: Subscript out of range`.

**The sub-entity column answers to two headers.** The business renamed it: the
workbook now heads column L `الجهة الفرعية`, where it used to read
`مكان التوزيع`. Both are accepted and both resolve to the one payload field
`source_distribution_place`, so no header has to be renamed in a live workbook.
A sheet carrying both columns takes the current spelling, falls back to the
legacy one where the current cell is blank, and refuses only a row where the two
hold genuinely different values. The web Smart Import accepts both headers
too, so the two Excel surfaces agree. See
`docs/unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md`.

Absent on purpose, by decision rather than oversight:

* **`الرقم`** — the selector, not a field. It is the immutable business key and
  a row cannot rename the account it selected.
* **`النوع` as device type** — derived from the account number's grammar.
* The **retired allocation columns** and `row_color` — no file column moves
  activation machinery, and the row colour is authored on the web.

Two authorities are checked beyond the token: `notes` needs
`starlink-accounts.notes.update`, and **moving** an account to another branch
needs the import authority Smart Import requires. Sync is **update-only** — an
account number the estate does not have is reported, never created — and it
never creates master data: an unknown classification, entity or place name fails
that row rather than inventing the record.

## Two safety rules worth knowing

* **A row whose sendable cells are all empty is held back and counted**, not
  sent. An emptied cell means "clear this column" to the server, so a stray
  Ctrl-A would otherwise wipe a thousand accounts. A partly-filled row still
  syncs and its blank cells still clear — that is an edit, not an accident.
* **Nothing is skipped in silence.** Rows held back, and rows with no account
  number, are counted in the summary.

## Two safety rules on dates and formulas

* **A formula sends what it evaluates to, never its source.** The payment-day
  column is `=DAY($L)` and displays `18`; the payload carries `18`. This was a
  real defect: the literal string `=DAY($L2002)` reached the server and was
  filed as account data.
* **A date is sent as `yyyy-mm-dd`, never as Excel's serial number.** VBA's
  `.Value2` hands a date cell back as `46252`, and a bare number handed to a
  date column is read as a Unix timestamp — which is how `2026-08-18` once
  became `1970-01-01`. The mapper reads `.Value`, which is typed, and formats
  every date the one canonical way.

## Arabic

Two independent problems, and fixing only the first is why the workbook still
showed `?????` after the last attempt.

**1. Storage.** A VBA module is stored in the machine's ANSI codepage, so Arabic
written as a literal becomes `?` on save — no import method avoids it. Every
runtime string is therefore carried as `LeventU("0645 0632 …")` code points and
the `.bas` files are pure ASCII. This part was already right: all 90 shipped
literals decode correctly in the installed project.

**2. Display.** `MsgBox` is an **ANSI API**. It takes the perfectly correct
Unicode string and down-converts it through the system codepage at display time,
so on a non-Arabic Windows locale every dialog painted question marks — prompt
and title alike, not just the title. `LeventText.LeventMsg` calls `MessageBoxW`,
the wide API, and adds RTL reading order. **Nothing in the pack calls raw
`MsgBox`**, and `Install-LeventSync.ps1` fails the install if any pack module
carries a `??` run inside an executable string literal.

Two captions stay ASCII deliberately, because both are drawn through an ANSI
path: the message-box title and the UserForm's own `Caption`. `LEVENT` is a
brand name and reads the same in either language; the Arabic lives in the body
and in the control captions, which are true Unicode surfaces.

```
dialog body / control captions := Arabic, through LeventU + LeventMsg
window titles                  := ASCII "LEVENT"
```

Verified at the Excel runtime, not from terminal output: a real dialog is opened
through a real production path, its on-screen text read back with the wide
window API and screenshotted, and the UserForm's captions read off the live form
object. Both come back as clean Arabic with the token box masked.
