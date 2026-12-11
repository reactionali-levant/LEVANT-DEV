# Intake and the Request Center

What happens to a filed request on the Request Center — a Supervisor's approve
or reject (an Operator's conversion included), a trusted initiator's own New
Activation, the plan-change pair on a row, the Operator's supplier handoff and
supplier tasks — and the administration of the identities that act on
requests: Operators' Classifications, and the Operator, Supervisor and Sender
records, delegated by permission. Routes under `/api/platform/requests/*`,
`/api/platform/intake/*` and `/api/platform/admin/intake/*`.

The flows behind them are [WORKFLOWS.md](../project/WORKFLOWS.md) §§ 1–6;
Intake identities are [ARCHITECTURE.md](../project/ARCHITECTURE.md) § 4. The
Extension's half of a plan change (the execution claim) is in
[STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md).
Error codes: [ERROR_CODES.md](ERROR_CODES.md).

## Supervisor approve / reject — `POST /api/platform/requests/{id}/{approve,reject}` and `/api/platform/intake/approvals/{id}/{approve,reject}`

Both take a required integer `revision`: the `command_revision` the row showed
(`command_revision` on the Supervisor projection of both surfaces). An
approval that does not say which version of the request it approves can
approve one nobody saw — an Operator may convert a request between the page
loading and the press. A mismatch answers `stale_action` (409) and changes
nothing; a missing or non-integer revision is `validation_error`. The same
comparison, in the same place under the row lock, binds the Telegram
`ap:` / `apkg:` buttons.

Who may decide is `SupervisorApprovalAuthority`: never the author of the
CURRENT command — the requester at revision 0, the converting Operator after.
`can_approve` / `can_reject` on each Supervisor row is that same answer.

**An Operator's conversion is decided here too** (every conversion waits for
the Classification Supervisor since 2026-09-29). The row then carries
`pending_conversion: {from, to, reason, converted_by|null}` (null otherwise),
and `display_status` reads «بانتظار موافقة المشرف على تحويل النوع». Approve
answers `result: approved` as for any request. Reject answers
`result: conversion_rejected` — NOT `rejected`: the request is restored to its
previous type, payload and approval at a new revision, still pending, and the
`reason` is kept with the decision for the Operators; it is never written as
the request's `rejection_reason` and nothing reaches the requester. The
Operator's assigned row carries the same `pending_conversion`, and
`can_set_status` is false while the request is not actionable; a status
change sent anyway is `state_conflict` (409) with nothing changed.

**A New Activation is never an Operator's row** (2026-10-16): the assigned
view (`GET /api/platform/requests?view=assigned`) lists no `new_activation`,
its type filter does not offer it, and writing one through the assigned update
is `not_found` (404), whatever `owner_operator_id` a row filed before carries.
The status / note write (`PATCH /api/platform/admin/intake/submissions/{id}`)
changes a New Activation only for an administrator, only while it is pending.

**A New Activation attempt held for internal handling** («الايميل مستخدم» on
its own serial) carries `activation_hold: {code: email_used_known_serial,
reason_code: email_used, account_number?}` on Supervisor rows (with the
account number) and admin rows (without), and `hold_code` on Billing rows;
null otherwise. It is NEVER on the Sender's row — the requester
is not told, and their row reads as an activation in progress.

Approve also takes `package` (`100gb` | `unlimited`), and a New Activation
requires it — approving one IS choosing its package, through the same
`approveWithPackage()` the bot's package keyboard calls. Rows carry
`approval_selects_package`. Refusals the requester can recover from (`no_stock`,
the `serial_*` outcomes, `prerequisite_failed`, `incomplete_data`) answer 200
with `result` and, for a serial, `refusal {service_status, notes}` — the
approver's answer, which keeps the account's notes; the requester's own
surfaces never carry them (`serial_not_eligible`). Nothing changed and the
request can be approved again.

## A request that changes nothing — `POST /api/platform/intake/my-requests`

A `device_temporary_stop` for a device whose account reads «إيقاف مؤقت», or a
`stopped_device_reactivation` for one that reads «فعال», is refused with
`device_already_in_requested_state` (422) and `refusal: {service_status}` —
the status word the account page shows — and nothing is filed (2026-10-16).
It is decided inside the filing transaction against the account as it stands
(`ServiceStateNoOp`), so a device that moved after the form was opened is
judged as it is now. `device_stop` is never refused for «إيقاف مؤقت»; a
status that is not an approved word refuses nothing. The bot keeps the same
rule twice: when it reads the device (asking for another number) and when it
files. The SPA words it as «الجهاز فعال بالفعل» or «الجهاز في الحالة … بالفعل».

## Filing a New Activation on the web — `POST /api/platform/intake/my-requests`

A New Activation is filed with no owning Operator (`owner_operator_id` null),
whoever files it — it is not Operator work.

The branch is required and the Place is not (2026-10-20). `entity_id` names
the branch (a person holding one may omit it); `public_code` or
`distribution_place_id` name a «الجهة الفرعية» and may both be omitted, which
files the request with no Place. A Place that is named must be active and
actively assigned to that branch, or the request is refused with
`place_unavailable` (422) and nothing is filed — the same answer for an
unknown, foreign, retired or inactive Place. `place_required` is no longer
sent. The existing-account types still accept no place or branch key: their
destination is the account's Entity, and its Place only while that pair is
live (a stale one is left off, never copied).

The device type is derived from the exact validated serial family:
`M1HT…` and `M1FV…` are Mini; `4PBA…` is Standard. M1FV has the exact shape
four prefix characters, eight digits and three letters-or-digits, the suffix
required (it was letters only until a real `…D9D` label was refused,
2026-11-14); `4PBA` / `M1HT` take the same suffix optionally. The families and
their formats are written only in `SerialNumber`; the bot's question and
refusal are built from it (`SerialFamiliesCopyTest`). The bot infers Mini
without asking; a conversation saved at the short-lived M1FV type question
re-reads its serial and ignores any stale type button. The web also derives
Mini from M1FV. Both surfaces reject unknown M-prefixes and other unsupported
shapes as `invalid_serial_number`; the web continues to reject any
client-supplied `device_type` as `server_selects_device_type` (422).
An M1FV request already awaiting approval from the short-lived explicit-choice
flow is resolved and saved as Mini when approved; other filed requests retain
their recorded type.

«رقم الكتاب» travels as `book_number_status` (`none` or `provided`) and
`book_number` (the reference, for `provided` only), on `new_activation` only —
on any other type either key is a `validation_error`. Whether the request may
or must carry it is the server's, against the destination's Classification
(`new_activation_book_number_enabled`) at the moment of filing: where it asks,
an answer is required (`book_number_required` — a blank is never «لا يوجد
كتاب»); where it does not, an answer is refused (`book_number_not_accepted`);
a reference that is not one, or a state and value that disagree, is
`invalid_book_number`. The value is stored as typed, trimmed of surrounding
whitespace and directional marks. `GET /api/platform/intake/my-entities`
carries `classification.asks_book_number` per branch for drawing the control;
it decides nothing.

`my-entities` lists exactly the destinations `RequestDestinationService`
authorises, and `my-requests` files only to them. For a holder of
`starlink-intake.requests.submit-anywhere` that is every active Entity under
an active Classification, each with its active assigned Places, and every
account whose Entity is such a destination by exact identifier — the same shape, with no
account, person or count in it. A request filed outside the filer's own scope
never answers `awaits_package_decision: true`, and
`my-requests/{id}/activation-package` answers it `request_not_found`: its
package is its Classification's Supervisor's.

**The Classification question** (2026-10-21). `my-entities` carries
`classifications: [{id, name}]` — the Classifications an Operator files
inside, in the bot's order (their assignments, or the reach of
submit-anywhere, their own first) — and each branch's `classification.id`.
Two or more is the question the form asks before a branch; one is selected
for them without asking; a Sender and a Supervisor get `[]`, are asked
nothing and send nothing. `my-requests` accepts an optional
`classification_id` on `new_activation` (any other type: a
`validation_error`): a narrowing, never authority. A branch outside it is
refused `place_unavailable` (422) — the one answer for every unusable
destination — and nothing is filed; inside it, the branch is authorised
exactly as without it. `intake.request.created` records the request's
`classification_id` and `submission_scope` whichever surface filed it. The
form's branch search (an Operator's list longer than eight) narrows the
chosen Classification's branches by exact code or name, client-side only.


The bot asks it where the conversation's destination asks it, decided once
when the destination is resolved and kept for the conversation; the same
submission service checks the state and value, not the setting again — a
change a minute later neither refuses a request the sender finished nor
erases an answer.

## «رقم الكتاب» on the views

`book_number` on a row is `null` where the request was not asked it — every
other type, a Classification that does not ask, every request filed before the
question — and otherwise `{status, value, display}` (`BookNumber::projection()`),
`display` being the reference or «لا يوجد كتاب». It is read from the request
itself (`intake_submissions`), never from the account. It is on the
Supervisor's, Operator's and Billing's Request Center rows, on the Supervisor
approval detail (`GET /api/platform/intake/approvals/{id}`) and on the administrator's
submission list (`/api/platform/admin/intake/submissions`); not on the
Sender's row nor on the administrator's Request Center overview, which reads
no request contents. On Telegram the same line, «رقم الكتاب: …», is on the
Supervisor's approval card, the Operator's card (`/mine`, `/req`), the
Classification group's topic message and the internal billing message — never
on the supplier's activation dispatch. It is in no export.

## A trusted initiator's own New Activation — `POST /api/platform/intake/my-requests/{id}/activation-package`

`{package, revision}` → `{result, request, refusal}`, where `refusal` is
`{service_status}` and never the account's notes — the filer is the requester.
The web half of the bot's
package keyboard: a Supervisor's or Operator's own New Activation is filed with
`awaits_package_decision: true`, sends no approval card, and is committed only
by this explicit choice. `approveTrustedWithPackage()` decides everything —
trusted identity re-derived from the locked user, the actor must be the filer,
destination re-authorised, serial table and stock binding — and records no
self-approval. Fresh 2FA, like approve. Somebody else's request, a missing one
and one the actor may no longer commit all answer `request_not_found` (404);
`stale_action` and `already_handled` as for approve. A Supervisor's own pending
activation also shows `can_choose_activation_package` in their Request Center
view, so leaving the filing page does not strand it.

## «إضافة حساب تقني» — `technical_account_addition`

Filed on `POST /api/platform/intake/my-requests` like any existing-account
type, with `identifier_value` and its two answers: `technical_email` (required,
an e-mail, at most 255) and `technical_number` (required, a string — never a
number, so leading zeros survive — at most 64). Both are prohibited on every
other type, and `entity_id`, `classification_id`, `distribution_place_id`,
`public_code`, `problem`, `stop_reason` and `package` are prohibited on this
one (`validation_error`): the account is the destination and there is nothing
else to describe. The submission service re-applies the same rules
(`technical_account_details_invalid`) and files exactly
`{technical_email, technical_number}`. No Supervisor approval.

The Operator's assigned row carries `technical_account: {technical_email,
technical_number}` for this type and `null` for every other; no other
projection — the requester's, the Supervisor's, the administrator's —
carries either value.

## «تغيير الباقة» on the Request Center

Every Request Center row carries `plan_change`, null for other types. Legacy
requests carry `{current_package,target_package}` (`100gb` / `unlimited`). Dynamic
requests carry `{current_plan_id,target_plan_id,current_plan_name,target_plan_name}`,
with distinct positive IDs and frozen display names. Neither contains a provider
SKU. Approving selects nothing and requires the same revision: the Supervisor
approves that immutable selection. Separate `commercial_selection` returns only
customer name, amount, currency, exponent, cycle and timing, never internal cost.

With `PLANS_DYNAMIC_CATALOG_ENABLED` ON, `GET /api/platform/intake/commercial-plans/plan_change?identifier_value=…`
returns scoped published USD offers except the current commercial ID, across
arbitrary allowances. Submit uses `commercial_plan_id`, `commercial_price_id`,
`plan_change_timing` (`immediate` / `next_cycle`). No client SKU or current-plan
assertion is authority. The server resolves current identity and revalidates
publication, mapping and price under the account lock. Telegram binds its reviewed
current/target IDs and selection at final send. Unavailable or stale selection
files nothing. Scheduled offers reflect administrator availability, while actual
execution additionally needs the provider's offered timing and separate default-
OFF scheduled-write rollout gate (see operations contract).

### Fixed New Activation choices (2026-11-07)

With `PLANS_DYNAMIC_CATALOG_ENABLED` ON,
`GET /api/platform/intake/commercial-plans/new_activation` includes active,
visible fixed plans with a current USD price even without provider mappings.
`POST /api/platform/intake/my-requests` accepts the selected
`commercial_plan_id` and `commercial_price_id`, revalidates publication and
current price, and freezes the customer selection. An unavailable plan or a
replaced price answers `commercial_plan_unavailable` (422) and files nothing.
Telegram follows the same selection and filing checks and rechecks a live
catalog choice when its button is tapped. Hiding a plan affects new choices;
it does not revoke the frozen selection on a request filed earlier, which can
continue through approval. The supplier fulfills manually; only successful
activation applies the frozen plan and price to the account. No provider SKU
or internal cost is exposed, and this request-time availability does not
authorize an automated provider write. Data-block activation still requires a
resolvable base mapping.

### Data-block configurations (2026-10-30)

`GET /api/platform/intake/commercial-plans/{new_activation|plan_change}` (session,
`identity`) answers `{enabled, offers, configurations}`. `offers` are fixed plans
as above; a data-block plan never appears there. `configurations` lists each
published, rule-valid, fully priced configuration:
`{plan:{id,key,name_ar,description}, configuration:{id,name_ar,label,total_data_gb,blocks:[{block_size_gb,quantity}]}, price:{currency,minor_unit_exponent,sell_price_minor,pricing_token}, timing_options}`.
`sell_price_minor` is the FINAL price; the components, internal costs, provider
ids and provider prices are never returned. For `plan_change` the list is empty
unless `PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` is on, and a line on a
data-block plan gets empty `offers` and `configurations` while that flag is
off. With it on, a line on a data-block plan also gets the OTHER
configurations of its own plan — a change of its monthly blocks (owner,
2026-10-31) — but only when its frozen quote and the last synced pool agree
which configuration it is on (`DataBlockCurrentConfiguration`); never the one
it is on, and with `timing_options` reduced to `["next_cycle"]` (none when the
plan does not enable the next cycle). A fixed line never gets its own plan.

`POST /api/platform/intake/my-requests` chooses a configuration with
`commercial_plan_id` + `commercial_configuration_id` + `commercial_pricing_token`
(64 hex) — never with `commercial_price_id` too (`validation_error`). The server
prices it again inside the filing transaction and writes an immutable
`commercial_price_quotes` row; the stored `commercial_selection` keeps the fixed
shape (`plan_name_ar` is the configuration's full name, `sell_price_minor` its
final price, `price_id` null) plus `configuration_id`, `configuration_label`,
`block_quantities`, `total_data_gb`, `pricing_basis`, `pricing_token` and
`quote_id`. A forged or stale token, an unpublished or unpriced configuration, or
configuration keys while the catalog is off answer `commercial_plan_unavailable`
(422) and file nothing. A client naming a price or a quote —
`sell_price_minor`, `commercial_sell_price_minor`, `commercial_selection`,
`commercial_price_quote_id` — is refused by name (`validation_error`). A forged
plan change to or from a data-block plan while its flag is off answers
`plan_change_package_unknown`. A configuration of the line's own plan is filed
as a monthly change: the payload names the same plan twice with
`current_configuration_id` (the one LEVANT and Starlink agree on) and
`target_configuration_id`, and its `commercial_selection.configuration_id` is
the target. Filed with `plan_change_timing: immediate` it answers
`commercial_plan_unavailable` and files nothing; its own configuration, or one
from a line whose configuration is not confirmed, is no intent at all.
Telegram offers the same configurations and timings in its numbered list and
sends the same ids and token. When a target publishes one timing only, the
wizard asks no timing question and takes that timing through the same
current-plan recheck; the review still names it and «إرسال» still files.

Operator conversion uses the same commercial choices and immutable price preview,
short menu/preview tokens bound to the operator's unexpired conversation, request
and revision. Saving the reason rechecks the preview and creates a new pending
Supervisor decision; stale callbacks and prices cannot convert a request.

Successful manual completion (`POST /api/platform/requests/{id}/assigned`
with `status: done`, or the authorised admin status update) now creates one
Data Entry follow-up in the same transaction if none exists (2026-10-24),
using the stored request pair. The Telegram finish path uses the same rule.
Its source is `manual_completion`, independent of any provider execution;
the Data Entry projection and source wording are specified in
[STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md).
Staging, `not_done`, note-only edits and repeats create no additional work.
The existing ownership, active-user and approval checks still precede the
decision. A missing exact account is `account_not_matched` (404); an invalid
stored pair or a request identity/revision that moved during completion is
`validation_error` (422) on `status`, with Arabic correction guidance. Either
refusal leaves the request, task and note unchanged. No completion writes an
account package, fabricates provider verification, or releases an unknown
provider claim.

## «📌 حجز الطلب» — `POST /api/platform/requests/{id}/claim`

Ownership is explicit (owner, 2026-10-22). A request is filed owned only when
exactly one eligible Operator serves its Classification; with several it is
filed with `owner_operator_id` null and offered to each of them, and the first
claim wins. Only the owner works it — status, note, conversion, supplier
handoff, completion — and only while they still hold its Classification,
read live: the owner column is never authority on its own.

The assigned view (`GET /api/platform/requests?view=assigned`) lists the
Operator's own requests AND the unowned ones they may claim: Operator work, in
a Classification they hold, pending, approval `not_required` or `approved`, not
with the supplier. Every assigned row carries `capabilities.can_claim`; an
unowned row is `can_claim: true` with `can_set_status`, `can_add_note`,
`can_hand_off_to_supplier` and `can_withdraw_supplier_handoff` all false and no
`available_actions`. A row another Operator claims leaves the list.

No body → `200 {request}`, the claimant's projection (`can_claim: false`, their
capabilities). Pressing it on a request already yours answers the same.
Refusals: `permission_denied` (not an active Operator), `request_not_found`
(missing, or not in a Classification the Operator holds — one answer),
`request_already_claimed` (409, somebody else got there first),
`request_not_claimable` (409: finished, awaiting or refused by its Supervisor,
a New Activation, with the supplier, held by an activation). Nothing changes
on any of them. Fresh 2FA, like the sibling writes.

The bot's «📌 حجز الطلب» (`cl:{id}`) is the same `RequestClaimService`: the
web and Telegram race fairly, under the request row lock. Audited: `intake.request.claimed`,
`intake.request.claim_refused` (`reason: already_claimed`). After a claim the
other Operators' claim cards are deleted, or edited to «تم حجز الطلب من مشغّل
آخر.» with no details and no buttons (`intake_request_offers`); a card left
behind is refused when pressed. `/طلباتي` lists owned requests, then the
claimable ones with the claim button.

An owner who is switched off, removed, disabled or no longer assigned the
Classification releases their pending requests to unowned
(`intake.request.ownership_released`, with the reason) and they are offered
again — never handed to another Operator. Claiming never moves the
Classification's support relay.

## «إحالة للمورد» — `POST /api/platform/requests/{id}/supplier-handoff`

`{reason: payment_due|other, reason_text?, revision}` → `201 {request}` — the
Operator's projection of the request, now `stage: awaiting_supplier`
(«بانتظار المورد»). `reason_text` is required for `other` (1–500 characters) and
ignored for `payment_due`; `revision` is the `command_revision` the row showed.
Refusals: `permission_denied` (not an active Operator), `request_not_found`
(missing, or not this Operator's), `stale_action`, `state_conflict` (not
pending, a New Activation, an activation attempt, a staged outcome, a
Supervisor decision pending, or already with the supplier),
`supplier_destination_missing`, `validation_error`. Nothing is written on any
of them.

**Withdrawal** — `POST /api/platform/requests/{id}/supplier-handoff/withdraw`
`{handoff_id, revision}` → `200 {request}`, the same projection, actionable
again. Same authority as creating one (`permission_denied`,
`request_not_found`, `stale_action`); a `handoff_id` that is not the request's
ACTIVE handoff — answered, already withdrawn, another request's — is
`state_conflict`. The handoff becomes `cancelled` (its `decided_by` is the
Operator), and the request's status, command, revision, approval and payload
do not move. No requester or Operator message is sent; a withdrawn card is
edited to say so, and its buttons act on nothing.

**The Operator bot offers the same two actions** — no new route. The card's
«📨 إحالة للمورد» (`oh:m:{id}:{rev}`) opens «💳 عليه دفع» (`oh:p`), «📝 سبب
آخر» (`oh:o`, then the typed words) and «↩️ رجوع» (`oh:x`); an active
handoff's card carries only «🚫 إلغاء الإحالة للمورد» (`oh:w:{id}:{rev}:{hid}`,
confirmed by `oh:wy:…`). It is drawn exactly where the web row's
`can_hand_off_to_supplier` is true, and only for the request's own Operator
(`SupplierHandoffEligibility`); every press is `create()` / `withdraw()`
again, so a stale or forged button changes nothing and is answered with the
same refusal the web gets, in Arabic.

While the handoff is active the request keeps its `status`, `command`,
`command_revision` and `approval_status`, `isOperatorActionable()` is
false, so `can_set_status` and `can_hand_off_to_supplier` are false (and
`can_withdraw_supplier_handoff` is true) and a
status change is `state_conflict`. The supplier's «✅» then FINISHES the
request (`status: done`, `stage: completed`, no Operator action left), or —
when the completion refuses — leaves it pending and actionable again. The
Operator's row carries
`supplier_handoffs: [{id, status: active|resolved|unresolved|cancelled, reason_code,
reason_text, outcome_note, completion_outcome, requested_by, requested_at,
decided_by, decided_at, supplier_delivery}]`, newest first; no other
projection does. `completion_outcome` is what a «✅» did:
`request_completed`, or a returned `account_not_matched` / `draft_staged` /
`not_actionable`, or `request_not_open` (already finished); null for every
other answer. The Sender's and the Supervisor's own rows read `in_progress`
throughout — a requester-side surface never says «بانتظار المورد».

## «طلبات المورد» — `GET|POST /api/platform/requests/supplier-tasks`

Work an Operator asks the supplier to do on an ACCOUNT — not a request:

```
GET  ?page=   -> { items: [{id, type: payment|add_card, status: open|done|not_done|cancelled,
                          account_number, note, outcome_note, requested_by,
                          requested_at, decided_by, decided_at, supplier_delivery,
                          can_withdraw}],
                   meta: {page, per_page, total, last_page}, capabilities: {can_create} }
POST {identifier, type: payment|add_card, note?}  -> 201 {task}
POST /{id}/withdraw                               -> 200 {task}   («سحب الطلب»)
```

Both need an active Operator (`permission_denied`, 403 — asked before any
device is resolved); the list is the tasks of the Classifications they hold
(retired ones included), plus an OPEN task on an account that has since
moved into a Classification they operate — the task that would otherwise
answer `supplier_task_exists` for that account.
POST is fresh 2FA. `identifier` is any identifier the estate stores (number,
serial, KIT, UT, ACC), resolved by the canonical existing-account resolver;
unknown and outside the Operator's Classifications are both
`account_not_matched` (404). `supplier_task_exists` (409) while the same type
for the account is open; `supplier_destination_missing` (409) with no
supplier group; `entity_bound_disabled` (503) while the entity-bound intake
flag is off, as «تقديم طلب» answers — the bot's device step refuses then too. A `note` carrying a payment card number is `validation_error`
with `errors.note = ['card_number']` and is stored nowhere. `id` is a ULID;
no internal id, token, chat or message id is returned. Answering is the
supplier's, on Telegram only (`sk:y|n:<token>`).

**Withdrawal** ends an open task without the supplier — without it, a card
that never reached the group held the account's slot for that type for ever.
Fresh 2FA; an active Operator — not only the one who asked — who holds the
task's Classification (a retired one included) or operates the account's
Classification now (`SupplierTaskService::mayWithdraw()`). `{id}` is the
ULID; unknown, malformed and anybody else's all answer `supplier_task_not_found`
(404); an answered or withdrawn task is `state_conflict` (409). The task
becomes `cancelled` (`decided_by` is the withdrawer), the slot frees, the
buttons already sent decide nothing, an unsent card is superseded, a sent
one edited, and one still on its way edited the moment it is confirmed sent.
Nobody is notified. `can_withdraw` is a hint.

## Operator classifications — `PUT /api/platform/admin/intake/operators/{id}/classifications`

An Intake **Operator** may serve one or more Classifications. A **Sender** and a
**Classification Supervisor** serve exactly one, and nothing here changes that:
the pivot exists for operators and the existence of a table is not a reason to
widen a business rule.

The body is the RESULTING SET, not a delta — `{"classification_ids": [3, 7]}` —
which is why the verb is `PUT`. Assigning five branches is one request with one
transaction and no half-applied state; `classification_ids` is `present` rather
than `sometimes`, so an omitted key is a `validation_error` instead of being
read as "change nothing", and `[]` is a deliberate revocation of everything.

- **Only ACTIVE classifications may be assigned.** An id that does not exist and
  one that is retired share `classification_not_found`, and one bad member
  refuses the whole set. An assignment into a retired branch would authorise
  nothing while reading on the screen as though it did.
- **It is a diff.** An unchanged assignment keeps its row, its primary key and
  its timestamps — those record when somebody was actually given a branch, and a
  delete-and-reinsert would rewrite that history on every unrelated save.
- **Duplicates in the payload collapse**, against the `(operator,
  classification)` unique index.
- **Revocation is immediate and total.** `OperatorHierarchyScopeResolver` is the
  single authority for an operator's scope, is re-read on every call and caches
  nothing, so a Telegram callback issued before a revocation and tapped after it
  resolves against the new set. Child scope is derived, never stored: the
  Entities and Places under a removed Classification become unreachable in the
  same instant, and there is no stale child row to survive the parent.

The audit row records `attached` and `detached` ids, never the whole set —
what changed is the fact worth keeping.

The same pivot is also written from the classification page
(`POST/DELETE /api/accounts/master-data/admin/classifications/{id}/operators`).
That surface is master-data administration and carries
`master-data.classifications.manage`; this one is intake-bot administration and
carries `starlink-intake.operator-classifications.manage` + `2fa.fresh:15` —
NOT the Operator's record key, which no longer confers branches. Both write the
same rows and cannot disagree, because there is only one table.

## Intake identity administration — delegated by permission

The Operator and Supervisor identity routes keep their `/api/platform/admin/intake/…`
URLs but are not behind the `admin` middleware: `auth + 2fa.verified`, writes
`2fa.fresh:15`, and every action decided by `IntakeIdentityManagementAuthorizer`
on named keys. Each type is three authorities — the record, where it acts, its
Telegram chat — and a compound act needs every one it uses:

| | record | where it acts | chat |
|---|---|---|---|
| Operator | `starlink-intake.operators.manage` | `starlink-intake.operator-classifications.manage` | `starlink-intake.operators.telegram.manage` |
| Supervisor | `starlink-intake.supervisors.manage` | `starlink-intake.supervisor-classifications.manage` | `starlink-intake.supervisors.telegram.manage` |
| Sender | `senders.manage` | `senders.entities.manage` | `senders.telegram.manage` |

A type's chat key also requires that type's record key and reaches no other
type. A refusal is `permission_denied` (403) — decided before validation or
lookup on the Operator create and classification sync, so a refused caller
cannot learn which user or operator ids exist.

`GET .../operators` adds `capabilities {can_create, can_toggle_active,
can_delete, can_edit_classifications}`, and
`available_classifications` is `[]` unless the caller may assign them. For an
Operator the chat key confers one act: creating the record, which puts the
chat its user already holds on duty (it never names a chat).
`GET .../supervisor-identities` computes its `capabilities` from the keys
(`can_invite` needs the record and the Classification key; `can_link_telegram` /
`can_unlink_telegram` the chat key) and adds `available_classifications`
(`[]` unless the caller may choose one). The Sender `capabilities` follow the
same split (`can_invite` and `can_choose_classification` need both Sender keys;
the entity capabilities the branch key; `can_link_telegram` the chat key).

**The Operator selector** — `GET .../operators/eligible-users?search=` →
`{users: [{id, name, email, telegram_linked}], total}`; `telegram_linked` says
whether the person has a chat to copy (never the chat itself), so the page can
say why adding one without is refused. `search` is required, 2–120 characters
(`validation_error` otherwise); at most 25 active users who are not already
Operators; `total` is the match count so the page can say when to narrow the
term. Same keys as creating an Operator. It replaces the page's use of
`/admin/users`, the whole user directory.

**The Operator's Relay Group** (2026-10-22). Requests go to the
Classification's Intake Group; a Sender's private conversations go to the
Relay Group of each eligible Operator serving their Classification. Every
Operator row carries `relay_chat_id`, `relay_chat_title` and `relay_enabled`,
and `capabilities` carries `can_edit_relay` and `can_toggle_relay`.
`PATCH .../operators/{id}` takes `relay_chat_id` (a Telegram chat id,
`^-?\d+$`, or null to clear — this needs `operators.telegram.manage` as well
as `operators.manage`, decided on the key's presence: 403
`permission_denied` otherwise), `relay_chat_title` (≤120) and `relay_enabled`
(boolean; both `operators.manage`), with or without `is_active`; at least one
of the four is required. `POST .../operators` still refuses the relay keys by
name (`validation_error`) — the group is set after the Operator exists. The
relay group is not the Operator's own chat: `telegram_id` stays read-only and
refused by name.

**The chat is the user's** (2026-10-16). Linking, relinking or unlinking a
user's Telegram — on the Users page, the Sender and Supervisor pages or the
lookup admin — moves every Sender, Supervisor and Operator row linked to that
user to the new chat in the same transaction (unlinking leaves them on the
`pending:` placeholder); the audit row lists them
(`intake_identities_followed`). A chat that another person's Intake identity,
or a compatibility identity with no user, answers to is `intake_chat_in_use`
(409) with nothing written. So a phone change is one relink on the Users page.

**The Platform User is the only writable source** (2026-10-17). `POST
.../operators` takes `{user_id}` only — an active, undeleted user
(`validation_error` otherwise) — and the row copies that user's
`users.telegram_chat_id` under the lock on the user row. A user with no chat is
`intake_operator_user_unlinked` (409): link it on the Users page first; this
endpoint never links one. A chat another identity still answers to is
`intake_chat_in_use` (409); a user who already has a row is
`intake_operator_exists` (422). `PATCH .../operators/{id}` takes `{is_active}`
only. A `telegram_id` on either is a `validation_error` (prohibited by name):
no Operator endpoint writes a chat, and a drifted row is repaired by relinking
the user. Putting a drifted row back on the rota is `telegram_conflict` (409).
An Operator row carries `telegram_id` — the mirror, `null` for the `pending:`
placeholder — and `telegram_state`: `linked`, `unlinked` (the user has no
chat) or `drifted` (the row's chat is not its user's, so the bot does not
answer it).

**One Sender page.** Senders are written only through
`/api/platform/intake/senders` («المرسلون», `/senders`); the older
`/api/platform/admin/intake/senders` routes are gone and the old page address
redirects. A Classification Supervisor added on the Classification page names
a Platform User (`user_id`); one without is `supervisor_requires_user` (422).

Changing where your OWN Supervisor, Sender or Operator identity acts — its
Classification(s) or branches — or linking or adding yourself to a record
answers `cannot_self` (422) with nothing written, whatever keys you hold, on
these pages and on the classification page's Operator attach / detach and
«add supervisor» alike. The one exception: an administrator (by role)
changing their own Operator's Classifications, as before. A `%` or `_` in a selector's `search`
is a literal character.

## The Intake bot's status — `/api/platform/admin/telegram/bots/{bot}/maintenance`

`GET` → `{maintenance: {bot, enabled, runtime_enabled, server_enforced,
changed_at, changed_by}}` — `enabled` is what the bot does now (the webhook's
own decision), `runtime_enabled` the switch on «إعدادات البوت»,
`server_enforced` whether the server's variables force maintenance (never
which variable, or its value). `PUT {enabled: boolean}` (fresh 2FA) answers the
same with `changed` (false when it was already so; nothing is written or
audited then). Only `starlink-intake` (`not_found` otherwise); an actor who is
not an active administrator is `forbidden`; `enabled` that is not a boolean is
`validation_error`. Turning it off never lifts `server_enforced`, and the
page offers no restart while `server_enforced` is true.

## Announcements — `/api/platform/admin/intake/announcements/*`

Every route is in the admin group, and every write is behind `2fa.fresh:15`.
An announcement is content plus a saved audience; each send is a run (owner,
2026-10-16).

**The audience** is `{classification_ids: int[]|null, recipient_types:
("sender"|"supervisor"|"operator")[], user_ids: int[]}`. `classification_ids`
null means every Classification the sender may address. The audience is the
union of:

- the identity kinds chosen inside those Classifications — active rows whose
  account, if any, is not disabled; Operators by their assigned
  Classifications;
- live Platform Users named one by one, at most 200.

The union is deduplicated by chat and each person is counted once.
`AnnouncementAudienceResolver` decides it, on every preview, save and send,
from the actor's own account scope:

- a Classification outside that scope, or — for a limited scope — a named
  person holding no Intake identity inside it, is `audience_outside_scope`
  (403), never narrowed;
- an unreadable audience is `invalid_audience` (422);
- a missing audience on create, or on an announcement saved before
  audiences, means every active Sender.

A recipient whose identity is not on a chat its person holds now is kept and
counted as skipped.

| Route | Answers |
|---|---|
| `GET …/announcements` | `{items, page, last_page, total, audience_options: {classifications: [{id, name, is_active}]}}` — the Classifications the builder may offer this person |
| `POST …/announcements/audience-preview` `{audience}` | `{preview: {total, by_type: {sender?, supervisor?, operator?, user?}, skipped}}` — counts only: no name, chat or account. A read, not behind fresh 2FA |
| `GET …/announcements/eligible-users?search=` | `{users: [{id, name, email}], total}` — live, linked accounts matching 2–120 characters, at most 25; for a limited scope only people holding an Intake identity inside it |
| `POST …/announcements` `{text, audience?}` | 201 `{announcement}`. `invalid_announcement_text` (422) for an empty text or one over 4,000 characters |
| `PATCH …/announcements/{id}` `{text?, audience?}` | `{announcement}`. Runs already made keep the text and audience they sent |
| `POST …/announcements/{id}/test` | 200 `{run}`: a run of one, to the actor's own linked chat (skipped if they have none), sent within the request — finished when it answers |
| `POST …/announcements/{id}/runs` | 201 `{run}`: send, or send again, to the saved audience as it resolves now; the run is queued. `run_in_progress` (409) while a send of it is still running; `audience_empty` (422) when nobody is in it |
| `GET …/announcements/{id}/runs` | `{announcement, runs}`, newest first |
| `GET …/announcements/{id}/deliveries?run_id=&problems_only=` | `{announcement, run, items, page, last_page, total}` for one run (the latest when none is named), 100 a page; `problems_only` keeps the failed and skipped. `not_found` (404) when there is no run. Each item is `{id, run_id, recipient_type: sender\|supervisor\|operator\|user\|admin_user, recipient_id, status: pending\|sent\|failed\|skipped, error_code, attempted_at}` — never the recipient's chat or Telegram's own error text; `error_code` is `no_telegram_chat`, `run_abandoned`, `application_exception` or Telegram's numeric code |

An `announcement` is `{id, created_by_user_id, created_by_name, text,
audience, named_users: [{id, name}], runs_count, last_send: run|null,
created_at}`. `named_users` carries names only, so the builder can show who
was named.

A `run` is `{id, kind: test|send, status: sending|sent|partial_failed|failed,
started_by_name, recipient_count, sent_count, failed_count, skipped_count,
started_at, finished_at}`.

A run is processed by `SendIntakeAnnouncementJob`. It sends the text it was
started with, even if the announcement is edited before the run is
processed. One recipient's failure, an exception included, is that
recipient's `failed` delivery and never strands the run. A send run with no
delivery attempted for 15 minutes is not in progress: the next send closes it
(what it still owed is `failed`, `run_abandoned`, unsent) and starts, so a
killed or lost job cannot block an announcement for ever. A job queued before runs existed sends the announcement's latest
send run. A delivery is unique per (run, recipient), so a person can be sent
an announcement again, but never twice in one run.

### New Activation requester acknowledgement (2026-11-18)

`my-entities` and the compatibility `my-entity` response include
`activation_notice: {version, text, accept_label, cancel_label}` from the shared
server notice. The approved version is `2026-11-18-v1`. The web review renders
`text` verbatim; acceptance applies to that review only, not future requests.

`POST /api/platform/intake/my-requests` requires `activation_notice_version` equal
to the current version when `type=new_activation`; missing/stale values return
422 validation errors before any submission. The field is prohibited for other
types. Preview/catalog reads do not require acknowledgement. Existing filed
requests are not re-evaluated, and normal identity/scope/permission decisions are
unchanged. A current version records acknowledgement, not permission to bypass
any other business or authorization rule.

The server-created internal `payload.activation_notice_consent` records version,
UTC acceptance time, the resolved submitting user ID, and source. A caller cannot
supply the receipt or substitute its actor/time through the request contract.
Legacy Telegram submissions retain a null user ID when no platform user resolves,
with the existing sender chat attribution unchanged. Public request cards do not
interpolate this internal key; the warning is only a requester confirmation, not
an announcement or supplier/supervisor message.

The version maps to immutable approved copy. Any future visible-text or terms
change must bump `NewActivationNotice::VERSION`; reusing a version for changed
copy would incorrectly accept a stale screen and make historical receipts
ambiguous. The receipt stores the version, not a text snapshot.
