# Workflows

The business flows an engineer must understand before changing them. High
level only: the code (class names given) and its tests are the detail, and
[`docs/contracts/`](../contracts/README.md) holds
the endpoint contracts. Exact Telegram and UI copy lives in code and tests,
not here.

## 1. Intake requests

Requests reach LEVANT through the intake bot (`StarlinkIntake`) or the web
Request Center. Request types: `new_activation`, `device_stop`,
`device_temporary_stop`, `stopped_device_reactivation`, `plan_change`,
`fault`, `password_change`, `technical_account_addition`.

«إضافة حساب تقني» (`technical_account_addition`, `/technical`; 2026-10-22)
asks three questions and nothing else: «رقم الجهاز» (any stored identifier,
resolved like every existing-account request; unknown and out of scope get one
reply), «أرسل الإيميل.» (`technical_email`, a valid e-mail, trimmed) and
«أرسل الرقم.» (`technical_number`, kept as typed — leading zeros and all —
trimmed, one line, at most 64 characters). Then the shared review with its
optional note, and it is filed as ordinary Operator work: no Supervisor, no
package, no Place, no priority question, no account or Starlink write on
completion, never converted or handed to the supplier. The e-mail and the
number appear on the Operator's card and Request Center row only — not in the
Intake Group's topic, the requester's confirmation or any other view.

1. **Who files.** A Sender (its entities), a Classification Supervisor (its
   classification) or an Operator (its classifications) —
   `RequestInitiatorResolver`. A Supervisor or Operator is a trusted
   initiator: their own request commits without a fabricated self-approval
   row, after the destination is re-authorised.
   - **Submit anywhere** (DECISIONS): a requester holding
     `starlink-intake.requests.submit-anywhere` may file for every active
     destination. The permission is re-read through the flow and at the write;
     the request then belongs to its destination Classification. Its audit
     records `submission_scope` as `assigned` or `explicit_anywhere`.
   - **A holder's draft stays out of the relay.** `relay_suppressed` keeps the
     request draft out of every Relay Group the requester's conversation goes
     to (their Classification's Operators', 2026-10-22). Help, device
     list and lookups are reads and do not become part of the draft. Restarting
     a request discards the old unfinished draft and recalculates the new hold.
   - **A filed request's messages stay in its own Classification.** The private
     requester message always goes out; its relay copy is allowed only when the
     filed request Classification equals the requester's current
     Classification — whose Operators' Relay Groups carry the conversation —
     checked and delivered from one resolution. Same-Classification
     confirmations may open the normal topic; foreign ones create none.
2. **Where it is filed.** Classification → Entity is the destination and
   the Entity is its lowest mandatory level; «الجهة الفرعية» is optional
   metadata (2026-10-20). The Classification is normally derived from the
   branch and never asked: a Sender's profile and a Supervisor are one
   Classification each. An Operator files a New Activation inside a
   Classification fixed first (2026-10-21): one whose filing authority spans
   several — their assignments, or everything submit-anywhere reaches —
   chooses it, by name for their own Classifications (on Telegram as on the
   web; one reached only by submit-anywhere is drawn by its branches on
   Telegram); one with a single Classification has it selected without a
   question. It is a navigation aid, not authority: only its branches are
   offered, accepted or searched, a branch outside it is refused, and a
   Classification they no longer hold restarts the request rather than
   falling back to another. Inside it an Operator may type a branch's name
   (where the Classification shows names) or its code: an exact code or a
   unique exact name chooses; branches sharing the name, or a partial name,
   are offered to pick from and never chosen for them; anything else —
   including another Classification's branch — is "not found", worded alike.
   A new activation names its branch by a public code
   resolved by the server, and a Place only if the branch has one to name:
   none is not asked, one is taken without asking, several are offered beside
   «بدون جهة فرعية» (the web field is optional). A named Place must be live
   with that Entity or the request is refused. A request on an existing
   account takes its Classification and Entity from the account row, matched
   exactly by the account number, and the row's Place only while it is still
   live for that Entity: a missing or stale Place never refuses the request
   and is never copied onto it (`place_note` in the audit). A foreign Entity
   is refused whatever its account's Place says.
3. **Approval gate.** `CommandRegistry::approvalPolicyFor()` maps every type
   to a policy, and every surface reads the same map: a New Activation is
   approved by choosing its package; stops, temporary stops, reactivations
   and plan changes need a Supervisor's approval; faults, password changes
   and technical account additions need none; an unknown type fails closed
   to Supervisor approval.
   - Nobody approves their own decision, and the decision is the CURRENT
     command (`SupervisorApprovalAuthority`). A Supervisor who filed the
     original as themselves may approve an Operator's conversion of it.
   - Every approval is bound to the request's `command_revision`; a stale
     card or page answers "stale" and changes nothing.
   - A rejection is announced to the requester after it commits. The bot
     then asks the Supervisor once for a reason. `/تخطي`, cancel, any `/`
     command or a greeting ends the question with no reason (the command is
     then handled as usual); only written words reach the requester.
4. **Routing.** A request goes to its own Classification's Intake Group, or
   to no group at all (`IntakeRoutingService::routableGroupFor()`); there is
   no fallback chat. An active Sender's or Classification Supervisor's
   private support conversation with the bot is mirrored into the Relay Group
   of each eligible Operator serving their current Classification, one topic
   per Telegram person, and answered from there (`relayDestinationsFor()`).
   The Supervisor approval-rejection reason conversation remains on its own
   dedicated path, not a new support-relay message. With no eligible Operator
   group the support conversation is relayed nowhere. The two never stand in
   for each other.
5. **The Operator.** Only an actionable request — pending, approved or not
   needing approval, not with the supplier
   (`IntakeSubmission::isOperatorActionable()`) — can be completed,
   converted or handed off, always checked under the request's row lock.
   A New Activation is not Operator work (2026-10-16): it is filed with no
   owning Operator, no Operator is sent it as a new request, and it is in no
   Operator's `/mine`, card, note or Request Center list. After the
   Supervisor's package decision it goes straight to the supplier (§ 2).
   - **Who works it** (2026-10-22). One eligible Operator serving the
     Classification owns it from filing. With several, it is filed with no
     owner and, once it is Operator work, each of them gets the card with
     «📌 حجز الطلب» and nothing else. The first claim, in the bot or on the
     web, owns it: the claimant's card becomes their working card, the
     others' cards are deleted (or reduced to «تم حجز الطلب من مشغّل آخر.»),
     a later press is told the same and changes nothing, and the request
     leaves the others' lists. Nobody works an unclaimed request.
   - `/طلباتي` lists the Operator's own requests, then the unowned ones they
     may claim; the Request Center's assigned view does the same, a claimable
     row offering only «📌 حجز الطلب».
   - An owner switched off, removed, disabled or taken off the Classification
     gives their pending requests back: unowned, audited, offered again —
     never handed to another Operator, even the only one left.
6. **A request that changes nothing is refused** (2026-10-16). A temporary
   stop for a device already «إيقاف مؤقت», or a reactivation for one already
   «فعال», is refused with the device's state named — when the bot reads the
   device (so the sender may give another number), and again when the request
   is filed, on Telegram and on the web (`device_already_in_requested_state`),
   so a device that moved meanwhile is caught. A conversion to such a type is
   not offered and is refused (`already_in_state`). «إيقاف الجهاز» is never
   refused for «إيقاف مؤقت»: it ends what a pause only suspends. The rule asks
   `RequestLifecycleEffect`, the same table completion writes
   (`ServiceStateNoOp`); a status that is not an approved word refuses
   nothing.
7. **Completion is staged.** An outcome press writes a durable draft
   (`IntakeCompletionDraft`); «إنهاء» commits everything in one transaction
   (`RequestCompletionService`, idempotent); the requester is notified after
   commit. A lifecycle «تم» writes the account (financial status, internal
   note) and is refused if no account carries the request's number; «لم يتم»
   writes nothing to the account. The internal note and the financial status
   never reach the requester. A handled request loses its buttons only once a
   durable completion exists.
8. **Conversion.** An Operator may convert a pending existing-account request
   between stop, temporary stop, reactivation, fault and plan change (never to
   or from a new activation or a technical account addition, never to a
   password change). Every conversion
   waits for the Classification Supervisor; approving makes it actionable as
   its new type, rejecting restores the previous type and payload at a new
   revision. History is immutable (`intake_submission_conversions`,
   `…_conversion_decisions`); the Supervisor's card is a durable delivery.
9. **Faults on a stopped device.** A fault whose account LEVANT last saw as
   «إيقاف مؤقت» first offers to file a reactivation instead.
10. **Starting over.** Starting any request — its command, its Arabic word or
   its menu button — over an unfinished request draft, of the same type or
   another, discards that draft (nothing from it was sent), closes its old
   screen with one line and no buttons, and asks the new request's first
   question in a new message; an old button files nothing. A draft is a
   conversation of a registered request type, expired or not. A request
   already filed is never touched, and a draft being sent at that instant is
   left to finish.
11. **Reading beside a draft.** Help, the device list and its pages, `/device`,
    «استعلام عن جهاز» and «الاستعلام عن طلب» never replace, cancel or redraw a
    request draft. Their replies are new messages, so the draft's screen and
    buttons stay as they were; the draft's next question is drawn below them
    and the old screen loses its buttons. A lookup that asks for a number keeps
    its question beside the conversation (`IntakeLookupPrompt`, as long as a
    conversation would wait), and the next message answers it; a miss asks
    again. «/الغاء» then cancels the lookup and keeps the draft — a second one
    cancels the draft. Starting a request, or pressing one of the draft's own
    buttons, closes the lookup: whichever question is newest takes the next
    message.

`status_updated_at` is when a request reached its current status; only a
status change stamps it (the dashboard counts completions by it).

**Notes are three different fields:** the requester's own note
(`requester_note`), the Operator's completion note the requester sees
(`note`), and the account's internal notes (`starlink_accounts.notes`), which
are never sent to a requester.

**The Request Center** (web) shows each person only the views their authority
gives them — their own requests, Supervisor approvals, assigned Operator work,
Billing's activation decisions, an administrator's read-only overview. Asking
for a view grants nothing. The web and Telegram share the same services, so a
decision taken on one surface makes the other's buttons stale, never a second
decision.

## 2. New activation

1. A Sender files a New Activation with the device serial and destination —
   a branch, with or without a «الجهة الفرعية», and first its Classification
   when an Operator serves several (§ 1). The device type is derived from the
   exact confirmed family — `M1HT…` and `M1FV…` are Mini; `4PBA…` is Standard.
   The accepted `M1FV` shape is four prefix characters, eight digits and three
   letters or digits (required; letters only until 2026-11-14, when a real
   `…D9D` label was refused). It proceeds as Mini without a type question, including when editing
   a reviewed request. A conversation left at the short-lived M1FV type
   question re-reads its saved serial and ignores the stale Mini/Standard
   button. Unknown M-prefixes remain invalid. The web still refuses a
   client-supplied type (`server_selects_device_type`); it derives Mini from a
   valid M1FV serial itself. A request already waiting for approval from that
   short-lived step is resolved as Mini when approved, and its saved type is
   corrected with that approval; other filed requests keep their recorded type.
   Where the destination's Classification
   turned on «طلب رقم الكتاب في التفعيل الجديد», the bot asks «رقم الكتاب»
   after the customer's name and before the priority; «لا يوجد كتاب» is an
   answer. The request stores `not_asked`, `none` or `provided` with the
   reference as typed (`BookNumber`). Whether a conversation asks it is
   decided when its destination is resolved and kept for that conversation;
   the step counter counts it then. The web form asks it where the branch's
   Classification asks it now, and the server refuses a missing answer there
   and any answer elsewhere. Supervisors, Operators and Billing see it beside
   the customer's name; the supplier never does.
   With the dynamic catalog ON the requester picks a published fixed plan or
   a published data-block configuration (e.g. «أولوية محلية — 2×50GB +
   1×500GB») at its final USD price, from one list on the web and in
   Telegram. New Activation choices are controlled by
   `visible_in_new_activation`; Plan Change visibility, plan status, prices,
   provider mappings and existing account packages are separate. The bot
   checks the live catalog when a button is tapped, so an older chooser cannot
   start a new request with a plan hidden in the meantime. Filing freezes the
   selected price version. A request filed before a plan is hidden keeps its
   snapshot and can proceed through approval. Only Billing's success applies
   the plan and price to the account. The existing free financial status is
   unchanged. This selection grants no automated provider write; data-block
   activation retains its base-SKU resolution requirement.
   A configuration is chosen by its id and the token of the price
   shown; the filing prices it again and freezes it into a
   `commercial_price_quotes` row, or refuses if the price moved
   (`commercial_plan_unavailable` — choose again). The review repeats the
   name and price. Approval re-checks the payload against its quote; the
   attempt (every rollover attempt too) carries it; activation success hands
   it to the account, which is invoiced at that final price from then on. The
   supplier's dispatch carries the configuration's name and quantities, never
   a price.
2. The Supervisor or trusted initiator approves the request as filed. Legacy
   New Activation package choices remain 100 GB and the open package; dynamic
   commercial requests retain their frozen plan selection. Approval runs
   `ActivationSerialResolver` (the serial decision table) and binds stock under
   row locks:
   - a known serial uses its own account (`غير مفعل بعد`);
   - an unknown serial draws the global `جاهز للتفعيل` pool by device type,
     `ORDER BY id`.
   The active job row is the reservation: `UNIQUE (starlink_account_id,
   active_slot)` and `UNIQUE (identifier_value, active_slot)`.
3. The supplier's activation group receives the job (no entity name). Billing
   decides: success completes the request `done`; failure ends it terminally
   `not_done`; nothing final reaches the account row before success. On
   success the account takes the request's Classification and Entity, and its
   Place only while that Entity–Place pair is still live — a request filed
   with no Place, or one whose Place was retired meanwhile, leaves the account
   with no Place, never the Place a pool account carried before.
4. «الايميل مستخدم» concludes nothing about the request. For a pool account
   it blocks that account, ends the attempt and continues the same request as
   the next attempt (`ActivationRolloverService`). For a known serial the
   attempt is held for internal handling and nothing moves. No Operator is
   told either way (2026-10-17: New Activation is not Operator work). A
   rollover needs nobody — a shortage that lasts is the `waiting_for_account`
   operational alert; a hold needs a person and is the `known_serial_hold`
   operational alert, once per attempt, to the bot administrators who receive
   operational alerts. The requester is told nothing.
5. **The supplier's «❌» asks one private question at a time** — «ما سبب عدم
   التفعيل للجهاز …؟», naming the device. A second «❌» while one is open (and
   not past its time) is refused until it is answered or cancelled; that
   device's buttons stay usable. An answer closes exactly the question it
   names — a reason button on the question, or a reply to it — and a question
   no longer open is told so, with nothing filed. A typed answer that names
   none closes the only open question; with two open (rows from before the
   rule) it closes neither and the supplier is asked to reply to the one they
   mean. A typed reason once closed whichever question the database returned
   first, failing another customer's request with these words (TG-02).

## 3. Stop, temporary stop and reactivation

- An existing-account request («إيقاف», «إيقاف مؤقت», «إعادة تفعيل») goes
  through Supervisor approval and the Operator, who completes it; a «تم»
  writes the lifecycle effect to the account and creates a Data Entry item
  (§ 8).
- **A stop close to its due date is chased until it is closed.** When a
  request becomes a «إيقاف» or «إيقاف مؤقت» — filed, or converted into one
  from another type and approved — the account's `payment_due_date` is
  compared with that day on the application calendar. Due 0–3 days ahead,
  inclusive, arms a near-due reminder (`intake_stop_due_reminders`), with that
  date as its snapshot; anything else — further away, already passed,
  missing, unreadable, or no exact account — arms nothing. The snapshot is kept: the monthly
  rollover moving the account to next month does not end or move it.
  - The first warning («⚠️ تاريخ استحقاق هذا الجهاز قريب جداً») rides on the
    Operator's request card the moment the request becomes Operator work —
    after the Supervisor's approval, never before — and then every six hours
    («⚠️ تذكير: … ما زال مفتوحاً»), with the card and its ordinary buttons,
    until the request is done or not done. The buttons decide nothing on
    their own: every press is re-authorised as on any card.
  - It goes to the request's own Operator alone while they are active, on
    their user's current chat and in scope; otherwise to the Classification's
    current Operators, once each — on an unowned request that warning is
    their claim card (2026-10-22), retired like any other once one claims. Asked again every time, so a request handed
    to someone else warns them next. Nobody reachable is audited once and
    retried; a failed send is retried on a backoff and is not a send; an
    uncertain one is not repeated before its six hours are up.
  - Awaiting a Supervisor or held by the supplier, it waits and resumes.
    Notifications only: nothing here writes the account, Starlink or the
    request.
  - A conversion, once decided (DECISIONS): between «إيقاف» and «إيقاف مؤقت»,
    approved, the same reminder carries on under the new type — snapshot,
    six-hour schedule and history kept, the next warning worded for the new
    type, and no new first warning; a stop that had no reminder gains none.
    Into a stop from another type, approved, it is judged fresh that day. Out
    of a stop into another type, approved, it ends. Rejected, whatever was
    proposed, the request and its reminder come back unchanged.
- On Starlink, the employee acts through the extension:
  - **Pause** is a confirmed DELETE on the service line; a scheduled stop's
    effective date is recorded and a sync follows once it takes effect.
    Sync results separately display a provider service-end schedule with its
    precise UTC effective instant. `due_unverified` means the date has arrived
    but Starlink's stopped state is not yet confirmed; it never claims an
    immediate pause. A later confirmed cancellation or fulfillment is worded
    separately. Shadow results do not claim these changes were persisted, and
    an older result without schedule metadata keeps its existing presentation.
    Clean LIVE sync stores the provider's explicit `subscription.end_date`
    independently of confirmed service status. Missing/failed reads do not
    cancel it; an explicit null from a newer, fresh read does. UTC observation
    watermarks retain microseconds, including cancellation tombstones, so an
    older snapshot cannot restore a removed schedule. A changed device identity
    hides the old schedule. The account table displays pending schedules too.
    `accounts:mark-provider-schedules-due` runs every minute via Laravel's
    scheduler, in bounded batches. Deployment must verify the scheduler is
    actually running; the command makes no Starlink calls and writes no billing.
    **At the date it writes «إيقاف مؤقت» itself** (owner, 2026-11-20) for a line
    LEVANT holds «فعال» — through `ServiceStatusTransitionService`, no person
    named — and marks the row `status_applied_at`; any other status is left. A
    Resume before the date clears the schedule (the extension observes
    Starlink's Resume and the sync after it reads no end date), so it never
    lands; a Resume no extension saw is corrected by the next read («فعال»).
    That status is LEVANT's record, not a stop anybody read: a return from it
    owes the supplier nothing until a read has seen the line stopped
    (`intake.reactivation_payment.not_created`, reason
    `stop_applied_by_date_unread`). Confirming execution still needs a fresh provider sync
    (browser/session dependent today), not merely the passage of time.
  - **Reactivation** has two proven paths and one request
    (`…/product/{id}/update?schedule=false`, body `{}`): an ENDED line on the
    product it already has, or a line the employee put into Standby by hand,
    moved onto the package LEVANT recorded (the one offered product of that
    package, «from now» only, named by a known product id). There is no
    package picker. Entering Standby is never automated, and a billing
    suspension refuses every reactivation.
  - Starlink's own Resume (cancelling a scheduled stop) is observed and
    recorded, never offered as an action.
- After Confirm the extension re-reads Starlink and re-checks every rule and
  figure; a moved figure means a new confirmation, a moved state sends
  nothing. Success is the read-back.

## 4. Plan change («تغيير الباقة»)

Outside the request flow, an account's plan is also changed from its **edit
form** («الباقة» in the account drawer, 2026-11-14): a LEVANT record for a line
already changed on Starlink by hand, or a correction. The person (accounts
update + `starlink-plans.manage` + financial fields) picks an active fixed plan,
reviews the server's warning — the account, old and new plan and price, this
month's payments the change reaches and those already issued, and what
Starlink last read (a live sync binds a disagreeing plan back), and that issued
revisions keep their files and frozen prices and that only the current month is
issued; it says nothing about a closed month's plan — and confirms it behind
fresh 2FA. It is effective when saved, never backdated, recorded in the plan
history (from which point history covers the account), and writes nothing to
Starlink
([ACCOUNTS_IMPORTS_MASTER_DATA.md](../contracts/ACCOUNTS_IMPORTS_MASTER_DATA.md)).

1. **Request.** Filed on the web, Telegram, or by Operator conversion.
   With the dynamic catalog OFF, `PlanChangeIntentResolver` preserves the exact
   legacy 100 GB ↔ Unlimited toggle (65 / 130 USD, then the package snapshot).
   With it ON, the requester explicitly selects a published commercial plan ID
   distinct from the current plan ID, its USD price version and an enabled
   timing. Allowances and prices are never plan identities. The immutable
   preview stores both IDs and names plus the request-time selling-price
   snapshot; final filing rechecks the current identity under the account lock.
   An unpriced or changed selection files nothing.
   A plan-change plan is OFFERED and filable **without a provider mapping** — an
   operator can change it on Starlink by hand and the account's plan is applied
   at «تم التغيير» (step 5) from the request's own frozen selection; the provider
   mapping is required only by the AUTOMATED write (step 3), which re-validates
   it at claim time. Fixed-plan manual new activation likewise does not need
   a provider mapping; data-block new activation still needs a resolvable SKU
   to be offered. A **data-block configuration** change is likewise offered and
   filable in the manual flow (`configurable_plan_change_enabled` — the
   AUTOMATION sub-gate — is not required; only the master
   `dynamic_plans_enabled`); its current configuration is LEVANT's own stored
   quote, not a provider-confirmed pool reading. **Leaving** a data-block plan —
   to a fixed plan (leaving Priority) or another data-block plan (Local ↔
   Global) — stays refused (`plan_change_package_unknown`), flags or not.
   The MANUAL flow resolves the current identity from LEVANT's OWN record — the
   account's `commercial_plan_id`, then the legacy baseline — NOT a provider
   reading (`PlanChangeIntentResolver::commercialStatePlan`). So an unknown
   provider read never blocks a valid stored plan, and a stale reading of a plan
   a prior operator-confirmed change superseded never makes the next request
   treat the old plan as current. The AUTOMATED execution keeps its own
   provider-state guard (`currentCommercialPlan` from the latest clean live
   reading) independently.
   Conversion offers the same published choices, binds menu and preview tokens,
   then revalidates current plan, target, price and timing when the reason is
   saved. Its current plan is LEVANT's record at every step, the Operator's
   menu included (until 2026-11-12 the menu read the provider identity, so a
   synced Priority line was refused as unknown). It offers fixed targets only,
   so a data-block line is offered none; a known plan with nothing published
   to change to is refused as exactly that, not as an unknown package. Every
   conversion still requires new Supervisor approval.
2. **Approval** by the Supervisor; the request then waits for its Operator.
3. **Execution on Starlink** (extension `ops.planChange`): the open,
   approved request is read from LEVANT; the service line must still be on the
   request's current commercial plan and its fresh change-options must offer the exact
   selected product with the exact requested timing. The employee confirms,
   the line and options are read again, then LEVANT rechecks the published
   plan, enabled timing and explicit product mapping while granting one
   server-side execution claim (`PlanChangeExecutionService`). Read-only
   catalog capture and admin mapping do not by themselves authorize a write.
   An immediate change is verified by read-back. A next-billing-cycle change
   stays held as scheduled until a later live sync reads the exact target SKU
   on that service line; only that read verifies it. A missing or ambiguous
   provider answer never triggers a second write.
   The `schedule=true` provider response/read-back remains an unverified
   integration boundary; no live provider write has been made for this path.
   `PLANS_DYNAMIC_SCHEDULED_WRITES_ENABLED` separately defaults OFF, so such
   requests may be collected but receive no scheduled execution grant.
   Only after verification does the frozen commercial selection update the
   account's future customer price. Scheduled acceptance and unknown results
   apply no price. Existing invoice snapshots and all supplier money rules stay
   unchanged. Draft-era requests carrying a legacy pair plus a commercial
   selection require resubmission with IDs after enabling the dynamic flow.
   **Data-block plans are executed only behind their write flag**
   (2026-10-30; owner, 2026-10-31). Plan Change offers no data-block
   configuration, and a line on a data-block plan no target, unless
   `PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` is on. With it on, a fixed line is
   offered the published configurations, and a Priority line the OTHER
   configurations of its own plan — a change of its monthly blocks, from the
   next cycle only, offered only when LEVANT's frozen quote and the last
   synced pool agree which configuration the line is on. Either request is
   filed (frozen into its quote) and approved; the claim refuses it
   (`configurable_execution_unproven`) and the panel draws no write while
   `PLANS_DATA_BLOCK_WRITES_ENABLED` is off, as it is everywhere until an
   owner-authorised real-provider test — and then only for the account the
   owner names (`PLANS_DATA_BLOCK_WRITES_ACCOUNTS`). With it on (and, for next
   cycle, the scheduled-writes flag), the Operator's «تغيير الباقة» claims and sends
   ONE write after its own dialog showing the blocks in Starlink's byte
   counts and Starlink's own price lines: the switch's base-plan update with
   `recurringDataBlocks`, or the pool's bulk block reservation
   (`applyToCurrentMonth: false`), dated by the end of this cycle as
   Starlink states it. A monthly change answers `scheduled`; either write is
   verified only by a sync whose THIS-cycle blocks equal the target — never
   on the Extension's own read — and only then does the account take the
   configuration's quote. Leaving
   Priority and Local ↔ Global are refused
   (`data_block_transition_unsupported`), and conversion offers fixed
   targets only.
4. **Data Entry follow-up** (extended 2026-10-24). Either the first VERIFIED
   execution — the claimant's report or a correlated live sync — or an
   authorised transition to `done` creates one `plan_change` item in that
   transition's transaction. Its notice goes after commit to the same Data
   Entry topic as Reactivation. The first trigger wins: a later report, sync,
   completion or repeated button keeps the existing item, source and status,
   without another notice. Staging an outcome, `not_done`, a note-only edit or
   an unknown/refused execution by itself creates no item.
5. **Completion** stays the Operator's, through the EXISTING buttons — no new
   confirmation step. Telegram's «تم تغيير الباقة» then «إنهاء», or the
   authorised website completion, owes the Data Entry follow-up (above) with an
   immutable manual snapshot of the stored request pair, reference, account
   number, command revision, completing actor and time — not the account's
   mutable package. A missing exact account or invalid/stale request intent
   refuses the completion atomically with a named response.
   **Legacy completion (2026-11-08):** the original 100 GB ↔ Unlimited
   workflow has no scheduled changes. A timing-less successful completion now
   updates `package` and `manual_package_confirmed_at`, with an
   `account.legacy_package_set_manually` operator-confirmed audit. It writes no
   financial amount or provider evidence. Unlinked accounts receive no inferred
   catalog price. For already-linked standard legacy accounts, the owner-approved
   bridge changes the commercial binding to the exact legacy target and its one
   current USD monthly price: 65 for 100 GB, 130 for Unlimited. A custom source
   price, quote, nonlegacy identity or changed/ambiguous target price refuses the
   whole completion. This frozen binding is used by subsequent billing. The manual request
   resolver and discrepancy report use this confirmed state; provider readers
   keep their separate observations. Old unconfirmed snapshots retain their
   existing provider-first resolution. Price backfill holds confirmed manual
   rows for explicit review, and activation/reuse clears the marker. A stale
   source package or unapproved commercial binding refuses completion atomically. Explicit
   next-cycle payloads remain unapplied. Previously done requests require a
   separately reviewed repair; this deploy does not replay or backfill them.
   **An IMMEDIATE «تم التغيير» now also applies the request's authorized target
   commercial plan to the LEVANT account** (`ManualCommercialPlanApplication`):
   `commercial_plan_id` plus the request's own frozen price (a fixed plan's
   version, or a configuration's quote — one, never both), the SAME fields a
   verified execution writes, analogous to how a reactivation's «تم» moves the
   service status. It is recorded **operator-confirmed, never provider-verified**
   (`account.commercial_plan_set_manually`, `verification: operator_confirmed`):
   it creates no `intake_plan_change_executions` row, calls no Starlink endpoint,
   releases no provider claim, and enables no provider write. **Every authorized
   manual completion path applies it identically** — the Telegram / Requests-page
   `RequestCompletionService` AND the website Request Center's
   `SubmissionStatusService` — under the same exclusive account lock, atomically
   and idempotently. The frozen price is re-validated against the catalog, and
   the account must still be on the plan the request was filed FROM (a moved
   account plan is a stale request): either mismatch refuses the completion
   atomically, leaving the account unchanged. «لم يتم التغيير» writes no plan.
   One exception, bound strictly to THIS request at its CURRENT revision: when
   the request's own provider-verified execution already applied the account
   (the canonical revision-scoped `PlanChangeExecutionService::verifiedFor`,
   matching this account, target and frozen selection), the completion that
   follows (e.g. the agent's verified-evidence `done`) neither re-applies nor
   rejects it as stale — the account legitimately moved via that verified
   execution, whose provider-verified provenance is kept (no operator-confirmed
   write). Because it is revision-scoped, an OLDER verified execution left by a
   conversion that bumped the revision has no standing — the new target is
   applied, not suppressed — and it is never a generic "account already equals
   target", so an unrelated stale request is still refused.
   A **next-cycle** change is not yet in effect, and scheduled commercial writes
   are unproven and OFF: it still completes and owes Data Entry, but the account
   write is **deferred, not performed** (a data-block configuration change is
   always next-cycle, so it defers too). This is the remaining activation
   decision (see [DECISIONS.md](DECISIONS.md)).
   Provider-backed items retain their execution and verified pair. With fixed-plan sync OFF, a later
   provider sync writes an `account_provider_plan_readings` row, never
   `commercial_plan_id`, so it cannot silently overwrite the operator-confirmed
   plan; a disagreement surfaces as `differs` in `intake:provider-plan-mismatches`,
   the same way a provider-verified write's would.

No supplier handoff and no supplier payment follow-up exist for plan changes
(see [DECISIONS.md](DECISIONS.md)).

## 5. Supplier Handoff («إحالة للمورد»)

The request's own Operator hands a pending existing-account request to the
supplier with a reason («عليه دفع» or free text), on the web or in the
Operator bot (`SupplierHandoffService`; eligibility is one rule,
`SupplierHandoffEligibility`). New activations and plan changes are never
offered.

- The handoff is its own record (`intake_supplier_handoffs`), one active per
  request; the request's status, command and approval do not move, and the
  request is not actionable while the supplier holds it.
- The supplier answers on Telegram with tokenised buttons (stored as SHA-256,
  re-minted per send; the presser needs `activations.process`). «✅»
  completes the request `done` with the supplier as the actor. If the
  completion refuses, the request goes back to its Operator with the reason.
  «❌» needs the supplier's note and returns the request to its Operator.
- The Operator may withdraw an active handoff; the request is untouched and
  actionable again.
- The requester never hears of a handoff.

## 6. Supplier Tasks («طلبات المورد»)

Work an Operator asks the supplier to do on an ACCOUNT — pay it, or add a
card to it — not a request (`SupplierTaskService`, `intake_supplier_tasks`).

- Filed from the bot or the Request Center; the device is resolved by the
  canonical existing-account resolver and must be in a classification the
  Operator operates. One open task per account and type.
- The supplier answers «✅» / «❌» (with a private reason); only the
  requesting Operator is told. An Operator of the classification may withdraw
  an open task.
- LEVANT never takes a payment-card number: a note or reason carrying one is
  refused and stored nowhere (`PaymentCardNumberGuard`).

## 7. Provider sync (Starlink → LEVANT)

`POST /api/starlink/operations/provider-sync` is LEVANT's data-entry source
for what Starlink reports. The extension sends raw evidence; the server
(`Services/ProviderSync/`) derives every meaning and refuses any
client-derived key.

- The company login names the account number (`ahmadsyria<N>` → `N`,
  `ahmadsham<N>` → `M<N>`; `CompanyAliasResolver`); the device type comes
  from the dish serial and is compared, never written.
- Reconciliation is estate-wide (`ProviderReconciler`); the answer is
  scoped. Nothing is created, renumbered or retyped: a finding becomes a
  deduplicated `provider_reconciliation_cases` row.
- A known physical device is never replaced: if none of Starlink's
  identifiers matches the account's serial, KIT or UT, nothing is written
  (`physical_device_mismatch`). One matching identifier proves the same dish
  and lets the stale others refresh.
- Candidate rows are locked in ascending id order before deciding.
- A failed read is not an empty value; an unreadable status writes no status.
  A line in or entering Standby keeps LEVANT's status and plan.
- **A billing hold keeps LEVANT's status** (team lead, 2026-11-14). A line
  Starlink suspended over an unpaid bill — suspended, not paused, with its
  billing category for the account in the same read (extension 0.22.0) — is
  not written «إيقاف مؤقت»: LEVANT keeps its status, the employee is told
  «Starlink أوقف الخدمة بسبب مشكلة في الفوترة… هذا ليس إيقافاً مؤقتاً», and the
  hold is kept as `service_billing_suspension_observed`. A real pause is still
  «إيقاف مؤقت». Recovery is a fresh read of the line in service.
- **A suspension LEVANT cannot confirm keeps LEVANT's status too** (owner,
  2026-11-15). Employees stop a line through the Extension, which Starlink
  reports as paused or ended — never as a suspension alone. So a line
  suspended, not paused, without the billing category (another category, none,
  a failed read, an extension before 0.22.0) — or a stopped line whose
  suspension flag could not be read — is neither a pause nor service: no
  status is written, the employee is told «Starlink أوقف الخدمة لسبب لم يتأكد
  منه LEVANT…» (an older extension shows «تعذّرت قراءة حالة الخدمة — لم تُعدَّل
  الحالة.», the one it can word), and the suspension is kept as
  `service_suspension_unconfirmed_observed`, from every extension version.
  Only a pause or an ended line writes «إيقاف مؤقت».
- A billing mailbox difference is a warning and a case, never a write. A
  contact from another billing day is its own one, `billing_mailbox_wrong_day`
  (DECISIONS, 2026-11-16), reported even when LEVANT names the same mailbox.
  The extension (0.24.0) repairs it BEFORE it syncs: «مزامنة LEVANT», «حساب
  الفوترة» and «تنفيذ الكل» run one billing flow that replaces a wrong-day
  contact with LEVANT's mailbox (both roles, then the old one deleted), so the
  sync that follows reads the repaired contact. Its outcome is a separate
  section of the toast, never a hold on the sync.
- `PROVIDER_SYNC_MODE` fails closed to `off`; `shadow` plans without writing;
  `live` writes. A clean live sync closes a pending NEW ACTIVATION Data Entry
  item only (§ 8).
- **When a sync runs.** After every operation that changes what a sync writes
  (the durable post-operation queue), on «مزامنة LEVANT», and inside «تنفيذ
  الكل». A gap the panel's read finds (`convergence` `mismatch`, a scheduled
  stop LEVANT does not hold among them since 0.25.0) waits for one of those;
  the sync by itself is decided but not built (DECISIONS, 2026-11-20).
- Idempotent per `client_operation_id`; a correlated operation explains the
  change it caused, and anything unexplained is recorded as an external
  observation with no performer.
- A live clean sync that READS the line «إيقاف مؤقت» keeps that fact as
  `service_stop_observed` (`ProviderStopReading`) — whether or not LEVANT's
  column moved, once per stop (until a state operation or an observed return
  says the line may have run again; a suspension reading in between does too;
  and a line last kept stopped as a suspension — only #146's server wrote
  that — now read paused or ended was stopped by somebody since). It says
  which flag it saw (`details.stop_cause`: paused, inactive), and so does an
  observed stop, which is that stop's only event when LEVANT's column moved.
  It is a reading, not a change: no
  performer, the syncing person as who read it, never shown as «changed
  outside LEVANT». A scheduled pause that lands is explained, and a stop
  LEVANT already held is no change, so without it nothing would keep that
  Starlink really had the line stopped.
- A Priority line's data pool is read with its own GET when the subscription
  names one (extension 0.16.0) and sent beside the line; a failed pool read is
  said inside that section, never in `read_errors`. A live clean sync records
  the pool (recurring and current-cycle blocks) and changes no plan, price or
  financial value — a Priority product names no 65 / 130.

The separate fixed-plan sync rollout (`PROVIDER_FIXED_PLAN_SYNC_MODE`, off by
default) can compare reviewed exact provider signatures with LEVANT's fixed
plans. Shadow proposes; live clean sync may atomically apply the reviewed fixed
plan and immutable price version, leaving legacy money and existing invoices
alone. Off, a live sync still derives the 65 / 130 `financial_value_amount` —
but only for an account with no commercial price version or quote; a
price-linked account is billed from its price and keeps its amount in every
mode (2026-11-10, M2903). Freshness, manual changes since capture, inventory/activation/request
ownership, a plan change still in flight (a verified one releases the line;
2026-11-14), scheduling, and identity conflicts hold the write. See the exact
contract in STARLINK_OPERATIONS_PROVIDER_SYNC.md. Matching the same plan never
re-prices its frozen agreement. This does not enable any Starlink write.

A Priority line mid-change binds its new plan only when the change has taken
effect: a change reserved for the next cycle binds after that cycle renews
it, never early; an «add to current cycle» upgrade binds now when the
employee's own operation, recorded as they made it on Starlink's page
(extension 0.21.0), proves it — a second upgrade in the same cycle too, by
the chain of those operations, each matched to the one-off it bought —
otherwise a person reviews it. After such an operation, and after a plan
change or a reactivation made with Starlink's own buttons, the extension
syncs the line by itself once a fresh read shows the change — never on a
read that still shows the line as it was — and tells the employee if no read
confirms it within two hours.

## 8. Data Entry and the Excel bridge (transitional)

The operational Excel workbook is still in production use; LEVANT is moving
toward removing it, and that cutover is not complete.

- Incoming provider blocks posted to the Data Entry chat/topic pair saved in
  the intake bot settings reach Data Entry, rather than support relay. The
  separately configured legacy inbound room still accepts blocks in General
  or its topics. Other topics in the activation group are not implicitly
  Data Entry destinations. Ordinary text opens no request wizard; applying a
  block still requires the posting person's own active-user permission.
- A completed lifecycle request creates a Data Entry work item
  (`activation-data-entry`, one per request and operation) that the workbook
  side completes; a «تغيير الباقة» creates its item on verification or manual
  completion (§ 4), and shows the recorded package move and its source. It is
  announced to the activation group's Data Entry topic
  configured in the intake bot settings; with no topic configured nothing is
  posted (the item still shows on the web) and nothing is rolled back. A clean live
  sync closes only a new activation's item. A stop, temporary stop or
  reactivation item stays for Data Entry when the sync matches it, and is
  superseded (`DataEntryTaskSupersession`) when a clean live reading
  contradicts it — never within an hour of the item, never while a scheduled
  pause has not taken effect, and never from a failed, conflicting, Standby,
  unreadable or shadow sync — nor from a suspension, which writes no status
  (2026-11-15).
- The workbook syncs rows through `POST /api/accounts/excel-sync/rows` (per-row
  results; a row applies completely or is refused by name) and creates new
  branches only on confirmation through the reference-data preview/apply
  routes. A blank hierarchy cell clears when the column is present.
- Bulk loading is Smart Import only (preview → queued apply, resumable). No
  file column moves activation inventory; `جاهز للتفعيل` in a file is a
  transition through `ServiceStatusTransitionService`.

## 9. Requester privacy

A requester (Sender, or a Supervisor reading their own request) never sees
supplier handoffs, supplier tasks, payment words, internal account notes,
financial status, activation holds or conversion internals. Their rows read
«قيد المعالجة» while LEVANT works. While an Operator's type change waits on
the Supervisor, «طلباتي» and `/استعلام` both describe the request as FILED
(`IntakeSubmission::requesterFacing()`): the filed type and «بانتظار موافقة
المشرف», never the proposed type. Only the request's ordinary completion
message reaches them.

## 10. Reactivation payment follow-up

A line reactivated after its account's `payment_due_date` has missed the
supplier's payment run. `ReactivationPaymentFollowUpService` turns PROOF of
such a reactivation into a durable follow-up and a supplier card:

- Proof is the extension's verified reactivation, a live clean sync that
  confirms a correlated or observed reactivation, or an observed
  «إيقاف مؤقت» → «فعال». A request alone is never proof.
- **An observed return is owed only from a proven stop**
  (`ReactivationStopEvidence` — the one rule). LEVANT's «إيقاف مؤقت» is often
  its own record (a stop request done, the workbook), and it stands as the stop
  unless the line's events contradict it: a pause Starlink accepted for later
  (`is_immediate` false), or a cancellation of one (Starlink's Resume), since
  the line last came back — or a scheduled pause still pending at the return,
  whenever it was made. Then the supplier pays only on affirmative evidence of
  a stop after it, and after the last return: **a live sync that READ the line
  stopped** — `service_stop_observed`, or an unexplained observed stop.
  A suspension reading since the last return — a billing hold
  (`service_billing_suspension_observed`; team lead, 2026-11-14) or one LEVANT
  could not confirm (`service_suspension_unconfirmed_observed`; owner,
  2026-11-15) — doubts it too, and only a stop somebody made, read after it
  (the line paused or ended — never suspended, never a stop with no cause — on
  a stop reading or an observed stop, more than the ordering tolerance after
  the suspension, from a FRESH read: the browser read it at most two minutes
  before LEVANT received it), clears it. A stop read a minute after the
  suspension proves nothing by itself, and the first fresh read of it clearly
  after the suspension is kept as a new reading, so the stop is not lost
  (review of #147). A return after a suspension
  is most likely Starlink lifting it, and whether the supplier owes anything
  for that is undecided, so nothing is created (audit `reason:
  billing_suspension` or `suspension_unconfirmed`). History is not rewritten:
  a stop recorded before 0.22.0 has no cause, clears no suspension, and an
  account stopped on such a stop still owes on its return as before — listed
  for a person by `intake:suspension-stop-review` (OPERATIONS).
  Nothing else: not a scheduled pause whose `effective_at` passed with no
  cancellation known (it was scheduled to stop; a cancellation by phone or
  support never reaches LEVANT), not a pause sent as immediate
  (`is_immediate` is what the page asked for, and no immediate pause has been
  captured — the sync after it reads the stop when there was one), and not a
  Resume after a seen stop (the proven Resume cancels a stop that has not
  happened). Evidence counts only in an order LEVANT can prove — more than two
  clocks' skew (4 minutes) apart; an untrusted time can raise a doubt and never
  settle one. **Uncertain evidence never creates a payment** (ACC-01: a line
  read «فعال» while its pause still waited, or after the pause was cancelled,
  or merely past its date, used to owe one). The observation
  itself is always recorded, and the audit row
  `intake.reactivation_payment.not_created` carries `reason: stop_unproven`
  and the `doubt_event_id`. LEVANT's own reactivations, and an observation that
  confirms one, are not affected.
- The rule (`ReactivationPaymentRule`): the due date strictly before the
  reactivation's business day (Europe/Istanbul). A missing due date or an
  untrusted reactivation time creates nothing and is audited.
- One follow-up per evidence (`UNIQUE (starlink_operation_event_id)`), and
  one reactivation is owed once even when two pieces of evidence describe it.
- The supplier presses «✅ تم الدفع»; only the current owner of the
  originating reactivation request is told; the requester never is.

## 11. Account and device reconciliation

- Billing contacts must hold both Billing and Technical. Existing roles are
  preserved, and a complete readback is required. Billing, Execute All and a
  recovered pending creation check those roles; manual sync reconciles only
  the one recognized company's BG contact's roles, without allocating or
  replacing a mailbox. Missing/ambiguous/custom-role cases remain findings.
- A provider-contact creation stores a durable, account-pinned intent before
  POST. Unknown replies recover by reading, not replaying. Only a confirmed
  refusal releases the slot; verified contact state precedes commit. An
  expired intent is still read back and LEVANT's commit decides it; one that
  stays unresolved is kept for review and blocks billing on its own account
  only (another account is not held up by it). Old intents pinned to no
  account still block everything and need review. MFA still uses the
  provider's own verification flow, never a client bypass.
- The role write's intent is saved before the PUT. A check that stops it
  before dispatch withdraws that intent (nothing was sent); a lost answer
  after dispatch keeps it until a read proves the roles, never re-sent.

- Device identity on the operations routes is the physical device (dish
  serial, then KIT, then UT); the ACC is metadata, because Starlink issues a
  new ACC when a device is transferred. Two identifiers naming different
  accounts is `identity_conflict`, never a win for one of them.
- Billing reservations and the account panel name the account by the
  company login; device identifiers are validation across the estate.
- The panel compares LEVANT's stored serial, KIT and UT with Starlink's
  (`DeviceIdentityComparison`): the same dish with stale identifiers needs a
  sync; another dish under the same login needs review, because a sync
  refuses it.
- A plan or Priority configuration that differs from Starlink's is
  reconciled by hand (owner, 2026-10-31). `accounts:provider-plan-mismatches`
  lists the accounts the last clean sync read differently from LEVANT — the
  plan Starlink's product maps to, and a Priority line's recurring blocks
  beside the configuration LEVANT sold — and the panel shows a Priority
  difference as an alert. Neither writes anything. The separately enabled fixed-plan sync described in § 7 is the only exception for reviewed fixed-plan bindings.

## 12. Supplier billing

1. The supplier's extension captures what it paid Starlink per account,
   choosing among billing mailboxes an administrator assigned it
   (`provider_billing_capturers`). It is evidence, never authority: the month,
   cycle and attribution are derived on the server.
2. Finance reviews the ledger, corrects amounts in place, uploads invoice
   evidence and exports the manager's file.
3. An administrator marks a business day paid to the supplier (one
   settlement per day and scope); the outstanding amount follows.
4. Customer invoices bill each classification from `paid_on` periods
   ([ARCHITECTURE.md](ARCHITECTURE.md) § 6). The export is the **whole current
   month** (business month, pinned at request start), generated whole each time;
   there is no A/B half-month picker, and already-issued half-month batches stay
   downloadable. Each applicable paid record is priced by the supplier ratio
   `forSupplierRatio(A, B, S)` (ARCHITECTURE § 6), on the plan in force when
   the month is issued — the month still running, the only one the action
   issues. (The generator, asked for a closed month, would price it on the plan
   history recorded for that month and refuse a month history does not reach:
   DECISIONS 2026-11-14.) A non-free row that cannot be
   priced — no fixed plan, no supplier baseline, no sell, a negative supplier
   amount, a configuration account — refuses the **whole ZIP**
   (`invoice_population_incomplete`, naming the accounts), and Finance fixes the
   data and re-exports. Generating a period again mints a revision only for a
   real change — a late payment, a supplier correction, an account moved or
   renamed. An account marked «مجاني» after its period was issued keeps that
   invoice's amount and workbook and is billed 0.00 from the next period;
   leaving free works the same way. A payment captured after its period was
   issued reads the account's status at the time it is generated.
