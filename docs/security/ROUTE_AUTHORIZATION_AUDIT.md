# Route authorization audit

**Scope:** all `api/` routes, production surface (Excel Lab unmounted). The
count is pinned by `RouteAuthorizationClassificationTest::PRODUCTION_API_ROUTES`;
every route carries an authorization decision. Open items are under *Findings*
and *What this audit does not yet cover*.

---

## Why this document exists

A sender was found holding the الأجهزة المقترنة card in production. The card was
the visible half. The whole of it:

```
GET    /api/platform/extension-tokens        auth + verified    no authorization
POST   /api/platform/pairing                 auth + fresh 2FA   no authorization
DELETE /api/platform/extension-tokens/{id}   auth + fresh 2FA   no authorization
```

No middleware, and nothing in `ExtensionTokensController` or `PairingController`
either. `POST /pairing` mints a future bearer-token grant — its own route comment
says so — and a sender could call it.

The test suite was green throughout, and that is the part worth understanding.
`RouteAuthorizationMatrixTest` asserted five things: state-changing routes are
authenticated, no unclassified public route exists, destructive routes require
fresh two-factor, import and export routes are authenticated, Smart Import writes
sit behind fresh two-factor. Every one of those is **authentication or session
freshness**. Not one is authorization.

So an authenticated, fresh-2FA-gated, entirely unguarded endpoint was
indistinguishable from a correct one. The file was named the route
*authorization* matrix while it did that. It is now
`RouteAuthenticationAndFreshnessMatrixTest`, which is what it always asserted.

> **The standing rule: authenticated does not mean authorized.**
> Every route must have an authorization decision, and the decision must be
> visible to a test. A route where nobody decided is a defect regardless of how
> many other checks it passes.

---

## Where the production routes stand

| Guard | Routes | How it is enforced |
| --- | ---: | --- |
| `EnsureAdmin` middleware | 92 | Declared on the route |
| `EnsurePermission` middleware | 3 | Declared on the route |
| Classified in the registry, authenticated | 197 | Declared in `RouteAuthorizationClassificationTest::CLASSIFIED` |
| Classified `public-or-secret` | 11 | Webhooks, login, invitations, pairing exchange |

These add up to 303, the pinned count (recounted 2026-11-14 from `route:list`
and `CLASSIFIED`; the last additions are #99's agent completion and the
account edit form's three plan-change routes, below).
The figures come from the same two sources the suite reads — the middleware on
the route table and the entries in `CLASSIFIED` — so a route cannot be
described here without being one of them. Recount from those two sources when
the surface changes; a table whose rows do not add up to the pinned count is describing
routes nobody can name.

The API surface grew from 277 to 285 for dynamic plan management. Seven
`/api/accounts/commercial-plans...` routes check the existing explicit
`starlink-plans.manage` permission in `CommercialPlanAdminController`; every
write also requires fresh two-factor authentication. One
`/api/starlink/operations/provider-products/catalog-capture` route checks the
existing `starlink-operations.use` permission through `OperationsAuthorizer`.
It records only catalog details from the extension's existing read response;
it does not add a provider-write ability.

`POST /api/accounts/provider-products/{product}/classification` is protected by
fresh 2FA at the route and the existing `starlink-plans.manage` permission in
`CommercialPlanAdminController` and `ProviderProductClassificationService`.
The same route classification is registered as `permission`; it changes only
the reviewed catalog class and cannot itself grant a provider write.

The 287th route, `GET /api/platform/intake/commercial-plans/{direction}`, is
classified `identity`. It resolves the authenticated sender's existing
identity before returning the customer-safe published offers; it accepts no
branch, account or provider identifier from the caller.

The surface grew from 287 to 293 for data-block plans (2026-10-30). Six routes —
`POST /api/accounts/commercial-plans/{plan}/block-rules`,
`DELETE /api/accounts/commercial-plan-block-rules/{rule}`,
`POST /api/accounts/commercial-plans/{plan}/configurations`,
`PATCH /api/accounts/commercial-plan-configurations/{configuration}`,
`POST /api/accounts/commercial-plans/{plan}/block-prices` and
`POST /api/accounts/commercial-plan-configurations/{configuration}/prices` —
are classified `permission`: every one is behind fresh two-factor
authentication, and `PlanConfigurationService` / `ConfigurationPriceService`
check the existing explicit-only `starlink-plans.manage` before anything else,
auditing the denial by the success action's name. They write LEVANT's own
catalogue and prices only; none reaches the provider.

Nothing is unaccounted for. `RouteAuthorizationClassificationTest` fails if a
route is added without a classification, if a classified route disappears, or if
a **state-changing** route is classified as resting on the session alone — which
is the exact shape `POST /pairing` had.

### Categories, and what each one promises

| Category | Meaning |
| --- | --- |
| `permission` | The controller consults `PlatformPermissionService` before acting |
| `scope` | Rows are filtered by `AccountScopeResolver` or an assignment-derived scope |
| `identity` | Derived server-side from the caller's sender or supervisor identity; no hierarchy parameter to forge |
| `own-resource` | The caller's own record, and only ever theirs |
| `session` | Authentication is genuinely the whole decision — read-only catalogues, your own workspace |
| `public-or-secret` | Deliberately reachable without a session |

**There is no `review` category, and there was.** The argument for it was that a
route whose authorization has not been verified is honest data. It is — but
honest data that ships green in `main` reads as "reviewed" to everybody who was
not in the conversation where it was written, which is the same failure as a
route authorization matrix that never checked authorization.

"We have not decided" belongs in this document, which has no green to borrow.
In the registry a route either has a decision or the suite fails.

---

## Activation data-entry queue

```
GET  /api/accounts/activation-data-entry
POST /api/accounts/activation-data-entry/{id}/complete
```

Both classified `permission`, both on `accounts.activation-data-entry.manage`,
which is `EXPLICIT_ONLY` — no role confers it, including `admin`. The decision is
`ActivationDataEntryService::mayEnterData()` against a re-read user row, so the
controller's check is an early refusal and never the authority. The Telegram
handler for the same workflow asks that same method: one permission, two
surfaces, one answer.

The POST is «مكتمل» and is the page's only write. It sits inside the module's
`2fa.fresh:15` group with the other writes — freshness is about the age of the
session and decides nothing about who may close an item.

What it writes is the whole point of recording it here: the work item's
`status`, `completed_at` and `completed_by_user_id`, and **nothing else**. No
account column, so no `service_status`, no allocation or availability column, no
activation job and no request. There are no provider details to write — the
caller supplies none — and `apply()` remains the only path that writes them,
through `ProviderDetailsWriter`. Completion is idempotent under a
`lockForUpdate()` read: a second click answers `already_completed` and does not
re-stamp the timestamp or re-attribute the actor.

## Bulk account import

```
POST /api/accounts/smart-imports/preview        auth + verified + fresh 2FA
GET  /api/accounts/smart-imports/{ref}          auth + verified
GET  /api/accounts/smart-imports/{ref}/rows     auth + verified
POST /api/accounts/smart-imports/{ref}/apply    auth + verified + fresh 2FA
```

All four are classified `permission`, and there is now exactly one door. Two
others were removed:

* **Excel account sync** — five bearer-token routes under
  `/api/accounts/excel-account-sync/*`, whose only client was VBA inside the
  workbook. The credential, the ability, the preview tokens and the VBA went
  together; nothing else called them.
* **Web Excel import** — four session routes under
  `/api/accounts/web-excel-imports/*`, a second upload → review → confirm
  product with its own planner. Its reader became an input format for this one.

Removing them removed a whole authorization surface. Bulk import is reachable
only with a session and a second factor, and no route treats a *file* as the
authenticated party.

One bearer-token write into account data has since come back, deliberately and
much smaller — see **Workbook row sync** below. It is not a bulk import: it
cannot create an account, cannot touch hierarchy, and cannot write any field
Activation V2 owns.

## Workbook reference data

```
POST /api/accounts/reference-data/preview   token.ability:module.accounts.excel.sync
POST /api/accounts/reference-data/apply     + throttle:20,1
```

Both classified `scope`.

Data Entry receives rows naming branches that do not exist yet — ordinary
business additions, arriving constantly — and the row sync refuses such a row
until somebody types the same three names into the website by hand. These two
routes remove that, without letting a sync create master data on sight: a typo
like `شركة الشمأل` must not become a permanent Classification that accounts are
then filed under. Preview says what is missing and **writes nothing**; a human
reads the names and confirms; apply creates exactly what the preview listed.

**The ability is the workbook's; the authority is the person's.** These sit on
the same `module.accounts.excel.sync` ability as the row sync because it is the
same workbook holding the same token. They do NOT inherit its authority:
`ReferenceDataPlanner` checks a master-data creation permission on the user
behind the token, per level. "May sync accounts" is not "may invent the branches
accounts are filed under", and no token ability was widened to build this.

**The permission is `master-data.reference-data.create`, and it is deliberately
new.** A pre-push audit measured what the intended operator actually holds: the
Excel token is issued to a named person by
`accounts:issue-excel-sync-token`, that person is an `employee`, and an
`employee` holds NONE of `master-data.classifications.manage`,
`…entities.manage`, `…distribution-places.manage` or either
`.own-classification` variant — those are seeded to `admin` and
`classification_supervisor`, and the classifications key is EXPLICIT_ONLY. The
preview answered `permission_denied` at every level and apply refused every
time; the feature could not be used by the only people it was built for.

Granting an existing `…manage` key would have fixed it and given away far too
much: each carries create AND update AND deactivate for its level, plus the
master-data administration pages. Letting somebody rename or retire every branch
so they can ADD one is an over-grant that stays invisible until it is used.

So the new key means exactly the four acts this workflow performs — create a
Classification, create an Entity, create a Distribution Place, link a Place to an
Entity — and is consulted nowhere else. `MasterDataService::update()`,
`setActive()` and `resolvePending()` still demand the full manage key, and
`EntityPlaceAssignmentService` treats a holder as NON-global, so they cannot link
a Place across Classifications. It is EXPLICIT_ONLY: no role confers it, and an
administrator grants it per person with
`php artisan platform:grant-explicit-permission <email> master-data.reference-data.create`.

The broader `…manage` keys are still accepted, so an administrator who already
had them keeps working unchanged.

Creation goes through `MasterDataService` and `EntityPlaceAssignmentService` —
the same services the admin pages use — so every object is created with the same
validation, the same public-code issuance and the same audit rows
(`master-data.classification.created`, `.entity.created`,
`.distribution_place.created`, and the assignment's own). One Apply is one
transaction. A duplicate-key race with another operator's Apply resolves to the
existing object rather than failing or duplicating.

A Distribution Place that already exists in the classification but is not linked
to the named entity produces an ASSIGN action against
`entity_distribution_place_assignments` — never a second place with the same
name. `distribution_places.entity_id` is origin, never current ownership.

## Workbook row sync

```
POST /api/accounts/excel-sync/rows   token.ability:module.accounts.excel.sync
                                     + throttle:20,1
```

Classified `scope`. This is the one route in the module authenticated by a
Sanctum token rather than a session, and it exists because the alternative was
worse: the operator's requirement is that selecting rows in the workbook and
pressing one button synchronises them, and a workbook cannot hold a browser
session with a second factor refreshed inside fifteen minutes. Making the
ordinary account routes bearer-callable so it could would have weakened the
estate's entire write surface for one client. This is the opposite trade — a
single endpoint, one ability, and nothing else reachable with it.

What bounds the blast radius of a stolen workbook token:

- **One ability.** `module.accounts.excel.sync` reaches this route and no other.
  Every other account, master-data, activation, export and admin route is
  session + 2FA, so the token is refused by all of them. `ExcelAccountSyncTest`
  asserts that against four of them by name.
- **It acts as a person.** The token belongs to a user, and every row is
  re-checked with `AccountScopeResolver` exactly as
  `UnifiedAccountService::assertInScope()` does. A token never reaches a row the
  person it was issued to cannot see.
- **A closed field allow-list — of the whole workbook, not a subset.**
  `ExcelAccountSyncService::WRITABLE` plus `HIERARCHY_FIELDS` name every mapped
  column of the nineteen-column contract, because for the Data Entry workflow
  the selected row **is** the authoritative record for the account it names.
  This corrected an earlier, narrower list that treated the workbook as a
  twelve-field patch client — the wrong product assumption, and one that made
  the workbook silently ignore the serial, the service status and the hierarchy
  an operator had typed. What stays out is unchanged and is not a subset
  judgement: `account_number` is the selector, `device_type` is derived from its
  grammar, `row_color` is no longer written by anybody (2026-11-14), and the retired
  allocation columns (`allocation_status`, `allocation_order`,
  `inventory_service_status`, `availability_status`) are refused exactly as
  Smart Import refuses them — no file column moves activation machinery.
- **Widening the contract did not widen the authority.** Every newly writable
  field is written through the canonical service that owns it, so this endpoint
  states an intent and the domain decides:
  `service_status` through `ServiceStatusTransitionService::applyLocked()` under
  the row lock (so `جاهز للتفعيل` from a cell is real claimable inventory or a
  named refusal, never a status word over lying stock); the three hierarchy
  names through `HierarchyResolutionService`, the same resolver Smart Import
  uses; the serial and the KIT/UT/ACC trio through
  `AccountRowDiff::fieldsFor()` and the guarded UNIQUE indexes; fields a running
  activation owns through `ActivationOwnedAccountFields`: while a job is running
  on the account, a row that would change one of them is refused whole as
  `activation_in_progress`, never half-applied or silently raced. `notes` still requires
  `starlink-accounts.notes.update`, and **moving** an account between branches
  additionally requires the `EXPLICIT_ONLY` import authority — the ability alone
  is not a cheaper route to it.
- **It never creates master data.** This is the one place the boundary is
  deliberately narrower than Smart Import, which would plan a creation for an
  unknown name. A workbook token is the weakest credential that reaches account
  data, and a cell typo must not mint an access-control boundary: an unresolved
  name fails the row as `hierarchy_not_found`.
- **Update only.** An unknown account number is reported, never created — a
  manual create needs authority and a hierarchy decision this boundary cannot
  express.
- **Per-row atomic.** Every row runs in its own transaction and every refusal is
  *thrown*, so a refusal discovered after the ordinary columns were written — a
  pool rule, an identifier the index caught — takes the whole row back with it.
  A failed row never half-overwrites an account, and its neighbours in the same
  batch still commit.
- **Administratively controlled.** `php artisan accounts:issue-excel-sync-token`
  issues it with an expiry and `--revoke` withdraws it; disabling the user
  revokes it like any other token. The value lives in Windows Credential
  Manager on the operator's machine, never in a cell, a workbook setting or VBA
  source.

- **Identifier ownership is enforced.** A row claiming a `serial_number`,
  `kit_number`, `ut_number` or `acc_number` that a *different* account already
  holds is refused as `account_identifier_conflict` — the same rule and the same
  code Smart Import applies, checked inside the row's own transaction against the
  locked account, so the narrow endpoint is not a cheaper way around the bulk
  path's protection. The serial joined that list when the workbook became
  authoritative for it; it carries a UNIQUE index of its own besides.

Every row is validated, authorised and audited server-side and returns its own
result. There is no client-side preview: the validation did not move to the
workbook, only the extra round trip went away.

### Bearer-only, and why the middleware says `strict`

`RequireTokenAbility` has two accept paths: a real bearer token, and an
already-resolved user it asks `tokenCan()`. The second exists for
`Sanctum::actingAs()` and is harmless on the Starlink module, whose routes only
ever see bearer tokens.

It is not harmless here. A cookie-session request authenticated through
Sanctum's stateful guard is *also* an already-resolved user, and the
`TransientToken` it carries answers `can()` **true for every ability** — so any
signed-in employee would have passed a gate meant for a workbook, on the one
account route that deliberately carries no fresh-2FA requirement. That was
verified, not assumed: the session reached the endpoint and got `200`.

The route therefore asks for `token.ability:<ability>,strict`, which skips the
resolved-user branch entirely: no bearer token, no entry, whoever you are.
`ExcelSyncTokenBoundaryTest` proves the whole boundary with **real** tokens
(`createToken()->plainTextToken` in an `Authorization` header) rather than
`Sanctum::actingAs()`, which cannot see this class of hole at all — it would
pass every case.

### The identifier race, and how it was closed

`kit_number`, `ut_number` and `acc_number` once had **no unique index**, which
left the ownership check application-level: two syncs of two *different*
accounts claiming one KIT lock different rows and could both pass it. That is
now closed at the database by the guarded UNIQUE indexes in
`2026_08_24_000001_add_unique_secondary_identifiers_to_starlink_accounts`, and
the service treats a `UniqueConstraintViolationException` as the same
`account_identifier_conflict` the check would have returned — because the
outcome is identical and a 500 tells the operator nothing.
`MySqlExcelSyncConcurrencyTest` pins what the row lock guarantees on top: two
syncs of one account serialise and neither write is lost, and a claim on an
identifier a concurrent sync is keeping is refused.

The route middleware is authentication and freshness. The authorization is
`SmartImportScope`, resolved from the database on **every** leg — preview, each
read, the pre-dispatch check, and again inside the queued apply:

- one of `starlink-accounts.import`, `.import.insert`, `.import.upsert`, and the
  mode requested must be the one that key carries. Permission to add rows is not
  permission to change the ones already there.
- creating hierarchy needs the master-data permission for that level. An actor
  who may import but not create gets those rows blocked as
  `requires_admin_hierarchy_creation`, never a silently shorter list.
- a scoped supervisor is confined to the classification its own assignment
  resolves to, never one the file names.

The two reads carry a second decision the middleware cannot make: they resolve
through the batch's `actor_user_id`. A preview is one person's reading of the
estate and the confirmation they are about to make; another user's reference
returns the same 404 as one that never existed, so a response cannot confirm a
reference exists. The apply refuses somebody else's preview **even for an
admin** — it was resolved against that actor's scope.

Apply is gated by `2fa.fresh:15` and re-checks everything after dispatch.
Reviewing five thousand rows can take longer than the freshness window, and the
click that commits is the right place to ask; the *worker* then re-reads the
actor, the scope, the mode and the file's hash, because the queue is not a
place where a decision can be trusted to have been made.

## The unified extension's operations bridge

The billing reservation and report routes, direct sync, the Starlink operations
log, the LEVANT panel and the plan-change execution claim, all on
`/api/starlink/*`, all bearer-token only.

| Route | Name | Classification |
| --- | --- | --- |
| `POST /billing-account/reservations` | `starlink.api.billing.reserve` | `permission` |
| `POST /billing-account/reservations/{id}/commit` | `starlink.api.billing.commit` | `permission` |
| `DELETE /billing-account/reservations/{id}` | `starlink.api.billing.release` | `permission` |
| `POST /operations/report` | `starlink.api.operations.report` | `permission` |
| `POST /operations/provider-sync` | `starlink.api.operations.provider-sync` | `permission` |
| `POST /operations/events` | `starlink.api.operations.events` | `permission` |
| `POST /operations/account-context` | `starlink.api.operations.account-context` | `permission` |
| `POST /operations/plan-change/executions` | `starlink.api.operations.plan-change.claim` | `permission` |
| `POST /operations/plan-change/executions/{uuid}/result` | `starlink.api.operations.plan-change.report` | `own-resource` |
| `GET /operations/capabilities` | `starlink.api.operations.capabilities` | `own-resource` |
| `GET /intake/requests` | `starlink.api.intake.requests.index` | `own-resource` |
| `GET /intake/requests/{id}` | `starlink.api.intake.requests.show` | `own-resource` |
| `POST /intake/requests/{id}/claim` | `starlink.api.intake.requests.claim` | `identity` |
| `POST /intake/requests/{id}/supplier-handoff` | `starlink.api.intake.requests.supplier-handoff` | `identity` |
| `POST /intake/requests/{id}/supplier-handoff/withdraw` | `starlink.api.intake.requests.supplier-handoff.withdraw` | `identity` |
| `POST /intake/requests/{id}/convert` | `starlink.api.intake.requests.convert` | `identity` |
| `POST /intake/requests/{id}/complete` | `starlink.api.intake.requests.complete` | `identity` |

The two `intake/requests` reads are the Hermes agent bridge (Phase 1). The
`module.starlink.intake.read` token ability is the device gate; the decision is
the operator identity behind the token, resolved by
`OperatorHierarchyScopeResolver` and scoped by
`RequestCenterService::assignedWorkQuery()` — its own and claimable work, the
same query the web assigned view uses, org-wide when the operator has
`operates_all_classifications`. A non-operator is `403 permission_denied`. Both
routes share that one query (the `show` route adds only `->whereKey($id)`, with
no `operatorCanManage`/admin shortcut), so reads only; "not found" and "outside
scope" answer alike.

The `claim` route is the Hermes agent WRITE path (Phase 2, first increment),
behind the SEPARATE `module.starlink.intake.operate` ability so a read token can
never mutate a request. It resolves the operator the same way and delegates to
the same `RequestClaimService` the web claim route uses, which takes the row
lock and decides first-claim-wins on the live Classification
(`operatorCanManage`), writes the audit row and settles the offer cards — hence
the same `identity` decision class as the web route. It is NOT identical in its
middleware: the web claim carries `2fa.fresh:15` and a cookie session, which an
agent has neither of. The compensating controls are a separate dormant write
ability (minted only by the audited provisioning command), and a
non-interactive, **non-admin** service identity — the controller refuses an
admin user (`403 permission_denied`) so the `operatorCanManage` is_admin
shortcut is never reached, and `intake:verify-identities` errors on an admin
org-wide operator. A non-operator is `403 permission_denied`; a taken request
`409 request_already_claimed`; a non-actionable one `409 request_not_claimable`;
a missing/out-of-scope/foreign id `404 request_not_found`, so those cannot be
told apart (the `409`s do reveal an in-scope id exists, as the web claim does).

The `supplier-handoff` and `supplier-handoff/withdraw` routes are the Phase 2
escalation and its reversal, on the SAME operate ability and the same two gates
(ability + operator identity, admin refused). Both delegate whole to
`SupplierHandoffService` (`create`/`withdraw`) — the same service the web «إحالة
للمورد» uses — which decides under the request's row lock that it is the
request's own operator, actionable at the revision read, not already with the
supplier; hence the same `identity` class as the web handoff routes
(`platform.api.requests.supplier-handoff.store`/`.withdraw`). Neither writes on
the customer's Starlink line nor completes the request — escalation routes it to
the supplier, withdrawal returns it. The agent surface takes `payment_due` only
(no free text to the supplier's Telegram group). A non-owner/out-of-scope id is
`404 request_not_found`, a stale revision `409 stale_action`, an unconfigured
destination `409 supplier_destination_missing`, other state conflicts
`409 state_conflict`, and any non-`payment_due` reason `422 validation_error`.
A controller-level denial (not an operator, or an admin identity) is refused
`403 permission_denied` AND audited `intake.agent.denied` (`channel = agent`).

The `convert` route is the Phase 2 conversion, same operate ability and gates.
It delegates whole to `RequestConversionService::convert` (the Operator bot's
«تحويل الطلب» service), which decides under the row lock and — by
`ConversionResult`'s contract — ALWAYS raises the Classification Supervisor's
approval card, so a conversion never takes effect on the agent's word alone;
hence `identity`. Restricted to the non-plan-change targets (a plan-change
conversion needs a catalog package/preview, refused `422`). No Starlink write
and no completion.

The `complete` route is the Phase 2 completion, same operate ability and gates.
It delegates the commit to `RequestCompletionService::complete` under the row
lock, but adds the gate the web path lacks: the agent may mark a request `done`
ONLY on verified execution evidence (today a verified `IntakePlanChangeExecution`
at the request's current revision), never on its own assertion; `not_done` is
always allowed. Hence `identity`. A foreign/out-of-scope id collapses to
`404 request_not_found`; a missing verified execution is
`409 completion_evidence_required`; a non-plan-change `done` is
`409 completion_evidence_unavailable`.

The remaining write (`execute`, the Starlink write itself) is the extension +
Hermes worker on the separate `module.starlink.operations` ability, not this one.
The operate ability ships dormant — pairing never mints it.

### Two gates, and why the ability is not the decision

Every write here carries
`token.ability:module.starlink.operations,strict`. **That is the device gate
only.** A Sanctum ability says what a paired browser may attempt; it says
nothing about who is holding it. So each route additionally puts the person
through `starlink-operations.use` (`OperationsAuthorizer::mayOperate()`) — a
role-grantable key seeded to `admin` and `employee`, deliberately withheld from
`classification_supervisor` and `sender`, and structurally impossible for
`billing`, which `deniedToBilling()` refuses the whole account domain.

**The permission is the whole account decision** (owner, 2026-09-26; the
Extension rule). A holder operates EVERY Starlink account through the
Extension, so these routes are classified `permission`, not `scope`:
`OperationsAuthorizer::mayOperateAccount()` does not consult
`AccountScopeResolver`, and a generic scope never rescues a missing permission.
The website scope is untouched by it. What the caller is TOLD about another
account — a conflicting one's number, a target's previous values — is still
their generic visibility (`OperationsAuthorizer::canSee()`), and a billing
reservation handle answers only its taker.

### `,strict` is load-bearing here

These routes **write**. Without `strict`, `RequireTokenAbility`'s acting-as
branch accepts an already-resolved user, and a cookie-session request carries a
`TransientToken` that answers `can()` true for every ability — so a signed-in
employee would pass a gate meant for a paired extension, on routes that
deliberately have no fresh-2FA middleware because a browser extension cannot
satisfy one. Same reasoning as the workbook row-sync boundary above.

### A new ability, not a widened one

`module.starlink.code.request` was not extended to cover operations. Every
extension in the field holds a code-only token, and reinterpreting those would
hand a new authority to devices nobody re-authorised. A legacy token gets
`token_legacy` (403) on the five operations writes and keeps working for codes.

### Why `capabilities` is gated on the *code* ability

Deliberately the weaker gate, because a legacy token is exactly the caller that
needs the answer. It returns whether this token carries operations, whether its
owner is eligible, and whether re-pairing would help — no account data, no
counts, and never the token value (asserted). Classified `own-resource`: it
reports on the caller and nothing else.

### Which account a reservation is for

`billing.reserve` names the account by the signed-in company login
(`BillingTargetResolver`) and reserves for it under the Extension rule; only an
account LEVANT does not have is `account_not_matched`. The device identifiers
are validation checked across the whole estate (`device_registered_elsewhere`,
naming nothing), so a dish held by an account the employee cannot see still
stops the mailbox. A request with no alias evidence keeps the older device
lookup, estate-wide like every operations lookup.

### What the client may never say

- **No `billing_account` parameter**, on any route. `ReserveBillingAccountRequest`
  *refuses* the key rather than ignoring it, because an ignored parameter reads
  to the next maintainer like an accepted one. The server picks the mailbox; a
  browser can see one account, never the seventy-five sharing its mailbox.
- **No destination on the relay.** `chat_id`, `thread_id`, `bot_token` and
  `destination` are refused the same way. A caller able to name a chat could post
  company operations into any chat the bot can reach.

### Direct sync (`operations/provider-sync`)

Same device gate and limiter as the rest of the group. The decision is taken in
`ProviderSyncService`, through `ProviderSyncAccess` (`OperationsSyncAccess`,
which is `OperationsAuthorizer`):

1. `mayOperate()` — `starlink-operations.use` — before anything is recorded; a
   refusal is `forbidden` (403) with no run row.
2. The account the company login names may be written by any holder — the
   Extension rule, `mayOperateAccount()`. The seam still answers
   `account_not_found` (run outcome `account_outside_access`) for an
   implementation that narrows it; `OperationsSyncAccess` never does.
3. Reconciliation itself runs over the WHOLE estate, deliberately: a serial
   held by an account the employee cannot see must still refuse the write. The
   other account in a conflict is counted, and named only if `canSee()` — the
   generic scope — holds for it; the target's previous values are shown on the
   same condition.

The Request refuses any server-derived key (`account_number`, `device_type`,
`service_status`, `financial_value_amount`, hierarchy ids, allocation fields,
`billing_account`, …) at any depth, with `validation_error` naming it.

### Operation events (`operations/events`)

One Starlink operation — performed through an Extension button, or observed on
Starlink's own page while the employee used it — recorded for «سجل عمليات
Starlink». `ExtensionOperationEventService` puts the person through
`mayOperate()` (`forbidden`, 403, nothing recorded) and records them as the
PERFORMER; nobody else can be named. The account is derived server-side, from
the company login and then the device, across the estate like every operations
lookup, and an event that matches no account is still recorded with the
identifiers the Extension read. The reply is the event id and nothing about the
match.

`ReportOperationEventRequest` refuses `starlink_account_id`, `account_number`,
`account_name`, `performed_by*`, `observed_by*`, `user_id` and `occurred_at`,
and the two `external_*` operations and the `provider_sync` source — those are
the server's alone, recorded by a live sync. `details` and `device` are closed
objects (`array:` with their keys), so a provider response cannot ride in under
an unknown key. An event id already used by another person or for another
operation is `operation_event_reused` (409); the same event again is a 200.

### The LEVANT panel (`operations/account-context`)

Which LEVANT account the Starlink page the employee is on is about, for the
Extension's panel. A POST because the evidence is a body; it READS — nothing
is reserved, synced, recorded or created, and no audit row is written.

- **Device gate, then person:** the operations ability (`,strict`), then
  `mayOperate()` — `forbidden` (403) without `starlink-operations.use`.
- **The account is the resolver's, never the page's.**
  `OperationsAccountContextRequest` requires the signed-in company logins
  (`alias_evidence`, possibly empty) and refuses `account_number`,
  `starlink_account_id`, `billing_account`, `service_status` and the other
  server-derived keys with `validation_error` naming the key. Resolution is
  `BillingTargetResolver` — the same as a reservation — and so is every
  refusal (`UnresolvedOperationsTarget`): `alias_missing` 422,
  `alias_ambiguous` / `device_registered_elsewhere` / `identity_conflict` 409,
  `account_not_matched` 404, none naming another account. The device is
  checked across the estate, so a forged serial cannot move the answer to
  another account; it can only refuse it.
- **Operating is not being told.** The account number — the one the login
  already names — is returned to anybody who may operate it. What LEVANT holds
  (`details`: name, `service_status`, `package`, `payment_due_date`, last clean
  live sync) needs `canSee()`, the website scope, and the restricted
  projection's fields only for a Sender or Supervisor; `details.financial`
  (status, value, billing mailbox) also needs the effective
  `starlink-accounts.sensitive-fields.view` on the full projection. No
  hierarchy names, notes or `ameen_code`.
- **Not a search.** One page's evidence in, at most one account out; no term,
  no list, no paging.

### «تغيير الباقة» execution (`operations/plan-change/executions`)

The grant a Starlink plan-change write needs, taken right before it, and the
result reported after. It replaced a key in each browser's own storage, which
two tabs could both read as free — and which another browser, machine or
Operator never saw.

- **Device gate, then person:** the operations ability (`,strict`), then
  `mayOperate()` — `forbidden` (403).
- **The account is the page's evidence's**, resolved and refused exactly as
  account-context is (`BillingTargetResolver`, `UnresolvedOperationsTarget`,
  the login required). `ClaimPlanChangeExecutionRequest` refuses every
  server-derived key by name, plus `submission_id`, `execution_id`,
  `correlation_id`, `state`.
- **The request only where account-context would name it:** `canSee()` and
  the full projection, else `plan_change_not_claimable` — the same answer as
  every other refusal, so a reference cannot be probed for. The reference,
  revision and pair the client sends are expectations; the service finds the
  request by reference AND this account's number, locks it, and refuses
  unless it is still a pending, Operator-actionable `plan_change` at that
  revision, filed against this account, naming that pair, with no outcome
  staged. Then `UNIQUE (submission_id, active_slot)`: one execution holds a
  request (claimed, verified, or unknown); a second answers
  `plan_change_execution_exists` (409) with its `hold`.
- **The result is the claimant's own** (`own-resource`): the execution by its
  UUID AND `executed_by_user_id`, else `plan_change_execution_not_found`
  (404, also for somebody else's). Forward only: refused releases the
  request, verified is final, unknown is never released; anything else is
  `state_conflict`. Audited `intake.plan_change.execution_claimed` /
  `_reported` / `_denied`, and `_verified_by_sync` when a live sync under the
  execution's correlation reads the target.

### Rate limiting and audit

`throttle:starlink-operations`, per user, deliberately separate from
`starlink-code` so a burst of Execute All calls cannot starve a code fetch. The
relay audits `starlink.ops_report.sent` / `.failed` with the account, the
message length and a sha256 — never the report body, which names accounts and
financial state, and never the bot token. Direct sync audits
`accounts.provider_sync.synced` (live, clean), `.refused` (live, a finding —
`denied`) and `.shadow_evaluated`, with outcome codes and changed field NAMES —
never a value, an identifier, a name or an email.

## Provider billing — the supplier ledger

Six routes, added with the provider-billing feature. Two are the supplier's
bridge on the StarlinkHelper module (bearer token); four are the finance
workspace on the Accounts module (cookie session).

| Route | Decision |
|---|---|
| `starlink.api.provider-billing.context` | `provider-billing.capture` on the person |
| `starlink.api.provider-billing.capture` | + a `provider_billing_capturers` row for the claimed mailbox |
| `accounts.api.provider-billing.index` | `provider-billing.view` |
| `accounts.api.provider-billing.summary` | `provider-billing.view` |
| `accounts.api.provider-billing.export` | `provider-billing.view` + `throttle:6,1` |
| `accounts.api.provider-billing.correct` | `provider-billing.correct` + `2fa.fresh:15` + **the entry must be inside the caller's view scope** |
| `accounts.api.provider-billing.full-correct` | `provider-billing.correct` + **an UNRESTRICTED view scope** + `2fa.fresh:15` + the same scoped entry lookup. The second condition is the internal boundary: it is held by `finance` and `admin` and can never be satisfied by `billing`, whose scope is `limitedTo` by construction |
| `accounts.api.provider-billing.destroy` | `provider-billing.delete` + `2fa.fresh:15` + **the entry must be inside the caller's view scope** |
| `starlink.api.provider-billing.daily-summary` | `provider-billing.capture` + assigned mailbox |
| `starlink.api.provider-billing.evidence.upload` | + the date must belong to that mailbox's billing family |
| `starlink.api.provider-billing.review` | the caller's own `ProviderBillingViewScope`; an empty scope is 403, never "everything" |
| `starlink.api.provider-billing.cycle-proposal` | `entryInScopeFor()` — unknown, not-yours and already-deleted share one 404. **Writes nothing** |
| `starlink.api.provider-billing.cycle-correction` | + `provider-billing.correct` on the person, checked at the write. Re-runs the resolver server-side; a client-posted month, due date or state is impossible because no argument carries one |
| `accounts.api.provider-billing.daily` | `provider-billing.view` |
| `accounts.api.provider-billing.daily.entries` | `provider-billing.view` + **the mailbox is a filter inside `ProviderBillingViewScope`, never a way to select one** |
| `accounts.api.provider-billing.day.settle` | `provider-billing.settle-day` + `2fa.fresh:15` — **admin only; Finance holds `.correct`/`.delete` here and is still refused** |
| `accounts.api.provider-billing.day.settle.revert` | same key, same gate — a correction is the same authority in the other direction |
| `accounts.api.provider-billing.evidence.store` | `provider-billing.evidence.manage` + `2fa.fresh:15` |
| `accounts.api.provider-billing.evidence.index` | `provider-billing.view` |
| `accounts.api.provider-billing.evidence.download` | `provider-billing.view` |
| `accounts.api.provider-billing.evidence.archive` | `provider-billing.view` + `throttle:6,1` |
| `accounts.api.provider-billing.evidence.withdraw` | `provider-billing.correct` + `2fa.fresh:15` |

`provider-billing.capture` and `provider-billing.direct-capture` are still
EXPLICIT_ONLY: no role confers either, `admin` included.

**`provider-billing.correct` and `provider-billing.delete` are no longer.** The
owner made correcting a mistyped amount and removing a mistyped row ordinary
workspace actions, so both are role defaults for `billing`, `finance` and
`admin`.

**`admin` is no longer seeded `provider-billing.view`.** It was, alongside those
two, on the reasoning that an administrator holding them with no view SCOPE
would be refused every row. That reasoning still holds and the conclusion
changed: the ledger is what the company pays its supplier across every
classification at once, so it is granted to named people rather than to everyone
who happens to be an administrator. Nobody is stranded — `allows()` reads a
per-user grant BEFORE the role table — but an administrator without that grant
now holds `.correct` and `.delete` INERTLY, reaching no rows. The contracting
migration refuses to run until somebody holds the replacement authority by name;
see `2026_09_17_000003`.

That widened who may restate committed money, so the boundary moved rather than
disappeared. **Both write routes now resolve the entry inside the caller's own
`ProviderBillingViewScope`** — the same scope the ledger page is built from,
applied by the same `ProviderBillingLedger::confine()` — via
`ProviderBillingAuthorizer::entryInScopeFor()`. A supplier reaches their
assigned mailboxes and their own direct captures and nothing else.

The previous endpoint looked an entry up by bare `public_id` with no scope
filter at all. That was survivable only while the key was held by two named
internal people; as a role default it would have let any supplier restate or
remove any other supplier's payment by pasting an id. **Do not reintroduce an
unscoped lookup on these routes.**

Unknown, outside-scope and already-deleted all answer
`provider_billing_entry_not_found`. The three are collapsed deliberately: a
caller who can tell them apart can walk the id space to discover which payments
other suppliers have recorded.

### Why these are `permission` and not `scope`

`AccountScopeResolver` is deliberately not applied to any of the six, and its
absence is the kind that usually is a defect — so it is recorded here.

**On the capture side** the caller is the external Starlink supplier. They hold
no `user_scope_grants` row and would resolve to zero accounts, which would make
the feature refuse every capture. Their boundary is instead the pair
`provider-billing.capture` + an assigned billing mailbox, and the ACC they send
is resolved by exact match server-side. A matched and an unmatched ACC produce
the same response body, so the endpoint cannot be used to discover which
accounts LEVANT holds.

**On the workspace side** a billing mailbox groups about seventy-five accounts
belonging to many different classifications. A branch-scoped view of a supplier
invoice would show a fraction of a payment and total to a figure matching
nothing an accountant could reconcile. The permission is the boundary, and it is
granted to the few people whose job is the whole estate's cost.

### What the supplier's token cannot do

`module.starlink.provider_billing` is a THIRD ability, not a widening of
`module.starlink.operations`. Had the capture routes reused the operations
ability, every supplier token would also have carried the billing allocator and
the operations report relay — authority no per-request check on these two routes
would take back.

### The invoice images

Thirteen routes now, six of them about the day's evidence. Three properties
carry the security of that half:

**No client string reaches a path.** A caller names a ULID or a date; the bytes
come from a `disk_path` this server generated
(`provider-invoices/2026/09/2026-09-18/<ulid>.jpg`). Traversal is not filtered —
there is no parameter to filter, which is the only version of that defence worth
having. The uploaded filename is kept as a sanitised label for humans and is
never read back as a path.

**The disk has no public address.** `provider_invoices` declares no `url` key,
`serve => false`, and a root outside the tree the `public/storage` symlink
publishes. `Storage::url()` on a local disk does not throw — it returns a
nominal `/storage/...` string whichever way it is configured — so the guarantee
asserted in tests is the directory separation, not an exception.

**Capture is not a read authority; capture PLUS an assignment is a narrow
one.** Listing, viewing, downloading and archiving follow
`ProviderBillingAuthorizer::viewScopeFor()`: `provider-billing.view` reads every
date, and a supplier reads only the dates their active mailbox assignments bill
on (opened in fb4b84b1).

**Withdrawal is internal only.** It needs `provider-billing.correct` AND the
unrestricted `provider-billing.view` scope. `.correct` alone was the whole check
until the `billing` role — the supplier — was given `.correct` by default for
scope-bounded ledger corrections; the image was then looked up by id with no
scope, so a supplier could delete the bytes of their own day's images (listed
to them) or of another billing family's. `ProviderInvoiceEvidenceTest` now signs
in the real `billing` role for that case — the older test used an employee who
never held `.correct`, so it passed whatever the endpoint decided.

### The classification invoices

```
POST accounts/provider-billing/invoices                     generate a period
GET  accounts/provider-billing/invoices                     what the latest revision says
GET  accounts/provider-billing/invoices/{batch}/download     the ZIP
```

`provider-billing.view` with an UNRESTRICTED scope, via
`ProviderBillingAuthorizer::mayGenerateInvoices()`. No new permission key, and
that is the decision rather than an omission: generating is a REPORTING act over
rows the caller can already see. It writes only the invoice tables, never the
ledger, and every figure in the document is derivable from what the ledger page
already shows them — a separate key would be ceremony over an act that grants no
new sight.

The scope must be unrestricted for the reason full correction needs it too: one
invoice covers every classification at once, so a supplier generating one would
be handed the whole estate's cost in a file. A supplier cannot reach these at
all — `billing` does not hold `provider-billing.view`.

**Fresh 2FA on the generate leg only.** It produces a financial document; the
read and the download are the same sight the permission already grants, and
asking for a code to download what was just generated teaches people to re-enter
one without reading why.

**No split day is accepted from the client.** The month's anchor decides it. A
caller able to name a boundary could invoice days 11-15 twice by disagreeing
with the anchor, which is the whole reason the anchor exists.

**The download names no path.** The bytes come from a `zip_disk_path` this
server wrote, on a private disk with no `url` key, streamed through the
controller — so no request value ever reaches a filesystem path. A missing file
answers `410 invoice_artifact_missing` rather than 404: the revision committed,
so the archive WAS written, and "no such revision" would be the wrong thing to
say.

**Contention answers 409, never 500.** Two people generating one month is
ordinary; the loser waits on a named lock and a ten-second timeout is
`invoice_month_lock_timeout`, a retryable condition. An operator told "something
went wrong" either retries blindly or files a bug, and neither is what the
situation wants.

### The invoice split policy

```
GET  accounts/provider-billing/invoice-settings     what the split is, and when a change applies
POST accounts/provider-billing/invoice-settings     change it, effective next month
```

`provider-billing.invoice-settings` — its own EXPLICIT_ONLY key — plus an
UNRESTRICTED Provider Billing scope, and fresh 2FA on the write.

Deliberately not `provider-billing.view`. That is a READ, and letting it carry
this would mean everybody who may look at the ledger may also redefine what a
billing period IS. Deliberately not `.correct-full` either: that restates ONE
payment, where this sets the boundary for every payment in a month. They are
unrelated authorities that happen to appear on the same page, and reusing one for
the other would make a page layout into an access-control decision.

The unrestricted scope is required for the same reason generation needs it — the
policy governs every classification at once, so somebody who can see one mailbox
has no business setting it. No role holds the key, `admin` included; it is
granted by name during rollout.

**The client sends `split_day` and nothing else.** The effective month is derived
from the server clock. A caller able to name it could schedule an arbitrary
future policy, or redefine a month somebody is already invoicing.

**POST rather than PATCH**, to keep the append-only route rule below intact. A
settings write is not a ledger write, but that guard is structural on purpose and
weakening it to save a verb would be a poor trade — and POST describes it better,
since the write CREATES a policy row for a future month.

Both refusals are business answers rather than failures:
`invoice_month_already_anchored` (the month has been generated and its boundary
is fixed) and `invoice_month_lock_timeout` both answer 409.

### Append-only, asserted structurally

There is no `DELETE`, `PUT` or `PATCH` anywhere under `provider-billing`; a
correction is a `POST` that inserts a new row and marks the old one superseded.
`ProviderBillingCorrectionTest::test_no_route_can_delete_or_overwrite_a_ledger_entry`
reads the route table rather than firing a verb, because an unrouted verb and a
guarded one both answer 404.

Withdrawing an invoice image keeps that rule rather than breaking it: it is a
`POST .../withdraw`, the row survives with its uploader, timestamp and digest,
and only the bytes are removed. A `DELETE` verb would have been the obvious
spelling and would have cost the structural assertion that nothing here can be
destroyed.


## «سجل عمليات Starlink»

| Route | Name | Classification |
| --- | --- | --- |
| `GET /api/accounts/starlink-operations/events` | `accounts.api.starlink-operations.events` | `scope` |
| `GET /api/accounts/starlink-operations/actors` | `accounts.api.starlink-operations.actors` | `scope` |

Session reads (`auth` + `2fa.verified`), no `admin` middleware. The decision
is `StarlinkOperationEventLog::mayRead()` —
`starlink-operations.audit.view`, role-grantable and seeded to `admin` alone,
never holdable by `billing` — and a refusal is `permission_denied` (403). The
permission is a READ of an investigation surface and is deliberately not part
of `starlink-operations.use`.

Which rows is the reader's WEBSITE scope, not the Extension rule: an
unrestricted reader (`AccountScopeModeResolver::isUnrestricted()`) sees every
row, including events no LEVANT account matched; a restricted reader sees the
events of accounts `AccountScopeResolver` gives them and none of the unmatched
ones. The employee list is built from the same visible rows. A plan
observation's values are LEVANT's 65 / 130 financial amounts and are shown only
to a `starlink-accounts.sensitive-fields.view` reader. Nothing here writes; the
table is written by the Extension route above and by a live provider sync.

## Roles, permissions and account scope

```
GET    platform/admin/access/catalog                      the closed catalog, labelled
GET    platform/admin/access/roles                        every role with its permission set and member counts
GET    platform/admin/access/users/{id}                   one person's EFFECTIVE permissions and their sources
POST   platform/admin/access/roles                        create a custom role
PATCH  platform/admin/access/roles/{role}                 name, description, active, default scope
PUT    platform/admin/access/roles/{role}/permissions     replace the role's permission set
DELETE platform/admin/access/roles/{role}                 delete an unused custom role
PUT    platform/admin/access/users/{id}/permission-overrides   inherit / allow / deny one key for one person
```

`auth + 2fa.verified + admin`, writes on `2fa.fresh:15` — so `EnsureAdmin` is the
route-table declaration and the classification test needs no entry. **It is not
the decision.** `PlatformRoleService` and `UserPermissionOverrideService` refuse
every write unless the caller holds `platform.permissions.manage` BY NAME
(EXPLICIT_ONLY), under row locks, and audit the refusal as `denied`. An
administrator without that key can read the page and change nothing on it. Role
edits carry an optimistic `version`; a stale one answers `409
role_version_conflict` and writes nothing.

What the services refuse whatever the caller holds: an EXPLICIT_ONLY key on a
role (`explicit_only_not_role_assignable`), a key outside `BILLING_ALLOWED` on
the `billing` role or on a billing user (`billing_role_restricted`), a deny on
an EXPLICIT_ONLY key (`explicit_only_has_no_deny`), the scope-default key as a
permission (`scope_is_not_a_permission`), deactivating or deleting a system role
(`system_role_protected`), deleting a role anybody holds (`role_in_use`), and
editing your own record (`cannot_self`).

```
GET    accounts/access/users/{user}/scope          mode, source, role default, grants
GET    accounts/access/scope-options               chooser: classifications, entities, places, accounts
PUT    accounts/access/users/{user}/scope/mode     inherit / all / restricted
POST   accounts/access/users/{user}/scope/grants   add a grant at one of four levels
DELETE accounts/access/users/{user}/scope/grants   remove one
```

`permission`: `starlink-accounts.scope-grants.manage` (EXPLICIT_ONLY) on every
route, **reads included** — who can see which accounts is access-control data
in its own right, and a page that only hid its buttons would still answer the
read. `ScopeGrantService` checks the key again under locks on both people.
Intake identities (sender, classification supervisor) are refused EVERY write
here — a scope mode, a grant at any of the four levels, and a revoke of any row
(`assignment_role_scope`, 409). Their rows are their intake assignment — a
sender's Entities, a supervisor's one Classification — owned by the Sender and
Supervisor management flows, which write them directly. The first version of
this refusal covered only the exact-account level, which let a scope manager add
a Classification to a sender or delete a supervisor's assignment by calling the
API. The refusal sits in the lock step every `ScopeGrantService` write passes
through, so it also closes the master-data users tab
(`master-data/admin/{level}/{id}/users`), which reaches the same service.

Enforcement stays in `AccountScopeResolver`. An exact-account grant is one more
`OR` inside `apply()`, so the web list, the export, the lookup bot and every
other scoped read inherit it; there is no controller filter to forget.


## Handing a request to the supplier — «إحالة للمورد»

```
POST   platform/requests/{id}/supplier-handoff            the request's own Operator (reason, revision)
POST   platform/requests/{id}/supplier-handoff/withdraw   the same Operator ends it (handoff_id, revision)
```

`identity`, on `2fa.fresh:15`. The route names only the request; the actor must
be an active Operator (`RequestCenterService::activeOperator`), and
`SupplierHandoffService` decides the rest under the request's row lock: the
request is theirs (`owner_operator_id`) and manageable, still pending, at the
`command_revision` the page showed (`stale_action`), not a New Activation, with
no activation attempt, no staged outcome, no Supervisor decision pending and no
handoff already active (`state_conflict`); a stranger's request and a missing
one both answer `request_not_found`. No supplier group configured is
`supplier_destination_missing`. One active handoff per request is also the
schema's: `UNIQUE (submission_id, active_slot)`.

Withdrawal («إلغاء الإحالة للمورد») takes the same authority, decided again in
`SupplierHandoffService::withdraw()` under the request's row lock: the owner
Operator, still able to manage the request, at the revision shown, and
`handoff_id` must be the handoff still active on that request
(`state_conflict` otherwise). It cancels the sub-task only — the request's
status, command, revision and approval are untouched — replaces the token
hash, supersedes a still-owed supplier card, and notifies nobody.

The supplier answers on Telegram, not over HTTP: the card's buttons carry a
token stored only as its SHA-256, and the pressing chat must belong to a user
holding `activations.process` (`ActivationAuthorizationService`) — the same
authority as the activation card. The card carries no Classification, Entity
or Distribution Place.

## Asking the supplier for work on an account — «طلبات المورد»

```
GET    platform/requests/supplier-tasks   the tasks of the Classifications the Operator holds (page)
POST   platform/requests/supplier-tasks   an active Operator asks: payment | add_card (identifier, type, note?)
POST   platform/requests/supplier-tasks/{id}/withdraw   «سحب الطلب»: an open task ended without the supplier
```

`identity`; the POST also on `2fa.fresh:15`. Both require an active Operator
(`RequestCenterService::activeOperator`, `permission_denied` otherwise —
asked FIRST, so a non-Operator cannot use the resolver to probe devices). The
list is bounded to `OperatorHierarchyScopeResolver::heldClassificationIdsFor()`.
A new task's device is resolved by `RequestDestinationService::resolveExistingAccount()`
— the one existing-account resolver every request type uses — and then
`SupplierTaskService::create()` re-reads and locks the Operator and requires
the account's Classification to be one they operate: an unknown device and
one outside their Classifications both answer `account_not_matched`. No
supplier group configured is `supplier_destination_missing`; one open task
per account and type is the schema's (`UNIQUE (starlink_account_id, type,
open_slot)`, `supplier_task_exists`). A note carrying a payment card number is
refused (`validation_error`, `errors.note = card_number`) and never stored.

A supplier task is not an intake request: no requester, no Supervisor
approval, no account or request write. The supplier answers on Telegram, not
over HTTP, exactly as for a handoff: a token stored only as its SHA-256, the
pressing chat a user holding `activations.process`, a «❌» needing a private
reason. The card carries the account's company login and number and the
Operator's note — no Classification, Entity, Place, person or card.

Withdrawal (`2fa.fresh:15`): an active Operator — not only the one who
asked — who holds the task's Classification (a retired one included) or
operates the account's Classification now, re-read and locked in
`SupplierTaskService::withdraw()` (`mayWithdraw()`). The list shows such an
Operator the open task of an account that moved into their Classification,
since it is what blocks a new one. The `{id}` is the
task's public ULID; an unknown, malformed or other-Classification id is
`supplier_task_not_found` (404) alike, and an answered or withdrawn task is
`state_conflict` (409). It frees the account's slot for that type; every
button already sent meets the open-task check under the row lock and is told
the task was withdrawn; a supplier card still owed is superseded and a sent
one edited; nobody is notified. Without it a card that
never reached the group held the slot for ever.

## Approving, and committing your own New Activation

```
POST   platform/requests/{id}/approve                       Request Center approve (revision; package for New Activation)
POST   platform/requests/{id}/reject                        Request Center reject (revision, reason)
POST   platform/intake/approvals/{id}/approve               legacy approvals API, same contract
POST   platform/intake/approvals/{id}/reject                legacy approvals API, same contract
POST   platform/intake/my-requests/{id}/activation-package  a trusted initiator commits their own New Activation
```

`identity`, all on `2fa.fresh:15`. There is no classification, supervisor or
filer parameter: the Supervisor's classification and record are resolved from
the session, and every decision is taken by `IntakeApprovalService` under the
submission's row lock, starting with the `command_revision` the page showed
(`stale_action` otherwise) and then `SupervisorApprovalAuthority`.

**A New Activation is approved only by choosing its package.** The service
refuses one reaching the generic approve with no package — or, with the
activation workflow on, at all (`package_required`) — and a package offered for
any other type (`package_not_accepted`). The web approve used to call the
generic path bare and mark a New Activation approved with no serial checked, no
stock bound and no job created.

`activation-package` is the web half of the bot's package keyboard for a
Supervisor's or Operator's OWN New Activation, which is filed and then waits for
their decision exactly as it does in Telegram — no card goes to anybody. The
route decides nothing: `approveTrustedWithPackage()` re-derives the trusted
identity from the locked user row, requires that this person filed the request,
re-authorises the destination and runs the serial decision table and stock
binding, and records the commit against the actor rather than a self-approval.
Somebody else's request, a missing one and one the actor may no longer commit
all answer `request_not_found`.

## Deleting a user

```
GET    platform/admin/users/{id}/deletion-impact   what deleting would refuse on, remove and retire (counts)
DELETE platform/admin/users/{id}                   delete: the account becomes a tombstone (fresh 2FA)
```

The admin group, both. `UserDeletionService` decides: it refuses only for work
still waiting on the person (an open failure question, a running activation
attempt they hold or claimed, an open request their Operator owns, a «تغيير
الباقة» write granted to them and not yet reported, a supplier handoff or task
they opened that still waits) and for an active Intake identity
the administrator may not manage — each identity is retired through its own
service, which asks that type's lifecycle key, so a per-person deny is not
bypassed by deleting the person instead. The preview is the same answer as
counts. A deleted user is `user_not_found` on every per-person admin route.
An open request their Operator owns is Operator work only: a New Activation
never holds a deletion back (`IntakeSubmission::scopeOperatorWork()`).

## One Sender administration (2026-10-16)

```
GET|POST         platform/admin/intake/senders        retired
PATCH|DELETE     platform/admin/intake/senders/{id}   retired
```

Four `admin` routes removed, 272 → 268. They wrote Senders by a typed chat id
with no Platform User beside «المرسلون» (`platform/intake/senders/*`,
`SenderManagementController`, decided by `IntakeIdentityManagementAuthorizer`),
which is the only Sender writer now. The SPA's `/admin/intake/senders` redirects
there.

## Announcements (2026-10-16)

```
GET    platform/admin/intake/announcements                      list, and the Classifications the builder may offer
GET    platform/admin/intake/announcements/{id}/runs            send history
GET    platform/admin/intake/announcements/{id}/deliveries      one run's deliveries (?run_id, default the latest)
GET    platform/admin/intake/announcements/eligible-users       the named-people selector (2+ chars, 25 at most)
POST   platform/admin/intake/announcements/audience-preview     counts only
POST   platform/admin/intake/announcements                      create (fresh 2FA)
PATCH  platform/admin/intake/announcements/{id}                 text and audience (fresh 2FA)
POST   platform/admin/intake/announcements/{id}/test            a run to the actor's own chat (fresh 2FA)
POST   platform/admin/intake/announcements/{id}/runs            send, or send again (fresh 2FA)
```

The admin group, every one; the writes behind `2fa.fresh:15`. `send-all` is
gone (272 = 268 + 4). Who an audience may reach is decided by
`AnnouncementAudienceResolver` on every preview, save and send, from the
actor's own account scope (`AccountScopeResolver`): a Classification outside it,
or a named person holding no Intake identity inside it (for a limited scope),
is `audience_outside_scope` (403), never narrowed. The preview carries counts
only. One send runs at a time per announcement (`run_in_progress`, 409).

## Bulk account edits (2026-10-17)

```
POST   accounts/starlink-accounts/bulk/preview   what one change would do to 1–100 selected accounts (writes nothing)
POST   accounts/starlink-accounts/bulk/apply     the change, all of it or none of it (fresh 2FA)
POST   accounts/starlink-accounts/bulk/selection which of a kept selection is still available (reads only; 2026-11-15)
```

`bulk/selection` (302 → 303) is `permission` too, decided by
`AccountBulkEditService::selection()`: the stored person must be offered at
least one bulk edit (`AccountCapabilities::bulkOperationsFor()` — view, the
full projection, an operation's keys), and the ids go through the same
`AccountScopeResolver` query the preview reads. It answers each id's account
number and name, or lists it as unavailable — deleted and out of scope in one
list, as the preview's `account_not_found` treats them — so nothing beyond the
table is shown.

`permission`, two routes, 272 → 274. `AccountBulkEditService` decides both, on
the stored person every time: the full projection (never a Sender or a
Classification Supervisor), `starlink-accounts.view` plus the permission the
same one-row change asks — `service-status.update`, `update.location`,
`update` (ownership) — `row-color.update` was the fourth until the operation
was removed (2026-11-14); every selected id through
`AccountScopeResolver`, a missing or out-of-scope id refusing the whole request
as `account_not_found` (404) without saying which; a move's destination through
`HierarchyValidator`. Apply never trusts the preview: it re-reads the rows under
a lock taken by primary key in ascending order and writes each through the same
`UnifiedAccountService` method a one-row edit uses, inside one transaction.

## Changing an account's plan from its edit form (2026-11-14)

```
GET  accounts/starlink-accounts/{id}/commercial-plan/options   fixed plans it may move to, at their current USD price
GET  accounts/starlink-accounts/{id}/commercial-plan/preview   the warning: old and new plan and price, billing, sync
PUT  accounts/starlink-accounts/{id}/commercial-plan           the change (fresh 2FA)
```

`permission`, three routes, 300 → 303. `AccountCommercialPlanController`
resolves the account through `AccountScopeResolver` on every route, so an
account outside the caller's scope and a missing one are the same 404.
`AccountCommercialPlanChange::mayChange()` decides on the stored person each
time — `starlink-accounts.update`, the EXPLICIT_ONLY `starlink-plans.manage`,
the financial fields and the unrestricted projection, the same bar the reviewed
sync recovery sets — and `apply()` asks again before the transaction. Every
refusal of the write (permission, scope, stale, busy, unavailable) is audited as
`account.commercial_plan_change_denied` after the rollback. The preview's ledger
facts (payment counts and days) need `provider-billing.view` besides. The write runs under the
account row lock with a compare-and-set on the plan fields the warning was drawn
from and the target's current price id the caller confirmed. It writes LEVANT's
plan and plan history only; nothing reaches Starlink, and the effective time is
the server's (`effective_from` / `effective_at` are refused by name).

## The row-colour route removed (2026-11-14)

```
PATCH accounts/starlink-accounts/{id}/row-color   removed
```

One route, 303 → 302. Nobody sets a row's colour by hand any more (team lead,
2026-11-14), so the route, `UnifiedAccountService::setRowColor()` and the
`row_color` bulk operation are gone; nothing writes `row_color`. Colours
already stored are kept and still sent and drawn. The key
`starlink-accounts.row-color.update` stays defined but no route or service
asks it.

## Claiming a request — «📌 حجز الطلب» (2026-10-22)

```
POST /api/platform/requests/{id}/claim   (fresh 2FA)
```

Classified `identity`, like `requests/{id}/assigned`: the session must belong
to an active Operator (`RequestCenterService::activeOperator()`), and
`RequestClaimService` decides the rest under the request's row lock — the
Operator still holds the request's Classification (read live), the request is
Operator work an Operator may act on now, and nobody owns it yet — the owner
read under that lock, so the first claimant wins and a second gets
`request_already_claimed` (409). A request this Operator may not see answers
`request_not_found`, exactly as an id that does not exist. Every work action
after it asks `IntakeAuthorizationService::operatorMayWork()`: owner AND
Classification. Audited `intake.request.claimed` / `intake.request.claim_refused`.

## The Intake bot's runtime maintenance switch (2026-10-22)

```
GET /api/platform/admin/telegram/bots/{bot}/maintenance
PUT /api/platform/admin/telegram/bots/{bot}/maintenance   (fresh 2FA)
```

Behind `admin` (the route table's own decision, so not in `CLASSIFIED`), `{bot}`
limited to `BotRuntimeMaintenance::CONTROLLABLE` (`starlink-intake`). The write
is decided again in `BotRuntimeMaintenance::set()`: the actor re-read, still an
administrator, not disabled — refused and audited
`telegram.maintenance.runtime_change_denied` otherwise; a change is audited
`telegram.maintenance.runtime_changed` with the bot, the requested and
resulting runtime state, whether the server enforces maintenance, and the
effective state.
It can only add maintenance; the server's variables are never lifted here. No
token, secret or environment value is in either answer.

## The home dashboard's analytics

`GET /api/platform/dashboard/analytics` — `scope`, behind `auth` +
`2fa.verified` and `throttle:60,1`.

The route admits every verified session because the home page belongs to
everybody; the decision is per SECTION, in `DashboardAnalyticsService`, and
each section asks the authority that already guards its page:

| Section | Decided by |
| --- | --- |
| `inventory` | `AccountScopeResolver` — the accounts page's rows, pool exclusion included |
| `operations`, `requests` | `RequestAnalyticsScopeResolver`, ONE identity by precedence and never a union: admin all; else a Supervisor's one Classification (an Operator assignment beside it widens nothing); else an Operator's held Classifications; else a Sender's own filed requests (`IntakeSubmission::scopeFiledBy`) |
| `approvals` | admin, or the ONE Classification the caller supervises |
| `activations` | admin, or `activations.process` — the Billing view, counts only, no hierarchy |
| `finance` | `ProviderBillingAuthorizer::viewScopeFor()` — the ledger page's own scope |
| `health` | admin |

A section the caller may not have is absent from the JSON, not sent and hidden.
Aggregates never widen a scope: every count runs inside the same query boundary
the page applies. The inventory's package split is read from
`financial_value_amount` and leaves as a plan category (100GB / Unlimited /
unknown) per scope — never an amount; nothing else financial reaches the
inventory section. The endpoint writes nothing.

### The rows behind a card, and the files

`GET /api/platform/dashboard/operations?type=&period=&page=` — `scope`, behind
`auth` + `2fa.verified` and `throttle:60,1`. The rows one operation card
counts: `RequestOperationsAnalytics::operationRows()`, the query the card's
count is a GROUP BY of, inside the caller's request scope from
`RequestAnalyticsScopeResolver` — resolved from the session, never from the
query string. `type` is checked against the closed list of request types
(`validation_error` otherwise); a caller with no request scope gets
`permission_denied`. The executor is `status_updated_by_user_id` or nobody, and
a Sender's rows carry no executor at all (`shows_executor: false`), as
«طلباتي» names no Operator.

`GET /api/platform/dashboard/operations/export?type=&period=` and
`GET /api/platform/dashboard/export?period=` — `scope`, `throttle:10,1`. The
first is the drill-down's rows as XLSX, through the same query and scope. The
second is built from `DashboardAnalyticsService::for()` — the payload the page
renders — so a section the caller may not have has no sheet (`health` is never
exported), and its operation rows are the drill-down query over every type.
Every cell is written through `SpreadsheetSafeCell`; more than 10,000
operation rows is `row_limit_exceeded` before anything is built. Each export
writes one `audit_events` row (`dashboard.exported`,
`dashboard.operations_exported`).

---

## Findings

### 1. Paired devices — CRITICAL — fixed

A sender could list, mint and revoke browser-extension pairings. `POST /pairing`
mints a bearer-token grant.

**Rule after the fix:** `platform.paired-devices.manage`, held by **admin,
employee and billing**. Not classification supervisor, not sender, not operator.

Applied as middleware on all three routes so the decision is visible from the
route table. Sender is excluded by not being on the list rather than by a
`role === 'sender'` check — a deny-list needs updating every time a role is added
and an allow-list does not.

Two details that would have made a quieter fix wrong:

- **Billing needs the key in `BILLING_ALLOWED` as well as in the role-permission
  table.** That role is an allow-list, and `deniedToBilling()` refuses anything
  missing from it *before* the table is read. The migration alone would have
  granted billing nothing, silently. There is a test that fails if the key is
  removed from either place.
- **Ownership was already correct** and was left alone. The controller scopes
  every query to the caller's own tokens, so a permitted user still cannot touch
  another's — and a non-owner gets 404, not 403, so the response does not confirm
  the id exists. Tested rather than assumed.

A sender keeps password, 2FA and recovery codes. What they lost is an extension
pairing.

### 2. ExcelLab uploads — DEFERRED — module unmounted

```
POST /api/excel-lab/inspect       InspectionUploadController
POST /api/excel-lab/jobs          JobUploadController
```

Any authenticated user, including a sender, may upload a spreadsheet for
processing. Reads are owner-scoped and answer 404 to a non-owner, so nothing
leaks between users — the open question is only whether every role should be able
to create work here at all.

Not fixed, because it is the same class of decision as paired devices and the same
answer applies: somebody has to say which roles are intended before a guard is
written. Guessing is how the wrong door gets locked.

The owner's answer was to switch the module off (`EXCEL_LAB_ENABLED`, default
false) rather than invent a permission for something nobody runs. That is a
deferral, and it is enforced: none of the module's routes exists in production,
so none is classified, and re-mounting it brings back unclassified routes that
fail `RouteAuthorizationClassificationTest` until somebody decides who may call
them. The open decision is in `docs/project/DECISIONS.md`.

### 3. Assignment management — classified `permission`

```
POST   /api/platform/intake/senders/{id}/entities              add a branch
DELETE /api/platform/intake/senders/{id}/entities/{entityId}   remove one
POST   /api/accounts/master-data/admin/entities/{id}/places    share a place
DELETE /api/accounts/master-data/admin/entities/{id}/places/{placeId}
```

Four routes added so that a sender covering several branches, and a Distribution
Place serving several Entities, can be expressed by an administrator rather than
by hand-written SQL against production.

The sender pair carries `senders.manage` — the same permission as the existing
replacing route, because adding a branch is the same authority as swapping one
and gating the additive, safe operation harder than the destructive one it
replaces would be backwards.

The place pair is decided inside `EntityPlaceAssignmentService`, not in the
controller, because the controller is not the only caller. A global place
manager may link anything; a scoped one is confined to the classification its
own assignment resolves to, and an assignment that is missing or broken
resolves to nothing rather than to everything.

Both DELETEs deactivate. Requests already filed against a pair still name it,
and other Entities sharing a Place must not notice one branch stepping away.

Two further routes join that pair, both classified
`permission` and both decided in `SenderIdentityService`:

```
GET  /api/platform/intake/senders/eligible-users   the existing-user selector
POST /api/platform/intake/senders/from-user        add somebody who has an account
```

`from-user` grants exactly what an invitation grants — a branch assignment and
an allow-list row — without minting a credential, so it carries the same
`senders.manage` decision and the same fresh-2FA gate as `senders/invite`. It
writes no role: a user whose role would have to change is refused with
`user_role_conflict`, because `users.role` is exclusive and promoting somebody
as a side effect of adding them to a branch would take away whatever they were.

`eligible-users` is a read of people, so it is deliberately the narrowest one
that can serve a selector: it requires a search term of at least two characters,
returns at most 25 rows, lists only users who could actually be added, and hides
a sender belonging to another Classification from a bound supervisor. Listing
ineligible users with a reason would be friendlier and would also hand a
supervisor a searchable index of the whole `users` table, which is the grant
this surface exists to avoid.

The focused intake-management work adds three sender-management routes:
complete Entity-set sync, deletion impact, and guarded hard deletion. The sync
and delete writes also require fresh 2FA; the service rechecks management scope
under the transaction lock. Hard deletion is available only when submission,
approval and code-request history has no protected reference; otherwise the
API returns blockers and the supported action remains Disable.

Since 2026-10-02 the Sender routes no longer rest on `senders.manage` alone:
a Sender's branches are `senders.entities.manage` (replace, add, sync, remove,
and choosing them on an invitation or an add-from-user) and its chat is
`senders.telegram.manage` together with `senders.manage`.
The supervisor routes moved out of `EnsureAdmin` — see «Intake identity
administration» below.

### 3b. Operator classifications — `starlink-intake.operator-classifications.manage` + `2fa.fresh:15`

```
PUT /api/platform/admin/intake/operators/{id}/classifications
```

Replaces the whole set of Classifications an Intake Operator serves, in one
transaction. Classified `permission` since 2026-10-02, when it left the admin
group: `IntakeOperatorController` refuses before the operator is looked up, and
`OperatorClassificationAssignmentService::sync()` decides again for any caller.

**Not your own Operator.** A delegate who is an Operator is refused their own
set (`cannot_self`, 422, audited `intake.operator.classifications.change_refused`)
— narrowing included; the key is global and would otherwise let its holder
assign themselves every branch. An administrator, by role, may still edit their
own Operator's set, as before the key existed; the exception lives in that
self-guard and nowhere else. The classification page's attach / detach asks the
SAME guard (`OperatorClassificationAssignmentService::refuseOwnOperator()`), and
its «add supervisor» refuses the actor themselves
(`classification.supervisor.add_refused`): both reach the same rows by another
key, and a guard on one door alone would be a guard on nothing.

**Its own key, not the record's.** Until the delegation this route sat beside
`POST`, `PATCH` and `DELETE /intake/operators/{id}` under one admin decision, on
the reasoning that deleting the record revokes every branch at once. The owner
split them: which branches somebody acts for is hierarchy authority, and
managing an Operator's record no longer confers it. The same pivot rows can also
be written from the classification page, which is master-data administration
and carries the EXPLICIT_ONLY `master-data.classifications.manage`; its
authorization is unchanged, and it now asks the same self-guard.

Fresh 2FA because the write grants and revokes hierarchy authority: after it, a
person can — or can no longer — file requests against a branch, see its work
queue, and act on its submissions.

**What it cannot do.** It names classifications only. It cannot create one,
cannot reactivate a retired one, and refuses any id that is not currently active
— an assignment to a retired branch authorises nothing and would read on the
screen as though it did. It cannot touch Senders or Classification Supervisors,
whose single-classification rule is unchanged and enforced elsewhere.

**The revocation half is the load-bearing half.** Removing a classification from
the set ends the operator's authority over it immediately, everywhere:
`OperatorHierarchyScopeResolver` is re-read on every call and nothing caches it,
so a Telegram callback issued before the revocation and tapped after it resolves
against the new set. `IntakeAuthorizationService::operatorCanManage()` was
changed in the same commit for exactly this reason — it used to accept
`intake_submissions.owner_operator_id` as an alternative to holding the
submission's Classification, which let a revoked operator keep approving,
rejecting and closing every request already sitting in their queue.

### 3c. Intake identity administration — delegated by permission (2026-10-02)

```
GET    platform/admin/intake/operators                               any Operator key
GET    platform/admin/intake/operators/eligible-users?search=        operators.manage + operators.telegram.manage
POST   platform/admin/intake/operators                               operators.manage + operators.telegram.manage (the row copies the user's chat; no telegram_id is accepted)
PATCH  platform/admin/intake/operators/{id}                          operators.manage (is_active, relay_enabled, relay_chat_title); + operators.telegram.manage when relay_chat_id is present; telegram_id refused by name
DELETE platform/admin/intake/operators/{id}                          operators.manage
PUT    platform/admin/intake/operators/{id}/classifications          operator-classifications.manage
GET    platform/admin/intake/supervisor-identities                   any Supervisor key
GET    platform/admin/intake/supervisor-identities/{id}/deletion-impact   supervisors.manage
POST   platform/admin/intake/supervisor-identities/invite            supervisors.manage + supervisor-classifications.manage (+ supervisors.telegram.manage when a chat is named)
POST   platform/admin/intake/supervisor-identities/{id}/link-user    supervisors.manage
POST   platform/admin/intake/supervisor-identities/invites/{invite}/resend   supervisors.manage
POST   platform/admin/intake/supervisor-identities/{id}/telegram     supervisors.manage + supervisors.telegram.manage
DELETE platform/admin/intake/supervisor-identities/{id}/telegram     supervisors.manage + supervisors.telegram.manage
PUT    platform/admin/intake/supervisor-identities/{id}/classification   supervisor-classifications.manage
POST   platform/admin/intake/supervisor-identities/{id}/active       supervisors.manage
DELETE platform/admin/intake/supervisor-identities/{id}              supervisors.manage
```

(Keys abbreviated: every one but `senders.*` is under `starlink-intake.`.)

All sixteen are classified `permission`. They left the `admin` group and nothing
else did: they sit in their own group with `auth + 2fa.verified`, writes on
`2fa.fresh:15`, and keep their URLs and route names so no client changed. The
`/admin` in the path is history, not authority.

**One decision for three types.** `IntakeIdentityManagementAuthorizer` answers
for Operators, Supervisors and Senders alike, through `PlatformPermissionService`
and no role check, so a named deny on an administrator removes the ability (and
the menu entry) like any other key. A compound act needs every authority it
uses. Each type has its own Telegram key, and it also needs that type's
lifecycle key: a Sender manager's chat key reaches no Operator or Supervisor
chat, and no chat key does anything alone. The supervisor surface used to
re-check `role = admin` in `SupervisorIdentityService::assertMayProvision()`;
that check is gone and the keys are the decision.

**Refused before anything is read.** The Operator create runs its decision in the
Form Request's `authorize()`, before `exists:users,id` could tell a refused
caller which user ids exist; the classification sync refuses before the
operator is looked up. Both answer `permission_denied` (403).

**The selector is not a directory.** The Operator page used to fill its user
picker from `GET /admin/users`, which a delegate must not read. The new
`eligible-users` answers a term of two characters or more, at most 25 active
users who are not already Operators, as `{id, name, email}` plus the match
count — and only to somebody who could create an Operator.

**No self-escalation through one's own identity.** The Supervisor and Sender
services refuse (`cannot_self`, 422) changing where the actor's OWN identity
acts — a Supervisor holding the Classification key moving themselves, a Sender
holding a Sender key widening their own branches — and linking oneself to a
record. A refused self-reassignment is audited
`supervisor.classification.change_refused` (denied). Operators are covered too
(3b above), with the one administrator exception. Both selectors escape `%` /
`_` with `ESCAPE '!'`, so a wildcard term matches only itself.

**Seeding.** `admin` holds every key by role. `2026_10_02_000001` copied each
`senders.manage` statement — role rows and person rows, allow and deny — onto
the two Sender keys it used to imply (`senders.entities.manage`,
`senders.telegram.manage`) and onto nothing else. No other role has an Operator
or Supervisor key; the role editor may still give one to any role.

### 4. The suite could not see this class of defect — fixed

Covered above. Two files now, with honest names:

- `RouteAuthenticationAndFreshnessMatrixTest` — is somebody logged in, and
  recently enough
- `RouteAuthorizationClassificationTest` — did anybody decide *who*

Neither replaces behavioural testing. Whether a supervisor can reach another
branch's rows is a question about behaviour, answered one request at a time by
the module role matrices. A route can be perfectly classified and still leak.

---

## What this audit does not yet cover

Stated plainly so the green suite is not read as more than it is.

- **Behavioural role matrices per module.** The classification proves a decision
  exists, not that it is right. Sending real requests as each of admin, employee,
  billing, supervisor, sender, operator, disabled and anonymous — with missing
  assignments, wrong-level assignments, foreign resources and forged inputs — is
  phase D and is not done.
- **Scope correctness.** `scope` and `identity` routes are classified by reading
  the controller. That they filter is verified; that they filter *correctly* in
  every case is not.
- **Non-enumeration.** Several endpoints deliberately answer 404 rather than 403
  so a response does not confirm a record exists. Only the paired-device and
  ExcelLab paths have been checked for this.
- **The 89 `EnsureAdmin` routes.** Admin-only is a coarse decision. Some of these
  may warrant a finer permission; none has been reviewed for that.

---

## Method

The counts come from `php artisan route:list --json`, filtered to `api/`.

Two scans were run and the first was wrong, which is worth recording because the
wrong number was the alarming one. Counting routes with no authorization
*middleware* gave 196, then 54 after also checking for a permission call inside
the controller. Both were inflated: `EnsureAdmin` is an authorization decision and
the filter was not counting it. With that corrected the figure was 11, of which
one was `logout`, five were `RequestCenter`/`SupervisorApproval` routes that
authorize through services, two were ExcelLab, and three were the real defect.

A scary number that survives one round of checking is not evidence.

### Billing allocation verification (2026-11-18)

`starlink.api.billing.verify` (`POST /api/starlink/billing-account/verify`) is
classified PERMISSION. Middleware requires a persistent bearer token with
`module.starlink.operations` and the existing operations rate limit. Controller
checks `OperationsAuthorizer::mayOperate`; `BillingTargetResolver` resolves
company alias/device evidence, and `BillingAllocationVerifier` rechecks
`mayOperateAccount` in the service. Reservation handles additionally require
the same actor and resolved account. No allocator mutation, financial block,
internal account id, actual mismatched target or other owner's handle is
returned. Cookie sessions, code-only tokens, disabled users and users without
the operations permission retain their existing refusals. Route count 303→304
records this one deliberately added read-only action endpoint.
