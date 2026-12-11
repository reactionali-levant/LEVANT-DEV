# Decisions

Owner rulings that are easy to reverse by accident, and the decisions still
open. Not a diary: a ruling that the code fully encodes and nobody is likely to
undo does not need to be here. Dates appear only where they mark a boundary.
Before changing anything below, get a new explicit owner decision.

## Current rulings

### Data and Starlink

- **Starlink is authoritative for `service_status` when a sync happens**
  (2026-09-26). The provider's reading overwrites whatever LEVANT held —
  including `محجوز للنقل`, `محظور` and `جاهز للتفعيل` — for that one column only.
  A same-day ruling protecting some statuses was revoked; nothing of it remains.
- **A provider write never touches `financial_status`** and writes only
  `فعال` / `إيقاف مؤقت` as status.
- **`payment_date` is Starlink's billing day of the month** (2026-10-11).
  Provider Sync writes `billing_day_of_month` as Starlink states it. It never
  writes the day of `payment_due_date`: day 31 stays 31 in September, whose due
  date is the 30th. The workbook still sends its own `=DAY(…)` value. A
  different one is a divergence: the Extension's «متزامن» shows it, and the next
  sync restores Starlink's day.
- **`payment_due_date` is the billing day in the CURRENT calendar month, for
  every account** (2026-10-17), whether or not anybody opened or synced it
  since the month changed. `accounts:refresh-current-due-dates` projects it
  daily from `payment_date` alone (`CurrentMonthDueDate`: application
  timezone, clamped to the month's last day, a passed day staying in this
  month) — never from the previous due date, so day 31 is the 30th in November
  and the 31st again in December. A row whose `payment_date` is missing or not
  a day 1–31 is left untouched and counted, never inferred. The rollover is
  calendar maintenance, not an edit: it changes no `updated_at` or
  `updated_by_user_id`. The reactivation payment rule still reads the stored
  date as it is (below); the rollover is what keeps that date in this month.
- **An operational condition is separate from the subscription status**
  (2026-10-28). The extension's «🩺 تشخيص الحساب» (`ops.diagnostics`) and the
  LEVANT panel read Starlink's restrictions, suspensions, travel-registration
  state and device alerts, but LEVANT's stored `service_status` keeps its
  meaning — the subscription state Provider Sync writes (فعال / إيقاف مؤقت),
  never widened to carry a restriction. An "active" subscription must never
  conceal a current disabling or restricting condition: the diagnostic report
  keeps each as its own finding with its own evidence (effect `disabling_now`
  / `restricting_now` / `upcoming` / `unknown`), and the panel shows «الاشتراك
  فعّال — الخدمة معطّلة» rather than a single status. A stale device reading is
  not presented as the current state. The contradiction behind M1951 — the
  network disabling a device while its travel registration reads Completed —
  is surfaced for review, not resolved: the evidence does not prove its cause.
- **A device type LEVANT lacks is for review, never written by a sync**
  (2026-10-11). Starlink's side is read from the physical dish serial; LEVANT's
  stored type is a protected inventory and activation fact.
- **A provider write needs a product id the server knows** (2026-10-04). Starlink's
  product description may name a plan for display, comparison and sync, never
  to authorise a plan change or a Standby reactivation. New catalogue ids are
  added to the server's `KNOWN_PRODUCT_IDS` only after a read-only capture.
- **LEVANT's existing 65 / 130 commercial values are USD** (2026-10-28).
  Amount and currency remain separate: `65` / `130` and `USD`, never a symbol
  embedded in the amount. New catalog prices use the existing currency columns.
  Do not backfill or reinterpret existing price history, invoices, transactions
  or financial records without a separate owner decision.
- **Dynamic commercial prices do not redefine supplier billing** (2026-10-28).
  A plan's LEVANT selling price and its internal cost remain separate from what
  the supplier records as paid to Starlink. Existing supplier ledger amounts,
  invoice attribution, billing dates and cycle rules stay authoritative and
  unchanged; any business-rule change in that area needs explicit approval.
- **Dynamic plan permission stays single for now** (2026-10-28). The existing
  `starlink-plans.manage` permission continues to cover editing plan details,
  selling prices, internal costs, provider links, lifecycle and publication.
  Do not widen this permission to more roles or split its capabilities without
  a new owner decision.
- **New Activation may show dynamic plans without a device-specific read first**
  (2026-10-28). Availability is confirmed while the employee handles the
  request; an existing-line plan-change read is not proof of New Activation
  eligibility.
- **New Activation visibility governs new choices, not filed requests**
  (2026-11-13). The administrator's `visible_in_new_activation` setting
  controls every commercial plan offered for a new request. Hiding a plan
  removes it from web and Telegram choices and stale Telegram chooser buttons
  cannot select it for a new request. A request filed while the plan was shown
  keeps its frozen selection and can proceed through approval after the plan
  is hidden; do not rewrite or block it because visibility changed.
- **Dynamic Plan Change targets are commercial plan IDs** (2026-10-29).
  Any distinct administrator-published eligible subscription plan may be chosen,
  regardless of allowance. The request's selling price is frozen when submitted;
  changing the catalog later cannot reprice it. The exact legacy behavior remains
  while the dynamic flag is OFF. Existing customer invoices and supplier billing
  contracts are preserved.
- **Plan Change timing follows the request and the live line** (2026-10-29).
  Requesters may choose immediate or next billing cycle only when that timing
  is enabled for the published commercial plan and the exact line's fresh
  Starlink change-options read offers it. Never infer that a target plan
  supports both. A scheduled change stays held until a later read proves the
  target product is current. If the target or timing is absent for the line,
  refuse the write and tell the requester it is unavailable for that device.
- **A captured and mapped provider product is not write authority by itself**
  (2026-10-29). For Plan Change, the approved request must name the published
  commercial plan and requested timing; a fresh read of that exact service
  line must offer the exact product and timing; and the server must re-check
  the active mapping and plan visibility under the execution claim. A catalog
  capture or administrative mapping alone never authorizes a provider write.
  Other provider-write paths keep their existing trust rules.
- **Legacy manual plan completion is immediate** (owner, 2026-11-08).
  The original two-package request workflow has no scheduled changes; its
  timing-less «تم التغيير» means the operator completed the change now. Apply
  the requested package with explicit manual provenance, not a financial amount
  or inferred commercial price. The owner additionally approved the already-linked
  standard legacy bridge: `legacy-100gb` at USD 65/month ↔ `legacy-unlimited` at
  USD 130/month. Validate the source's frozen standard price and bind exactly one
  current approved target price version. Custom prices/plans, quotes, ambiguous
  or changed target prices refuse; unlinked accounts are not auto-priced by this
  bridge. Keep provider evidence separate. Historical
  completed requests need review before repair, not automatic replay.
- **The manual commercial workflow is separate from provider execution**
  (2026-11-01). LEVANT's commercial plan-change must work without waiting for
  inventory or complete Starlink product IDs. Eligible active plans appear in
  bot/request plan-change choices **without a provider mapping**; the mapping is
  required only by the AUTOMATED provider write, which re-validates it at claim
  time. An authorised **immediate** «تم التغيير» applies the request's frozen
  target commercial plan and price to the account — operator-confirmed
  (`account.commercial_plan_set_manually`, `verification: operator_confirmed`),
  never provider-verified: it writes the same account fields a verified
  execution does, but creates no execution, calls no Starlink endpoint, releases
  no provider claim and enables no provider write. A moved frozen price refuses
  the completion atomically; «لم يتم التغيير» changes no plan. A later provider
  sync writes only an `account_provider_plan_readings` row, never
  `commercial_plan_id`, so it cannot silently overwrite the operator-confirmed
  plan; a disagreement surfaces as `differs` in `intake:provider-plan-mismatches`.
  Extended 2026-11-07: fixed New Activation plans also appear without a
  provider mapping. The supplier fulfills the request manually; approval and
  rollover retain the frozen plan and price, and only Billing's successful
  activation applies them to the account. This does not confer provider-write
  authority or change automation flags. Data-block New Activation still needs
  a resolvable base SKU. Extended 2026-11-01 (review follow-up): the manual
  flow resolves the CURRENT plan from
  LEVANT's own `commercial_plan_id` (then the legacy baseline), not a provider
  reading (`commercialStatePlan`), so an unknown read never blocks a valid
  stored plan and a stale read never makes the next request treat a superseded
  plan as current; the automated execution keeps its own provider-state guard.
  Data-block CONFIGURATION changes are offered and filable in the manual flow
  too (only the master `dynamic_plans_enabled`, not the
  `configurable_plan_change_enabled` automation sub-gate; the current
  configuration is LEVANT's stored quote, not a provider-confirmed pool), while
  LEAVING a data-block plan (to a fixed plan or another data-block plan) stays
  refused regardless of flags. Both completion surfaces apply it identically
  (`RequestCompletionService` and the website `SubmissionStatusService`) under
  one exclusive account lock, and a request whose account plan moved since
  filing is refused as stale — the account is left unchanged, EXCEPT where the
  request's OWN provider-verified execution already applied it, checked by the
  canonical revision-scoped `PlanChangeExecutionService::verifiedFor` and
  matched to this account/target/frozen selection (never a generic
  account-equals-target). The following completion then accepts it without
  re-applying and keeps it provider-verified; because the predicate is
  revision-scoped, an older verified execution left by a conversion that bumped
  the revision does not suppress the new target. The Telegram wizard
  (`PlanChangeCommand`) uses the same manual commercial state and transition
  rules as the web and resolver.
- **Data-block plans are priced by one of two LEVANT methods, never both**
  (2026-10-30). An administrator chooses per plan: a fixed final price per
  configuration, or a base price plus a price per block. Where a configuration
  of a component-priced plan has its own fixed final price, that price
  REPLACES the formula; it is never added to it. Every figure is a LEVANT
  selling price entered by an administrator — Starlink's prices (for example
  Local Priority's EUR 25 base, EUR 16.81 per 50 GB, EUR 84.03 per 500 GB, or
  Global Priority's EUR 150 base) are reference only and never price a sale.
  No tax or exchange-rate conversion is applied; a configuration with any
  component missing in the requested currency is not for sale.
- **Requesters choose published configurations, not free quantities**
  (2026-10-30). An administrator creates and publishes each block combination
  separately for New Activation and Plan Change, within limits the
  administrator sets (the 0–9 / 0–40 seen on one provider screen are not
  universal). A configuration without a valid price is not offered, and none
  without a block: Starlink requires at least one recurring block (help
  centre, 2026-10-31), so the total is at least 1 though a size may be zero.
- **Plan Change to or from a data-block plan stays behind its own flags**
  (2026-10-30; updated by the owner 2026-10-31).
  `PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` is off by default, so no such
  request is offered. With it on, requests can be filed and approved, and the
  execution claim refuses every data-block change while
  `PLANS_DATA_BLOCK_WRITES_ENABLED` is off — also the default, and to stay off
  until an owner-authorised real-provider validation. The two writes M2049's
  read showed are built behind it: a switch from a fixed plan to a
  configuration, and a change of a Priority line's monthly blocks. The same
  plan's other configurations are offered as that monthly change, from the
  next cycle only — never this cycle's blocks — and only from the
  configuration LEVANT and Starlink agree the line is on. Leaving Priority and
  Local ↔ Global are not built: an immediate change forfeits unused priority
  data (Starlink's help centre), and the rule for that is the owner's to make.
  Ordinary plan changes are untouched.
- **A New Activation's configuration price applies when the activation
  succeeds** (2026-10-30), the same moment as a fixed commercial plan's. The
  frozen quote reaches the account then and prices invoices from then on; no
  provider read of the block quantities gates it, because none is captured yet.
- **Devices whose Starlink plan differs from LEVANT are corrected by hand**
  (owner, 2026-10-31). Once the plans and configurations exist in LEVANT, the
  owner reconciles each device. Nothing reclassifies the estate, changes a
  stored financial value, bulk-applies a commercial identity, or takes a
  customer price from Starlink's prices. Reading and comparing the provider's
  identity is allowed (`accounts:provider-plan-mismatches`, the panel's
  `data_blocks`); every correction stays manual. **Narrowed 2026-11-10** (owner,
  plan-pricing handoff: «make plan sync actually work»): once the owner arms
  `PROVIDER_FIXED_PLAN_SYNC_MODE=live`, a clean live sync re-binds a linked
  account's fixed plan and price version from a reviewed read signature
  (`provider_fixed_plan_read_maps`, provisioned by
  `accounts:provision-fixed-plan-read-maps`); it never changes the legacy
  amount, a quote or an issued invoice. Until then, and for anything no
  reviewed signature names, correction stays manual.
- **What a Starlink product is in LEVANT's catalogue** (owner, 2026-11-10,
  from the Hermes inventory). Roam is one product id per data tier, the country
  a varying prefix: every id Starlink describes as «Roam - Unlimited» is
  `legacy-unlimited` (bar the two «Roam Mini» ids under Open decisions), every
  «Roam - 100GB» `legacy-100gb`. Local and Global
  Priority are ONE base product each; the plan is the recurring block
  configuration — Local 50 GB × 1 is `localpriority50`, 50 GB × 2
  `localpriority100`, 500 GB × 1 `localpriority500`, Global 50 GB × 1
  `globalpriority50`. Only configurations a read has shown are mapped, or
  (owner, 2026-11-11: cover the catalogue's other sizes on real evidence)
  ones Starlink's own blocks FORCE: each family's recurring blocks are
  50 GB and 500 GB, 0–40 of each, so a catalogue allowance only one
  combination reaches is that combination — Local 150–450 GB and Global
  100–450 GB are n × 50 GB. A total two combinations reach still names
  neither (500 GB is one block or ten), so those are listed for review, not
  mapped. Standby is no plan. The list and its evidence:
  `FixedPlanReadSignatureManifest`.
- **A confirmed current-cycle upgrade binds the new plan and its price now**
  (owner, 2026-11-11). When an employee raises a Priority line «add to
  current cycle», LEVANT binds the new fixed plan and its price version on the
  first sync that PROVES it — not after the next cycle renews it. Starlink's
  read alone never proves it (an upgrade applied now and a one-off top-up
  beside a scheduled change read the same), so the proof is the employee's
  own operation, recorded when they made it on Starlink's page
  (`data_block_change`, extension 0.21.0), against a read that shows exactly
  its effect (`ProviderCurrentCycleUpgradeProof`, rule in
  [`STARLINK_OPERATIONS_PROVIDER_SYNC.md`](../contracts/STARLINK_OPERATIONS_PROVIDER_SYNC.md)):
  the newest operation on the line, in this cycle, whose one-off was bought
  at its moment — an older upgrade a later change undid never proves a later,
  unrelated top-up (review, 2026-11-11).
  Anything unproven stays held for a person, who corrects it by hand (the
  documented confirmation); nothing is guessed. A change reserved for the
  next cycle alone is never applied before that cycle starts. The legacy
  amount, quotes and issued invoices are untouched, as for every binding.
- **Priority products are recognised from a real read, never inferred**
  (2026-10-31). M2049's read showed a Priority line's subscription is its
  terminal access fee and its data a pool of recurring blocks; the eight
  Local / Global ids it showed are `ProviderDataBlockProducts`, apart from the
  fixed-plan write list. Starlink renames both plans on 2026-12-01; an id that
  follows is not derived from these, it stays unknown until a read shows it.
  Starlink's help centre (read 2026-10-31) says an IMMEDIATE plan change does
  not carry unused priority data over, an immediate downgrade refunds nothing,
  a scheduled change keeps the current plan to the end of the cycle, a monthly
  block change applies from the next cycle (or, by choice, adds to the current
  one), and every line needs at least one recurring block. The panel says the
  first plainly beside a Priority line's immediate options; no money is
  computed from it.
- **Standby is not a LEVANT state**, and entering Standby is never automated
  (that write was never captured).
- **Billing contacts:** CREATE and KEEP are followed by a durable sync
  (2026-09-28). CHANGE stays disabled until a Starlink contact replace/delete
  endpoint is proven; none may be guessed.
- **The billing contact holds Billing AND Technical** (owner, 2026-11-16).
  «إضافة حساب الفوترة» and «تنفيذ الكل» complete it — new, existing or kept
  (a recovered pending commit on the next press) — with Technical (1002, not Technical Configuration or Read Only)
  and Billing (1004), keeping every other role and custom role from a fresh
  read, proven by a second read; a refusal or an unproven outcome is said, never
  repeated blind. The access write (`PUT …/contacts/{subjectId}/access`) and the
  list shape (`subjectId`, `roles`, `customRoles` read / `customRoleIds`
  written) were captured on M1864 with the owner's authorization. Only an empty
  `customRoles` was observed, so a contact holding any custom role is never
  written — its roles are left to a person until such an entry is captured.
  An address identifies a contact only over the whole, paged list, and success
  is proven on the same `subjectId` (review, 2026-11-17).
- **A billing mailbox names a billing day** (owner, 2026-11-16): `bg-10` is the
  10th's, judged through the 28–31 rule (`BillingAccountKey::servesBillingDay`).
  When none of Starlink's company contacts is the line's day, the sync reports
  `billing_mailbox_wrong_day` (a warning and a case, never a write) and the
  billing flow shows the mailbox the allocator reserved for the right day.
  **Replaced, since 0.24.0** (owner, 2026-11-20: Sync, Add Billing and Execute
  All use one working replacement flow, no manual switch): the extension
  creates LEVANT's mailbox, completes Billing + Technical, commits a
  reservation, and only then deletes the exact wrong-day contact by its
  `subjectId` — each step decided by a fresh read, success only on a final
  read (`extension/ops/billing-replacement.js`). A same-day mailbox that is
  not LEVANT's is still a person's choice; a contact holding any other role or
  a custom role is never deleted. The server's sync itself still never writes
  billing.
- **A provider service-end date stops the line in LEVANT at that date**
  (owner, 2026-11-20). A «Cancel service» — the extension's «إيقاف مؤقت» or
  Starlink's own page — is scheduled by Starlink to end at the paid cycle's
  end ("Your service is scheduled to end on 12/12/2026"). LEVANT records that
  date from the read, keeps the line «فعال» until it, and at it writes
  «إيقاف مؤقت» itself, without waiting for a read; a Resume before the date
  removes the schedule. It replaces the 2026-11-18 rule that the sweep only
  marks `due_unverified`. The supplier-payment rule is unchanged: a stop
  applied by date is not a stop anybody read.
- **No data gap between LEVANT and Starlink** (owner, 2026-11-20). LEVANT's
  verdict on the panel's read names every field a sync repairs, a scheduled
  stop LEVANT does not hold first of all (`service_end`, 0.25.0). The owner
  wants the extension to start that sync by itself where the verdict says
  `mismatch` — **decided, not built**: a first version was withdrawn before
  merge because a sync started from a panel read can run beside an operation
  whose event is not recorded yet (the employee's change logged as nobody's),
  replace the post-operation queue's waiting entry, and undo a stop applied by
  date. It is to be decided in the worker's queue (no owed or leased entry for
  the line, no account operation in flight, no fallback correlation), and
  never on a line whose schedule is `due_unverified`.
- **The inventory's per-account order** (owner, 2026-11-20): «تقرير الجرد»
  (identity proof, the "before" state) → «تنفيذ الكل» → «مزامنة LEVANT» only
  if «تنفيذ الكل»'s own sync did not land → «تقرير الجرد» again (the "after"
  state the final Excel uses). The report carries every problem the extension
  can read: the travel counter, obligations, tickets, the dish's active
  alerts and the account's suspensions. Hermes runs and supervises the
  inventory as the owner's deputy; duplicate-write protection lives in the
  extension and the runner, not in Hermes's instructions.
- **The live Starlink billing day chooses the billing mailbox family**
  (2026-10-24). A stored LEVANT mailbox from another day must not be recreated
  on Starlink: day 17 with `bg.16.01` stored reserves a mailbox from day 17.
  The allocator still maps days 29–31 to family 28 and respects capacity.
  The Extension commits the replacement in LEVANT after the provider CREATE
  succeeds; a concurrent manual change is a conflict, never overwritten.
  This uses the provider's billing day, not the clamped payment due-date day,
  and does not enable replacing an existing Starlink contact.
- **Data Entry supersession** (2026-10-04): a clean live sync that contradicts a
  stop / temporary-stop / reactivation item marks it superseded; a sync never
  completes those items.
- **The lookup card shows no allocation state** (2026-10-14): no «الإتاحة»,
  «حالة المخزون», «حالة المخزون التقنية» or «غير متاح» badge; «حالة الخدمة»
  is the state. Its «الباقة» is a recorded known `package` first, else the
  synced 65 / 130 value through `ProviderPlanValue::packageFor()`, else «—»,
  shown by name only — the card's own display order; plan change keeps the
  synced value first through `StoredPlan`.
- **A lookup by UT needs the complete UT** (2026-10-17). The account-lookup
  bot finds a terminal only by the whole id `UserTerminalId` defines, with or
  without `ut`, in any case; a suffix, prefix or any other fragment resolves
  nothing. The «last 5 digits or more» suffix search is retired, with its
  setting — not to be brought back as a suffix, a substring, a minimum length
  or a fuzzy match. Details: `docs/unified-accounts/TELEGRAM_LOOKUP_ARCHITECTURE.md`.
- **A bulk account edit is a closed list of fields, at most 100 chosen accounts, all or nothing**
  (2026-10-17; row colour removed 2026-11-14; widened by the owner
  2026-11-15; selection kept across searches and pages 2026-11-15; due date,
  billing account and plan added by the owner 2026-11-15). Service status, the
  hierarchy (a complete destination), ownership type, the account type
  («النوع», the `type` column — not the device type), the financial status, the
  notes (append a line, replace, or clear), the due date, the billing account
  and the plan — each under the permissions the same one-row change asks, the
  financial fields with the sensitive-field key, the plan with
  `starlink-plans.manage` as well. The owner's rulings for the last three:
  - **Due date:** the full date is set, and the billing day (`payment_date`)
    with it as that date's day — the two always agree. The billing account is
    never changed with it; the preview tells the employee to review it. Not
    permanent: the daily refresh keeps the due date in the current month
    (the day holds, a date in another month does not), and the next Provider
    Sync of the line writes both from Starlink.
  - **Billing account:** a mailbox named explicitly (`bg.D` / `bg.D.NN`) is
    set even when that takes it past the 75 the allocator keeps; the preview
    says so with the mailbox, its day and the resulting count, and staff
    correct it later. A mismatch with Starlink's billing contact is not a
    reason to refuse. Nothing is sent to Starlink and no other field moves.
    Never cleared in bulk.
  - **Plan:** LEVANT's plan is set even when Starlink's last reading names
    another plan, a product the catalogue does not know, or nothing —
    employees check Starlink themselves. Through the one-row plan change: its
    holds, the current price, history from now (never backdated), issued
    invoices untouched. Starlink is not changed and not assumed changed; a
    later sync may bind the line back, and the preview says so.

  Never an identifier (account number, name, serial, KIT, UT, ACC), the device
  type, `ameen_code`, activation data, archive or delete, or provider evidence.
  A selection is the accounts the employee chose, at most
  100, kept across searches, filters, sorting and pages (owner, 2026-11-15:
  accounts are gathered one search at a time and edited exactly as gathered; it used to be
  the current page's rows, cleared by any new filter, sort or page). The page
  checkbox takes or releases the visible page only; an addition past 100 is
  refused whole and said; an account deleted or out of scope since it was
  chosen is named as unavailable and removed only by the employee — never
  dropped silently. One row that cannot take the change refuses the whole
  request. Not offered on the restricted projection (Senders,
  Classification Supervisors), whatever they are granted — engineering's
  security default, since the preview counts what that table hides; the owner
  may revisit it.
- **A billing hold keeps LEVANT's status and creates no supplier payment**
  (team lead, 2026-11-14). With reliable evidence (Starlink's billing category
  1 read with the suspended line) the sync keeps LEVANT's service status, tells
  the employee clearly, and does not treat it as a pause. No supplier
  reactivation payment is created merely because the hold disappears — that
  policy is undecided. Recovery is confirmed from a fresh provider read.
- **A suspension LEVANT cannot confirm is neither a pause nor service** (owner,
  2026-11-15). Employees always stop a line through the recognised Extension
  flow, which Starlink reports as paused or ended; nobody stops a line in a way
  Starlink shows only as a suspension. So a suspension without the billing
  evidence — another or unnamed reason, none, a failed read, an older
  extension — keeps LEVANT's status, says so plainly (with a fallback an older
  extension can show), is kept as a reading, and its return alone creates no
  supplier payment; a later pause or ended line, read as such, is handled
  normally. No fee is invented. History is not modified, no card is made or
  withdrawn for it, and billing policy for it is not decided here: the team
  reviews it with the read-only `intake:suspension-stop-review`.
- **Nobody sets a row's colour by hand** (team lead, 2026-11-14). The row menu's
  «تغيير لون الصف», the bulk operation and the one-row route are gone; a row's
  appearance is otherwise unchanged — colours already stored are kept and drawn
  as before (the identity cell's bar and tint), and the service-status cell
  colours are untouched. No whole-row status colour. Nothing writes
  `row_color` now; `starlink-accounts.row-color.update` stays defined, unused,
  because its rows and role grants exist (retiring it is a separate data
  change).

### Access

- **An account's Place is optional** (2026-11, owner): create, edit, the bulk
  move and the imports may file an account at its Entity as a whole. The
  Classification and the Entity stay required. Leaving the Place empty must
  never widen a Place-scoped person's reach or create an account its author
  cannot see — the destination-visibility rule in ARCHITECTURE.md § 4.
- **The Extension is not account-scoped** (2026-09-26): `starlink-operations.use`
  operates every account; seeing LEVANT's record still follows website scope.
- **Intake identity management is delegated by named keys** (2026-10-02), three
  per identity type. An administrator (by role) may still change their own
  Operator's classifications; nobody else may change where their own identity
  acts.
- **`admin` does not read the provider-billing ledger by role**; a named person
  holds `provider-billing.view` and `.correct-full`.
- **One canonical Classification.** `intake_parties` is retired; Levant Link was
  absorbed as the `Accounts` module with native RBAC (no third-party permission
  package).
- **«الجهة الفرعية»** is the user-facing name of a Distribution Place
  (2026-09-29); code, keys and routes keep their names.
- **Authorization converges on named permissions plus scope** (2026-10-10) —
  a direction to migrate toward, not a change already made. A hard-coded
  `admin` role gate gives way to a named permission the service checks with
  the resource's scope, and `admin` becomes a role that bundles permissions
  rather than an authority of its own. Very sensitive authorities may stay
  `EXPLICIT_ONLY`. Until a route is migrated it keeps its gate: the routes
  behind the `admin` middleware, and the admin shortcuts in the Request Center
  and status services, are still role-gated. Each migration is its own
  reviewed change; who then holds each key stays the owner's call, and nobody
  is granted one automatically.
- **The account export carries the columns the reader's table shows**
  (2026-10-13), except where `AccountExportService::NOT_EXPORTED` says why
  not, and sensitive columns only behind their own permission. It never
  widens the rows or the projection.
- **«القيمة المالية» is in the account export** (2026-10-14), for a
  full-projection reader holding `starlink-accounts.sensitive-fields.view`
  — the reader whose table shows the price — and for nobody else: never a
  Classification Supervisor or Sender, whatever permission rows they hold.
- **Deleting a user keeps their history** (2026-10-15). The account becomes a
  tombstone that can never sign in or act again, and every record still names
  them. Only work waiting on them right now refuses; filing, deciding,
  importing or announcing never does. Intake identities are retired by their
  own services, never bypassed. A deleted address or chat may be given to
  somebody new.
- **ExcelLab stays unmounted** (`EXCEL_LAB_ENABLED` false). Re-enabling it
  needs its own authorization decision for its upload routes.

### Intake

- **The Entity is the lowest mandatory Intake boundary; «الجهة الفرعية» is
  optional metadata** (2026-10-20). Classification → Entity decides who may
  file what, and routes it; a Distribution Place never does. An existing
  account is the requester's by its Entity: no Place, an inactive Place, a
  retired Entity–Place assignment or a Place of another Entity files the
  request against the Entity with no Place — the invalid pair is never copied
  onto the request, the account row is left as it is, and the audit row
  carries `place_note`. A New Activation may name no Place (the bot offers
  «بدون جهة فرعية» where a branch has several; one Place is still taken
  without asking; the web field is optional), and its attempt and the
  activated account carry a Place only while that pair is live. A Place that
  IS named must be live with the request's Entity or the request is refused.
  A stored Place never widens or moves authority; a foreign Entity stays
  refused whatever its account's Place says. The platform's own Place-level
  account grants are unchanged and still confer no submission authority.
- **An Operator files a New Activation inside a Classification chosen
  before the branch** (2026-10-21). The Classification is normally derived
  from the branch and never asked — not of a Sender or a Supervisor. An
  Operator whose filing authority spans more than one Classification
  selects one first, then a branch inside it only, then the optional Place;
  an Operator of one has it selected without a question. The Classification
  step is a navigation aid that narrows; the Entity remains the mandatory
  Intake authorisation boundary. It grants nothing: the choices are the
  Classifications of the branches they may already file for (their live
  assignments; with submit-anywhere, everything it reaches, their own
  first), a branch outside it is refused, and a Classification revoked or
  deactivated mid-request restarts it — never a fallback to another.
  **Operators may see the names of their own selectable Classifications in
  this chooser only** — the one exception to "no Classification name on
  Telegram"; a Classification reached only by submit-anywhere is not
  theirs and is not named (with no public code to use, it is drawn by its
  branches), and Senders and Supervisors receive no chooser. No public
  Classification code. Inside the Classification a branch may be typed by
  name or code, searched only there and within live authority: an exact
  code or unique exact name chooses; same-named or partial matches are
  offered, never chosen; no match keeps the person at the branch question.
  Submit-anywhere means what it did: a Sender or Supervisor holding it
  still gets one list.
- **Every request conversion waits for the Classification Supervisor**
  (2026-09-29), whatever the target type's own policy.
- **Filing anywhere is a named-person exception, and filing is not seeing**
  (2026-10-18). `starlink-intake.requests.submit-anywhere` lets somebody who
  already files requests (Sender, Classification Supervisor, Operator) file
  for every active destination. It is EXPLICIT_ONLY, held by no role
  (`admin` included), never usable by `billing`, and creates no requester.
  It grants no account view, lookup, export, financial or Starlink authority,
  and no authority over the filed request: its destination Classification owns
  approval, Operator work and group routing. A trusted initiator self-settles
  only inside assignment scope.
- **A holder's request draft reaches no support relay** (2026-10-18). A request
  draft opened while the requester holds submit-anywhere is copied to no relay:
  not the opening command, answers, bot questions or draft refusals. The marker
  is server-side `relay_suppressed`, authorizes nothing, and stays until that
  draft ends. Read-only help/device/list/status lookups remain outside the
  draft. A replacement request recalculates its hold from live permission.
- **A support relay never carries another Classification's request**
  (2026-10-18). A filed request's confirmation, approval/rejection, status,
  requester note, completion and activation notices remain private to the
  requester but are mirrored only when the request Classification equals the
  requester's current legitimate support-relay Classification. They are never
  re-routed to a foreign destination group. Same-Classification requests,
  including submit-anywhere to another Entity inside that Classification,
  retain normal relay behavior. Classification comparison and destinations
  come from one live relay resolution, never `submission_scope`, permission,
  payload or historical relay threads.
- **New Activation does not ask Mini / Standard** (2026-10-14). The type is
  the fully validated serial's exact family (`M1HT` Mini, `4PBA` Standard),
  never a first letter; it is decided from the serial wherever a request is
  assembled. A request filed before keeps the type it was filed with.
- **«رقم الكتاب» is a per-Classification question on New Activation only**
  (2026-10-14). Off for every Classification until an administrator turns it
  on through the Classification's own edit; optional («لا يوجد كتاب»);
  stored as `not_asked` / `none` / `provided`, the value as typed text. A
  bot conversation keeps what was decided when its destination was resolved —
  a later change to the setting neither asks it mid-request nor erases an
  answer; a web filing is held to the setting at the moment it is filed.
  Shown to the company's own staff only, never the supplier; in no export;
  rows from before it stay `not_asked`.
- **Starting any request discards an unfinished request draft** (2026-10-15),
  whatever the two types are — not only «تفعيل جديد» over itself. Only the
  draft goes; a filed request is never touched, and a draft being sent is
  left to finish.
- **Reading never replaces, cancels or redraws a request draft**
  (2026-10-16): help, the device list, `/device` and both «استعلام» menu
  buttons answer beside the draft, and the sender goes on from the step they
  were on. A lookup is not refused because a draft is open.
- **«إدارة الاستقبال» is the one control plane for intake** (2026-10-16).
  Who may file, approve or work a request, where a Classification's messages
  go, and what is announced are changed on the platform only; the bot's own
  administration commands say where to go and change nothing.
- **A person's Telegram chat is `users.telegram_chat_id`, and every Intake
  role follows it** (2026-10-16). Relinking a user moves their Sender,
  Supervisor and Operator rows with it, atomically; no old phone keeps any
  authority; a chat another identity answers to is refused, never taken over.
  The Platform User is the only writable source (2026-10-17): an Operator is
  created by naming the user, whose current chat the row copies (a user with
  none is refused, never linked from there), and no Operator page or endpoint
  rebinds a chat. `intake_operators.telegram_id` stays as a mirror.
- **One Sender page, «المرسلون» (`/senders`)** (2026-10-16). The older admin
  Sender page, which wrote Senders with no Platform User, is gone; its address
  redirects.
- **Formal request routing belongs to the Classification; support Relay
  routing belongs to the Operator** (2026-10-22; supersedes the 2026-10-16
  ruling that moved conversations into the Classification's group). A
  Classification's requests go to its Intake Group. A Sender's private
  conversation with the bot is mirrored into the Relay Group of every eligible
  Operator serving the Sender's CURRENT Classification
  (`intake_operators.relay_chat_id`, `relay_enabled`): active Operator, usable
  user, still assigned, relay on, a valid chat id. An Operator serving several
  Classifications receives all of them in their one group, on purpose; two
  Operators with one group are one destination. No eligible Operator group
  means no relay — never the Intake Group, another Operator, another
  Classification or an environment group. The Operator page shows and edits
  the relay group; the Operator's own chat stays its user's, read-only.
- **When several Operators can work a request, ownership is explicit: the
  first claim wins** (2026-10-22; replaces the first-created Operator becoming
  the owner, with every other Operator of the Classification sent working
  cards too). Exactly one eligible Operator serving the Classification is
  still made the owner when the request is filed. With several, it is filed
  with no owner and offered to each of them with «📌 حجز الطلب» and no work
  button; the first claim — on Telegram or the web — owns it, a later press is
  told «تم حجز الطلب من مشغّل آخر.», and the other Operators' cards are
  deleted or reduced to that line. Only the owner works a request, and only
  while they still hold its Classification: the owner column is never
  authority on its own. An owner who is switched off, removed, disabled or no
  longer assigned the Classification releases their pending requests to
  unowned — audited, offered again, never handed to another Operator. Only
  actionable Operator work is claimed (never a New Activation, a request
  awaiting or refused by its Supervisor, a finished one or one with the
  supplier). Claiming never moves the support relay.
- **«إضافة حساب تقني» captures device number, email and number only, then
  enters ordinary Operator work** (2026-10-22). Three questions — «رقم
  الجهاز», «الإيميل», «الرقم» — then the shared review; no Supervisor
  approval, no package or provider write, completed through the ordinary
  staged completion, claimed like any request, never converted or handed to
  the supplier. «الرقم» is opaque: kept as typed, never a number. The e-mail
  and the number reach the request's Operator only.
- **«تغيير الباقة» owes Data Entry a follow-up on verification or successful
  manual completion** (2026-10-24, extending the 2026-10-22 verification rule).
  Finishing «تم تغيير الباقة» also creates the item when no provider execution
  was recorded. The first trigger creates one item and one notice per request
  and operation: provider evidence comes from the verified execution; manual
  evidence is the immutable pair on the request the authorised person finished.
  Both Telegram and the web identify the source. Manual completion is never
  provider verification, an account/service-status write, or a supplier charge.
  A later trigger keeps the existing item and source; it does not reopen or
  resend it. Workflow and evidence details: [WORKFLOWS.md](WORKFLOWS.md) § 4.
- **An administrator may pause the Intake bot from LEVANT; the server stays
  the emergency authority** (2026-10-22). «حالة البوت» on «إعدادات البوت»
  switches maintenance on and off at once, confirmed both ways, with the
  approved notice and the linked-admin bypass unchanged. It only adds
  maintenance: while the server's variables force it the page shows the bot
  stopped, says why, and offers no restart.
- **New Activation is not Operator work** (2026-10-16). It is never sent,
  listed, assigned or completed as an Operator's request; it stays with the
  Supervisor's approval, the supplier and Billing, Data Entry, the activation
  operations, the sender's own history, the administrators' views and the
  audit. **No Operator is notified about one at all** (2026-10-17, replacing
  the 2026-10-16 reading that kept the «الايميل مستخدم» notices): a rollover
  tells nobody, and a known-serial hold — which needs a person — is an
  operational alert to the bot administrators who receive them. The supplier
  and activation workflow itself is unchanged.
- **A request that would change nothing is refused** (2026-10-16): a
  temporary stop for a device already «إيقاف مؤقت», a reactivation for one
  already «فعال» — on Telegram, on the web and in a conversion, at the start
  and again when filed. «إيقاف الجهاز» is not refused on «إيقاف مؤقت»: it
  ends a service a pause only suspends.
- **An announcement is content sent in runs** (2026-10-16), to an audience of
  Classifications, Sender / Supervisor / Operator identities and named people
  inside the sender's own scope, once per person. Sending again is an
  explicit, confirmed new run; every run keeps its own history.
- **A Supervisor who filed the original request as themselves may approve an
  Operator's conversion of it** (2026-09-24).
- **«الايميل مستخدم»** (2026-09-29) rolls a pool account over to the next attempt;
  a known serial is held for internal handling and nothing moves.
- **A supplier's «✅» on a handoff finishes the request** (2026-10-04), with the
  supplier as the actor. **A requester never hears of supplier handoffs, supplier
  tasks or payments.**
- **Supplier Tasks are tasks, not requests** (2026-10-04). LEVANT never takes a
  payment-card number.
- **A fault on a device last seen stopped first offers a reactivation**
  (2026-10-04).
- **Plan change:** nobody chooses the target; the current package comes from the
  synced 65 / 130 value first, then the `package` column (2026-10-03) — for an
  account with no commercial plan; a linked account's current package is its
  plan's (`PlanChangeIntentResolver::currentPackage()`), which the Extension's
  panel and a Standby reactivation also read. Since 2026-11-10 the 65 / 130
  value is not synced on a price-linked account at all: the owner ruled the
  plan's price IS the account's money («keep one»), so a sync never moves that
  money off its plan;
  completing a plan change writes nothing to the account (2026-10-03); there is no
  freshness limit on LEVANT's last synced plan.
- **A stop or temporary stop filed close to its due date warns its Operator
  until it is closed** (2026-10-17). The window is 0–3 calendar days before
  `payment_due_date` on the application calendar, inclusive: the owner named
  one, two and three days, and the due date itself is included as more
  urgent, not quieter. Qualification is decided once, when the request
  becomes a stop (filed, or approved into a stop from another type), against
  the due date the account holds that day, and that date is kept — the
  monthly rollover never ends a reminder. The first warning goes with the
  request card once it is Operator work, then every six hours; to the
  request's own Operator, or the Classification's current Operators when that
  Operator cannot be reached. Only these two types; notifications only.
  - Conversions (2026-10-18): «إيقاف» and «إيقاف مؤقت» are one stop
    obligation. An approved conversion between them carries the reminder onto
    the new type — snapshot, schedule and history kept, never judged again,
    so a due date that passed meanwhile does not end it — and a stop that
    never qualified gains none. An approved conversion into a stop from
    another type is judged fresh on its approval day; one out of a stop into
    another type ends the reminder. A rejected conversion, whatever it
    proposed, restores the request and carries its reminder back unchanged.
- **Reactivation payment follow-up:** the stored due date is used as it is, with
  no freshness check and no extra provider read (2026-10-01); a rare unneeded card
  is accepted over false precision.
- **LEVANT is the screen on the Starlink account page** (2026-10-02).
- **«📊 تحليل الاستهلاك» is decision support for an Unlimited → 100 GB
  downgrade** (2026-10-20). It reads the line's Starlink BILLING cycles
  (`billingCyclesAnnotated[].totalAmountGB`, GB as stated) — never calendar
  months — from the usage document the panel already read, and analyses the
  completed cycles that START January–September of the latest ended window;
  the running cycle is never an input and a missing cycle is never zero.
  Fewer than three completed readings → «يحتاج مراجعة» (not enough data).
  RED «لا ينصح بالتخفيض»: any of the latest three ≥ 100 GB, or two or more
  in the window ≥ 100 GB. GREEN «ينصح بالتخفيض»: each of the latest three
  ≤ 80 GB, their average ≤ 70 GB, and at most one cycle in the window
  ≥ 100 GB. AMBER «يحتاج مراجعة» otherwise. The trend is shown, never
  decides. Thresholds live in `OPS_USAGE_ANALYSIS.POLICY`; read only, it
  copies a report and writes nothing.

### Provider billing and invoices

- **A correction edits the row; a delete removes the record logically.** An
  append-only ledger read as double payments to everybody looking at it.
- **«تاريخ دفع المورد» is the LEVANT registration time** (`recorded_at`), allowed to
  precede the Starlink payment; Starlink's own time stays separate evidence.
- **The manager's export is exactly eleven columns**; the day-settlement state is
  deliberately not in it.
- **Supplier amounts are whole dollars.**
- **The billing cycle comes from Starlink's published current cycle and fails
  closed** (2026-09-14, "OQ6"): the bounded uncertainty is accepted; the supplier
  may supply a cycle start only when Starlink publishes none.
- **Invoice attribution is retired from operations** (2026-09-14). Existing
  attribution rows remain historical evidence; the supplier extension no longer
  sends invoices.
- **Billing mailboxes hold 75 accounts**, a constant. There is no manual closure
  of a mailbox; mailboxes already past 75 are tolerated, never "corrected".
- **The workspace shows ONE current attention concept, «مشاكل تحتاج متابعة»**
  (2026-10-14). What a payment needs is decided against the account as it
  stands, so creating the account or correcting its mailbox clears the row with
  nothing written to the payment; the captured `match_state` stays as evidence.
  No «غير مطابق» / «اختلاف حساب الفوترة» figures, no match-state or per-reason
  filter, no number-source badge. The supplier's extension queue lists only
  what its cycle recheck can resolve.
- **A New Activation payment waiting for its ACC is not a follow-up item**
  (2026-10-16). The account it names is created without an ACC and gets one
  later; until then the payment is simply waiting. Once the account has an
  ACC, every rule applies to it as to any other.
- **Free status is never applied retroactively to an issued invoice**
  (2026-10-31). Previously issued invoices keep their historical amounts; an
  account that becomes «مجاني» — or stops being free — is invoiced at its new
  status from the billing periods not yet issued. Regenerating an issued period
  keeps every row its latest revision holds in the bucket it was issued in, so
  the free mark alone mints no revision, and a revision minted for a genuine
  reason (a supplier correction, a classification move) keeps it there too.
  It applies to every pricing model alike — the 65 / 130 rules, a frozen
  commercial price. Supplier billing is untouched. Nothing records when an
  account's status changed and no effective date is assumed, so a payment
  captured after its period was issued reads today's status (WORKFLOWS § 12).
- **The customer invoice export is the whole current month, priced by the
  supplier ratio** (2026-11-07). The export covers the whole business month
  (Europe/Istanbul), pinned when the request starts and regenerated whole each
  time; the days-1–15 / 16–end A/B split is retired from new exports, and the
  SPA no longer offers the picker. Already-issued half-month batches stay
  downloadable unchanged. The amount owed per applicable paid record is
  `forSupplierRatio(A, B, S)`: A the supplier amount, B the supplier baseline
  of the account's fixed plan in force at invoice time, S our sell price;
  free → 0, `A=0` → 0, `A<B` → `(A/B)×S`, `A=B` → `S`, `A>B` → `S + 1.25×(A−B)`.
  Exact integer/rational arithmetic, rounded **once** to the nearest whole US
  dollar (0.50 up), bounded against overflow; the markup applies only to the
  excess. The baseline **B is a new field** distinct from `cost_minor`,
  effective-dated and immutable, never guessed or back-filled. A non-free row
  that cannot be priced refuses the **whole ZIP** (`invoice_population_incomplete`,
  naming the accounts); nothing is written and no price is guessed. 0 ≠ free ≠
  missing: a real zero supplier payment on a non-free account still needs a
  valid baseline and sell. Each issued item snapshots `supplier_amount_minor`,
  `supplier_baseline_minor`, `sell_price_minor` and `pricing_policy`, so a later
  price edit never rewrites an issued invoice (ARCHITECTURE § 6).
- **A supplier-amount correction after issue re-prices only its own row, on its
  frozen prices** (owner, 2026-11-07, confirmed). When a supplier amount is
  corrected after an invoice was issued, the original invoice, its file and its
  snapshot stay unchanged. Issuing a new revision re-computes **only the
  corrected row**, from the corrected amount A against the **B (supplier
  baseline) and S (sell) frozen on the original invoice** — never today's
  catalog prices — and the revision is plainly a revision. Every other issued
  row keeps its price; a later catalog price change alone never re-prices an
  issued row. The reference prices the corrected row uses are the issued row's
  own frozen B and S.
- **A month keeps the plan and price in effect during it** (team lead,
  2026-11-14). A previous month is billed on the plan and price the account was
  on during that month even when its invoice is issued after a later upgrade or
  downgrade — October on the $65 plan stays $65 after a November change to
  $130 — and an issued invoice is never changed. Implemented as the plan history
  (`account_commercial_plan_periods`): a row no revision issued in a closed
  month is priced on the plan in force when that month closed, **only where the
  history recorded it with a known start**; every plan writer records its
  change, at the instant it writes it, with its source (ARCHITECTURE § 6).
  History is evidence only from when it was recorded: it starts empty, so it
  knows no account's plan before that account's first recorded change, and the
  state that change replaced is known only at that instant. A closed month it
  does not reach is refused by name (`plan_history_unknown`), never priced on
  the current plan or on the last state history holds (review of #140,
  2026-11-14). The product issues only the current month, priced on the plan in
  force at issue without reading history, so this refuses nothing the product
  can issue today. The earlier
  ruling stands: a confirmed **immediate** change takes the new price at once —
  the edit form's change is effective when saved and is never backdated.
  Supplier billing and the ratio formula are unchanged; B stays the plan's
  baseline in force at issue. What this does **not** settle is listed under
  open decisions: the change month itself, backdated corrections, and plan
  history before each account's first recorded change.
- **Billing targets fixed plans only; data-block creation is hidden**
  (2026-11-07). No account is on a composite/data-block plan today, so new
  data-block creation is hidden behind `accounts.dynamic_plans_enabled` (default
  off), re-enablably — the configuration code and data are preserved, not
  deleted. The gate is enforced in the backend, not only the UI: both a new
  data-block **configuration** (`PlanConfigurationService`) and a new data-block
  **parent plan** (`PlanCatalogService::createPlan`, kind `data_blocks`) are
  refused by name while the flag is off (`configuration_catalog_disabled` /
  `plan_data_blocks_disabled`); fixed plans and existing data-block plans with
  their requests are untouched. LEVANT does not adopt a base-plus-blocks
  composition rule for supplier baselines; a configuration account reaching the
  month-end export is refused and named, never billed on a guessed price.
- **Hermes is an org-wide operator, not an admin** (2026-10-31). The automated
  agent (Hermes) acts through LEVANT as an Intake Operator that serves every
  classification, carried by the `operates_all_classifications` flag read live
  by `OperatorHierarchyScopeResolver` — never a role, a permission, or admin.
  Supervisors keep approval authority and Hermes never approves its own work;
  it claims under the same first-claim-wins lock as a human, so it cannot double
  process. Phase 1 is read-only (`module.starlink.intake.read`). Phase 2 adds
  writes behind the separate `module.starlink.intake.operate` ability, one
  increment at a time — claim, escalation (supplier handoff + withdraw),
  conversion and completion shipped; the Starlink `execute` write (on the
  separate operations ability) follows. Because Hermes being admin would reach the
  `operatorCanManage` is_admin shortcut and bypass classification scope, the
  org-wide service identity must never be an admin: the agent operate surface
  refuses an admin user at runtime, and `intake:verify-identities` raises
  `operator_org_wide_is_admin` (ERROR) at provisioning.

  **The service operator is created without a Telegram chat** (2026-11-01). A
  human operator's row copies the user's linked chat (`OperatorTelegramBinding`),
  but Hermes is non-interactive and answers no bot, so linking a real chat just
  to create its row is wrong. `intake:hermes-operator --create-operator` creates
  the row with the platform's **existing** chat-less placeholder
  `telegram_id = 'pending:<id>'` — the same value an unlinked human operator
  carries — deliberately NOT a bespoke sentinel: only `pending:` is understood by
  `IntakeIdentityLinkGuard::chatOf()` as "no chat", so a bespoke prefix would read
  as a real chat and wrongly block reactivation (`OperatorTelegramBinding::setActive`
  would raise `telegram_conflict`) and show a "drifted" fault on the admin page.
  The lifecycle (claim/complete) gates on the org-wide flag + `is_active`, never
  the `telegram_id`, while every Telegram send is gated on a numeric chat
  (`/^\d{1,32}$/`, e.g. `RequestOfferCards`), so the service operator works
  through the bearer API and receives no bot message. The estate verifier's chat
  checks are skipped for a service identity, so the placeholder raises no finding.
  No real chat is ever linked.

  **The autonomy flag does not gate the claim endpoint.** `hermes_autonomous_enabled`
  (default off) gates the not-yet-built autonomous WORKER — the thing that would
  pull and claim requests on its own initiative. An owner-directed claim (the
  owner tells Hermes to take a specific request) is allowed with the flag off,
  which is why the claim route does not read the flag. The brakes on agent
  claims are therefore token revocation and deactivating the operator row (which
  releases its claimed work via `RequestOwnershipReleaseService`), not the flag;
  the provisioning command must perform that release when the org-wide flag is
  cleared. New activations stay the supplier workflow; Hermes plays no supplier
  role.

  **The agent escalates with `payment_due` only — no free text** (2026-11-01).
  The web «إحالة للمورد» also allows a free-text `other` reason, which renders
  verbatim on the supplier's Telegram group. An agent authoring that field would
  put LLM-chosen words — derived from customer text it can read estate-wide —
  into a third-party chat, which the channel rule makes unrecallable, and a human
  operator (not the agent) is the one accountable for it. So the agent
  supplier-handoff surface accepts `payment_due` only; widening it needs an
  explicit owner decision and a fixed template, never raw agent text. Agent
  escalations are audited with `channel = agent`, distinct from the interactive,
  2FA-gated `web` channel, since the agent route carries no fresh 2FA.

  **The agent converts to non-plan-change targets only** (2026-11-01). The agent
  `convert` surface proposes a type change (reactivation, stop, temporary stop,
  fault) through `RequestConversionService`, which always raises the Supervisor's
  approval card — so a conversion never takes effect on the agent's word alone.
  `plan_change` is excluded: it needs a target package from the live catalog and
  a matched preview, which is the plan-SELECTION decision gated behind the
  autonomous-execution authorisation. The caller supplies the target explicitly
  (owner-directed); the agent choosing targets autonomously is the unbuilt worker.

  **The agent completes a request only on verified execution evidence**
  (2026-11-01). The web «تم» trusts the operator and completes a plan change as a
  MANUAL one; the automated operator must never do that. The agent `complete`
  surface marks a request `done` ONLY when verified execution evidence exists —
  today a verified `IntakePlanChangeExecution` at the request's current revision
  (the output of the extension's execute → verify flow). Every other lifecycle
  `done` is refused (`completion_evidence_unavailable`) until its own evidence
  model is built; `not_done` is always allowed (it records a non-success, no
  account write). This is the one place the agent surface deliberately does MORE
  than the human operator path.
  The conversion `reason` (3..1000 chars) is allowed as free text — unlike the
  escalate reason — because it is **internal-only**: it reaches the Classification
  Supervisor's and the Operator's cards and the Request Center, never the
  requester and never the supplier. The agent (and its skill) must not echo a
  hierarchy name (Classification / Entity / Place) into it — the same channel-rule
  discipline a human operator's reason carries, since both render on Telegram.

## Open decisions

- **A stale Starlink read after a finished plan change** (2026-11-14). The
  fixed-plan binding binds a clean read once a change is verified, so a read
  still showing the previous product would bind the previous plan until a
  later read corrects it (contract: STARLINK_OPERATIONS_PROVIDER_SYNC.md,
  "Known limitation"). Not observed, not ruled out. None of the candidate
  guards proves freshness: two matching later reads can both be stale; an
  operation event proves an operation happened, not where the line ended up;
  a third product proves a change, not that the read is current. Holding every
  reversion-shaped read for a person protects against the stale read but
  delays a genuine reversal (a customer moved back by hand) and bills the
  wrong plan meanwhile. Which, if any, is the owner's — after evidence of how
  Starlink's endpoints behave after a change is captured read-only.

- **Roam 300 GB and Roam 50 GB** (2026-11-10). The inventory read one line on
  each (`us-consumer-subscription-mini-roam-300`,
  `lk-consumer-subscription-mini-roam`). LEVANT sells neither tier, so neither
  is provisioned and their lines bind nothing. The owner decides whether they
  get a plan and a price, or the lines move to a tier LEVANT sells.
- **Which block configuration binds each Priority size of 500 GB and up**
  (2026-11-11). Local 1 TB–4.5 TB and Global 500 GB–4.5 TB are each reached
  by several combinations of 50 GB and 500 GB blocks at different supplier
  costs (1 TB: 2 × 500, 1 × 500 + 10 × 50, or 20 × 50), and no inventory line
  showed any of them; Local 500 GB is mapped as the one 500 GB block the
  inventory read, its ten-block form is not. None binds until decided: the
  provisioning dry run lists every one («For review, not provisioned»).
  Evidence for the decision: the catalogue's supplier prices follow the
  k × 500 GB form — Local 250 GB and 500 GB both cost 131 (the access fee
  plus 125 EUR either way), 1 TB 233 (fee + 2 × 500 GB). The owner decides
  whether each size binds as k × 500 GB only, or other forms too (and at
  which price), before a line on one is re-bound.
- **Two «Roam Mini» ids described as Unlimited** (2026-11-10).
  `sv-consumer-subscription-roam-mini-0526` and
  `us-consumer-subscription-roam-mini-increased-0526` (one line each) carry
  Starlink's description «Roam - Unlimited» but a SKU name from the capped
  Mini family. Neither is provisioned until the owner confirms which LEVANT
  plan each line is on.

- **The change month** (2026-11-14). Which plan prices the payments of the
  month a plan changed in — including payments made before the change, a
  prorated upgrade charge, and a downgrade — is not decided. Until it is, the
  month still running is priced as before: every row no revision issued, on
  the plan in force when the month is issued (so a 2 November renewal is priced
  on a plan upgraded on the 10th). The edit form's warning says so. The
  alternative is per payment: each row on the plan in force on its payment day.
- **Correcting a past month's plan** (2026-11-14). No writer may backdate a
  plan; a wrong plan LEVANT held during a closed month (a mis-linked account, a
  Starlink change the sync observed only after the month closed) has no
  correction path. Whether one exists, who may use it, and whether it may touch
  a month already issued, is the owner's.
- **Plan history before an account's first recorded change** (2026-11-14).
  Nothing is back-filled, and the history refuses what it does not reach
  (`plan_history_unknown`): every closed month of an account nothing has
  recorded, and every month that closed before an account's first recorded
  change (the state that change replaced is true at that instant, from a start
  nobody recorded). At deploy that is every account's every month. The audit
  trail holds earlier changes (`account.fixed_plan_bound_from_provider_read`,
  `account.commercial_plan_set_manually`, …). Options, if a closed month is ever
  to be issued: a **baseline capture** — one reviewed command (dry run, then
  apply) writing each account's current plan as a row with a known start at the
  capture instant, which makes months that close after it issuable and leaves
  every month before it refused; **seeding from the audit trail**, a reviewed
  dry run and apply that reaches back only where the audit trail holds every
  change; or keeping the refusal. None is built; none matters while only the
  current month can be issued.
- **The supplier baseline of a closed month** (2026-11-14). B stays the plan's
  baseline in force at issue (2026-11-07), now read for the plan the month was
  on. So a closed month on a plan whose price changed since is billed with that
  month's S and today's B, and a plan with no price in force any more refuses
  the export by name (`missing_supplier_baseline`). Whether a closed month
  should use the baseline in force when it closed is the owner's.
- **Issuing a month after it closed** (2026-11-14). The generate action issues
  only the current business month, so a payment captured after its month
  closed reaches no invoice. If late issuance is wanted, the history above
  prices such a month on its own plan where it recorded that plan with a known
  start, and refuses it by name otherwise — so without a baseline capture or
  audit seeding (above) every account would refuse; the action, its permission
  and its revision rules are the owner's to decide.
- **A late payment in an issued period for an account whose free status has
  since changed** (2026-10-31). It reads today's status, because nothing
  records when the status changed. Billing it at the status the period was
  issued under needs an effective-date rule the owner has not made.
- **Next-cycle manual plan changes before scheduled-write validation**
  (2026-10-30; narrowed 2026-11-01). An **immediate** manual «تم التغيير» now
  applies the account's commercial plan and frozen price operator-confirmed (see
  the manual-workflow decision above). A **next-cycle** change is not yet in
  effect and scheduled commercial writes stay unproven and OFF, so manual
  completion still defers the account write: the request completes and owes Data
  Entry, but no plan or price is applied then, and a data-block configuration
  change (always next-cycle) defers too. The owner must choose whether to keep
  collecting next-cycle requests pending a validated scheduled rollout, disable
  next-cycle availability through the plan administration controls for now, or
  commission an evidence-based deferred-application workflow (effective-date and
  pricing-timing rules, none inferred here). This is the remaining activation
  decision; no option has been hidden or selected by this change.
- **Provider evidence for data-block plans** (2026-10-30, partly answered
  2026-10-31). The owner-authorised read-only capture of a real Local Priority
  line (M2049) is done: products, the data pool and the block editor's shape
  are known. No Global Priority line has been read (only offered), and no
  data-block WRITE has been made, so neither write's answer or read-back is
  proven. Both writes are built behind `PLANS_DATA_BLOCK_WRITES_ENABLED`
  (off); a provider-write test needs its own explicit authorisation. Still
  the owner's: whether to build a current-cycle block increase (Starlink's
  "add to this cycle", charged now), and what leaving Priority or moving
  Local ↔ Global should do about unused priority data. **First write observed
  (2026-11-10, an employee in Starlink's own UI, not LEVANT):** «add to current
  cycle» 50 → 100 GB sent the `recurring-data` request with
  `applyToCurrentMonth=true`, 50 GB × 2 and 500 GB × 0, and answered 200
  `isValid=true`. This cycle then held the 50 GB block `RecurringPerBillingCycle`
  plus another of the same id `OneTimePurchase`; `usageLimit` read 100 GB; the
  next cycle reserved 2 × 50 GB (Starlink: the 100 GB monthly amount starts
  5 December); auto top-up stayed off; the immediate read still said
  `restricted=true` (not followed up). The owner usually adds to the current
  cycle. LEVANT's built monthly write is next-cycle only; the current-cycle
  write is designed and tested on fake reads in extension 0.20.2 and is not
  sendable until its preview request is captured. From 0.21.0 the extension
  OBSERVES this request (and the monthly `bulk-reserved-data-blocks`) when an
  employee makes it on Starlink's page, and records it; it still sends
  neither.
- **The automated Priority plan change itself** (2026-11-10). Production prices
  Priority as FIXED plans (`localpriority50`, `localpriority100`, …), while the
  built data-block writes act on data-block CONFIGURATIONS (quotes), which no
  account uses; a fixed-plan change cannot target a Priority base (it is not a
  subscription SKU), and the reviewed read signatures are read evidence that
  never grants a write. Automating «تغيير الباقة» between fixed Priority plans
  needs the owner to choose where a fixed Priority plan's write configuration
  lives (its own reviewed write map, or the read signature promoted by a
  deliberate ruling) and the current-cycle write's capture (the billing rule
  is decided: «A confirmed current-cycle upgrade binds the new plan and its
  price now», above). **Recommended (2026-11-11, design in PR #122):** a separate, empty-on-
  deploy `provider_fixed_plan_write_maps` — one reviewed row per fixed Priority
  plan (base SKU, pool type, exact blocks, which timings it allows), provisioned
  by a dry-run/digest/reviewer command like the read maps and required to equal
  that plan's reviewed READ signature (so what is written reads back as the same
  plan); the server derives the blocks from it, never from a client, behind the
  kill-switch, the data-block write flag, a new fixed-block flag and an account
  allow-list. Fixed plans only: no configuration, quote or composite plan comes
  back to any picker, and the read maps stay read-only evidence.
- **Lookup bot hierarchy:** whether Classification and Distribution Place names
  may appear on the lookup card. Pending.
- **Supplier Handoff for plan changes:** not offered; not yet decided.
- **Plan-change supplier payment follow-up:** not built. Observed behaviour
  (M501, 2026-10-03) shows a plan change creates a payable balance at once. The
  following sync moved `payment_due_date` from 2026-09-15 to 2026-10-15, but
  that is the move ANY October sync makes: the stored due date is the billing
  day in the current calendar month (`CurrentMonthDueDate`), not a cycle fact.
  A future rule should be triggered by the confirmed charge, not decided from
  the stored due date.
- **An ACC that trusted provider evidence puts on another account:** pending.
  Uniqueness itself is settled — the database holds serial, KIT, UT and ACC
  unique, so two accounts never share one. The open question is a transfer or
  reassignment: when trusted provider evidence says an ACC now belongs to a
  different LEVANT account (Starlink issues a new ACC when a device moves),
  should LEVANT move it automatically, or keep refusing and require a manual
  reconciliation? Today it refuses and nothing moves: the write is
  `account_identifier_conflict`, and on a provider sync `identifier_conflict`,
  kept as a reconciliation case for somebody to resolve by hand.
- **Excel cutover:** deferred. The operational workbook is still in use, and
  the owner's ruling is that there is no cutover until staff operational
  readiness and training are complete; retiring it then still needs its own
  decision.
- **Contract-release cleanup:** dropping `intake_parties`, every `party_id` /
  `intake_party_id` column, the retired allocation columns and
  `inventory_service_status`, with their compatibility shims and indexes, is
  planned but not done.
- **Account export, file-only columns:** whether any of the four columns the
  full file carries but the table no longer draws
  (`AccountExportService::EXPORT_ONLY`: the place's public code, the retired
  `allocation_status` / `availability_status`, `is_active`) should leave it —
  removing an exported column is a compatibility change for whoever reads the
  file. Today all four are exported.
- **Selecting every filtered row** for a bulk edit (beyond the 100 chosen
  accounts) is not built and not decided.
- **Account pool visibility:** `AccountScopeResolver` hides "available"
  inventory from Senders and Supervisors by the retired `allocation_status`
  column, which nothing writes any more, so the Activation V2 ready pool is not
  hidden by that rule. Needs a decision on the intended behaviour.

Not owner decisions, and recorded where they are run: the queue's
`retry_after` against the longest job timeout, and production's dependency on
PHP `ext-imap`, are operations and engineering debt in
[OPERATIONS.md](OPERATIONS.md) §§ 1, 4 and 11.
