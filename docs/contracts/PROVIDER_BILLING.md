# Provider billing

The supplier ledger, from both ends: the supplier extension's capture under
`/api/starlink/provider-billing/*` (its own `module.starlink.provider_billing`
ability) and the finance workspace under `/api/accounts/provider-billing/*`
(the SPA's session) — corrections and deletion, the daily breakdown, invoice
attribution, the billing cycle and due date, the manager's export, day
settlement, filters, الرقم, the supplier's note and invoice evidence.

The ledger's place in the system is [ARCHITECTURE.md](../project/ARCHITECTURE.md)
§ 6 (*Supplier ledger*); the flow is [WORKFLOWS.md](../project/WORKFLOWS.md)
§ 12; owner rulings are in [DECISIONS.md](../project/DECISIONS.md). Error codes:
[ERROR_CODES.md](ERROR_CODES.md).

## Provider billing — the supplier ledger

Two surfaces, one table.

**Capture** (`POST /api/starlink/provider-billing/{context,entries}`) is the
supplier's extension: a bearer token carrying `module.starlink.provider_billing`
— a THIRD ability, never a widening of `module.starlink.operations`.

**Workspace** (`GET /api/accounts/provider-billing/{entries,summary,export}` and
`POST .../entries/{entry}/corrections`) is the SPA's cookie session.

What a client may say is deliberately small, and the keys it may NOT say are
refused rather than ignored — `starlink_account_id`, `account_number`,
`billing_month`, `match_state`, `billing_account` and `recorded_by` all answer
`validation_error` naming the offending key:

- **`billing_month` is derived, never received.** It is `Y-m` of `due_date`,
  which is itself bounded to a sane window. One input instead of two means there
  is no second field to disagree with the first.
- **The billing mailbox is selected, never claimed.** `provider_billing_email`
  names the Starlink login the extension is signed in as; LEVANT cannot verify
  that, so it only picks among `provider_billing_capturers` rows an
  administrator issued. Anything else is `billing_account_not_assigned`.
- **`amount_usd` is the only manual financial input.** A decimal STRING matched
  against `^\d{1,7}(\.\d{1,2})?$` and required to be `> 0` — never `numeric`,
  which accepts `1e5`, and never a float column. `provider_amount` and
  `provider_currency` are evidence and can never become it.
- **Matching is exact.** `WHERE acc_number = ?`, and two matches count as none.
  A matched and an unmatched capture return the SAME body shape, so the endpoint
  cannot be used to discover which accounts exist.
- **`201` means recorded, `200` means already recorded.** A repeat of a
  `submission_uuid` returns the original entry unchanged, including its amount.

## Correction edits the row; deletion removes the record

The ledger shipped append-only and no longer is. The owner tested «تصحيح»
against real invoices: a superseding row reads as a second payment to everybody
looking at the screen.

```
POST   /api/accounts/provider-billing/entries/{entry}/corrections   200
DELETE /api/accounts/provider-billing/entries/{entry}               200
```

- **The correction URL and verb are unchanged**, and only their meaning moved —
  the SPA already called them, so renaming would have been churn for nothing.
  It answers **200**, not 201: nothing is created, and `entry_id` is the id the
  caller already held.
- **Only `amount_usd` and `reason` may change.** Not the ACC, the mailbox, the
  billing month, the due date, the operation type, the provider login, or who
  recorded it and when. Those say WHICH payment a row is; changing them would
  make it a different one, and the service accepts only two arguments so there
  is nothing else to leak through.
- **The audit row is the history.** Updating in place means
  `previous_amount_usd` exists nowhere else, so it is written in the same
  transaction as the update.
- **`DELETE` is a logical removal.** `deleted_at`, `deleted_by_user_id` and
  `deletion_reason`; the row keeps its audit trail and stops counting in the
  table, the monthly total, the daily breakdown, the export and the duplicate
  probe. The WHOLE correction family is marked in one transaction, so deleting
  a legacy chain's effective row can never resurface its superseded
  predecessor's amount.
- **Evidence is never cascaded.** Invoice images belong to a billing DATE and
  are shared by every payment on it; they are withdrawn through their own
  audited POST.
- **Both are scoped, and that is the boundary.**
  `provider-billing.correct` and `provider-billing.delete` are defaults for
  `billing`, `finance` and `admin`, so the endpoints resolve an entry inside the
  caller's own `ProviderBillingViewScope`. A supplier reaches their assigned
  mailboxes and their own direct captures; unknown, not-yours and
  already-deleted all answer `provider_billing_entry_not_found`, deliberately
  identical so an id cannot be used to discover another supplier's payments.

Legacy append-only chains are NOT rewritten. `current()` is
`superseded_at IS NULL AND deleted_at IS NULL`, so a superseded predecessor
still does not count and old data keeps reading correctly with no migration
over historical money.

## The supplier amount is whole dollars

`amount_usd` is accepted in **integer syntax only** — `115`, `1`, `999`. A JSON
number `115` is the same amount as the string `"115"`; everything else is
refused, including `115.00`.

That last one is deliberate and is the whole reason the rule is stated here:
the owner's packages are priced in whole dollars, so the decimal point never
carries information, and accepting two spellings of one number would leave every
consumer deciding which one it emits. `UsdAmount` is the single definition and
both writers — capture and correction — go through it.

**Storage and reads keep two decimal places.** The column stays
`DECIMAL(12,2)` and every read returns `115.00`. The write contract and the read
contract differ on purpose: narrowing the column would be a migration whose only
effect is to make a future half-dollar unrepresentable, which is a product
decision rather than a schema one.

## Daily breakdown — `POST /api/starlink/provider-billing/daily-summary` and `GET /api/accounts/provider-billing/daily`

حسبة اليوم: one billing date's entries, grouped by amount and by billing
mailbox. The supplier's version is bounded to their own mailboxes; the finance
version covers every mailbox and honours the workspace's filters.

- **Counts come from SQL, sums are computed in integer cents in PHP.**
  `SUM(amount_usd)` is exact on MySQL and inexact on SQLite, which has no
  DECIMAL type, so the aggregate a test asserts would not be the aggregate
  production computes. `MoneyCents` converts by string surgery — no float is
  created anywhere on the path.
- **Only EFFECTIVE entries count** (`superseded_at IS NULL`). A $115 entry
  corrected to $110 counts once, as $110. A deliberate SECOND entry is a
  different payment and still counts — the filter is the supersession marker,
  never "one row per ACC".
- **Mailboxes are grouped by the captured snapshot**, never by the account's
  current allocation. Regrouping by today's mailbox would rewrite last month's
  breakdown every time the allocator moves an account.
- `is_rare` is a **review hint** and never a rejection: an amount appearing at
  most `rare_max_count` times, and only once the day has at least
  `rare_min_sample` entries, because on a four-entry day nothing is rare.

The month summary gains `days[]` — the dates that carry money, under the same
filters as the totals beside them. A "date" here is the day the supplier PAID
(`paid_on`), never an invoice due date and never `recorded_at`.

## Which Starlink invoice a payment settled

`provider_billing_entry_invoices` records the invoices a supplier payment was
applied to. The capture accepts two optional snapshot blocks and the ledger
returns four more fields:

```
provider_payment    {publicId, status, amount, currencyCode, paymentDate, appliedInvoiceNumbers[]}
provider_invoices[] {payableEntityReferenceId, accountNumber, paymentDueDate,
                     payableEntityCreatedDate, totalAmount, isoCurrencyCode,
                     payableEntityType, payableEntityStatus}

invoice_attribution         attributed | pending | unavailable | conflict | legacy
invoices[]                  {number, due_date, period, invoice_total, currency}
invoice_count               int
has_multiple_invoice_dates  bool
```

**The join is `publicId`, and nothing else.** The same id appears in Starlink's
`/public/payments/account/{ACC}` and `/public/payment/with-invoices`, so the
payment is identified exactly. Never by amount — one observed account holds
three `Captured` payments of exactly 95 EUR — never by date proximity, never by
"the newest one". Invoices then match `appliedInvoiceNumbers[]` against
`payableEntityReferenceId` exactly.

**The server verifies; it does not trust.** The extension does the discovery
because only it can reach Starlink, but `ProviderInvoiceAttributionResolver`
re-checks that every submitted invoice appears in the PAYMENT's own
`appliedInvoiceNumbers` and that its `accountNumber` matches the captured ACC.
Either failing is `conflict`, and a conflict attaches **nothing** — attaching
the half that agreed would present a disputed attribution as a partial one.
`invoice_attribution_state` and `invoice_attribution_note` are refused from a
client with `validation_error`: a caller able to assert `attributed` could
claim a provider relationship that does not exist.

**Only `Captured` settles anything**, compared exactly. Every `Failed` payment
observed carries an empty applied list.

**Nothing blocks the money.** Starlink publishes the link a short time after the
charge, so `pending` is ordinary and the payment is recorded regardless;
`unavailable` covers a payment that never succeeded or was never identified.
Only `conflict` is a defect. A supplier's payment is never lost because the
provider was a minute behind.

**Pagination is mandatory.** The observed page-0 response is `limit:10,
isLastPage:false`, and a suspended account's unpaid April invoice will not be on
page 0. The extension walks `pageIndex` until every named invoice is found, the
provider says `isLastPage`, or a 24-page ceiling stops a provider that never
does — the three are distinguished, because only the last is a defect.

### One payment is one row, always

`appliedInvoiceNumbers` is an ARRAY: a payment can clear April and May together.
The money stays on the parent and only the attribution fans out. A $190 payment
settling two invoices is **one** `provider_billing_entries` row of $190 with two
children — never two $190 rows, in the table, the totals or the XLSX.

**No per-invoice allocation is invented.** `invoice_total_amount` is the
provider's total for the invoice, which equals the applied portion only by
coincidence — partial payments, credits and deposits all break it. Nothing sums
those columns into an amount.

**Provider integers stay raw.** `payableEntityType` and `payableEntityStatus`
appear in the evidence with no legend; `invoice_type_raw` / `invoice_status_raw`
keep them unnamed rather than inventing a meaning.

### The date model — three different facts

The supplier sends LEVANT **one invoice per day** listing what they actually
paid that day. That day is the reconciliation unit, and it is none of the other
two dates.

| Field | Answers |
|---|---|
| `paid_on` / `billing_month` | **when the supplier PAID** — what the row is filed under |
| `provider_paid_at` | the same fact with its time, exactly as Starlink stated it |
| `invoices[].due_date` | which provider invoice was settled |
| `recorded_at` | when an employee typed it in — audit metadata only |

Every one of these days is on the business calendar, Europe/Istanbul
(`ProviderBillingBusinessTime`), never the application's UTC and never the
browser's. `GET .../summary` with no `month` answers for the CURRENT business
month, and every summary carries `month` and `timezone` so the page adopts the
server's month rather than computing one. Instants (`recorded_at`,
`provider_paid_at`) are presented with the business offset (`+03:00`); a full
correction may send any offset and the same instant is no change. A provider
timestamp with no offset — Starlink's `paymentDate` is sent that way — is read
as UTC (`ProviderTimestamp`), never in `APP_TIMEZONE`; an explicit offset is
respected exactly.

`paid_on` is the day the provider took the money whenever a verified `Captured`
payment says so, and the capture instant otherwise. `billing_month` is `Y-m` of
it — the two always move together, which is the invariant the 2026-09-08 refile
migration established.

**An invoice due date never decides a day.** An April invoice settled on 9
September is on the 9 September supplier invoice; filing it in April would put
the money months from the paper it has to match. **`recorded_at` never decides
one either** — a payment taken at 22:10 on 30 September and registered on 1
October is September's, and it was landing in October.

`due_date` on the parent remains the INVOICE's date — the earliest when a
payment settled several, with the full set on the child rows.

**Legacy rows keep everything.** Nothing can know when the provider took an old
payment, so no month, day or date is rewritten.

### The period labels

Compared as `Y-m` against `billing_month`: `previous`, `current`, `later` —
«فاتورة سابقة», «فاتورة الشهر الحالي», «فاتورة لاحقة». Descriptions, not
verdicts: we know the exact date, so a vague word like «تجاوز» adds nothing and
implies a fault the data does not support. Paying ahead is `later` and is
ordinary.

### The day list

`GET .../summary` returns `days[]` keyed by **complete dates**, grouped by
`paid_on` — the day the supplier paid. A day's detail therefore legitimately
holds invoices due 2 September, 7 September, 1 April and 9 September together,
because they were all PAID that day.

A payment covering several invoices needs no special handling: it has exactly
one payment date. The `multi_invoice` bucket that existed while grouping used
invoice dates is gone, and the amount is counted once, in full, on that day.

The heading is «أيام الدفع في هذا الشهر».

### Historical rows

Every row captured before this reads `legacy` and is **not** repaired. Their
`due_date` describes the wrong invoice, and no SQL migration can know the
provider relationship — inferring one from amount, month or nearest date would
launder a wrong date into a confident one. Their stored date is preserved
complete, wrong month and all. Rows carrying a `provider_payment_public_id` are
enrichable later through the extension; the Laravel server never authenticates
to Starlink.

**Correction does not touch attribution.** An amount correction restates money
and says nothing about which invoice was paid. Re-attribution, if it is ever
needed, is a separate audited path. **Deletion** is logical, so the child
snapshots stay with the audited record and leave every read with the parent; the
FK cascades only on a real delete, so no orphan can exist. **Invoice evidence is
unrelated** — an uploaded screenshot belongs to a billing DATE and is not a
Starlink `INV-` reference.

## شهر الفوترة — the billing CYCLE, read from the provider's PUBLISHED cycle

The cycle is what Starlink publishes as CURRENT for the account, read from
`/api/webagg/v1/public/subscriptions/query` and forwarded by the extension as
`provider_current_cycle`. The server resolves it; the client asserts nothing.

```
previousDueDate  =  the cycle START      →  billing_due_date, and Y-m of it is billing_period_month
nextDueDate      =  the exclusive END    →  billing_cycle_next_boundary_on (technical evidence only)
```

**Validity is four conditions, all of them.** The echoed `customerAccountId`
must match the captured ACC, `previousDueDate` must exist, `nextDueDate` must
exist, and `nextDueDate` must be later than `previousDueDate`. `status` is NOT a
hard rule and is not sent.

The boundary is the condition that does the work. A terminated account was
observed publishing a `previousDueDate` that kept rolling a year past the end of
real billing with `nextDueDate` null — a complete, plausible, entirely fictional
cycle. Without the boundary it would have resolved.

**`/api/accounts/v2/accounts` is REFUSED as a cycle source.** It carries
`previousDueDate` and `nextDueDate` too, and for a dead subscription it returned
a full cycle and `status: "Active"` that Starlink's own Billing UI ignored. It
agrees on healthy accounts, which is exactly why it must not be rehabilitated.

**It fails CLOSED.** Evidence that does not satisfy every condition leaves
`billing_period_month` and `billing_due_date` NULL, `billing_period_state`
`unresolved`, and a reason from a fixed vocabulary — `cycle_evidence_absent`,
`cycle_account_mismatch`, `cycle_dates_unreadable`, `cycle_not_current`,
`cycle_dates_invalid`. There is no fallback to the current month, an invoice
date, an amount or `billingDayOfMonth`. **The money is still recorded**: a
supplier's payment is never lost because the provider published nothing.

**Provenance is stored.** `billing_period_source` is `provider_cycle`, `manual`,
or NULL for unresolved and for history. A confirmed manual correction outranks a
later automatic suggestion, and the apply refuses rather than overwriting it.

**Dates are calendar dates.** Read as the provider wrote them, with no timezone
conversion that could move the day, and round-tripped so `2026-02-31` is refused
rather than silently becoming 3 March.

**Client-asserted cycle fields are refused**, exactly as `invoice_attribution_state`
is: `billing_period_month`, `billing_due_date`, `billing_period_state`,
`billing_period_reason`, `billing_cycle_next_boundary_on` and
`billing_period_source` all answer `validation_error` when a client sends them.

### `supplier_cycle_start` — the supplier's fallback, for accounts with no cycle

Some accounts genuinely have no current cycle for Starlink to publish, and the
supplier still pays for them. Every such payment landed `unresolved`, which is
correct and left the month with gaps nobody could close from inside the product.
One OPTIONAL capture field closes them:

```
supplier_cycle_start   "2026-08-28"   one calendar day, exact `Y-m-d`
```

**Eligibility is decided by the SERVER from the provider evidence**, never by the
field's presence and never by the client. Exactly two situations qualify, and
both mean "Starlink is not publishing a current cycle for this account":

- the client sent no cycle AND said so with the note `cycle_absent`;
- the response identified the right ACC with a readable `previousDueDate` and no
  `nextDueDate` — the resolver's own `cycle_not_current`.

**Everything else is refused, and the reason matters more than the list.** A
request that FAILED (`cycle_read_failed:`), a script that THREW
(`cycle_script_error:`), a response about another account, an unreadable date, a
provider contradicting itself — none of those prove the provider published
nothing. They prove we do not know, and a supplier may not turn that into a
billing period. **Silence does not qualify either**: absent evidence with no note
is refused, because the extension installed in the field reads no cycle at all
and sends no note, and the oldest client must not be the one with the widest
permission.

When it applies:

```
billing_due_date               = supplier_cycle_start
billing_period_month           = Y-m of it
billing_period_state           = resolved
billing_period_reason          = null
billing_period_source          = supplier_fallback
billing_cycle_next_boundary_on = null        (the provider published none)
billing_day_of_month           = unchanged   (the provider's own word, or nothing)
```

`billing_day_of_month` is snapshotted from the cycle document's own
`billingDayOfMonth` exactly as it is on the ordinary path, so it is **null for a
`cycle_absent` capture** — there was no document — and the provider's stated day
for a `cycle_not_current` one, where there was. It is never derived from
`supplier_cycle_start`, and the transitional top-level `billing_day_of_month`
key never reaches it: that key belongs to the withdrawn payment-attempt rule and
a client cannot write the column by sending it.

- **A published cycle always wins.** A manual start sent alongside a valid
  provider cycle is REFUSED with `validation_error` (422) rather than ignored,
  the same shape as `server_selects_billing_account`: the server owns the field
  and a client that believes it set the period while the row says otherwise has
  learned the wrong contract. Nothing is recorded.
- **An assertion the evidence does not support is refused too.** Sending a date
  for `cycle_read_failed:`, a script error, an ACC mismatch or an unreadable
  date is a 422 with nothing written — not a silent drop. A client that sent a
  date and got a `201` would believe it had filed the payment under August while
  the row carried no period at all, and the row would sit in Needs Review with
  nobody expecting it there. The payment is not lost: the same capture without
  the assertion records exactly as it does today.
- **Absent is not invalid.** No date, or a blank one, keeps today's behaviour
  exactly: the money is recorded and the row stays `unresolved` and reviewable.
  Refusing THAT would lose a real payment over an empty box — and the installed
  `0.8.5` client sends no date on every capture. An INVALID date, or one the
  evidence does not support, is a different thing and is a 422.
- **`supplier_fallback` is a third provenance, not a reuse of `manual`.**
  `manual` is an internal Finance/Admin correction and is what makes a human's
  answer outrank a later automatic suggestion — an authority the supplier does
  not have. This records that an external party chose the date because there was
  nothing to verify.
- **Nothing revisits these rows.** No polling, no background reconciliation, no
  new review queue. The provenance is how a future feature finds them
  deliberately.

### The withdrawn payment-attempt rule

Until this workstream the cycle was inferred from the account's payment ATTEMPT
history — the previous success, then the OLDEST failure after it. It is gone:
`BillingPeriodResolver` is deleted and nothing reads that history to decide a
month.

Two things survive it and must not be mistaken for the live rule:

- **The reason codes those rows carry.** `no_payment_history`,
  `unreadable_payment_history:*`, `ambiguous_payment_order` and the rest are
  live in production on real rows, are never rewritten (Decision 6), and are
  still rendered as sentences by `BillingCycleReasonText` so the review queue can
  explain its oldest items.
- **The transitional payload.** During the staged rollout the extension sends
  `provider_payment_history` and `billing_day_of_month` ALONGSIDE
  `provider_current_cycle`, so it can reach the supplier before this server
  ships. The server ignores them for the cycle decision — the deprecated
  evidence cannot alter a billing result — and they are removed from the
  extension only after the server lands.

## تاريخ الاستحقاق — the cycle's own start date

`billing_due_date` IS the cycle start (`previousDueDate`), stored once at
registration. The operational due date and the billing month are two halves of
one fact and are written together, so a row can never carry a month from one
reading beside a due date from another.

It is no longer composed from `billing_period_month` plus the account's
`billingDayOfMonth`. That join needed two independent halves to agree — the
cycle from one source and the day from the account document — and either half
missing meant no due date at all. The provider states the date; we store it.

`billing_day_of_month` is still SNAPSHOTTED from the selected ACC's own
`accounts/v2/accounts` document as evidence, and it is retired with the cycle
when a correction moves the ACC, because it belongs to the old account. It
decides nothing.

## Invoice attribution is now SECONDARY evidence

Nothing about it was removed: `provider_payment`, `provider_invoices`, the child
rows, the invoice numbers and due dates, and the attribution states all stay.
It simply no longer drives anything — `billing_period_month` and
`billing_due_date` come from the provider's published cycle (see «شهر الفوترة»
above), so an `unavailable`
attribution is the ordinary outcome of registering before paying rather than a
defect.

**The previous/current/later classification is gone from the operational
surfaces** — the supplier panel, the ledger table and the XLSX. It classified an
invoice's date against the month the row was FILED in, which under
register-then-pay is the month of REGISTRATION, so it called ordinary payments
«فاتورة لاحقة». A future invoice cannot be paid, so the distinction had no
business meaning. The invoice's exact DATE is shown instead. `period` is still
computed and stored.

## تاريخ دفع المورد is the LEVANT REGISTRATION time

An internal accounting convention the owner confirmed, and deliberately allowed
to precede the Starlink payment: the supplier registers a whole mailbox between
21:00 and 21:30 and pays at 21:35. The manager column is `recorded_at`, and a
Pending or Captured provider payment arriving later **never rewrites it**.

Starlink's own instant stays as `provider_paid_at` — separate technical
evidence, exported and shown under its own heading «تاريخ الدفع لدى Starlink»
so the two can never be read as one fact.

`paid_on` and `billing_month` are unchanged: they are where the money is FILED
(the capture day when no verified payment exists, which is the ordinary case),
and they still drive the daily cards, the month filter and the multi-day export.

## The manager's eleven columns

The XLSX **is** these eleven and nothing else; the ledger table leads with them:

```
ACC · رمز الأمين · المبلغ بالدولار · تاريخ الاستحقاق · حساب الفوترة ·
نوع العملية · شهر الفوترة · الرقم · تاريخ دفع المورد · ملاحظات · سجله
```

**The XLSX carries no other column.** `تاريخ الدفع لدى Starlink`,
`شهر التسجيل`, `يوم التسجيل`, `استحقاق الفاتورة (قديم)`, the invoice evidence,
match state, number source and cycle state are all still recorded and still
reachable on the website — they are simply not in a file somebody reconciles an
invoice against. On the WEBSITE they come after the eleven, before the actions.

**There is ONE operational due date.** `تاريخ الاستحقاق` is `billing_due_date`.
The legacy `due_date` scalar is gone from both the file and the ledger table: it
names the invoice a payment often provably did NOT settle, and under a heading
sharing the word «استحقاق» it read as a contradiction nobody could resolve. It
stays in the database and appears as invoice evidence in the day/invoice detail,
where it reads as evidence rather than as a rival answer.

**No raw internal value reaches the file.** `نوع العملية` uses the established
`OPERATION_LABELS`; `شهر الفوترة` is rendered by `ArabicMonth` as
«سبتمبر 2026» rather than `2026-09`. The stored values are unchanged — only the
presentation.

**رمز الأمين is gated, and Finance holds the gate.**
`starlink_accounts.ameen_code` is in `SENSITIVE_FIELDS`, so the value is null
unless the reader holds `starlink-accounts.sensitive-fields.view`. The COLUMN is
always present, so the file and the page have one shape whoever opens them. It
resolves the same ways as الرقم so the two columns cannot disagree about which
rows have data — the stored link, then an exact `acc_number` match, then **the
resolved business number itself**.

That third route exists because a direct capture has no mailbox and frequently
no linked account (the ACC was captured before Data Entry created the record, or
a transfer moved it), so the first two miss on exactly the rows a new activation
produces. But الرقم resolves for those rows and IS
`starlink_accounts.account_number`, the key every Ameen code was imported
against — the data was never missing, only unreachable. Exact and unique only:
`M59` never answers for `M590`, and where two accounts could share a number
neither answers. `account_number` is UNIQUE, so that last branch is defence in
depth.

Who holds it, and why:

- **`finance` does**, as a role default, since the 2026-09-12 migration. Finance
  sits ABOVE the supplier here — it reviews and corrects what the supplier
  recorded — and `ameen_code` is the identifier this file is reconciled against.
  A reconciliation column nobody can read is not a column. The canonical
  permission was granted rather than an Ameen-only key invented beside it.
- **`admin` does**, by role, as before.
- **`billing` — the external SUPPLIER — does not, and cannot.**
  `deniedToBilling()` refuses the key whatever the role table says, so even a
  seed that added the row by accident could not open it.
- **No other role does.** A reader who reaches the ledger through a per-person
  `provider-billing.view` grant sees the column empty.

**This does not make Finance an administrator.** The key gates a FIELD, not a
surface: every account-module route also requires `starlink-accounts.view`,
which `finance` does not hold, so a Finance session still gets 403 from the
account list, the account export and every master-data page.
`test_finance_still_cannot_reach_the_account_module` is the assertion that keeps
it that way.

## The September 2026 repair

`php artisan provider-billing:repair-september-2026` — **dry run by default**,
writes only with `--apply`.

The September batch was captured before the billing-period work shipped, by an
extension that sent no payment history, so every row is `unresolved` with
`no_payment_history` and an empty شهر الفوترة. Their legacy `due_date` came from
the account's `nextDueDate` and frequently points into October.

- **The MONTH comes from a person**, and the command says so: repaired rows
  record `september_2026_confirmed_repair`, never a resolver reason. Labelling
  them as though a previous `Captured` and a failure block had been observed
  would put evidence in the audit trail that was never captured.
- **The DAY comes from the data** — the snapshotted `billing_day_of_month`, else
  the day component of the legacy date, which is the account's own billing day
  even when the month around it is wrong. Never the 1st, never today.
- **A day outside 1-28 is left alone and reported**, not clamped.
- **Never touched:** rows the resolver already answered (real evidence beats a
  statement about a batch), rows outside `2026-09`, removed rows, and every
  invoice date, amount, ACC, mailbox, payment timestamp and `recorded_at`.
- Idempotent, transactional, and audited as
  `provider_billing.september_2026_repaired`.

## Has LEVANT paid the SUPPLIER for this day? — `POST .../days/{date}/settlement`

A LEVANT business state and **not a Starlink one**. Every other payment fact on
this page describes what the supplier paid the PROVIDER — `Captured`/`Pending`/
`Failed`, `provider_paid_at`, invoice attribution. This is the other side of the
transaction. No provider field is read or written by it.

```
POST   /api/accounts/provider-billing/days/{date}/settlement          -> {settlement}
POST   /api/accounts/provider-billing/days/{date}/settlement/revert   -> {settlement}
GET    .../daily    -> + settlement {is_paid, paid_at, paid_by}
GET    .../summary  -> days[] + is_paid
```

- **The unit is the DAY**, keyed on the same `paid_on` the cards group by. The
  supplier sends LEVANT one invoice per day, so a day settles whole. There is no
  per-entry, per-mailbox or per-bucket flag — that would invent a partial-payment
  workflow and print «تم الدفع» sixty-six times in a table.
- **`UNIQUE(settlement_scope, paid_on)`**, and the scope is why. There is no
  supplier entity in this database — a supplier is a set of
  `provider_billing_capturers` assignments — so nothing says today's single pool
  is the only one there will be. `UNIQUE(paid_on)` would be the schema in which
  onboarding a second supplier makes one click settle both of their 8
  Septembers, unrecoverably. The scope is server-derived and single today
  (`ProviderBillingDaySettlementService::SCOPE`); this is capacity, not a
  multi-supplier feature.
- **Idempotent at the database.** A double-click and two admins pressing at once
  both lose a check-then-insert, so the write upserts under `lockForUpdate()`
  against that index. A repeat returns the standing settlement and does **not**
  restate who settled it or when.
- **A revert MARKS the row** (`reverted_at`, `reverted_by_user_id`) rather than
  deleting it: "never settled" and "settled, then corrected" are different claims
  about a real transfer. Settling again reuses the row, so one day is always one
  row and `audit_events` carries the sequence.
- **Admin writes; the supplier and Finance read.**
  `provider-billing.settle-day` is seeded to `admin` alone. Finance holds
  `provider-billing.correct` and `.delete` on this same page and is still
  refused — restating the ledger and declaring that a transfer to an external
  party happened are different authorities. `billing` cannot hold it at all
  (`BILLING_ALLOWED` is an allow-list). Both writes also carry `2fa.fresh:15`,
  and a refusal is audited as `denied`.
- **The read respects `ProviderBillingViewScope`.** A day holding no rows the
  caller may see returns `is_paid: null` — neither true nor false — because
  answering would confirm that somebody else billed on it.
- **It changes no figure.** Not the daily total, the entry count, `amount_usd`,
  the grouping or the monthly KPIs. It is metadata about LEVANT's settlement.
- **Audit:** `provider_billing.day_marked_paid` and
  `provider_billing.day_payment_reverted`, each with `paid_on`,
  `settlement_scope` and `settlement_id`.

**It is deliberately NOT in the XLSX.** The manager's eleven columns are
per-ENTRY and this state is per-DAY; adding it would repeat one word down every
row and change a contract that has not been renegotiated. If the manager wants
settlement in the file, that is a product decision to take explicitly.

## One Billing Account's amount composition — `GET .../daily/entries`

«bg.10 — 66 جهاز — $6,430» is an aggregate nobody can act on. The composition —
twenty at $115, twenty-six at $80, twenty at $55 — is what the supplier
reconciles against, and this route returns the rows behind ONE of those numbers.

**The composition itself is not new and needed no endpoint.**
`ProviderBillingDailyBreakdown::mailboxRows()` has emitted
`billing_accounts[].amounts[] {amount_usd, count, subtotal_usd}` on
`GET .../daily` since the breakdown shipped; the page simply never rendered it.
It groups by integer CENTS (`MoneyCents`), so `115`, `115.0` and `115.00` are
one bucket whichever driver answered.

```
GET /api/accounts/provider-billing/daily/entries
    ?date=2026-09-08 &billing_account=bg.10 &amount_usd=115.00
    [&operation_type= &search= &acc= &per_page=]
→ { data: [ …presentMany… ], meta: { current_page, last_page, total,
                                      bucket: { billing_account, amount_usd } } }
```

- **A server route, not a browser filter.** The ledger table is paginated, so
  filtering the loaded rows would explain sixty-six entries from whichever
  twenty-five were in memory and present it as the account's full composition.
- **The scope is built by the same code as the breakdown.**
  `ProviderBillingLedgerController::dailyFilters()` is shared by `daily` and
  `dailyEntries`, so a chip saying «$115 × 20» cannot open nineteen rows.
- **`billing_account` must be PRESENT, and empty is the direct-capture bucket.**
  `ConvertEmptyStringsToNull` rewrites `?billing_account=` to null, so presence
  is checked with `has()` — absent is `validation_error`, empty is
  `whereNull('billing_account')`. An absent key reading as "every mailbox" would
  make one chip open the whole day.
- **The mailbox is matched EXACTLY**, not through `BillingAccountKey` — it is
  the breakdown's own grouping key, and normalising it would make the rows
  disagree with the count printed on the chip.
- **`amount_usd` is a READ filter and deliberately not `UsdAmount`**, which is
  the whole-dollar WRITE contract and would refuse the `115.00` the chip
  displays. Shape is `^\d{1,9}(\.\d{1,2})?$` and must be `> 0`; the value is
  canonicalised through `MoneyCents` and echoed in `meta.bucket`. Errors are
  `invalid_amount_usd` and `invalid_evidence_date` — no new codes.
- **It is LOCAL and never becomes a page filter.** `bucket_billing_account` and
  `bucket_amount_usd` are read only here; `index`, `summary` and `export` never
  see them. They narrow INSIDE `ProviderBillingViewScope` and inside the page's
  own filters, so naming another supplier's mailbox returns nothing rather than
  their rows. There is no global amount filter on this page and this does not
  add one.

## The operator's filters, and what still has to be paid

Two kinds of filter reach `GET /api/accounts/provider-billing/*`, and the
difference is the whole reason the page's figures can be trusted.

**WORKSPACE filters** say which slice of the month is being looked at, so they
narrow the table, the four KPIs, the day strip and the export together:
`month`, `billing_account`, `acc`, `operation_type` and `search`. (`match_state`
was one until 2026-10-14 — see «مشاكل تحتاج متابعة» below.)

**TABLE-ONLY drilldowns** narrow the rows and nothing else: `needs_review` and
`settlement_status`. They are read in `index()` alone, so `summary()`,
`daily()`, `dailyEntries()` and `export()` cannot see them — structurally, not
by promise. The SPA mirrors the same split in `providerBilling.ts`: `params()`
builds the workspace request that the summary, the day, the bucket and the
export all share, and the two drilldowns are appended only by
`fetchProviderBillingEntries`. This is the invariant that was learned the hard way: while the review
toggle lived in the shared filters, a day chip read «$230 · 2» and opened to
«$690 · 6», and the manager's XLSX silently became a review-only file. A KPI
card is a shortcut INTO rows, never a lens over the month's own totals.

### المبلغ المتبقي للدفع — `remaining_amount_usd`

`GET .../summary` carries a second money figure beside `total_amount_usd`: what
LEVANT still owes the supplier under the same filters.

**Settlement is per DAY, and this does not invent a per-entry one.** The supplier
sends one invoice per day, `provider_billing_day_settlements` is
`UNIQUE(settlement_scope, paid_on)`, and a row with a null `reverted_at` IS the
settlement. So an entry is OUTSTANDING exactly when its own `paid_on` day
carries no live settlement in the caller's scope, and marking a day paid drops
every row on that day out of the figure at once.

- **A null `paid_on` is outstanding and can never be paid.** No day settlement
  covers a row that belongs to no day. The `NOT EXISTS` gives that for free.
- **`total_amount_usd` does not move.** The money was recorded either way; the
  two answer different questions and both stay on screen.
- **Summed in integer cents** through `MoneyCents`, like the day strip — which an
  operator checks this against. `total_amount_usd` still sums in SQL and is
  deliberately left alone: changing how a live KPI is computed is its own
  decision, not a side effect of adding a card.
- **One predicate, two surfaces.** `settlement_status=unpaid` selects exactly the
  rows this figure sums, and `paid` is its inverse, so a card can never open a
  list that disagrees with it.
- **It is a correlated `EXISTS` / `NOT EXISTS` on two DATE columns.** Never
  `whereIn('paid_on', $days)`: the column is DATE and Laravel writes a date-cast
  attribute through `getDateFormat()`, so SQLite stores `2026-09-08 00:00:00`
  where MySQL truncates — that comparison matched every row in production and
  none in the test database. `MySqlProviderBillingSettlementFilterTest` proves
  the current shape on the engine production actually uses.

### `settlement_status`

`settlement_status` is `all` (no constraint), `unpaid` or `paid`.

### «مشاكل تحتاج متابعة» — what a payment needs from a person NOW

One attention concept, decided on the server by `ProviderBillingAttention`
against the account **as it stands**, and read by everything that shows it:
`needs_review_count` on `GET .../summary` (and the dashboard's
`periodSummary`), the `needs_review=1` drilldown, and each row's
`review_reasons` + `review_reason_texts` on `GET .../entries`.

| Reason | When |
|---|---|
| `account_not_matched` | no LEVANT account resolves for the ACC now — the stored link, else one exact `acc_number` match (`ProviderBillingLeventAccountResolver`) — except a New Activation still waiting for its ACC (below) |
| `billing_account_mismatch` | a mailbox capture whose account resolves, the server never confirmed its mailbox (`match_state` unmatched or mismatch), and the account's mailbox now differs through `BillingAccountKey` |
| `billing_cycle_unresolved` | `billing_period_state = unresolved` — the row's own column, which the cycle recheck rewrites |

- **A New Activation waiting for its ACC is not a problem** (2026-10-16). The
  supplier pays before Data Entry gives the device its ACC, so for a
  `new_activation` row with no account for its ACC, `account_not_matched` is
  not raised while the account its login names (`ProviderLoginAccountNumber`)
  has no ACC yet, or the login names none. Once that account has an ACC the
  row is judged like any other: the payment's own ACC resolves it, and a
  DIFFERENT ACC there is `account_not_matched`. A transfer or renewal pays for
  an account that must already exist and is never excused. The rule is
  `ProviderBillingAttention::reasonsFor()`, so the count, the drilldown and
  the row agree.
- **Current, not captured.** It replaced three figures read from `match_state`,
  the snapshot the capture wrote: `unmatched_count`, `review_count` and a
  `needs_review_count` over both plus the cycle. That snapshot never moved, so a
  payment captured before Data Entry created its account stayed «غير مطابق»
  while الرقم showed the account, and a mismatch stayed after Finance moved the
  account to the payment's mailbox. Now creating the account, or correcting its
  mailbox, clears the row with nothing written to it.
- **History is kept.** `match_state`, `starlink_account_id`,
  `account_billing_account_snapshot` and `provider_login_snapshot` stay as the
  capture (or the last full correction) wrote them; a full correction is still
  the one legitimate rewrite. `match_state` and `account_billing_account` are no
  longer in the entries payload — a client reading them beside the current
  answer is the contradiction this replaced. `account_number_source` stays as
  machine data and is not rendered.
- **A confirmed mailbox stays confirmed.** A row captured MATCHED is never
  re-judged on its mailbox: a later reallocation of the account is an allocation
  event, not a fault in a past payment. The current answer can clear a problem
  the capture recorded, and can find one the capture could not check (an
  account created later on another mailbox), but never invents one about a
  payment the server confirmed.
- **One rule, no SQL copy.** The count and the drilldown run `reasonsFor()` over
  the caller's own filtered query and keep the ids it flags; the drilldown is
  that id list applied to the same query, so the figure and the rows are one set
  by construction, and they stay inside `ProviderBillingViewScope`, the month and
  the workspace filters. SQL only skips rows that cannot be flagged (captured
  MATCHED, still linked, cycle resolved).
- **`unmatched_count`, `review_count`, `match_state=` and `review_reason=` are
  gone** (2026-10-14), not redefined: a client still reading the figures finds
  them missing rather than quietly counting something else. `needs_review` is on
  only for exactly `1`.
- **Sentences are the server's.** One per code, in order, Arabic, never a
  provider string; the cycle's detail comes from `BillingCycleReasonText`.

**The supplier's extension queue** — `POST /api/starlink/provider-billing/review`
— lists only the rows its one action can resolve: a current
`billing_cycle_unresolved`, in the supplier's own `ProviderBillingViewScope`. A
row needing only LEVANT's follow-up (an ACC with no account, a mailbox that
disagrees) is not offered there under a recheck button that cannot help; it is
on the website's workspace. A queued row that also carries one of those says so
in the supplier's wording — «تتابعه إدارة LEVANT، ولا يلزمك إجراء.» The cycle
recheck and apply routes are unchanged.

### `search`

One operator box over `acc_snapshot`, `billing_account`, the provider login, and
**الرقم** — which is resolved rather than stored, so the server reaches both of
the approved sources `ProviderBillingAccountNumberResolver` uses: the LEVANT
account (by stored link, or by exact ACC match) and, for a DIRECT capture only,
the number derived from the login.

- **`acc` is unchanged and still accepted.** It is an existing parameter with
  existing callers; `search` is a NEW key beside it rather than a silent
  redefinition.
- **A term that IS a number means الرقم, and is matched exactly.** `LIKE` is
  case-insensitive on both engines and the estate's mini logins END in their
  digits, so searching `M204` as free text also matches
  `ahmadshaM204@shamstar.site` — including when that row is a billing MAILBOX
  capture whose الرقم is deliberately nothing. A number therefore goes through
  `ProviderLoginAccountNumber::loginFor()` and matches the login exactly; only a
  non-numeric term searches the login as text.
- **`ameen_code` is deliberately NOT searched.** It is a sensitive field behind
  `starlink-accounts.sensitive-fields.view` and refused outright to the supplier
  role. A search predicate is a read: matching on it would let somebody who
  cannot see the column confirm its contents one guess at a time.

## Exporting only some payment days — `GET .../export?paid_on_dates[]=`

The supplier sends LEVANT **one invoice per day**, so the unit a person
reconciles against is a day and the useful export is usually two or three of
them rather than a whole month. `paid_on_dates[]` narrows the file to the days
somebody picked.

- **The dimension is `paid_on`**, the same column
  `ProviderBillingDailyBreakdown::daysInMonth()` builds the day cards from, so
  the strip and a day-scoped file describe one set. Never `due_date` — which
  invoice was settled, often months earlier — and never `recorded_at`.
- **Absent and empty both mean the whole month.** That is every existing
  caller's behaviour and it is the default; a financial export that quietly
  started returning a subset would be believed.
- **Complete dates, never day numbers.** `8` is a different day in every month.
- **Refused, never dropped.** A malformed day, one outside the exported month, a
  scalar instead of a list, or more than one month's worth is
  `invalid_export_dates`. Silently skipping one would widen the file by a day
  the operator excluded or narrow it by one they picked, and the number at the
  bottom would be wrong with nothing saying so. The out-of-month rule is not
  arbitrary: `billing_month` is `Y-m` of `paid_on` by construction, so such a
  day cannot select a row in this file. An invalid MONTH still answers
  `invalid_billing_month` — the more specific of the two.
- **Only the export reads it.** `index`, `summary` and `daily` never see the
  parameter, so a day selection cannot move the table or the four KPIs. Applied
  at `ProviderBillingLedger::query()` inside a closure, so it NARROWS the
  mailbox filter and `ProviderBillingViewScope` rather than `OR`-ing past them.
- **The filename carries the selection** —
  `provider-billing-2026-09-days-08-09.xlsx`. The name already held the month,
  so two different day selections would otherwise download under one name. The
  whole-month name is unchanged, and the sheet's columns, wording and totals
  semantics are untouched: this changes WHICH rows are exported, not what a row
  means.
- Comparison is `whereDate`, not `whereIn`. The column is DATE and Laravel
  writes a date-cast attribute through `getDateFormat()`, so SQLite holds
  `2026-09-08 00:00:00` while MySQL truncates — `whereIn` matches everything in
  production and nothing in the test database.

## Customer invoices — `GET` / `POST /api/accounts/provider-billing/invoices`

The customer-facing invoice export: one ZIP, an Excel file per classification
(plus `مجاني` and `غير_مصنف`), billing each classification's payments by
`paid_on`. Auth is cookie-session; the generate (`POST`) is gated by
`2fa.fresh:15`, both decided by `ProviderBillingAuthorizer::mayGenerateInvoices`
(the read `GET` has no fresh-2FA gate). The pricing rule and immutability live in
[ARCHITECTURE § 6](../project/ARCHITECTURE.md#customer-invoices).

- **Inputs are `billing_month?` (`Y-m`) and `period_index?` only** — both
  optional. `period_index` is `in:a,b,m`; omitted it defaults to `m`, the whole
  current month. `billing_month` omitted defaults to the current
  provider-billing business month (`ProviderBillingBusinessTime::currentMonth()`,
  Europe/Istanbul), pinned when the request starts. **Everything else is
  server-derived** — the split day from the month's anchor (never a client
  parameter; a client-named boundary could double-invoice the overlap), the
  membership by `paid_on`, and every price. A client that sends any other key
  (a due amount, a split day, `pricing_policy`, a snapshot column) has it
  ignored, never read.
- **`m` (whole month) is the export in use.** The `a`/`b` half-month indices
  (days 1–split, split+1–end) are retired from new exports and the SPA no longer
  offers a picker; already-issued half-month batches stay downloadable by their
  batch id, unchanged. `InvoicePopulationIncompleteException` is raised only when
  a row could not be priced, which happens only on the `m` ratio path — the
  legacy `a`/`b` path never rejects.
- **`POST` returns the `InvoiceGenerationResult`**: `{created,
  has_previous_revision, batch_id, billing_month, period_index, period_start,
  period_end, split_day_used, revision, entry_count, unclassified_count,
  classification_file_count, total_customer_due_usd, zip_sha256,
  global_undated_count, diff: {new[], removed[], billing_changed[],
  master_data_changed[], total_changes}}`. Regeneration mints a new revision only
  on a real change (a late payment, a supplier correction, an account moved or
  renamed); an unchanged period returns the existing revision (`created:false`).
- **`GET` returns the `InvoicePeriodStatus`** for a month+index: `{billing_month,
  period_index, period_start, period_end, split_day, revision|null, generated_at,
  entry_count, unclassified_count, classification_file_count,
  total_customer_due_usd, global_undated_count}`. A null `revision` means never
  generated, not an empty period.
- **`invoice_population_incomplete` (422) refuses the WHOLE ZIP.** When any
  non-free, applicable row cannot be priced, nothing is written and no price is
  guessed; the body is `{code, message (Arabic), rejections: [{entryId,
  accountNumber, reason}]}`. `reason` is one of
  `missing_supplier_baseline`, `no_commercial_plan_resolved`, `sell_price_not_usd`,
  `negative_supplier_amount`, `configuration_account_no_fixed_supplier_price`,
  `amount_exceeds_safe_bound` (an amount past the ~$1M safe integer bound — a data
  error, named here rather than thrown opaquely), `plan_history_unknown` (a
  closed month the plan history does not reach — no row for the account, or a
  month before its first recorded change; history is evidence only from when it
  was recorded), or `plan_history_out_of_step` (a closed month the plan history
  covers but cannot vouch for — the account's plan was changed without being
  recorded). The two history reasons arise only for a closed month, which the
  generate action never issues (it issues the current month, priced on the plan
  in force at issue, and decides "current" at the instant it chose the month).
  Free accounts are exempt (due
  0); a genuine zero supplier payment on a non-free account still requires a valid
  baseline and sell (0 ≠ free ≠ missing). Finance fixes the named accounts and
  re-exports. Registered in [ERROR_CODES.md](ERROR_CODES.md).
- **`invoice_period_policy_conflict` (422)** refuses a generate that would bill a
  month under a period policy conflicting with one already issued for it — a
  whole-month (`m`) export when a half-month (`a`/`b`) batch exists, or a half
  when a whole-month batch exists. A month is billed under one policy; the other
  way would re-bill the overlap. Already-issued invoices stay downloadable.
- **The archive downloads at `GET .../invoices/{batch}/download`** — a private
  disk, this is the only route to it.

## الرقم — the business number behind a captured ACC

`GET /api/accounts/provider-billing/entries` carries two more fields, and the
XLSX export two more columns:

```
account_number         "453" | "M204" | null
account_number_source  levent_match | provider_login | not_found
```

The ledger could say WHETHER a payment matched an account and never WHICH one,
so checking a month against the supplier's invoices meant looking every ACC up
by hand. `ProviderBillingAccountNumberResolver` is the single authority; the SPA
and the export render what it decides, because a rule implemented on the page
would be missing from the file people actually reconcile against.

- **The LEVANT record wins, always.** `starlink_accounts.account_number` is the
  canonical business number and is what every other screen and report files the
  device under; a derived value may never contradict it.
- **It is reached two ways and both are `levent_match`:** the link the capture
  stored, then a live exact match on `acc_number`. The stored link answers for a
  row whose ACC a transfer has since moved — Starlink issues a new
  `accountReferenceId` for the same dish — and the live match answers for a row
  captured before Data Entry created the account. There is no reconciliation
  job and none is wanted: the account appearing IS the reconciliation.
- **Matching is exact and two matches count as none.** `acc_number` is UNIQUE as
  of the 2026-08-24 secondary-identifier migration, so the branch is defence in
  depth; where it fires the ACCs are logged as
  `provider_billing.account_number.ambiguous_acc`.
- **`provider_login` is an INFERENCE and is fenced twice.** Only for
  `new_activation` and `transfer_or_renewal` — the two operations that are one
  account each — and only through `ProviderLoginAccountNumber`, which is fully
  anchored: `^ahmadsham(\d{1,24})@shamstar\.site$` yields `M` + digits and
  `^ahmadsyria(\d{1,24})@shamstar\.site$` yields the digits alone, after trim
  and lowercase. Nothing else derives anything.
- **A `billing_account` entry NEVER derives from its login.** A billing mailbox
  holds many accounts, so its login names none of them; `bg.13` in a column
  headed الرقم would put a mailbox where a device belongs, on the screen used to
  check invoices. `operation_type = null` — a row from before the
  classification existed — fails closed with it.

It reads; it never writes, and it never widens a scope. The account row is
consulted only to answer a question about an entry the caller already holds, so
Finance, an administrator and a supplier each see the number for exactly the
rows their existing `ProviderBillingViewScope` already returned.

In the export the two columns are **appended**, after `ملاحظة المورد`. The
contract columns do not move — a consumer reading this file by position must not
start reading a different column, and one that keeps working while returning the
wrong value is worse than one that fails. Both go through `SpreadsheetSafeCell`:
`account_number` has no grammar at the column level, so a leading `=` can reach
it from an import.

On the page the الرقم column **replaced** the standalone حالة المطابقة column,
which said only whether a row matched something and never what. Since
2026-10-14 the number is shown alone: the «متطابق» / «من حساب الدخول» source
badges taught the page's internals, and whether a LEVANT account stands behind
the number is what the row's attention line says, in words — see «مشاكل تحتاج
متابعة».

## The supplier's note

`supplier_note` is optional free text the supplier types beside the amount —
"باقة نادرة", "دفعة مؤجلة" — and it is EVIDENCE, never authority. Nothing
reads it: not matching, not the billing month, not the mailbox, not a total. It
is stored, exported as the LAST column, and shown in the ledger.

- **Optional and absent-by-default.** `null` and `""` both mean no note; a
  whitespace-only value stores as `null`, because a note nobody typed must not
  render as a blank cell that looks like a note somebody cleared.
- **1000 characters**, refused past that rather than truncated: silently keeping
  the first thousand characters of somebody's explanation is worse than telling
  them it did not fit.
- **A replay never rewrites it.** A repeated `submission_uuid` returns the
  original entry unchanged — the amount and the note together. The note belongs
  to the payment, not to the retry.
- **The audit row records its LENGTH, never its text.** It is operator-authored
  free text about a third party's account and the audit log is read by people
  who are not finance.

Finance's own upload route and the workspace both read it; a correction carries
its own `correction_reason` and does not touch the original's note, which
survives on the superseded row exactly as captured.

## Daily invoice evidence — `POST /api/starlink/provider-billing/evidence` and the `/evidence*` reads

The images belong to a billing **DATE** (`2026-09-18`), not to an account and
not to a bare day — "day 18" repeats every month and would merge September's
evidence with October's. It is the same date the ledger already carries as
`due_date`, so a day's images and a day's money share one key.

**Upload** is multipart, several files at once, on the supplier's capture
ability. Three gates before a byte is written: the person may capture, the
claimed mailbox is one they hold, and the date belongs to that mailbox's billing
family. The `billing_day` a row is filed under comes from the resolved mailbox
key and is **refused** if a client sends it, along with `disk_path`, `sha256`
and `public_id`.

Per-file failures do not fail the batch — nineteen good screenshots must not be
lost to one screen recording — and each is named in `failed[]` by index.

**Type is decided from the bytes**, twice: `finfo` for the MIME and
`getimagesize()` for the structure, and both must agree. JPEG, PNG and WEBP
only. SVG is refused by name as well as by structure: it is XML a browser
executes, and it is the format most likely to pass a check written in
extensions.

**Deduplication is `UNIQUE (evidence_date, sha256)`.** The same bytes twice in
one day is one row and reports `duplicates`, not an error; the same bytes on a
different date are that date's own evidence.

**Reads follow `ProviderBillingAuthorizer::viewScopeFor()`**: `provider-billing.view`
reads every date; a supplier reads only the dates their active mailbox
assignments bill on (capture PLUS an assignment — capture alone reads nothing),
and a date outside that scope lists as empty, the same as a date with no images. Files live on the `provider_invoices` disk, which has no `url` key,
sits outside the published tree, and is reachable only through the controller. A
caller names a ULID or a DATE; the bytes come from a `disk_path` this server
wrote, so no request value ever reaches a filesystem path.

**Finance uploads too** — `POST /api/accounts/provider-billing/evidence`, on
the SPA's cookie session, `provider-billing.evidence.manage` plus fresh 2FA. The
same service, the same content sniffing, the same per-file isolation and the
same `UNIQUE (evidence_date, sha256)`; the only difference is where
`billing_day` comes from, which on this route is derived from the date rather
than from a mailbox the caller resolved. It exists because the supplier is not
the only person who ever holds a screenshot, and the alternative was issuing
finance a supplier credential. `provider-billing.view` alone cannot upload.

**Withdrawal is a POST, not a DELETE.** Nothing under `/provider-billing` may be
deleted or overwritten; a withdrawal removes the BYTES and keeps the row with
its uploader, timestamp, digest and reason. It needs `provider-billing.correct`
AND the unrestricted Finance view (`provider-billing.view`), plus fresh 2FA — a
supplier uploads and cannot unsend. `.correct` alone is not enough: the `billing`
role carries it by default for scope-bounded ledger corrections, and an image
belongs to a whole billing date, so no restricted scope may withdraw one. The
refusal (`permission_denied`, 403) is decided before the lookup.
