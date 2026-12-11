# Architecture

How LEVANT is put together, who owns which data, and where the trust
boundaries are. Business flows are in [WORKFLOWS.md](WORKFLOWS.md); owner
rulings in [DECISIONS.md](DECISIONS.md). Endpoint contracts (shapes and error
codes) live in [`docs/contracts/`](../contracts/README.md)
and are not repeated here. Class names are given so the code can be found; the
code and its tests are the detail.

## 1. Platform and modules

```
app/Platform/*   generic infrastructure: auth, 2FA, RBAC, audit, pairing and
                 tokens, admin, workspace, dashboard, Telegram plumbing
app/Modules/*    product code, one directory per module
```

`ModuleRegistry` (`app/Platform/Modules`) mounts each module listed in
`app/Platform/config/platform.php` at `/api/<key>/*` and `/tools/<key>/*` and
registers its migrations.

| Module | Key | Owns |
|---|---|---|
| `Accounts` | `accounts` | the account table, hierarchy and scope, imports and the Excel bridge, provider sync, the supplier ledger and customer invoices, the operation log, dashboard analytics |
| `StarlinkHelper` | `starlink` | mail codes and password-reset links over IMAP and their bot; every Extension API under `/api/starlink/*` (operations, billing allocation, plan-change claims, supplier billing capture) |
| `StarlinkIntake` | `starlink-intake` | the intake bot, Supervisor approval, Operators, activation jobs, completion, conversion, Supplier Handoff, Supplier Tasks |
| `TelegramAccountLookup` | `telegram-account-lookup` | the read-only account lookup bot |
| `ExcelLab` | `excel-lab` | an optional workbook tool, mounted only when `EXCEL_LAB_ENABLED` is true (tests: `phpunit.excel-lab.xml`) |

New tools land as new modules. Tool-specific concerns do not drift into
`app/Platform`.

## 2. Surfaces, authentication and transports

| Surface | Authentication |
|---|---|
| Web dashboard (React SPA, Arabic, RTL) | Sanctum cookie session + 2FA; sensitive writes also `2fa.fresh:15` |
| Unified Starlink extension | Sanctum bearer token with module abilities |
| Supplier billing extension | bearer token with its own ability `module.starlink.provider_billing` |
| Telegram bots | per-bot webhook secret |
| Excel workbook sync | bearer token with the Excel-sync ability |
| Hermes agent (intake operator) | bearer token with `module.starlink.intake.read` (reads) or `module.starlink.intake.operate` (writes); authorised by the operator identity behind the token. Ships dormant |

- **Login** is throttled per IP and per email; a disabled account gets the same
  answer as a wrong password.
- **Pairing** mints the extension's token: an `XXXX-XXXX` code, valid five
  minutes, single use, stored hashed. Tokens last 90 days, a few per person, and
  carry the abilities granted at minting — gaining a new ability means pairing
  again.
- **Bearer routes use `token.ability:…,strict`.** On a cookie session Sanctum's
  transient token answers yes to every ability; `strict` is what keeps cookie
  sessions off bearer routes. The same gate refuses a token whose owner is
  disabled (`account_disabled`) or gone, and the code and reset-link paths
  refuse a missing user instead of skipping their access check.
- **2FA codes are single use.** A TOTP step is accepted once and never one
  older than the last accepted (`user_two_factor.last_totp_step`), and the
  step that confirms enrolment is spent with the confirmation, so the setup
  code never passes the challenge; a recovery code is spent by one conditional
  update. `MySqlTwoFactorSingleUseConcurrencyTest` races each on MySQL.
- **A credential change ends sessions as well as tokens.** An admin
  password reset or 2FA reset deletes all of that person's extension tokens and
  browser sessions (`SessionEvictor`, the `database` session driver), and a
  person changing their own password keeps only the session they are using.
  Disabling one's OWN 2FA (`POST /api/platform/2fa/disable`) ends every
  session, the current one included, so enrolling again starts with a password
  login; the admin route refuses one's own account (`cannot_self`). A stolen
  session must not outlive the act meant to recover the account, nor enrol an
  authenticator of its own.
- **Layered authorization:** middleware is the coarse gate; every protected
  mutation is decided again in a service or policy.
- **Workspace:** `GET /api/platform/workspace` tells the SPA which pages and
  capabilities to show. It fails closed (disabled account, unknown role), a
  custom role gets the staff workspace, and it carries booleans, never
  permission keys. Hiding navigation is never security.
- The SPA's `<meta name="referrer" content="strict-origin-when-cross-origin">`
  is load-bearing: a `no-referrer` policy once made same-origin API calls fail.

**Telegram bots are never merged.** Mail codes (`StarlinkHelper`), intake
(`StarlinkIntake`) and account lookup (`TelegramAccountLookup`) each own a
token, webhook route and secret, outbound client, rate limits and audit
actions. The operations-report relay is a fourth, outbound-only bot with the
same isolation. Intake identities are chat rows (`intake_senders`,
`intake_party_supervisors`, `intake_operators`); lookup users are platform users
matched by `users.telegram_chat_id`. One never confers the other.

**The Extension rule.** Effective `starlink-operations.use` lets a person
operate EVERY Starlink account through the Extension, whatever their website
scope — decided only in `OperationsAuthorizer`. `AccountScopeResolver` is
untouched, so the website, the lookup bot, exports and account CRUD keep the
person's scope. Operating is not being told: LEVANT's record, or another
account in a conflict, is shown only within website scope
(`OperationsAuthorizer::canSee()`). A Standby reactivation must be told (it
restores the recorded package), so it is refused outside that scope.

## 3. The account table

`starlink_accounts` is the single account table: inventory, activation,
operational, financial and operator-authored data in one row, with no second
account table and no synchronisation layer. The model is the authority:
`StarlinkAccount`'s `CATEGORY_*` constants and `SENSITIVE_FIELDS`.

- **Field categories.** A workflow writes only the categories it owns.
  Activation failure resets the inventory and reservation categories only.
- **Sensitive fields** — financial status, financial value, billing account and
  `ameen_code` (رمز الأمين) — need `starlink-accounts.sensitive-fields.view` to
  read or write, are omitted (not nulled) without it, and never reach Telegram.
- **`account_number`** is the immutable business key (`^\d+$` standard,
  `^M\d+$` mini; `271` and `M271` differ), not mass-assignable; new rows use
  `StarlinkAccount::createWithNumber()`. Serial, KIT, UT and ACC are unique.
- **`service_status` decides activation eligibility** (`ServiceStatus`,
  alias-canonicalising). Exactly two values allow activation, named
  explicitly: `جاهز للتفعيل` (ready stock an unknown serial may draw, by device
  type only) and `غير مفعل بعد` (a known serial awaiting activation). Everything
  else refuses — including `محجوز للنقل`, an operational hold. Never rewrite
  this as "is an approved status". Status changes go through
  `ServiceStatusTransitionService` (pool rules: no serial, no history, no
  active job).
- **Activation success** writes, in one transaction, the account name, status
  `فعال`, `activated_at`/`_by`, the serial and the hierarchy from the job (a pool
  account takes the activating branch). Nothing final is written before
  Billing confirms success.
- **Provider writes** go only through
  `ProviderDetailsWriter::updateWithoutAllocationMutation()` (allow-listed,
  event-quiet): never `financial_status` (only `financial_value_amount`, 65 /
  130, and never on an account billed from a commercial price or quote, nor
  with the fixed-plan mode armed — `isLegacyAmountPreserved()`); status only `فعال` or `إيقاف مؤقت` (`ProviderServiceState`); Starlink is
  authoritative for that one column whenever a sync happens; identifiers are
  checked against every other row first (`account_identifier_conflict`; a UT
  matches with or without its `ut` prefix); and a running activation refuses a
  write to any column it writes back (`activation_in_progress`).
- **Only a running activation freezes columns** (`ActivationOwnedAccountFields`);
  a finished one freezes nothing.
- **`payment_due_date` is derived, `payment_date` is its source.** Provider
  Sync writes the pair; `CurrentMonthDueDateRefresher` (daily,
  `accounts:refresh-current-due-dates`) re-projects the due date into the
  current month for every row whose billing day is readable. It is
  set-based — one UPDATE per distinct `payment_date` spelling, each naming that
  spelling in its WHERE so a pair Provider Sync rewrote meanwhile is never
  split — and writes through the query builder: no model events, no
  `updated_at`, no `updated_by_user_id`, one run-level audit
  (`account.payment_due_dates_refreshed`). A reader that needs the date as it
  was keeps its own snapshot — the near-due stop reminder
  (`intake_stop_due_reminders`) does — rather than holding the account.
- **A bulk edit is not a second writer.** `AccountBulkEditService` applies one
  change from a closed list (`AccountBulkOperation`) to up to 100 selected rows by calling, for each row, the
  same `UnifiedAccountService` method a one-row edit uses — its permission,
  scope check, row lock and audit — inside one transaction that locks the
  selection by primary key in ascending order and re-decides every row, so a
  refusal anywhere unwinds every row. Never on the restricted projection. A mass move opts into `AccountRelocationPolicy`
  (reserved rows, active jobs), which the one-row admin move does not.
  Contract: [ACCOUNTS_IMPORTS_MASTER_DATA.md](../contracts/ACCOUNTS_IMPORTS_MASTER_DATA.md).
- **Retired, awaiting the contract release:** `inventory_service_status`,
  `allocation_status`, `allocation_order`, the FIFO queue, `intake_parties` and
  every party column. No decision reads them and no client may send them; a
  few V1-compatibility paths still write them (activation on a legacy
  `reserved` row, the `disabled` default on create, the intake-party column on
  the classification page) until the contract release. Account visibility for
  Senders and Supervisors still filters on `allocation_status` — an open
  decision (DECISIONS: account pool visibility).

## 4. Hierarchy, scope and access control

### Hierarchy

`classifications → entities → distribution_places`, each a managed record.
Users see a Distribution Place as «الجهة الفرعية» (presentation only).

- Names match on `name_normalized`; aliases are never created automatically.
- A Distribution Place is identified by (classification, name). One place may
  serve several entities through `entity_distribution_place_assignments`;
  `distribution_places.entity_id` is origin, never current ownership.
- An Intake destination is Classification → Entity, and the Entity is its
  lowest mandatory level (2026-10-20). A Distribution Place is optional
  metadata: when a request names one it is held to a live pair with the
  Entity (`RequestDestinationService::authorizeFinalDestination()`), never a
  place alone, and an entity is never inferred from a place. A request on an
  existing account takes its Classification and Entity from the account row,
  and the row's Place only while it is still live for that Entity
  (`usablePlaceOf()`); a stale one is left off the request, never copied, and
  recorded as `place_note`. A Place never widens or moves authority.
- The Classification of a new destination is derived from its Entity for a
  Sender and a Supervisor. An Operator files inside a Classification fixed
  first (2026-10-21), from `RequestDestinationService::classificationChoicesFor()`
  — the Classifications of the same Entity query every other answer reads, so
  live assignments through `OperatorHierarchyScopeResolver`, or the reach of
  submit-anywhere: chosen when there are several, selected without a question
  when there is one. It is stored on the conversation
  (`selected_classification_id`, RESTRICT; the estate reset releases and
  expires it) and passed to the submission as `classification_id`; it is a
  navigation aid that only narrows — the Entity stays the authorisation
  boundary, must be in it at every step and at the write, and is then
  authorised exactly as without it. A branch typed by name or code is
  searched inside it and the live authorised set only (`EntityNameSearch`;
  names only where the Classification shows them on Telegram), never
  globally; only an exact code or a unique exact name chooses.
- Public codes (6 characters) name Entities and Places on Telegram; once
  assigned and communicated they are permanent. A Classification has no
  public code (`classifications.code` is an optional administrative field,
  never shown on Telegram).
- Intake submissions and activation jobs keep the three FKs and their original
  free text; read them through `hierarchySnapshot()`, never as a bare id. The
  Place FK and text may be null; a record filed with no Place is resolved with
  `distribution_place` null. An activated account takes its attempt's Place
  only while that pair is live — never a stock account's previous Place.

### Who sees which accounts

`AccountScopeResolver` is the single authority for the website, exports and
the lookup bot:

1. no `starlink-accounts.view` → nothing;
2. a Sender or Classification Supervisor → their intake assignment, checked
   first and never widened (generic scope writes refuse their rows);
3. otherwise the effective scope mode (`AccountScopeModeResolver`: the
   person's setting, else the role default): `all`, or `restricted` = the
   union of `user_scope_grants` at classification, entity, place or account
   level. **Restricted with no grants is zero rows.** A place grant reaches
   that place's accounts only — the Intake rule that a Place is optional
   (2026-10-20) never widens it to the place's Entity.

**A write's destination must be visible to its author.** The pickers lift a
Place grant to its Entity and Classification so the cascade can reach the
Place, so each level passing on its own does not mean the row will be
visible. `HierarchyValidator` therefore also asks
`AccountScopeResolver::wouldSee()` — the row filter's OR, asked of a
destination — before any create or move: a Place-scoped user cannot file at
the Entity with no Place (`distribution_place_required`) or in a sibling Place
(`hierarchy_outside_scope`). `entityWideIds()` (Entity grants plus Entities
under Classification grants, never lifted from a Place) is what may leave the
Place empty and what the Place options expand from. A detach (all three levels
`null`) leaves the account under no grant at all, so only an unrestricted user
may detach one.

Ask `AccountScopeModeResolver::isUnrestricted()` for "unrestricted".

### Permissions

`PlatformPermissionService::decide()` is the one precedence:
disabled → unknown key → billing allow-list → EXPLICIT_ONLY (named allow only)
→ the scope default (`starlink-accounts.view.all`, decided by the role alone)
→ named deny → named allow → role → no.

- Roles are records (`platform_roles`: six shipped, plus custom ones).
  Per-person rows in `platform_user_permissions` are `allow` or `deny`; **every
  reader must filter on `effect`**.
- `EXPLICIT_ONLY` keys are held by a named person only, never through a role,
  not even `admin`: account import, export and delete, scope-grant management,
  classification management, reference-data creation, data-entry management,
  activation recovery, provider-billing capture, direct capture, full
  correction, invoice settings, managing the commercial-plan catalog
  (`starlink-plans.manage` — a selling price is a money decision), and filing
  Intake requests anywhere. Grant with
  `php artisan platform:grant-explicit-permission <email|id> <key>`. "The feature
  is missing for an admin" usually means this.
- `PER_USER_GRANTABLE` keys may be a role default and a named grant.
  Moving a key out of `EXPLICIT_ONLY` widens who can hold it; never do it for a
  key that writes money.
- `billing` (the external supplier) is an allow-list (`BILLING_ALLOWED`).
- `finance` is a workspace bundle (ledger view, evidence, scoped correction and
  deletion, the sensitive-field view for رمز الأمين), not an authority. It never
  holds capture, full correction, invoice settings or day settlement.
- Changing a user's role is still an admin-role action. `PermissionManagerGuard`
  keeps at least one active holder of `platform.permissions.manage`; if every
  manager is lost, recovery is the grant command above.
- **Central Access** (`/admin/access`) shows one person's whole access, built by
  `UserAccessSummary` from the owning authorities; the page computes no
  precedence. Permissions and scope keep separate managers.

### Intake identities

- `RequestInitiatorResolver` resolves a Sender (its entity grants), a
  Classification Supervisor (one classification) or an Operator (its assigned
  classifications). A place grant confers no submission authority; an admin
  files nothing as a branch.
- **Submission scope is not account scope.** Where a requester may file is
  `RequestDestinationService`; `starlink-intake.requests.submit-anywhere`
  widens it for an existing requester only. It never touches
  `AccountScopeResolver`, so account table/detail/lookup/export scope does
  not move. `TrustedOwnRequestPolicy` decides whether a trusted initiator may
  settle their own request, from assignment scope rather than this exception.
- Managing Operators, Supervisors and Senders is delegated by named keys —
  three per type (the record, where it acts, its Telegram chat) — decided only
  by `IntakeIdentityManagementAuthorizer`. A compound act needs every key it
  uses; a chat key also needs its type's record key; nobody changes where their
  own identity acts (`cannot_self`; an admin's own Operator classifications
  excepted).
- **Two surfaces write where an Intake identity acts.** Besides the Operator,
  Supervisor and Sender pages, the Classification page
  (`ClassificationIntakeConfigService`, behind the `EXPLICIT_ONLY` key
  `master-data.classifications.manage`) attaches and detaches Operators and
  Senders and adds and moves Supervisors. Every self rule must hold on both
  surfaces, decided by one method both call — as
  `OperatorClassificationAssignmentService::refuseOwnOperator()` is for
  Operators; adding oneself as a Supervisor is refused on both. Open: the
  Classification page's Sender attach / detach and its Supervisor move
  (`moveSupervisor`, the deprecated party endpoint) do not yet check whether
  the record is the actor's own.
- Accepting an invitation provisions user, role and assignment in one
  transaction. A record with history cannot be deleted, only disabled;
  deleting its user retires it through the same services
  (`UserDeletionService`).
- **The chat is the person's, and every Intake role follows it** (2026-10-16).
  `users.telegram_chat_id` is the one personal chat — also the lookup- and
  mail-bot identity. Linking, relinking or unlinking it (`TelegramLinkService`,
  on every surface) moves every Sender, Supervisor and Operator row linked to
  the user in the same transaction, under the lock on the user row
  (`IntakeIdentityLinkGuard::followUserChat()`); unlinking leaves the rows on
  the `pending:` placeholder. A chat another identity already answers to —
  somebody else's row or a compatibility row — is refused
  (`intake_chat_in_use`), never taken over. A phone change is one relink on
  the Users page. The bot reads the same rule: a linked row answers only while
  its user holds that chat and is not disabled (`answeringTo()` on the
  models; `ApprovalCardRecipients` for approval cards); a row with no user is a
  compatibility identity from before accounts and answers by its own chat.
  A row adopted for an existing user takes the user's chat. A role change that
  would leave an active row describing somebody without its role is still
  refused by name (`intake_identity_linked`), and putting a row back on the
  rota re-checks role and chat (`activationConflict()`, `telegram_conflict`).
  **There is no second writable copy** (2026-10-17): a row's `telegram_id` is
  a mirror the bot's routing reads, written only by `TelegramLinkService`
  (through `followUserChat()`), by creating the row from the user's current
  chat, and by releasing it when the person is deleted. Sender and Supervisor
  pages link a chat through `TelegramLinkService`; the Operator page names
  only the Platform User (`OperatorTelegramBinding` copies the chat, refusing
  a user with none as `intake_operator_user_unlinked`) and takes no
  `telegram_id` anywhere. A drifted row is repaired by relinking the user.
- **No Intake identity is administered from the bot** (2026-10-16). The bot
  administrators' commands (`BotAdminService`) say where to go and change
  nothing; a Classification Supervisor is added for a Platform User only
  (`supervisor_requires_user`); Senders are written only on «المرسلون»
  (`/senders`).
- **New Activation is not Operator work** (2026-10-16).
  `IntakeSubmission::NOT_OPERATOR_WORK` and `scopeOperatorWork()` are the one
  definition: the Operator notification, `/mine`, a request's card and note in
  the Operator bot, the Request Center's assigned list and its update, the
  operations workload and the deletion blocker for owned requests all read it,
  and a New Activation is filed with no owning Operator. Only an administrator
  writes its status or note, and only while it is pending. **No Operator is
  told anything about one** (2026-10-17): a «الايميل مستخدم» rollover needs
  nobody (the audit and the attempt history record it; a shortage that lasts
  is the `waiting_for_account` operational alert), and a known-serial hold
  needs a person, so it is the `known_serial_hold` operational alert
  (`ActivationOperationalNotifier`, to the bot administrators who receive
  operational alerts, once per attempt). The Operator notices owed before are
  retired by the activation recovery, never sent; a retired hold notice
  raises the hold's alert if the attempt is still held
  (`ActivationOperatorNoticeService`).
- **A request is worked by its owner, and claimed when several could own
  it** (2026-10-22). `IntakeRoutingService::autoOwnerFor()` makes the single
  eligible Operator the owner at filing, or nobody. Every work action —
  completion, status, note, conversion, supplier handoff — asks
  `IntakeAuthorizationService::operatorMayWork()`: owner AND
  `operatorCanManage()` (the Classification, read live), so the owner column
  alone authorises nothing. `RequestClaimService` decides a claim under the
  request row lock — active Operator, usable user, holds the Classification,
  `isOperatorActionable()`, nobody owns it yet — and audits
  `intake.request.claimed` / `intake.request.claim_refused`. The bot's `cl:`
  button and `POST /api/platform/requests/{id}/claim` both call it.
  `RequestOfferCards` sends and records every claim card
  (`intake_request_offers`, including a near-due warning drawn on an unowned
  stop) and, after a claim, edits the claimant's into their working card and
  deletes or tombstones the rest; presentation only — a card left behind is
  refused when pressed. `RequestOwnershipReleaseService` returns a pending
  request to unowned when its owner is switched off, removed, disabled or
  loses the Classification (the Operator page, the Classification page, the
  Users page), or is found ineligible when the request is announced; audited
  `intake.request.ownership_released`, offered again, never reassigned.
- **«إضافة حساب تقني» is a registry type like any other** (2026-10-22).
  `TechnicalAccountAdditionCommand` asks its three questions through the
  shared `DeviceIdentifierStep`; `TechnicalAccountDetails` is the one rule for
  its two answers, applied by the wizard, the web form and again by
  `SenderRequestSubmissionService` at the write. `CommandRegistry` gives it
  `NotRequired` approval and the existing-account destination;
  `RequestLifecycleEffect` has no row for it, so completing it writes nothing;
  `RequestConversionService` and `SupplierHandoffEligibility` exclude it. The
  answers appear on the Operator card (`IntakeMessageCatalog::operatorCard()`)
  and the Operator projection (`RequestCenterProjector::forOperator()`) only.
  Menu buttons start every public type through `PublicRequestTypes::
  keyForCallback()`, with no branch per type.
- A private chat with no intake row is silently ignored — the first thing to
  check when "the bot does not answer".

## 5. Telegram is a third-party channel

Everything rendered to Telegram crosses a third party and stays on phones the
company does not administer.

- Distribution-place names never reach Telegram, and neither do
  Classification names, with one exception (2026-10-21): the Classification
  question an Operator of several is asked (§ 4) shows the names of the
  active Classifications they are assigned to now
  (`ClassificationChooserNamePolicy`), as button captions only — the button
  carries the id, and no message text, review, card or other recipient ever
  gets the name. An option reached only through submit-anywhere is not
  theirs and is drawn by its branches (`ClassificationChoice`). Senders and
  Supervisors are never asked. An entity name appears only where its
  classification enables `telegram_show_entity_names`
  (`EntityTelegramNamePolicy`), and never in the supplier's activation
  dispatch or the Data Entry group.
- Intake bot messages are plain text (no `parse_mode`), so user-typed text
  cannot inject markup. The lookup bot sends MarkdownV2 and the mail-code bot
  Markdown; both escape every interpolated value.
- Request references are 8 characters from an unambiguous alphabet, never the
  row id. Looking one up finds only the requester's own requests (or a
  Supervisor's classification); "unknown" and "not yours" are the same reply.
- The lookup bot only reads, through `AccountScopeResolver`; "no such account"
  and "outside your scope" are the same reply. Financial fields appear only on
  the full card with the sensitive-field permission; notes only with
  `telegram-account-lookup.notes.view`.
- A webhook answers 200 once its secret is accepted, even when processing fails,
  and deduplicates by `update_id` with a unique insert into the bot's own table
  (`intake_telegram_updates`, `starlink_helper_telegram_updates`,
  `telegram_lookup_updates`), claimed before anything reads or writes.
- On the intake webhook, `DataEntryTelegramDestination` recognises the exact
  Data Entry chat/topic pair saved in the bot settings
  (`activation_group_chat_id` + `data_entry_group_topic_id`). Both the webhook
  relay exclusion and the bot's group handler use that same matcher. The
  explicitly configured legacy inbound room
  (`starlink_intake.activation_data_entry.group_chat_id`) remains supported,
  including General and its other topics; the saved activation group alone
  does not claim its other topics. Matching selects the handler, never the
  actor's authority: block markers, the human `from.id`, and the service's
  active-user/permission checks still decide whether anything is applied.
- **An active Sender's or Classification Supervisor's support conversation
  goes to their Operators' Relay Groups, and nowhere else** (2026-10-22
  routing, extended to Supervisors 2026-10-25). Formal requests belong to the Classification
  (its Intake Group, `routableGroupFor()`); support conversations belong to
  the Operator. `RelayBotService` and the outgoing mirror in
  `IntakeTelegramClient` read one authority,
  `IntakeRoutingService::relayDestinationsFor()`: the relay group of each
  eligible Operator serving the requester's CURRENT Classification (active,
  user usable, still assigned, `relay_enabled`, a valid `relay_chat_id`),
  deduplicated by chat. No eligible group means no relay and a logged
  `intake.relay.destination_missing` — never the Intake Group (the
  2026-10-16 to 2026-10-22 destination), another Operator or an environment
  group. A reply is delivered only from a group that is a current destination,
  a request topic is never a conversation, and a reply reaches the person only
  while their Sender/Supervisor identity still answers to that chat; a stored
  mapping is never authority.
  `intake:report-relay-destinations` reports stale mappings and, per
  Classification, its Intake Group and Operators' relay groups.
- **An announcement reaches only whom its sender may address**
  (2026-10-16). `AnnouncementAudienceResolver` resolves the saved audience on
  every preview, save and send from the actor's own account scope; a
  Classification outside it, or a named person with no Intake identity inside
  a limited scope, is refused, never narrowed. Recipients are deduplicated by
  chat. Each send is an `intake_announcement_runs` row with its own text,
  audience snapshot and deliveries; one run sends at a time per announcement,
  and one quiet for 15 minutes is closed by the next send. Delivery history
  names the recipient and the outcome, never their chat.
- A Sender's or Classification Supervisor's private support chat is mirrored
  into the Relay Groups of their own Classification's Operators (above),
  except a request draft opened while they hold
  `starlink-intake.requests.submit-anywhere`: `IntakeRelayPolicy`
  holds the whole draft out of the relay. The relay is never re-routed to the request's
  Classification. A filed request's message reaches the relay only when the
  request Classification is the requester's current relay Classification;
  `RequestNoticeRelay` and `RelayBotService` compare and deliver from one
  destination resolution, so a stored historical thread is never authority.
- Bots never create users or master data. An unknown chat is told
  "unauthorized" with its chat id; an unknown or out-of-scope code gets the
  same reply as an unknown one.

## 6. Data sources of truth

| Fact | Authority |
|---|---|
| Account identity, hierarchy, LEVANT's financial status | LEVANT (`starlink_accounts`) |
| Line status at the moment of a sync | Starlink, via Provider Sync |
| Legacy package classification | `ProviderPlanValue::classify()` on the server |
| Exact fixed plan from provider read evidence | `ProviderFixedPlanResolver`, separately reviewed base/family/recurring signature |
| What the supplier was charged | `provider_billing_entries` |
| What a classification owes | customer invoices (`Services/ProviderBilling/Invoicing/`) |
| Which billing mailbox an account uses | `BillingAccountAllocator` assigns it, and is the only writer that checks capacity; the web edit, Excel sync, Smart Import, the Telegram data-entry block and the backfill command also write the column |
| Who did what to a Starlink line | `starlink_operation_events` (append-only) |

### Product classification and provider writes

`ProviderPlanValue::classify()` returns a package and how it is known:
`known_product_id` (an id in `KNOWN_PRODUCT_IDS`, exactly as captured),
`description` (Starlink's words, or an id that matches only once normalised)
or `unknown`. Legacy display, comparison and a sync's 65 / 130 accept either;
the separate fixed-plan mode suppresses the legacy amount write and compares
exact commercial identity instead. **A
provider write — a plan change (both products) or a Standby reactivation (its
target) — accepts only `known_product_id`**; the plan-change claim
re-classifies both ids on the server. `KNOWN_PRODUCT_IDS` is the write
allow-list: an id joins it only after a read-only capture of a real account.
The extension holds no product table.

**Dynamic commercial plans.** Web/Telegram New Activation and Plan Change use
published catalog selections with separate selling prices and supplier costs.
Dynamic Plan Change carries current/target commercial IDs, independently of
allowance, plus immutable labels and a price/timing snapshot. The extension
selects only the approved request's mapped SKU from that exact line's fresh
change-options. `PlanChangeExecutionService` locks account, request, plans,
products and mappings before opening any consistent-read authorization snapshot,
then grants one execution. `account_provider_plan_readings` records the latest
clean LIVE SKU, line, subscription reference and observation time independently
of financial value; an unknown current SKU cannot fall back to old money.
Identity changes emit transactional `account.provider_plan_identity_read` audits;
verified commercial application emits `account.commercial_plan_applied`.
Verification applies the frozen commercial price to future customer billing;
regeneration retains issued invoice snapshots. Supplier billing remains unchanged.
The legacy payload and behavior remain when the feature flag is OFF.
New captured products remain unknown until an administrator with
the existing `starlink-plans.manage` permission explicitly classifies them.
The classification is audited and repeated read-only captures preserve it.
A fixed plan maps only to an approved subscription product, a data-block plan
only to an approved `data_block_base`; access fees, Standby, recurring blocks
and one-time top-ups map to no plan. Even an approved mapping is not write authority: the live
line must offer the exact SKU and timing, and the execution claim rechecks the
active plan and mapping. `commercial_plan_prices` are append-only versions in
integer minor units + currency, requests retain their request-time selling-price snapshots, and issued invoice
items retain their own immutable amounts; supplier billing rules remain separate. Services live in
`app/Modules/Accounts/Services/Plans/`; `MinorUnits` does currency-aware
conversion with an overflow guard (`MoneyCents` stays the pinned two-decimal
legacy path). Managed
under the explicit-only `starlink-plans.manage` permission. The whole catalog is
gated by `PLANS_DYNAMIC_CATALOG_ENABLED` (default off): while off,
`ProviderPlanValue` remains the source of truth and no new customer-facing selection
reads the catalog. Existing stored request snapshots remain readable. Scheduled
provider writes additionally require `PLANS_DYNAMIC_SCHEDULED_WRITES_ENABLED`,
default OFF pending authorized real-provider validation; fixture tests cannot
prove the provider integration. `LegacyPlansCatalogSeeder` represents today's 100 GB and
Unlimited plans in it, deriving every SKU and region from
`ProviderPlanValue::knownProductIds()` so nothing is invented. Its consumer
offer projection is allow-listed: LEVANT's selling amount and currency may be
shown, but internal cost, tax, fees, account constraints and Starlink reference
prices are not returned.

**Reviewed fixed-plan read signatures** are distinct from write mappings.
`ProviderFixedPlanResolver` reads `provider_fixed_plan_read_maps`: exact base
SKU/family and recurring SKU/units/unit bytes resolve to an approved fixed
plan+immutable price version. No write eligibility is added to the provider
catalog. `ProviderFixedPlanBinding` runs in provider sync's account-first
transaction, behind a separate default-off switch; shadow is non-mutating,
live updates the commercial pair only. Fixed mode preserves legacy money;
same-plan observations preserve historical frozen price versions. The extension
shows the account's stored identity separately from this read match. See the
operations/provider-sync contract for held states and chronology.

**Data-block plans** (Local / Global Priority and the like). A plan's
`configuration_kind` is `fixed` (one product, one price — every plan before
this) or `data_blocks`, set at creation and never changed. A `data_blocks` plan
sells published **configurations** (`commercial_plan_configurations`: block
size → quantity, one row per combination, published separately for New
Activation and Plan Change). Its quantity limits are
`commercial_plan_block_rules` plus the plan's `min_total_blocks`, all entered by
an administrator; a plan with any limit unset sells nothing, and the 0–9 / 0–40
seen on one Starlink screen are not constants. One limit is Starlink's, not the
administrator's: a configuration carries at least one block in total (a size
may be zero), so `min_total_blocks` is at least 1 and `ConfigurationRules`
refuses an empty configuration at creation, publication and every quote —
whatever minimum a plan was saved with. Every offer re-checks the
current rules, so tightening a rule withdraws configurations it now forbids.
Two pricing methods, never combined (owner, 2026-10-30): `fixed` sells each
configuration at its own final price (`commercial_configuration_prices`) or
not at all; `component` sells base (`commercial_plan_prices`, which for these
plans is the BASE price) + Σ quantity × unit price (`commercial_block_prices`),
except that a configuration with its own fixed price is sold at that price
instead — it replaces the formula and is never added to it. All of these are
LEVANT selling prices typed by an administrator: no provider price, cost or tax
enters them, and a component missing in the requested currency (or carrying
another exponent) leaves the configuration unpriced — nothing is converted.
`ConfigurationQuoter` prices; `PlanConfigurationService` and
`ConfigurationPriceService` are the writers, under `starlink-plans.manage`,
audited, every price version append-only with a DB-held one-open-version index.
A `data_blocks` plan never appears in `offer()` or
`customerOffersAnyRegion()` — its single price row is only the base — but in
`configurationOffersAnyRegion()`, which returns the final price and a
`pricing_token` (a fingerprint of every version and amount used), never the
components. A requester chooses a configuration by id plus that token; the
filing prices it again inside its transaction, refuses a different token
(`commercial_plan_unavailable`), and writes a **`commercial_price_quotes`**
row — insert-only, undeletable — holding the quantities, method, every version
id and unit amount, and the final price. The request, its activation attempts
(rollover included) and, on activation success, the account carry
`commercial_price_quote_id`; an account carries a quote or a fixed price
version, never both (activation and plan-change application each write one and
clear the other). `InvoicePopulation` bills a quote's final price exactly like
a fixed version — USD/2 places only, free outranks it in a period not yet
issued, and an issued row keeps its bucket (DECISIONS, 2026-10-31) — and invoice
items freeze `commercial_price_quote_id` so regeneration never re-prices an
issued period. A data-block plan's own price version (its base) never prices an
invoice or an approval on its own. Supplier billing reads none of this.

**Data-block writes: built, disabled, unproven** (owner, 2026-10-31). The
fixed-plan write still sends only `{}` and refuses any option carrying
`dataBlocks` or a data pool (`extension/ops/reactivation.js`), and any fixed
plan change on a line that has a pool (`DATA_POOL`,
`extension/ops/plan-change.js`). Two Priority writes exist beside it, both
READ from Starlink's own page code on M2049 and never sent
(`extension/ops/data-block-change.js`):

- a **switch** from a fixed plan to a data-block configuration — the same
  `…/product/{base}/update?schedule=` request with
  `{"recurringDataBlocks": [{productId, count}]}`, from a line with no pool;
- a **monthly block change** on the SAME data-block plan — `POST
  …/data-pool/{pool}/bulk-reserved-data-blocks` re-stating every block of the
  base with `applyToCurrentMonth: false`, so it renews from the next cycle
  only (owner, 2026-10-31; Starlink's "add to this cycle" is not built).

`PlanChangeExecutionService` grants either only while
`PLANS_DATA_BLOCK_WRITES_ENABLED` is on (default off; it requires the catalog
and configurable flags too, and a next-cycle grant the scheduled-writes flag),
and only for an account named in `PLANS_DATA_BLOCK_WRITES_ACCOUNTS` (empty:
none); off, every data-block claim is refused `configurable_execution_unproven`
exactly as before, and account-context names no data-block request. One
data-block execution at most is in flight per account, whatever request it
serves: the pool reading the checks rest on is the last sync's, and nothing
syncs after a scheduled write. A grant records its kind, the configuration's blocks
(`target_blocks`, from the frozen quote, each size named by the target plan's
approved block), the quote and — for a monthly change — the pool, after
checking the line is still on the request's plan and product, the line and
subscription the last sync read, LEVANT's own reading of no pool for a switch, and for a monthly
change the same pool, the configuration LEVANT and Starlink agree the line is
on (`DataBlockCurrentConfiguration::confirmed()`) and nothing already
scheduled. Leaving Priority, Local ↔ Global and Priority → Priority on another
plan are refused `data_block_transition_unsupported`: Starlink's help centre
says an immediate change forfeits unused priority data, and no rule for that
is decided. The extension writes only when the grant is exactly the blocks the
dialog showed. The grant also refuses a frozen configuration with no block,
and any block of the plan that does not belong with the base it writes to
(`DataBlockProductFamily`, the admin rule held again at execution). A monthly change is dated by the end of this cycle as
Starlink's pool states it, never by a date LEVANT works out. Either write is
verified only when a sync shows THIS cycle's blocks equal the target
(`confirmDataBlocksFromLiveSync`) — never by the claimant's `verified`
report, which is refused, and never by the product-based confirmation.
Verified, the account takes the configuration's frozen quote. Conversion offers fixed
targets only.

**Priority products and data pools** (read-only, M2049, 2026-10-31). A
Priority line's subscription IS its terminal access fee
(`cy-consumer-local-priority-terminal-access-fee`); its data lives in a
**data pool** the subscription names (`dataPoolId`). `ProviderDataBlockProducts`
is the server's list of the eight ids that read showed — each Local and Global
base, 50 GB / 500 GB recurring block and 50 GB top-up, with its family and size
— and is deliberately apart from `KNOWN_PRODUCT_IDS`: none prices as 65 / 130,
none opens a fixed-plan write. Provider products gain two types,
`data_block_base` and `data_top_up`. A recognised id holds the type the read
showed: a capture sets it over an earlier capture or classification (audited
with what it was), no one may reclassify it, and only that type approves it —
a classification of it counts for nothing, so an access fee classified as a
fixed plan's subscription before the server knew it is not one.
`ProviderPlanValue::classify()` answers `unknown` for a recognised id before
any description is read, so no wording makes Priority Roam. Any other id stays
`unknown` — the size and role the capture read from `dataBlockProducts` are
kept in `metadata` as evidence for whoever classifies it, never as a type; the
first size read stands, and a later different one is audited as a conflict. A block rule's provider product must be
an approved recurring block of the rule's own size where a read showed one
(`block_product_size_mismatch`), of the same Priority family and region as
every base the plan maps (`DataBlockProductFamily`): a Global block behind a
Local plan, or a CY row on a GR base, is refused by name, and so is a block
whose family no read showed — never inferred from the id's words. Mapping a
base beside blocks it does not fit is refused the same way, so a plan mapped
to two regions or two families names no block at all. `CommercialCatalogQuery::planForProduct()`
resolves a base only to a data-block plan and a subscription only to a fixed
one, so `ProviderPlanIdentity` names a Priority line's plan and never reads it
as Roam.

A clean LIVE sync records the line's pool beside its product
(`account_provider_data_pool_readings`, `ProviderDataPoolIdentity`, under
`PLANS_DYNAMIC_CATALOG_ENABLED`): the blocks that renew each cycle
(`reservedDataBlocks`) and this cycle's (`dataBlocks`, prorated when bought
mid-cycle). A line read without a pool records "none"; a pool the extension
could not read keeps the last reading. `DataBlockConfigurationComparison` sets
the account's frozen quote beside the recurring blocks — `matches`, `differs`
(with why) or `not_comparable` — for account-context's `data_blocks`, the panel
and the read-only `accounts:provider-plan-mismatches`. Account-context returns
null for that quote-only comparison on an existing fixed commercial agreement with no
dynamic quote; its separate `fixed_plan_match` projection owns fixed identity,
including unread/unmatched evidence and real disagreements. This presentation
boundary neither declares a match nor changes the legacy report command.
Nothing here writes a plan, a price, a financial value or a commercial identity:
the estate is reconciled by hand (DECISIONS, 2026-10-31).

`/admin/plans` is offered only to a person holding that same explicit-only
permission. Its session API reads and writes the LEVANT catalogue through the
versioned services; prices are append-only and mapping changes are audited.
Provider products have no manual create or edit route. The Extension may capture
bounded product id, name, description and currency fields from the existing
read-only Starlink change-options response. The capture route stores no line or
account identifiers and no provider price; the region is taken from the product
id prefix. A new id remains `unknown` and cannot be mapped or written until it
is added to the server's confirmed provider-product list. A capture alone never
grants authority for a provider write.

### Billing mailboxes

`BillingAccountAllocator` gives an account its Starlink billing mailbox
`bg.<day>[.<NN>]` (`BillingAccountKey`; Starlink spells it with `-`). Days 29–31
use 28. A mailbox holds 75 accounts (stored plus active reservations); the
allocator walks `bg.D`, `bg.D.01` … and takes the first with room. One lock row
per billing day serialises allocation; reservations expire lazily after ten
minutes. Operators of the Extension reserve, commit or release; the client may
never name a mailbox. The live provider billing day selects the family. A
readable stored mailbox is reused only if its family matches that day; a
different family reserves new capacity without changing the account yet.
`previous_billing_account` on the reservation snapshots the value it will
replace. After the provider CREATE succeeds, commit replaces only that value
(or accepts the already-committed target); an intervening edit, including a
clear, refuses with `billing_account_conflict`. A held reservation is checked
before reusing any stored assignment: its day must match, and its baseline
must be unchanged unless the stored value already equals its target exactly.
An unreadable stored mailbox still fails
closed rather than guessing a replacement. Back-office tools:
`accounts:backfill-billing-accounts`
(dry run unless applied; any problem refuses the whole apply) and
`accounts:billing-capacity` (read-only).

### Supplier ledger

`provider_billing_entries` is authoritative for supplier cost only — never for
identity, classification, status or allocation. The supplier's extension is
evidence, never authority.

- Each row keeps a snapshot (`acc_snapshot`, `billing_account`) beside its
  current link; the snapshot never changes. Deleting an account keeps the row.
- A correction edits the amount in place and its audit row is the only history;
  a delete is logical and removes the whole correction family. Every total reads
  `ProviderBillingEntry::current()`. A full correction (which payment a row is)
  is its own permission and re-derives everything it implies.
- Correction, deletion and the supplier's review queue are bounded by the
  caller's `ProviderBillingViewScope`; unknown, not-yours and deleted all answer
  404. `AccountScopeResolver` deliberately does not apply to the ledger.
- `paid_on` (the day the provider took the money, on the Europe/Istanbul
  business calendar) files a row; `recorded_at` is when it was registered. The
  billing cycle comes from Starlink's published current cycle and fails closed;
  a supplier may supply a cycle start only when Starlink publishes none. A
  recheck re-runs the server's resolver on fresh provider evidence and never
  overwrites a manual correction.
- Amounts are whole dollars on input, two decimals in storage, summed in integer
  cents; no money is computed in JavaScript.
- Captures never store customer personal data. Invoice evidence images are
  sniffed by content, served with their stored type and `nosniff`, never
  re-encoded, and kept off the public disk. A supplier reads only the dates
  their assigned mailboxes bill on and can never withdraw an image: withdrawal
  needs `provider-billing.correct` and the unrestricted Finance view.
- Invoice attribution by payment `publicId` is retired from operations; existing
  attribution rows remain historical evidence.

### Customer invoices

Membership is `paid_on`, inclusive, within server-generated periods. The export
in use is the **whole current month** (`InvoicePeriod::month()`, index `m`): the
month is the provider-billing business month (Europe/Istanbul), pinned when the
request starts, and the applicable set is generated whole each time. The two
half-month halves (`InvoicePeriodPolicy`, indices `a`/`b`) are retired from new
exports — the SPA no longer offers the picker — but already-issued half-month
batches stay downloadable by their own batch id, unchanged.

The month-end amount owed is `CustomerDueAmount::forSupplierRatio(A, B, S,
isFree)` per applicable paid record, where **A** is the supplier amount
(`provider_billing_entries.amount_usd`), **B** the supplier baseline price of the
account's fixed plan in force at invoice time, and **S** our selling price. The
branches: free → 0; `A = 0` → 0; `A < B` → `(A/B) × S`; `A = B` → `S`; `A > B` →
`S + 1.25 × (A − B)`. Computed in exact integer/rational arithmetic and rounded
**once** to the nearest whole US dollar (0.50 up), never any intermediate
rounding, bounded (`MAX_RATIO_MINOR`) against overflow. The 1.25 markup applies
only to the excess over the baseline.

**The supplier baseline (B) is a new, distinct field**
(`commercial_plan_prices.supplier_price_minor`, and the parallel columns on
configuration/block/quote prices), separate from `cost_minor`, which keeps its
own meaning and data. It is effective-dated and immutable like the sell price; B
is never guessed or back-filled.

A non-free, applicable row that cannot be priced — no resolvable fixed plan, no
supplier baseline in force, no agreed sell, a negative supplier amount, or a
configuration account with no fixed supplier price — **refuses the whole ZIP**
(`InvoicePopulationIncompleteException` → 422 `invoice_population_incomplete`,
carrying `rejections[] {entryId, accountNumber, reason}`): nothing is written and
no price is guessed. Finance fixes the named accounts and re-exports. Free
accounts are exempt (due 0); a genuine zero supplier payment on a non-free
account still requires a valid baseline and sell (0 ≠ free ≠ missing).

**Which plan a row is priced on.** A month still running — the only month the
generate action issues — is priced on the plan in force at issue, as before,
including after a change earlier in that month; history is not read for it.
"Running" is decided at the instant the action chose the month, so an issue
that waits past midnight for the month lock still prices the month it chose as
running. A row no revision issued in a month that has **closed** is priced from
the plan and price version the account was on when that month closed, read
from the plan history (`account_commercial_plan_periods`,
`AccountCommercialPlanHistory`), not from the account's current plan — a plan
changed in November never re-prices October (DECISIONS, 2026-11-14) — and only
where the history recorded that plan with a known start. B is that plan's
baseline in force at issue (unchanged). The generator prices any month it is
asked for by this rule; the product asks only for the current one.

The history is append-only, with at most one open row per account (a unique
`open_slot`). Every writer of an account's plan fields — the edit
form (`AccountCommercialPlanChange`), the fixed-plan sync
(`ProviderFixedPlanBinding`), the manual «تم التغيير» completion, a verified
execution, a New Activation and the legacy backfill — records the change inside
its own transaction at the instant it is written, with its source and
reference; nothing is backdated, and `PlanHistoryWriterCensusTest` fails on a new
writer that does not record. The first recorded change also records the state it
replaced, from an unknown start (`effective_from` null): evidence of what was
replaced at that instant, never of an earlier month. **History is evidence only
from when it was recorded.** `stateAt()` answers a closed month only from a row
whose start was recorded (coverage `recorded`; a running month is answered by
the current-month rule, coverage `in_force_at_issue`). A closed month with no
row at all, before the first recorded start, or inside that replaced state
refuses the whole ZIP with `plan_history_unknown` — nothing is back-filled or
guessed, so at deploy every account's closed months refuse. A closed month the
history covers but cannot vouch for — its open row disagrees with the account,
or a recorded change replaced a state history did not hold — refuses with
`plan_history_out_of_step`.

Each issued item snapshots its inputs — `supplier_amount_minor`,
`supplier_baseline_minor`, `sell_price_minor`, `pricing_policy` — so a later
price edit cannot rewrite an issued invoice. Issued revisions and artifacts are
immutable (`InvoiceFingerprint`; legacy batches via
`CustomerDueAmount::legacyContract()`). A regeneration keeps each row the
period's latest revision holds in the free bucket it was issued in
(`provider_billing_invoice_batch_items.is_free`, read from the due on items
issued before it existed), so free status reaches only periods not yet issued
(DECISIONS, 2026-10-31).

Billing targets **fixed plans only**: no account is on a data-block/composite
plan today, and new configuration creation and selection are hidden behind the
`accounts.dynamic_plans_enabled` flag (default off), re-enablably, with the
configuration code and data preserved. The legacy A/B `forEntry()` tiers
(`مجاني` → 0; supplier 55 → 65; below 55 with a 65 financial value → 65; below
120 → 130; otherwise supplier × 1.25) remain only for regenerating already-issued
half-month batches.

## 7. The Starlink extension

`extension/` is one sideloaded MV3 extension: the mail helper (verification
codes, password-reset links) and the LEVANT operations workspace inside
Starlink's own website. Internals: [extension/README.md](../../extension/README.md);
rules: [`.claude/rules/chrome-extension.md`](../../.claude/rules/chrome-extension.md).

- **Identity.** The pinned `manifest.key` gives the stable id
  `fhkdgaoppgkccolanmbiifjhfehneihb`; regenerating it breaks every pairing. The
  bearer token lives only in the worker; the worker is the only writer of the
  token and the pairing marker, and everything kept across a re-pair (event
  outbox, auto-sync queue) is bound to the pairing it was made under. LEVANT is
  called only from the worker; Starlink only from the page, with the employee's
  session.
- **Workspace.** On the account page LEVANT is a full-screen workspace. The
  service line comes from Starlink's own line list (several lines → the
  employee picks; none is assumed). Starlink reads are labelled by source and
  are GETs, plus one proven read-only telemetry query. LEVANT's record comes
  from `POST /api/starlink/operations/account-context`. Plan and device
  identity are compared: an identified account is not necessarily a
  synchronised one. «تحليل الاستهلاك» (`ops.usageAnalysis`, 0.11.0) analyses
  the billing cycles of the usage document the workspace already read for the
  selected line (`ops/usage-analysis.js`, a pure policy); it asks LEVANT
  nothing and drops an answer for a line that is no longer on screen.
  «🩺 تشخيص الحساب» (`ops.diagnostics`, 0.14.0) is a second read-only pass that
  judges whether the service is working and why not — travel restrictions
  (enforced vs approaching), account suspensions, a device the network is
  disabling, registration state and device-reading freshness — as one
  structured JSON for Hermes, every condition kept with its own evidence and
  never collapsed into one status. It reuses the panel's Starlink parsers
  (`ops/diagnostics-report.js`), reads through the same door set as the
  inventory report, and leaves `service_status` meaning unchanged (DECISIONS,
  2026-10-28).
- **Actions.** Each action is described once (`ops/action-catalog.js`) and run
  only through `ops/action-registry.js`, from the menu, shortcuts or the panel.
  Only trusted input acts; shortcuts use `KeyboardEvent.code`; a lock is never
  stored as availability.
- **Provider writes** (reactivation, plan change, pause, billing contact, data
  sharing) re-read Starlink after the employee confirms, send at most one
  request, take success from a read-back rather than the HTTP status, and never
  re-send an unconfirmed write. A plan change also needs an approved Intake
  request and LEVANT's execution claim; both writes that pick a product need
  server-known product ids. A billing suspension (Starlink's category 1) blocks
  every reactivation. Entering Standby is never automated.
- **Events and sync.** Operation events go through a durable outbox and are
  filed at operation time. After a successful operation the worker keeps one
  durable sync request per line until LEVANT answers. The page observer watches
  an allow-list of five Starlink routes and posts only derived facts.

## 8. The Excel / Data Entry bridge (transitional)

LEVANT intends to retire the operational Excel workbook, but it is a
production dependency today and the cutover is not done.

- `integrations/levent-excel-sync/` (VBA in the workbook) syncs selected rows
  to `POST /api/accounts/excel-sync/rows` and creates confirmed reference data
  through `/api/accounts/reference-data/{preview,apply}`. Field contract:
  [EXCEL_ROW_SYNC_CONTRACT.md](../unified-accounts/EXCEL_ROW_SYNC_CONTRACT.md);
  installation: [INSTALL.md](../../integrations/levent-excel-sync/INSTALL.md).
- Data Entry work items (`activation-data-entry`) are the follow-ups the
  workbook side still owns ([WORKFLOWS.md](WORKFLOWS.md) § 8). A `plan_change`
  item is queued by `PlanChangeDataEntryFollowUp` inside either the provider
  verification transaction or the authorised manual completion transaction.
  Provider evidence is its `plan_change_execution_id`; manual evidence is an
  immutable `plan_change_completion` snapshot, with no execution FK. The
  first-created item keeps its source and status under the unique
  `(submission_id, operation)` key, and only its creator schedules the notice
  after commit (`DataEntryNotifier::notifyPlanChange()`). The task model owns
  the safe pair/source projection used by Telegram and the website.
  A verified report takes the account row before the execution row, the order
  a sync takes them. Manual completion takes a shared account lock before the
  request lock and revalidates the request identity/revision after authorisation,
  so a task's account/request foreign keys do not reverse that lock order.
  The passed request is only a lock hint; it starts no earlier database read
  snapshot. The completion also rereads the same Operator/user after waiting,
  and Telegram rechecks the original chat binding. A disabled or rebound
  identity cannot retain authority through the caller's cached model.
- **Smart Import** is the one bulk path (`.csv`, `.txt`, `.xlsx`, `.xlsm`):
  - a preview writes nothing and belongs to its creator; apply is queued,
    re-resolves the actor, scope, file hash and every row, and commits in
    chunks that resume after interruption;
  - accounts match on `account_number` only; other identifiers guard against
    conflicts across the estate; identical duplicate rows collapse, differing
    ones block;
  - only whitelisted columns are written (`AccountRowDiff::IMPORTABLE`); notes
    need `starlink-accounts.notes.update`, and the financial columns
    (`StarlinkAccount::sensitiveColumns()`: financial status, price, billing
    account, رمز الأمين) need `starlink-accounts.sensitive-fields.view` — the
    same keys the account page demands. Without one, its columns are withheld
    on create and update alike (a blank price cell clears nothing), the row
    still applies, and the preview and the result name the reason
    (`notes_permission_missing`, `sensitive_permission_missing`), never a
    value; a blank hierarchy cell clears when
    the column is present and preserves when it is absent; no file column moves
    activation inventory; no mode deletes anything;
  - every write is journalled and can be rolled back within the rollback window;
  - one running apply per person and a small global limit;
  - a workbook is read from its accounts sheet, «الصفحة الرئيسية» or the older
    «عام», by the VBA pack's own rule (`WorkbookContract::SHEETS`), and its
    رمز الأمين column is imported like the CSV one (blank says nothing).

## 9. Other subsystems

- **Mailbox reads never consume mail.** Every native IMAP read passes
  `FT_PEEK`; access is checked before IMAP is opened. Previews parse the whole
  MIME message (`MimeMessage`). Mailbox access per user is an allow-list
  (`user_starlink_accounts`: an exact address, `prefix*@domain` or `@domain`).
- **Operations dashboard.** One endpoint; a section appears only when the
  authority behind its own page allows it; events and snapshots are never
  mixed. Catalog: [OPERATIONS_DASHBOARD.md](../architecture/OPERATIONS_DASHBOARD.md).
- **Audit.** Every state change that matters in an investigation writes
  `audit_events` through `AuditLogger`, which deny-lists secrets.
- **Supplier Handoff locks in one order:** the request row, then the handoff
  row, then a delivery row — when a handoff is created, for every decision on
  it, its withdrawal and the delivery claim (which takes the handoff before its
  delivery row). `SupplierHandoffService` holds the order and
  `MySqlSupplierHandoffConcurrencyTest` proves it with `FOR UPDATE NOWAIT`;
  code that takes these rows in another order can deadlock against them.
- **Near-due stop reminders are request state, not account state.**
  `intake_stop_due_reminders` holds one row per stop obligation, at the
  request revision it answers for (`UNIQUE submission_id, command_revision`),
  with the due-date snapshot; `StopDueReminderLifecycle` arms, carries and
  ends it inside the transaction that changed the request (a carry moves the
  row in place onto the new revision a conversion's decision leaves), and
  `StopDueReminderService` claims each cycle under the request row's lock,
  then the reminder's — the completion's and the approval's order — and
  sends after commit. Recipients are resolved per cycle, never stored; one
  delivery row per cycle and chat (`intake_stop_due_reminder_deliveries`) is
  the backstop against a second send. `MySqlStopDueReminderConcurrencyTest`
  forces the races.
- **Route authorization.** Every route carries a recorded decision in
  `RouteAuthorizationClassificationTest` and
  [ROUTE_AUTHORIZATION_AUDIT.md](../security/ROUTE_AUTHORIZATION_AUDIT.md).

### Recorded commercial plan presentation

The account catalog link, not a legacy package string or amount, supplies the
plan name on the account API/table, scoped filter options, export and lookup
card (`AccountPlanPresentation`). Price and provider data never accompany that
operational identity. A missing linked record remains unknown; unlinked rows
retain their previous surface-specific legacy fallback. Provider observations
and commercial account assignments remain separate evidence: display does not
change either, billing, or free financial status.
