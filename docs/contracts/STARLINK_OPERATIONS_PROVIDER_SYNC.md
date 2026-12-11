# Starlink operations and provider sync

The unified Extension's API under `/api/starlink/*`: how a Starlink page's
device and company login name a LEVANT account (billing-mailbox reservations
and the operations report), the LEVANT panel inside Starlink's page, the
plan-change execution claim, the direct Starlink → LEVANT sync, the Starlink
operations log with the page that reads it, and the mail helper's reset-link
fetch.

The supplier's billing capture under `/api/starlink/provider-billing/*` is in
[PROVIDER_BILLING.md](PROVIDER_BILLING.md). The flows are
[WORKFLOWS.md](../project/WORKFLOWS.md) §§ 3, 4, 7, 10 and 11; the Extension
itself is [ARCHITECTURE.md](../project/ARCHITECTURE.md) § 7 and
[extension/README.md](../../extension/README.md). Error codes:
[ERROR_CODES.md](ERROR_CODES.md).

## Device identity on the operations routes

`POST /api/starlink/billing-account/reservations` and
`POST /api/starlink/operations/report` identify an account by the **physical
device**, never by the provider's account reference:

```
dish_serial_number   -> starlink_accounts.serial_number   4PBA068083778CT
kit_number           -> starlink_accounts.kit_number      KIT406770602WWC
user_terminal_id     -> starlink_accounts.ut_number       2130880c-80616403-d992e656
account_reference_id -> metadata only, never resolved     ACC-DF-15668511-24635-49
```

**Starlink's field names do not match ours, and two are swapped.** The provider
calls the dish serial `dishSerialNumber` and calls the KIT `serialNumber`. The
translation happens once, in `ProviderDeviceIdentity`.

`account_number` is **not** an identity input on these routes and was removed.
A Starlink device may be **transferred**, and the provider issues a new
`accountReferenceId` for the same dish when it is — so ACC identified an account
only until the device moved, and the failure surfaced as `account_not_matched`,
which reads like a permissions problem. The three device identifiers survive a
transfer.

Resolution order is **dish serial, then KIT, then UT**, and the order applies
only when a higher identifier is NOT FOUND. Two identifiers naming different
accounts is `identity_conflict`, never a win for the higher-ranked one: both
come off one terminal, so at least one stored value is wrong and a billing
mailbox written on that basis lands on a disputed account.

The report route treats all of them as optional but refuses evidence that
resolves to nothing.

**The reservation route names the account by the company login.** It takes
`alias_evidence: [{source, email}]` — the signed-in Starlink emails, raw — and
the server parses them with `CompanyAliasResolver` (`ahmadsyria<N>` → `N`,
`ahmadsham<N>` → `M<N>`) and looks that exact number up (`BillingTargetResolver`).
**No serial is required**: an account whose dish Starlink has not reported yet
still gets its mailbox. The device identifiers, when sent, are VALIDATION,
checked across the whole estate — held by another account is
`device_registered_elsewhere`, naming nothing. No company login is
`alias_missing`, two numbers `alias_ambiguous`; neither falls back to the
device. An account LEVANT does not have is `account_not_matched`. A request
with NO `alias_evidence` is an older extension and is resolved by the device,
and must then carry at least one of the three (`validation_error` otherwise).

`DELETE .../reservations/{id}` takes an optional `?reason=` from a closed list —
`extension_release` (default), `keep_starlink_mailbox` (the employee kept the
mailbox Starlink already has), `provider_write_failed` — recorded on
`billing_account.released`. Anything else is `validation_error`. Commit and
release answer only the reservation's own taker; anybody else's handle is
`reservation_not_found`, exactly like one that never existed.

**The live billing day selects the mailbox family.** The Extension sends the
day read from Starlink, not the day inferred from LEVANT's old mailbox or a
calendar-clamped due date. The allocator normalises days 29–31 to family 28.
A readable existing mailbox is `already_assigned` only in the matching
family. With day 17 and `bg.16.01` stored, reserve returns a new day-17
reservation, using the ordinary capacity limit of 75 and suffix allocation.
An unreadable stored value is not silently replaced.

Reserve does not change LEVANT's mailbox. It records the current value in
`previous_billing_account`; after provider CREATE succeeds, commit can
replace that exact baseline or acknowledge the same already-committed target.
Any other intervening edit, including clearing the field, is
`billing_account_conflict` (409). A held reservation is reusable only for the
same normalised day and unchanged baseline, with the same exact-target
idempotence exception. This check precedes the `already_assigned` shortcut:
a concurrent edit to another mailbox in the requested family must not bypass
the pending attempt. A mismatch is the same conflict, since the earlier
provider write may already have happened. Release leaves
the stored mailbox alone. This adds no response field and does not enable
the disabled provider contact CHANGE path.

**These routes are not account-scoped** (owner, 2026-09-26; implemented).
Effective `starlink-operations.use` reaches every Starlink account through the
Extension, and `OperationsAuthorizer` is the only place that says so; website
and bot scopes do not restrict it, and a generic scope never rescues a missing
permission. Device resolution runs over the whole estate, so a row the caller
cannot see still takes part in matching and conflict — a conflict with it is
refused (`identity_conflict`, `device_registered_elsewhere`) without naming it.

Identity resolution **never writes**. A stale `acc_number` is left exactly as it
is; provider metadata is owned by `ProviderDetailsWriter` and the
synchronisation workflows, not by a billing call.

## The LEVANT panel — `POST /api/starlink/operations/account-context`

Which LEVANT account the Starlink page the employee is on is about, for the
Extension's panel (0.9.0). Same route group as the other operations routes
(`token.ability:module.starlink.operations,strict`, `throttle:starlink-operations`);
the person through `starlink-operations.use` (`forbidden`, 403). It READS:
nothing is reserved, synced, recorded or audited.

```
{ alias_evidence: [{source, email}],          // present, possibly empty
  dish_serial_number?, kit_number?, user_terminal_id?, account_reference_id?,
  product_id?, product_description?,           // the SELECTED line's product, raw
  offered_products?: [{product_id, product_description?}],   // ≤ 24, what change-options offers (0.10.6)
  provider_snapshot?: { snapshot_version, extension_version?, observed_at, account, alias_evidence,
                        service_line, billing, billing_contacts, read_errors } }   // the page's read (0.10.10)
-> 200 { account: { account_number,
                    details: null | { account_name, service_status,
                                      plan: null | {package: '100gb'|'unlimited'|null,
                                                    source: financial_value|package_snapshot|commercial_plan|none,
                                                    commercial_plan_id?, commercial_plan_name?},
                                      payment_due_date,
                                      last_synced_at: ISO-8601 | null,
                                      financial: null | {status, value_amount, billing_account},
                                      open_plan_change: null | {reference, current_package, target_package,
                                                                revision, execution: null|in_progress|unresolved|verified,
                                                                automated_execution_enabled: bool},
                                      device_comparison: null | {state: synced|mismatch|different_device|unknown,
                                                                 physical_match: bool,
                                                                 fields: {serial|kit|ut: {state: same|different|unknown,
                                                                                          provider, stored}}},
                                      convergence: null | {state: synced|mismatch|review|unknown, reason,
                                                           fields: {<key>: {state: same|different|review|unknown|not_reported,
                                                                            reason, values_hidden: bool,
                                                                            provider, levant}}},
                                      data_blocks: null | {state: matches|differs|not_comparable, reason,
                                                           levant: null | {blocks: [{size_gb, quantity, product_id}]},
                                                           provider: null | {data_pool_id, base_product_id, family,
                                                                             recurring: [{product_id, size_gb, units}],
                                                                             current_cycle: [{product_id, size_gb, count, bytes,
                                                                                              starts_at, expires_at}],
                                                                             observed_at}} } },
         provider_plan: null | {product_id: string|null, package: '100gb'|'unlimited'|null,
                                source: known_product_id|description|unknown},
         offered_plans?: [{product_id, package: '100gb'|'unlimited'|null,
                           source: known_product_id|description|unknown}] }   // only when offered_products was sent
```

- **Resolved exactly as a billing reservation is** — `BillingTargetResolver`,
  the company login first and the device as validation across the estate —
  and refused exactly as one is (`UnresolvedOperationsTarget`, shared with the
  reservation): `alias_missing` 422, `alias_ambiguous` /
  `device_registered_elsewhere` / `identity_conflict` 409, `account_not_matched`
  404. None names another account. The login is REQUIRED here; there is no
  device-only path.
- **The page never names the account.** `account_number`,
  `starlink_account_id`, `billing_account`, `service_status`, `package`,
  `payment_due_date`, `last_synced_at`, the hierarchy ids and the other keys in
  `OperationsAccountContextRequest::SERVER_DERIVED` are `validation_error`
  naming the key, never ignored.
- **Operating is not being told.** `account_number` — the one the login already
  names — is returned to anybody who may operate it. `details` is null outside
  the reader's WEBSITE scope (`OperationsAuthorizer::canSee`); inside it a
  Sender or Supervisor gets only restricted-projection fields (`last_synced_at`
  and `financial` null), and `financial` needs the effective
  `starlink-accounts.sensitive-fields.view` as well. Never hierarchy names,
  notes or `ameen_code`.
- **A linked account's `plan.package` is its commercial plan's** (2026-11-10):
  `commercial_plan` names the legacy plan's package (`legacy-100gb`,
  `legacy-unlimited`) and null for any other plan, exactly as the plan-change
  request reads it — never the legacy amount, which a sync no longer keeps
  current on a price-linked account. It is what a Standby reactivation
  restores, so a line comes back on the plan LEVANT bills, and a Priority plan
  (no package) is refused rather than guessed. An unlinked account keeps the
  `StoredPlan` reading (`financial_value`, then `package_snapshot`). The
  Extension validates `source` against its own list and reads
  `commercial_plan` as `none`; that is harmless, because a linked panel
  compares plan ids, never packages.
- **`last_synced_at`** is the newest `provider_sync_runs` row for the account
  that is `live`, `completed` and `exact_match` / `safe_provider_update`; a
  shadow, refused, failed or running sync is not "synced"
  (`ProviderSyncRun::lastCleanLiveSyncAt()`, shared with the plan-change bot).
- **A matched account is not a synchronized one (0.10.3).** `provider_plan` is
  about the PAGE: the plan the live line is on, named from the product the
  Extension read through `ProviderPlanValue::packageForSubscription()` — the
  mapping a live sync writes with, so the two agree exactly when a sync would
  change nothing. `null` when no product was sent; `package` null for a
  product LEVANT does not sell (Standby included). `product_id` echoes the
  product the answer names (null when only a description was sent): the
  Extension's plan change binds the package to the line's own product from
  that echo, never from what it remembers asking (0.10.7). `source` is how
  the server knows the package (`ProviderPlanClassification`, 0.10.8):
  `known_product_id` — an id in `ProviderPlanValue`'s map, exactly as
  captured, the ONLY basis for a provider write (plan change, Standby
  reactivation); `description` — recognised from Starlink's words, or from
  an id that matches a known one only once normalised: shown and compared,
  never written to; `unknown` —
  no plan. It is the server's word: a client sending `source`,
  `plan_source`, `confidence`, `trusted_for_provider_write`, `provider_plan`
  or `offered_plans` is refused by name, and an offered product is a closed
  object (`product_id`, `product_description` — anything else is refused as
  `offered_products.N.key`). `details.plan` is what
  LEVANT RECORDED: the linked commercial ID/name when present, independently
  of provider readings and the catalog flag (0.20.0). Unlinked accounts retain
  `StoredPlan`: synced financial value (65 / 130) first, activation `package`
  only when absent, never a snapshot contradicting an unknown present value. It
  replaced `details.package`, which was the snapshot alone and showed the open
  package for an account Starlink had on 100 GB. The panel compares the two
  for its plan alert (the chip itself is `convergence`, 0.10.10); the server writes nothing, and
  only «مزامنة LEVANT» changes LEVANT. `plan` and `open_plan_change` (the
  newest Operator-actionable «تغيير الباقة» request for the account and the
  pair it was filed for) are full-projection only, like `last_synced_at`.
  `open_plan_change.automated_execution_enabled` echoes the master
  automated-plan-change kill-switch (`PLANS_AUTOMATED_PLAN_CHANGE_ENABLED`): when
  `false`, the panel shows the request but offers no automated write — it is
  completed by hand — and the execution claim refuses
  (`plan_change_automation_disabled`) regardless. The claim re-decides under the
  lock; this field is only what to draw.
- **Resolved is not synchronized for the DEVICE either (0.10.6).** The
  resolver finds the account from ONE positive identifier and lets the others
  be stale — that keeps a re-kitted dish findable and lets Provider Sync repair
  it. `details.device_comparison` (`DeviceIdentityComparison`, full projection
  only) says, field by field, whether LEVANT's stored serial / KIT / UT are the
  page's, compared through the resolver's own lookup forms
  (`DeviceIdentityResolver::lookupForms` — a case or a `ut` prefix is never a
  difference). A live value with a different or missing stored one is
  `different`; a field the page did not report is `unknown`, never a mismatch.
  `physical_match` is `ProviderReconciler`'s test — one identifier the same,
  or LEVANT holds none — and a difference without it is `different_device`:
  another dish, which a sync refuses (`physical_device_mismatch`), not a
  repairable `mismatch`. The panel's chip says «متزامن» only when the plan
  and all three fields agree, «يحتاج مزامنة» when any differs on the same
  dish, «يحتاج مراجعة» for another dish, and «الحساب مطابق» otherwise — until
  0.10.10, which made the chip `convergence` (below). A live
  identifier held by ANOTHER account never reaches the comparison: it is
  `identity_conflict` / `device_registered_elsewhere`, refused as before. The
  resolver's semantics are unchanged and the server writes nothing — Provider
  Sync (`ProviderReconciler`) remains the one repair.
- **«متزامن» is Provider Sync's own verdict (0.10.10).** The chip once meant
  the plan and the device, while a sync wrote nine columns: a line Starlink
  showed Active and LEVANT held as `إيقاف مؤقت`, plan and device agreeing,
  read as «متزامن». The Extension now sends the snapshot it read
  (`provider_snapshot`: a Provider Sync body without `client_operation_id` or
  `correlation_id`, validated by the sync's own rules —
  `SyncProviderSnapshotRequest::evidenceRules()` — a server-derived key at any
  depth refused by name, another `snapshot_version`
  `provider_sync_snapshot_unsupported`), and `details.convergence` is
  `ProviderConvergence`: the sync's interpreter, reconciler and writer plan
  (`ProviderDetailsWriter::compare()`), run without writing, recording a run,
  opening a case or auditing. `<key>` is `account_name`, `acc`, `serial`,
  `kit`, `ut`, `plan`, `service_status`, `payment_due_date`, `payment_date`,
  `provider_alias` — the columns a live sync writes — `commercial_plan` (the
  account's linked commercial plan against the provider's observed one) and
  `account_number`, `device_type` (Starlink's side from the physical dish
  serial; LEVANT's a protected inventory fact, so one LEVANT lacks is review
  too) and `billing_account`, which have a Starlink counterpart no sync writes.
  `billing_account` is `unknown` with reason `billing_day_unknown` when the
  names agree but the line's billing day was not read (a failed billing read,
  none given, or another account's billing document) — never `same` on the
  names alone (2026-11-17).
  `service_end` (2026-11-20) is not a column: Starlink's scheduled end of
  service (`subscription.end_date`) against the schedule LEVANT keeps
  (`ProviderServiceScheduleService`), by the rules a live sync records it with.
  An end date LEVANT does not hold, or holds for another date, is `different`;
  Starlink's explicit none against a schedule LEVANT still holds (`scheduled`,
  `due_unverified`) is `different` (a cancellation a sync records), while one
  LEVANT holds as `fulfilled` is `same` (a stop that happened, its date then
  cleared); no `end_date` key at all (an older Extension) is `not_reported`.
  The two sides agreeing is `same` whatever the read could record; a
  difference a sync would not record — no ACC read, a line read naming
  another account, Standby's transition — is `unknown` with reason
  `schedule_unrecordable`, never a "needs sync" nobody can answer. Values are
  UTC dates (`Y-m-d`).
  `plan` and `commercial_plan` are DISTINCT keys: `plan` is the legacy
  money-derived package of `financial_value_amount`, `commercial_plan` the
  linked commercial plan. `plan` is present exactly when a live sync writes
  the money — the fixed-plan mode off AND the account has no commercial price
  version or quote (`ProviderFixedPlanComparison::isLegacyAmountPreserved()`,
  shared by the writer and this panel). A line with a plan id but no price
  link carries both at once, so they must not collapse (the commercial id
  would hide the money comparison). A field
  is `same`; `different` (a sync repairs it); `review` (a sync may not: another
  account's identifier, another dish, the device type, the billing mailbox —
  `BillingAccountAllocator`'s — or the number); `unknown` (Starlink's value
  could not be read, or the line is in Standby; `reason` names the
  interpreter's warning); or `not_reported` (Starlink holds none — not
  compared, as a sync would not write it). The account is `review` if any
  field is; `unknown` while an activation owns the row (`reason`
  `activation_in_progress`) or if any field is unknown and none differs;
  `mismatch` if one differs; `synced` only when something was compared and all
  of it agrees — and `unknown`, with `fields` empty and `reason` the blocking
  read, when the snapshot cannot be decided at all. Values follow the
  website's projection: `convergence` is null outside the full projection (a
  restricted reader is not told even whether a field differs, as for the
  device); `billing_account` values only with
  `starlink-accounts.sensitive-fields.view`; `provider_alias` never; `plan` as
  LEVANT's package, never the amount; `commercial_plan` values are internal plan
  ids, shown by name in the panel's own plan alert, never listed raw; withheld
  values are null with `values_hidden: true`. No snapshot (an older Extension):
  `convergence` null.
- **A Priority line's blocks beside LEVANT's configuration (0.16.0).**
  `details.data_blocks` is `DataBlockConfigurationComparison`, full projection
  only and only while `PLANS_DYNAMIC_CATALOG_ENABLED`: the account's frozen
  quote (`levant`) beside the blocks that renew each cycle (`provider.recurring`,
  Starlink's `reservedDataBlocks`; this cycle's are shown, not compared).
  `matches`; `differs` with `reason` `recurring_blocks_differ`,
  `levant_has_no_configuration` or `provider_has_no_pool`; `not_comparable`
  with `provider_unread` or `block_product_unmapped`. Starlink's side is the
  page's own pool read when the snapshot asked the pool question (its
  subscription carries `data_pool_id`), else the last clean sync's reading. Null
  when neither side has blocks — or the page's pool read failed and LEVANT sold
  none. It is also null for an existing linked `fixed` commercial plan with a
  null `commercial_price_quote_id`: having no dynamic quote is expected for a
  fixed agreement, not a block mismatch. `fixed_plan_match` remains that
  account's identity comparison, including unknown and genuinely different
  states while fixed binding is off. A non-null quote, a dynamic plan or an
  unlinked/missing plan keeps the existing block comparison. This is an
  account-context projection rule; the legacy mismatch-report command is
  unchanged. It is shown for a person to reconcile; nothing is written.
  `billing_account` is compared both ways (`BillingMailboxComparison`, the one
  definition the sync's warnings use): after a contacts read that SUCCEEDED,
  neither side holding a mailbox is `same`, and either side holding one the
  other does not is `review` — a read that proved Starlink lists none is
  evidence; a read that failed is `unknown`. Every column is classified;
  none waits for an owner decision. The column lists are held against
  `starlink_accounts` and `ProviderDetailsWriter::WRITABLE` by
  `ProviderConvergenceTest`.
- **A Standby line comes back on the package LEVANT recorded (0.10.6).**
  `offered_products` are the products Starlink's change-options offers the
  page's line, raw; `offered_plans` names each with the same
  `ProviderPlanValue::packageForSubscription()` a live sync writes with —
  Residential, Standby and the terminal fees are `null`, never guessed. It is
  about the PAGE, like `provider_plan`, so anybody who may operate the account
  gets it; the RECORDED package stays `details.plan` (full projection only).
  «تغيير الباقة» (0.10.7) reads its products the same way: the line's
  package is `provider_plan` for its own product, the target the ONE offered
  non-Standby product `offered_plans` names as the request's target — no
  extension table. A catalogue prefix decides nothing; what decides a WRITE
  is `source` (0.10.8): both products must be `known_product_id`, so a `gr-`
  account is writable exactly where its ids are in the server's map (the two
  M1696 showed are), and a product recognised only from Starlink's words is
  shown and compared, never written to.
  The Extension's reactivation picks the ONE offered, non-Standby product
  whose package equals `details.plan.package`, «from now» only, and only when
  `device_comparison.physical_match` says the line's dish is the record's and
  that product's `source` is `known_product_id`; none, several, an unknown or
  hidden recorded package, another dish, a target known only from its words
  (`provider_product_not_trusted`), or no answer is a refusal.
  It replaced a client table of `cy-` ids that refused M1696's `gr-`
  catalogue. Absent `offered_products`, the key is absent from the answer.
- **Not a search.** One page's evidence in, at most one account out.

The Extension refreshes it on a meaningful event only — the account page shown,
the account or line in the address bar changed, the panel opened, an operation
finished, the refresh button — never on a timer. Execute All asks it, fresh,
before its first write, and stops on a definite no (unmatched or ambiguous);
an unreachable LEVANT decides nothing there.

## Product catalogue capture — `POST /api/starlink/operations/provider-products/catalog-capture`

The products Starlink's change-options read named, saved as evidence for an
administrator to classify. Bearer token, `module.starlink.operations`, and
`OperationsAuthorizer::mayOperate` (`403 forbidden` otherwise).

```
POST …/provider-products/catalog-capture
{ products: [{product_id, name?, description?, currency?}] }   // 1–32; product_id in the provider grammar
-> 200 {captured: N} | 422 validation_error | 403 forbidden
```

It stores no provider price and enables no write: a captured product is
`unknown` until an administrator classifies it (or the server recognises its
id). The evidence is what an employee's extension read — `display_name` follows
the latest capture — never a classification.

## «تغيير الباقة» execution — `POST /api/starlink/operations/plan-change/executions` and `…/{execution}/result`

The ONE permission the Extension needs before its Starlink plan-change write
(0.10.5), and what Starlink then answered. Bearer token, operations ability,
`starlink-operations.use`.

```
POST …/plan-change/executions
{ alias_evidence: [{source,email}], dish_serial_number?, kit_number?, user_terminal_id?, account_reference_id?,
  request_reference, command_revision, service_line_id, subscription_reference_id,
  current_product_id, target_product_id, current_product_description?, target_product_description?,
  // EXACTLY one identity variant:
  current_package, target_package                            // legacy: 100gb ↔ unlimited
  // OR:
  current_plan_id, target_plan_id,                            // positive commercial IDs; distinct, save a
                                                              // monthly block change (one plan, two configurations)
  eligibility: {observed_at, timing: immediate|next_cycle, effective_at: null|ISO8601,
                active, is_paused, is_suspended, pending_product_id: null, delayed_product_id: null,
                data_pool_id?: null|string} }                 // 0.17.0: the line's pool, for a data-block request
-> 201 { execution: {id, correlation_id, state: claimed, request_reference, command_revision,
                     current_package, target_package, current_plan_id?, target_plan_id?, lease_seconds,
                     data_blocks?: {kind: data_block_switch|data_block_recurring, base_product_id,
                                    data_pool_id: null|string, blocks: [{product_id, count}]}} }
   422 validation_error | 422 provider_product_not_trusted {product}
   | 409 plan_change_automation_disabled | 409 plan_change_not_claimable
   | 409 plan_change_execution_exists {hold} | account-context's refusals

POST …/plan-change/executions/{uuid}/result
{ outcome: verified|refused|verification_unknown|scheduled,
  details?: {http_status?, provider_error_codes?[]} }
-> 200 {execution: {...}} | 404 plan_change_execution_not_found | 409 state_conflict
```

- **Master automated-plan-change kill-switch** (`PLANS_AUTOMATED_PLAN_CHANGE_ENABLED`,
  owner 2026-11-07, default OFF). Checked at the TOP of the claim, before either
  path and above every per-feature flag: off, every claim is
  `plan_change_automation_disabled` and nothing is granted — legacy or dynamic,
  immediate or next-cycle, fixed plan or data block. It is INDEPENDENT of the
  catalog flag, so enabling the catalog to offer/file plans never, on its own,
  arms the automated write. Requests are still filed, approved and completed by
  hand; `report()` and the live sync still record a grant issued before the
  switch was turned off (that write already left) — so turning it off is a safe
  transition, not a way to strand an in-flight result. account-context echoes
  the state as `open_plan_change.automated_execution_enabled`, so the panel
  draws the request to complete by hand and never offers a write the claim would
  refuse. Because the «تغيير الباقة» write goes from the browser straight to
  Starlink (not through LEVANT), a grant held across a stall could still be sent
  after the switch flips; the extension (0.19.0) re-asks account-context for the
  switch immediately BEFORE the write and sends nothing — releasing the grant
  (`result: refused`, nothing changed) — if it is off or cannot be confirmed.
  `intake:plan-change-pending` (read-only) lists the executions still holding a
  request, to resolve by a read what is in flight when the switch is turned off.
- **Identity is server-bound.** The account is resolved from the page's login/
  device evidence as in account-context, with full website visibility required
  for the request. `account_number`, `submission_id`, execution identity and
  state remain prohibited client authority. Current/target plan IDs must equal
  the stored approved request and revision; they do not authorize client SKUs.
  Dynamic IDs prohibit legacy package keys. A dynamic response has null package
  fields and the two commercial IDs; a true legacy response retains its shape.
- **Dynamic grant.** Catalog flag ON; active, published target; frozen USD price
  version still belongs to that target and matches the immutable amount/currency;
  selected timing still enabled. The current SKU must resolve unambiguously to
  the stored current commercial ID, and the exact target SKU must be an approved
  subscription mapped to the target for this account, region and Plan Change.
  Duplicate regional SKU identities and conflicting ownership fail closed.
  Current-plan identity uses the latest clean LIVE reading; a newer unknown
  product cannot fall back to an older activation or legacy financial value.
  `current_product_id` and `target_product_id` must differ — save a monthly
  block change, whose product does not move.
- **Data-block grant: built, refused while its flag is off** (owner,
  2026-10-31). A claim where either plan sells by data blocks, or whose
  selection is a configuration, is `plan_change_not_claimable` (audited
  `configurable_execution_unproven`) while `PLANS_DATA_BLOCK_WRITES_ENABLED` is
  off — the default — exactly as before; the account-context panel then never
  marks such a target as the request's write. With it on, only for an account
  listed in `PLANS_DATA_BLOCK_WRITES_ACCOUNTS` (empty: none —
  `data_block_account_not_allowed`), two kinds are granted and nothing else:
  `data_block_switch` (a fixed plan to a published configuration;
  `eligibility.data_pool_id` present and null, and LEVANT's own last reading of
  the line without a pool — none at all is `data_pool_unread`) and
  `data_block_recurring` (the same plan, another configuration, `next_cycle`
  only, `effective_at` the end of this cycle as Starlink's pool states it; the
  pool the last clean sync read, the configuration LEVANT and Starlink agree
  the line is on, nothing already scheduled). At most one data-block execution
  is claimed, unknown or scheduled per ACCOUNT, whatever request it serves
  (`data_block_execution_open`). Refusals, each audited by name: `data_block_transition_unsupported`
  (leaving Priority, Local ↔ Global, Priority → Priority on another plan),
  `commercial_selection_changed` (the frozen quote no longer the request's
  configuration, its price or currency, the target unpublished, the timing not
  enabled — the scheduled-writes flag included), `provider_identity_changed`,
  `service_line_changed`, `data_pool_present`, `data_pool_changed`,
  `current_configuration_changed`, `data_block_change_pending`,
  `block_product_unmapped` (a size the target plan sells without an approved
  block product), `block_quantity_unsupported` (beyond what the Extension
  carries: 40 of a size, 8 sizes), `configuration_has_no_block` (a frozen
  configuration with no block at all), `block_product_region_mismatch` /
  `block_product_family_mismatch` / `block_product_family_unknown` (a block the
  plan names that does not belong with the base this write is for — checked
  here, never left to the Extension's read of Starlink's catalogue). The grant's `data_blocks` is the only list the Extension may
  write — the frozen quote's blocks, each named by the target plan's approved
  block product, zeros kept for a monthly change — and it writes nothing when
  that list differs from what its dialog showed. A claim naming what the grant
  decides — `data_blocks`, `blocks`, `target_blocks`, `execution_kind`,
  `base_product_id`, a top-level `data_pool_id`, either configuration id,
  `quote_id` or `commercial_price_quote_id` — is refused by name
  (`validation_error`), never ignored; `eligibility.data_pool_id` is evidence
  and stays.
- **Fresh provider evidence.** `eligibility` has only the listed keys. Its time
  must be within 120 seconds past / 30 seconds future. Flags must read active,
  not paused or suspended, with explicit null pending/delayed products. Timing
  must equal the request. Immediate has null `effective_at`; next-cycle has an
  exact future date from the selected offered variant. The extension reads the
  pinned line and options again after confirmation, requires the target/timing
  actually offered by that line, and binds exact line/subscription references.
  A prior clean reading of that account must agree with current SKU/line/ref.
  These are authorized extension facts, not an independent backend provider
  session or cryptographic provider attestation. The server never calls Starlink.
- **Locks and hold.** Account, request and catalog trust rows are locked before
  any ordinary authorization snapshot. Pending/actionable approved request,
  exact revision, no staged completion and unique active execution slot are
  rechecked. Discovery or mapping alone grants nothing. Eligibility and selection
  are frozen on the execution; no new authority or role grant is introduced.
- **Legacy compatibility.** Flag OFF retains legacy behavior. True legacy
  requests without commercial selections retain the old provider-write allowlist.
  Draft-era legacy pairs with commercial selections require resubmission with
  IDs after enabling the dynamic flag, preventing verification without applying
  the frozen commercial price. Old extensions cannot execute the ID variant —
  nor, from this server on, the legacy one: every claim requires
  `service_line_id` and `subscription_reference_id`, which extensions before
  0.15.0 never send, so their claim is `422 validation_error` and nothing is
  granted (OPERATIONS: load the new build right after the server).
- **Results move forward only.** Only the claimant reports; definite refusal
  frees the slot, unknown holds it indefinitely, and verified is final. Scheduled
  acceptance retains the slot and applies no customer price until a later clean,
  fresh LIVE sync reads the target active on the exact line/reference with no
  delayed product. Dynamic sync proofs must be no older than the claim and
  contain an explicit delayed-product read. Correlated immediate verification
  still requires the claimant. A fresh eligible scheduled sync may be observed
  by another authorized employee. First verification applies the frozen plan/
  price IDs to future customer billing and queues Data Entry once; supplier
  amounts and already-issued invoice snapshots are unchanged.
  A data-block execution is never proven by the product alone (a monthly
  change keeps its product), nor by its claimant's word: a `verified` report
  for one is `409 state_conflict`, and the Extension reports
  `verification_unknown` (or `scheduled`) and syncs under the correlation. The
  product-based sync proof skips it, and
  `confirmDataBlocksFromLiveSync` verifies it only when a fresh clean LIVE
  sync of the exact line/reference reads THIS cycle's recurring blocks equal
  to `target_blocks` (and, for a monthly change, the same pool) — `scheduled`
  by any authorised reader's sync, claimed or unknown only by the claimant's
  correlated one. Verified, the account takes the configuration's frozen
  quote (`commercial_price_quote_id`, the fixed price version cleared).
- **Rollout blocker.** `PLANS_DYNAMIC_SCHEDULED_WRITES_ENABLED=false` independently
  refuses every next-cycle execution grant. Real `schedule=true` has not been
  validated; local tests simulate responses only. No production scheduled write
  may be enabled before separately authorized non-production provider validation.
- account-context `open_plan_change` contains either the stored legacy pair or
  `{current_plan_id,target_plan_id,current_plan_name,target_plan_name}`, plus
  `reference`, `revision`, `execution: null|in_progress|unresolved|scheduled|verified`
  and the minimal selection `{plan_id,plan_change_timing,configuration_id?}` for
  commercial requests. A data-block request — only for an account the write
  flag reaches, and only of a kind the claim grants — adds `data_blocks: {kind:
  switch|recurring, target: [{product_id, count}], current?: [...]}` (the
  configuration's blocks by product, and for a monthly change what LEVANT holds
  the line on now), and a monthly change `current_configuration_id` and
  `target_configuration_id`.
  Provider/current `plan` projections include commercial ID/name when enabled;
  `offered_plans` marks a mapped target `commercial_mapping` only for this
  approved request, exact SKU and enabled execution timing — a data-block
  target (a plan's base) only while `PLANS_DATA_BLOCK_WRITES_ENABLED` is on. No price is returned
  through this operations projection. Account-specific commercial names and
  mappings require full website visibility; outside it, only global legacy
  classification of the page's raw SKU is returned.

## Fixed-plan comparison and opt-in binding (0.20.0)

A linked `details.plan.commercial_plan_id` / `commercial_plan_name` always names
LEVANT's stored account link, even when the configurable-catalog flag is off.
It never substitutes the latest provider reading. Unlinked accounts retain the
legacy `StoredPlan` projection. The existing website scope and full-projection
gates still apply.

For linked accounts, or while fixed-plan sync mode is enabled, full readers
also receive `details.fixed_plan_match`:

```
{state: matched|unknown|ambiguous|unmatched|held, reason,
 commercial_plan_id: int|null, commercial_plan_name: string|null,
 comparison: same|different|unknown, mode: off|shadow|live}
```

No price version, amount or provider cost is exposed. The field is omitted for
restricted readers and for unlinked accounts with the new mode off. A nested
snapshot naming another login/account/device is held. `convergence.fields.commercial_plan`
carries this commercial-identity comparison (the legacy 65/130 money comparison
stays on `convergence.fields.plan`); unknown reads cannot yield a synchronized
chip. An exact different identity is `review`, even
in live mode: identity alone does not prove that ownership/price guards permit
a binding write. The separate `provider_plan` / offered-product
write-eligibility contract is unchanged: read mappings never grant provider
writes.

`PROVIDER_FIXED_PLAN_SYNC_MODE` is separate from `PROVIDER_SYNC_MODE` and defaults
to **off**. `shadow` proposes but changes no commercial binding. `live` may bind
only inside a clean authorized LIVE provider sync. Both modes suppress the old
`financial_value_amount` derivation; raw value, package, financial status, invoices,
price rows and quotes are not rewritten. Off keeps the previous sync behavior
except for an account billed from a commercial price version or quote
(`commercial_plan_price_id` / `commercial_price_quote_id`): its amount is never
derived either (2026-11-10), because invoicing bills it from that price and a
derived 65 / 130 only moved its money off its plan (M2903).
A matching current fixed plan keeps its existing valid frozen price, including
an expired historical version. A different plan receives the exact reviewed
plan+price pair atomically, with quote null, never a newly inferred price.

The separately reviewed `provider_fixed_plan_read_maps` signature is exact base
SKU + pool data-product type + recurring SKU/quantity/unit bytes. Ordinary fixed
SKUs require an explicit null `data_pool` section and explicitly null current and delayed pool IDs; `consume_from_pool` is preserved as read but does not determine pool membership (ordinary provider lines can report `true` without a pool). Missing pool evidence is still unknown, and only an exact reviewed subscription signature can bind. Their family is
`subscription`. Current-cycle/prorated bytes, top-ups, usage, descriptions, prices
and future offers are not match inputs. **This cycle is a gate, not an input**
(2026-11-10, `ProviderDataBlockCycle`): on a pool line the reserved blocks are
the plan only once this cycle's `RecurringPerBillingCycle` blocks are the same
products and counts. Told apart by `dataBlockType` — never by SKU, since a
`OneTimePurchase` can carry a recurring block's id — a reserved configuration
that differs is held `monthly_change_pending` (nothing one-off bought: it starts
with the next cycle, and is not applied early) or `current_cycle_change_unconfirmed`
(one-off blocks bought too: an upgrade applied now OR a top-up beside a scheduled
change — equal capacity is no proof, so a person reviews it) — **unless the
employee's own recorded operation proves the upgrade** (owner, 2026-11-11;
`ProviderCurrentCycleUpgradeProof`): a `data_block_change` on this account
and service line, `result: success`, by «add to current cycle»
(`change_path: recurring_data`, `apply_to_current_month: true`), whose target
`data_blocks` (units above zero) ARE the reservation, at a time LEVANT trusted
(`occurred_at_source: client`) within the last 35 days and no more than 5
minutes after the read; and a read that shows exactly its effect — what renews
this cycle unchanged, the reservation minus it never negative, one-off blocks
equal to that difference. That effect must be THIS operation's, still
standing, in this cycle (a 2026-11-11 review: an old upgrade, reverted, must
not prove a later unrelated top-up of the same shape):
  - **still standing** — it is the newest recorded operation that can
    reconfigure the line's blocks (`data_block_change` by any path,
    `service_plan_change`, `subscription_update`, `service_reactivate`; any
    result but `failure`; on this line, or on the account with no line
    named). Before it, back to the first anything else, only more «add to
    current» operations of this line (`success`, trusted time) may stand —
    the CHAIN of this cycle's upgrades (a second review, 2026-11-11: 50→100
    then 100→150 used to hold the second, whose read carries the first's
    one-off);
  - **its own purchase** — each operation of the chain, oldest first, bought
    exactly what it raised over the one before it (the first, over what
    renews), in one-off blocks STARTED within 5 minutes either side of it
    (Starlink stamps a block's `startDate` when it creates it); a second save
    of the same target raises and buys nothing. Every one-off must belong to
    one of them: an earlier one no recorded upgrade bought, or one bought
    later, holds the line;
  - **this cycle** — no operation of the chain is more than 5 minutes before
    the newest `starts_at` of this cycle's recurring blocks, and every
    recurring block states one.

  The 5 minutes rest on how Starlink stamps a block it creates (recurring
  blocks, read 2026-11-01, to the microsecond); a one-off's stamp next to its
  operation's own moment has not been captured. A stamp outside them is never
  bound — the line is held for review.

Proven, the line binds the new plan and its price NOW: the
binding answers `applied` with reason `current_cycle_upgrade_proven`, and its
audit row records `verification: reviewed_read_signature+current_cycle_operation`
and the `proof_event_id`. Anything less — no event, a failed or unconfirmed
one, another line or target, the monthly path, a next-cycle flag, an untrusted
time, a newer operation, a one-off bought before or after it or beyond the
difference, an operation older than what renews now — leaves it held
`current_cycle_change_unconfirmed`. The binding report
(`accounts:fixed-plan-binding-report`) applies the same proof. A block with no
type or an unseen type is `unknown` (`current_cycle_block_type_unknown`), an
unreadable list `current_cycle_unreadable`, and a cycle in which nothing renews
(a paused or suspended line) `current_cycle_empty` — no change is claimed either
way. The cycle is judged at the READ's own `observed_at`, never "now": a block
whose `expires_at` had passed by then is no part of it, archived or not; a read
with no time (`current_cycle_read_time_unknown`) or a block with no parseable
expiry (`current_cycle_block_undated`) decides nothing. The same rule — one
server object, `ProviderDataBlockCycle`, and its client twin
`OPS_PROVIDER_SNAPSHOT.cycleOf` — refuses a data-block claim (a change in
progress is `data_block_change_pending`, an undecidable cycle its own reason,
judged at the stored reading's time), is the only proof a data-block
execution's sync accepts, and is what the extension's Priority write rules
evaluate and verify with. One-off blocks beside an unchanged
reservation are top-ups and change no plan. Ordinary fixed (Roam) lines have
no pool and are unaffected. Explicit zero-unit reservations are
ignored; missing/malformed units or byte sizes, positive duplicate SKUs and
ambiguous mapping rows are refused. The target must be an active fixed plan,
with an approved currency and valid immutable price version belonging to it.

Only fresh 0.20.0+ snapshots qualify (at most five minutes old, not future).
Missing/malformed raw current or delayed IDs stay omitted: only provider null
or empty string proves absence. Missing/unreadable block collections stay
unknown, never empty. A pending or unknown delayed product/pool, unreadable
state, Standby, account changed since capture, an active activation/execution,
a pending plan request, a configuration account, or an identity/clock conflict
holds the commercial write. Rejected identity/equal-time evidence does not
replace the reading that refused it, so a new operation ID cannot bypass it.

The account is locked before deciding and rechecked before binding; catalog
rows are locked as well. An inventory status in the pre-write row holds that
reading's binding. Provider status remains authoritative: a later genuinely
fresh observation after a clean Active transition may qualify; retired
allocation flags are not an eligibility gate. Retries of the same operation
replay its stored result.

A sync carrying a line's fixed-plan comparison adds only:

```
fixed_plan_binding: {state: applied|unchanged|shadow|held|unknown|unmatched|ambiguous|disabled,
                     reason: string, applied: boolean}
```

**`held / plan_change_owned` — a plan change still owns the line.** The binding
leaves the account alone while LEVANT does not yet know where a plan change left
it: a `plan_change` request for the account is still pending, or one of its
`intake_plan_change_executions` is not verified — `claimed` (a write may be on
its way), `scheduled` (next cycle), `verification_unknown`, or any state the
binding does not know. A **verified** execution is finished and already applied
its plan; it holds only a reading not taken after its verification (`observed_at`
at least one second past `verified_at`, which is stored to the second). A
refused one never holds. The rows are selected and locked by `active_slot = 1`
under the account lock, as before; the state decides. Until 2026-11-14 the slot
itself decided, and since every state but a refusal keeps it, one completed
automated change held the account out of every later sync for ever
(`FixedPlanBindingAfterPlanChangeTest`). The binding runs before the sync
confirms an execution, so the sync that proves a change still answers
`plan_change_owned`; the next one binds. `php artisan
accounts:fixed-plan-binding-holds` (read-only) lists the accounts an execution
holds and which only a finished one did; its `evidence` attributes a past held
run to the finished execution only when no request (soft-deleted included) or
execution (refused included) could also have held it.

**Known limitation — a stale read after a finished change.** Once an execution
is verified, a later clean read is bound like any other, so a read on which
Starlink still (or again) shows the previous product would bind the previous
plan until a later read shows the line as it is. What is known: Starlink's
reads can trail its own write (the first read after an operation showing the
old plan or pool, `extension/README.md` 0.21.0 / 2026-11-11); a verified change
was read back with the target on both the line and `change-options`
(`plan-change.js` `verify`), while the sync reads the paginated service-lines
list (`provider-snapshot.js`) — a different endpoint. Whether Starlink ever
shows the old product AFTER showing the target has not been observed either
way. The Extension waits for the target before syncing a change made with
Starlink's own buttons and an unconfirmed LEVANT change; the immediate sync
after a confirmed LEVANT change, the «مزامنة LEVANT» button, another
employee's browser and a Hermes pass read the line as it is. No guard for this
exists; options are open (DECISIONS).

With the mode armed (`shadow`/`live`) `apply()` runs for the line and owns every
state above. With the mode `off` the binding never evaluates, but **any linked
line** — one with a `commercial_plan_id`, the same `applicable` set the overlay's
fixed-plan projection uses — still reports `state: disabled, reason:
fixed_plan_sync_disabled, applied: false`; it is not omitted. The gate is the
presence of a plan link, not its KIND: keying off fixed-kind would make `off`
disagree with armed (which emits a state for every applicable line, fixed or
dynamic) on a dynamic or a dangling-plan line. Omitting the key let the extension
read an unverified plan as a confirmed match: with no binding key and a clean
provider outcome it printed "up to date, no change needed" (M2903). A line with
no LEVANT plan carries no key, and that clean-match reading is correct for it.

This matters because in `off` mode the plan binding (`commercial_plan_id`) is
left untouched, so a line moved on Starlink keeps its stored plan until a person
reconciles it. The money no longer hides that on a price-linked account: until
2026-11-10 an `off` live sync rewrote its `financial_value_amount` from the
reading, so the money could move to the read plan's value beside the stale plan
(M2903: 130 beside Roam 100 GB); now it keeps its amount, as it does armed. The
`disabled` binding state is what tells the operator the plan match was not
checked, rather than claiming it matched.

Applied commercial changes add field names, not values, to `changes` and
`changed_fields`. Binding provenance is audited transactionally as
`account.fixed_plan_bound_from_provider_read`. No Starlink endpoint is written.
Deployment installs an empty mapping table and enables nothing. Approval and
activation are separate rollout actions (OPERATIONS).

**Extension version floor.** The sync message is rendered entirely in the
extension. The `fixed_plan_binding` line (and so the suppression of "up to date"
for an unverified fixed line) is read by **extension ≥ 0.20.0**; an older
extension ignores the field and still prints the clean "LEVANT محدّث بالفعل"
toast. The server cannot fix that message for an old client — the account-context
overlay's fixed-plan badges («المطابقة معلّقة» / «تحديث الربط معطّل») DO render on
older builds, so the mismatch is still visible there, but the toast is only
corrected by updating the extension. The server stays version-agnostic (it emits
the field for every capable client); the fix reaches an operator through the
sideload rollout (OPERATIONS § extension release), never a server gate on the
older client's sync.

## Direct Starlink -> LEVANT sync — `POST /api/starlink/operations/provider-sync`

### Explicit review of an unobserved current-cycle upgrade (0.21.6)

Ordinary sync and automatic operation capture remain unchanged. When the only
missing fact is **intent** behind an exact per-SKU current-cycle increase, a live
sync may return `fixed_plan_binding.review_confirmation`: an opaque encrypted
`token`, `account_number`, `service_line_id`, `from_plan`/`to_plan` (name,
price_minor, currency) and `expires_at`. It remains held, not a match or write.
Only the existing manual sync button presents this confirmation, and only to an unrestricted operator with account visibility, sensitive-price visibility and existing plan-management permission. The person
must explicitly attest that the displayed upgrade applies now, not an unrelated
one-off beside next-cycle scheduling. Cancel leaves the plan unchanged.

A fresh manual sync uses a NEW `client_operation_id` and the root optional string
`reviewed_upgrade_confirmation` (max8192). The server binds the token to the
same authenticated actor, account, line, exact evidence digest, previous
plan/price, reviewed mapping and target price, operation watermark and durable account/provider-review generation. It
expires after five minutes. All identity, access, freshness, account ownership,
map and billing guards run again. Invalid/expired/changed confirmations remain
held. The token participates in idempotency: an uncertain retry must preserve
both operation id and complete body, never change the approval under that id.

Acceptance writes a separate `provider_upgrade_reviews` record in the binding
transaction and audit verification `reviewed_read_signature+explicit_human_confirmation`.
It never alters/fabricates a Starlink operation. Subsequent unchanged same-cycle
reads may use that review, only while linked to the reviewed plan/price, before
expiry, and with no later non-failed reconfiguration event. Any changed evidence, account save or cycle invalidates it conservatively. A durable generation prevents an A→B→A return or same-second edit from reviving an old token. A future-only change, unknown capacity or unreviewed
mapping offers no confirmation. No Starlink write occurs.

Deploy the new `create_provider_upgrade_reviews` migration before enabling the
new server code and distributing extension0.21.6. The existing overlay stays on
`/account/home`; no provider-page action surface is broadened.


The subscription evidence additionally accepts optional bounded
`subscription_reference_id` and `delayed_product_id`. The 0.15.0 worker preserves
both; dynamic verification requires the exact reference and explicit absence of
a delayed product. Legacy evidence without these keys retains its old shape.

The extension sends what it READ off Starlink; the server derives every LEVANT
meaning and decides whether anything may be written. Same device gate and
limiter as the other operations writes; the person and the account are decided
in `ProviderSyncService` through `ProviderSyncAccess` — `starlink-operations.use`
reaches every account (the Extension rule, `OperationsAuthorizer`).

```
{ snapshot_version: 1, client_operation_id: uuid, correlation_id?: uuid, extension_version, observed_at,
  account:        {provider_account_reference, account_name, account_name_source: provider_account|signed_in_user},
  alias_evidence: [{source, email}],
  service_line:   {service_line_id, account_reference_id, terminal_status: selected|none|ambiguous,
                   terminal: {dish_serial_number, kit_number, user_terminal_id},
                   subscription: {product_id, product_description, active, is_suspended, is_paused,
                                  is_standby?, is_standby_pending?,
                                  data_pool_id?, delayed_data_pool_id?, consume_from_pool?}} | null,
  billing:        {account_reference, billing_day_of_month, previous_due_date, next_due_date} | null,
  billing_contacts: {mailboxes: [...]} | null,
  data_pool?:     {data_pool_id, read_error?,                  // 0.16.0, only for a line that names a pool
                   base_product_id, data_product_type, usage_limit_bytes, automatic_top_up,
                   recurring: [{product_id, units, unit_bytes}],                      // ≤ 20
                   current_cycle: [{product_id, count, bytes, type, starts_at, expires_at}]},  // ≤ 40
  suspensions?:   {categories: [int] | null, read_error?},     // 0.22.0, the account's own read
  read_errors:    [{source: signed_in_user|account|account_contact|service_line|billing|billing_contacts, reason}] }
```

- **Raw evidence only.** A key the server derives — `account_number`,
  `levent_account_number`, `device_type`, `financial_value_amount`,
  `financial_status`, `package`, `service_status`, `provider_alias`, the
  hierarchy ids, `allocation_status`, `availability_status`, `billing_account`,
  `billing_account_to_write`, `outcome`, `mode` — is refused at ANY depth with
  `validation_error` naming its path. Never ignored.
- **A failed read is not an empty field.** `read_errors` says which reads
  failed. A failed login or service-line read is `provider_read_failed`; an
  unreadable subscription state writes no status; a failed billing read — or
  a billing document about another account — writes neither the due date nor
  `payment_date`.
- **`payment_date` is Starlink's billing day** (2026-10-11):
  `billing_day_of_month` as Starlink states it, written as the text the column
  holds (`31`) — never the day of `payment_due_date`, which is clamped to the
  month's end (day 31 is a due date of the 30th in September).
- **A line in Standby keeps LEVANT's status and plan.** While either raw flag
  is true, or the product is `cy-standby-mode`, neither `service_status` nor
  `financial_value_amount` is written, the warning is
  `provider_standby_transitional`, and the data-entry item stays pending. A
  client that sends the flags and could not read one gets no status write
  (`service_state_unreadable`). The flags are in the digest only when sent, so
  an older extension's retry still replays.
- **A billing hold is not a pause (0.22.0; team lead, 2026-11-14).** The
  extension reads `GET /api/accounts/v1/accounts/{acc}/active-suspension-categories`
  for the snapshot's account and sends the numbers raw (`suspensions`, 0
  dropped; a failure — or a reason Starlink described in words — is
  `read_error` inside the section, never a `read_errors` source). When the
  line is suspended, not paused, and the categories hold 1 (Starlink's past-due
  billing, the test its own banner makes), `service_status` is NOT written:
  LEVANT keeps what it held, the warning is `provider_billing_suspended`, the
  panel's comparison reports the status `unknown` for that reason (never "needs
  sync"), and a live clean sync records `service_billing_suspension_observed`
  (below) instead of a stop. A real pause is «إيقاف مؤقت» whatever the account
  owes. Recovery is a fresh read of the line in service, never a lifted
  category. The section is in the digest only when sent.
- **A suspension LEVANT cannot confirm is neither a pause nor service (owner,
  2026-11-15).** A line suspended, not paused, WITHOUT category 1 beside it —
  no section (an extension before 0.22.0), a failed read, no category, another
  category (2 identity checks, 3 manual, 4 letter of authority, any unnamed
  number) — or a stopped line (`active: false`, not paused) whose
  `is_suspended` could not be read: `service_status` is NOT written either.
  The warnings are `provider_suspension_unconfirmed` AND
  `service_state_unreadable` — the second is the one an extension before
  0.22.1 can word («تعذّرت قراءة حالة الخدمة — لم تُعدَّل الحالة.»; an unknown
  code is dropped in silence); 0.22.1 shows the first and hides the second
  beside it. The comparison reports the status `unknown`, reason
  `provider_suspension_unconfirmed`; a live clean sync records
  `service_suspension_unconfirmed_observed` (below), and no stop. It applies
  to every extension version the moment the server is deployed. Only a pause
  (`is_paused: true`, whatever else is set) or an ended line (`active: false`,
  `is_suspended: false`) writes «إيقاف مؤقت»; only `active: true`, with neither
  flag true, writes «فعال».
- **A Priority line's pool is evidence, never money (0.16.0).** The
  extension reads `GET /api/accounts/v1/accounts/public/data-pool/{id}` only
  for a line whose subscription names a pool, and sends `data_pool` beside it:
  the blocks that renew each cycle (`recurring`, Starlink's
  `reservedDataBlocks`) and this cycle's (`current_cycle`, `dataBlocks` not
  archived), bytes as integers, rebuilt by the worker from known keys (an
  entry it cannot read turns the section into `read_error: unreadable`). A
  section said read without both lists is unread (`incomplete`), never "no
  blocks". A failed or mismatched pool read is
  `read_error` INSIDE the section — never a `read_errors` source, which an
  older LEVANT validates and would refuse the sync over. `data_pool_id: null`
  is a line read without a pool; a pool id that is not one is not sent at all.
  A live clean sync records it (`account_provider_data_pool_readings`, under
  `PLANS_DYNAMIC_CATALOG_ENABLED`) and writes nothing to the account; an
  unread pool keeps the last reading. The section and the subscription's pool
  keys are in the digest only when sent, so an older extension's retry still
  replays.
- **The number comes from the company login.** `ahmadsyria<N>@` names `N`,
  `ahmadsham<N>@` names `M<N>`; the two never cross, and nothing is padded.
  The DEVICE TYPE comes from the dish serial alone (`M…` Mini, else Standard)
  and is compared, never written.
- **The reconciliation is estate-wide; the answer is scoped.** An account the
  person may not operate reads as `account_not_found`; another account in a
  conflict is counted, and named only if the person may see it.

The response is `200` whenever the sync RAN — a conflict included — and is
structured so the client never parses a sentence:

```
{ outcome, success, mode: shadow|live, applied, replayed,
  provider_account_number,            // what the login named
  account: {account_number} | null,   // the account synced, when the person may operate it
  changed_fields: [...],
  changes: [{field, from?, to?}],     // values omitted for financial fields without sensitive-field access
  warnings: [...],
  task: completed|none|already_completed|left_pending|would_complete,
  conflict: {column?, accounts?: [{account_number|null}], detected_device_type?, stored_device_type?, candidate_numbers?} | null,
  next_action: none|check_login|retry|check_starlink|wait_for_activation|review }
```

`outcome` is one of `exact_match`, `safe_provider_update` (the two with
`success: true`), `number_mismatch`, `number_collision`,
`device_identity_conflict`, `identifier_conflict`, `device_type_conflict`,
`physical_device_mismatch`, `account_not_found`, `alias_ambiguous`,
`alias_missing`, `provider_read_failed`, `terminal_ambiguous`,
`activation_in_progress`, `concurrent_change`. The eight reviewable ones leave a
deduplicated `provider_reconciliation_cases` row; nothing is created,
renumbered or retyped.

`physical_device_mismatch`: the account already carries a physical device
(serial, KIT or UT) and NOT ONE incoming identifier matches it. A known device
is never replaced by a sync; nothing is written and the work item stays
pending. An account with no physical identity yet is populated, and an account
matched on any one identifier has its stale others refreshed — that match is
the proof it is the same dish. ACC is not physical identity.

A Starlink billing contact that differs from LEVANT's mailbox — including the
one an employee chose to KEEP — is a warning and never a refusal: the sync
still succeeds and the mailbox is never written (it is the allocator's).
`billing_mailbox_mismatch`: both hold one and LEVANT's is not among Starlink's;
`billing_mailbox_not_in_levent`: Starlink lists one and LEVANT holds none;
`billing_mailbox_not_in_starlink`: LEVANT holds one and Starlink's contacts —
read, not failed — list none; `billing_mailbox_wrong_day` (2026-11-16, ahead of
the other three): Starlink lists company mailboxes and none belongs to the
line's billing day through the 28–31 rule — even when LEVANT names the same
one. A day the read did not give (failed, absent, or another account's billing
document) is no day verdict. A contacts read that failed says nothing. It is
also kept as a `billing_mailbox_mismatch` case (`kind` `mismatch`,
`not_in_levent`, `not_in_starlink` or `wrong_day`, which also keeps
`billing_day`), deduplicated by account, LEVANT mailbox and the Starlink
mailboxes (and the day, for `wrong_day`), so the difference outlives the toast. The
Extension's «متزامن» reads the same comparison.

**Idempotency.** One UUID per logical sync, re-sent with the SAME snapshot when
the client cannot tell whether LEVANT received it: same person + same evidence
replays the stored answer (`replayed: true`, field names without values); a
different snapshot or person is `provider_sync_operation_reused`; still running
is `provider_sync_in_progress`. A new UUID over current data is an ordinary
`exact_match`. `observed_at`, `extension_version`, the id and `correlation_id` are
outside the digest, so a retry that re-read the same account is still a replay.

**`correlation_id`** names the recorded operation this sync follows (a pause,
a reactivation — see «سجل عمليات Starlink» below). It decides nothing about the
sync; it only stops a LIVE write that the operation explains from also being
recorded as an unexplained external change.

**Modes.** `off` answers `provider_sync_disabled`. `shadow` runs the same
decision through the same writer's plan and changes no account column and no
work item (`task: would_complete` where live would have closed one). `live`
writes through `ProviderDetailsWriter` and closes the newest pending NEW
ACTIVATION data-entry item on a clean outcome — a no-op included — and never
reopens a completed one. A lifecycle item (stop, temporary stop,
reactivation) is the workbook's and is never closed by a sync: `task` reads
`left_pending` while one waits. A clean live reading that contradicts one
supersedes it (see `docs/project/WORKFLOWS.md` § 8); `task` then reads `none` if nothing else is
owed. The response shape is unchanged.

`GET /api/accounts/activation-data-entry?status=completed` is the history:
`completed` and `superseded` rows, each row carrying `superseded: null |
{at, reason: provider_reports_active|provider_reports_suspended, by,
sync_operation_id}` — no provider payload.

Every row carries `operation` — `new_activation`, `device_stop`,
`device_temporary_stop`, `stopped_device_reactivation` or, since 2026-10-22,
`plan_change` — and `plan_change: null |
{current_package, target_package, source: provider_verification|manual_completion}`.
Dynamic rows replace the package pair with `current_plan_id`, `target_plan_id`,
`current_plan_name`, `target_plan_name`; both variants retain `source`.
The immutable identity comes from the verified execution
(`plan_change_execution_id`) or the immutable manual completion snapshot
(`plan_change_completion`), never the account's current package. The source
distinguishes those two facts; manual completion is not provider verification.
No actor identity or raw snapshot is included in this field; other operations
carry null. A `plan_change` item is created when the execution first turns
verified — by the claimant's `…/plan-change/executions/{id}/result` or a
correlated live sync — or when an authorised person finishes the request as
`done`. The first item is retained on the other trigger, with no second
notice, source rewrite or reopening. It is never closed or superseded by a
sync. The manual path makes no provider write or execution-state change.

`GET /api/starlink/operations/capabilities` carries
`provider_sync: {mode, snapshot_version}` and `ops_report: {full_telegram}`.

## «سجل عمليات Starlink» — `POST /api/starlink/operations/events`, `GET /api/accounts/starlink-operations/{events,actors}`

One append-only table, `starlink_operation_events`, written by two parties
and read by one page.

**The Extension reports an operation** (bearer token, operations group, the
person through `starlink-operations.use`):

```
{ event_id: uuid, correlation_id?: uuid,
  client_occurred_at?: strict ISO-8601,   // when it happened; chosen once with the id
  client_sent_at?: strict ISO-8601,       // this attempt's clock; NOT part of the event
  operation: billing_contact_create|billing_contact_keep|billing_contact_access|data_sharing_change|service_pause|
             service_pause_cancelled|service_reactivate|service_plan_change|subscription_update|
             data_block_change,
  source: extension_action|starlink_ui,
  result: success|failure|verification_unknown,
  extension_version?, alias_evidence?: [{source, email}],
  device?: {dish_serial_number?, kit_number?, user_terminal_id?},
  service_line_id?, provider_account_reference?, product_id?,
  previous_value?, new_value?, error_code?,
  details?: {http_status?, schedule?, is_immediate?, provider_error_codes?[], verification?: verified|failed|not_read,
             effective_at?: provider timestamp, reactivation_path?: ended_line|standby,
             change_path?: recurring_data|bulk_reserved, apply_to_current_month?: boolean,
             data_blocks?: [{product_id, count: 0..40}] (at most 8, no other key)} }
-> 201 {event_id, recorded: true} | 200 {event_id, recorded: false}
```

- **The performer is the token's person**; `performed_by*`, `observed_by*`,
  `user_id`, `starlink_account_id`, `account_number`, `account_name` and
  `occurred_at` are refused with `validation_error`. The account is derived
  from the company login, then the device, across the estate; an event that
  matches no account is still recorded, and the reply never says which.
- **`external_*` operations, the `provider_sync` source and the `observed`
  result are refused** — only a live sync records them.
- **When it happened is the client's claim, checked.** `client_occurred_at`
  is part of the fingerprint (compared in UTC to the millisecond, so the same
  instant in another zone is the same event and a moved one is a 409);
  `client_sent_at` is not. `ClientOperationTime` trusts the operation time
  only when the delivery clock is within 2 minutes of LEVANT's, the operation
  is not after its delivery, and it is at most 8 days older than it. A
  malformed stamp is a 422; a well-formed but untrusted one is NEVER refused
  — the event is recorded at receipt time, `occurred_at_source: received`,
  with the claim kept for diagnosis as canonical UTC text in any year
  (`1960-01-01T12:00:00.000Z`), never a database TIMESTAMP, so no claim can
  fail the insert.
- **`details` and `device` are closed objects.** An unknown key inside them is
  a 422, so a provider response or a header cannot be stored under a new name.
  Nothing else is persisted: no cookie, token, Authorization header, password,
  code or response body has a column.
- **What an update WAS comes from the observed before-state.** A reactivation
  is `schedule=false` on a line observed inactive with the SAME product
  (`reactivation_path: ended_line`) or observed in Standby onto a product
  PROVEN normal (`standby`); a running line (not in Standby) onto another
  product PROVEN normal is `service_plan_change`; a move INTO Standby, a
  target whose Standby-ness is unknown, no before-state, or anything else is
  `subscription_update`. "Proven" is Starlink's own `isStandby` for the target
  product, from the change-options read the page made for the same line
  (0.10.7, the observer's fifth route) — never a product id; it used to be
  `cy-standby-mode`, and a manual move onto `gr-standby-mode` was recorded as
  a plan change.
- **`service_pause_cancelled`** is Starlink's own Resume (`PUT …/resume`,
  proven): it cancels a scheduled stop, is never a reactivation, and has no
  Extension button.
- **`effective_at`** is the stop date a scheduled pause answered with; it is
  validated as a provider timestamp and stored in UTC.
- **`data_block_change`** (0.21.0) is a Priority line's blocks changed with
  Starlink's OWN editor, observed on its page (the observer's sixth and
  seventh routes): «add to current cycle» `PUT …/subscriptions/line/{ref}/recurring-data`
  — method from Starlink's route table, success from a real operation (200,
  `isValid: true`, 2026-11-10), so an accepted one is `success` — and the
  monthly blocks `POST …/data-pool/{pool}/bulk-reserved-data-blocks` — read
  from Starlink's code, its answer never captured, so one that did not refuse
  is `verification_unknown`. `change_path`, `apply_to_current_month` and the
  target `data_blocks` come from the page's own request body, reduced to those
  facts where it is read; the body is never sent. They are what the
  current-cycle upgrade proof reads (above), and they join the fingerprint
  only when sent, so every event recorded before keeps its digest. Each block
  is stored whole (never cut at 64 characters). The Extension follows it with
  an automatic sync only once a fresh read of the line's pool SHOWS the
  target (and, for «add to current cycle» raising what the cycle held before
  it, the one-off it bought, started at the operation, five minutes either
  way) — retried for two hours, then the employee is told no read confirmed
  it; it never re-sends the write. A `service_plan_change` or
  `service_reactivate` observed on Starlink's page is followed the same way
  (2026-11-11): synced once a read shows its target product — in place, or
  for a next-cycle change pending or in place — or the line active on it,
  never on a read that still shows the line as it was.
- **A replay is the same event.** The server stores an
  `OperationEventFingerprint` of every client fact (not the id, not the
  account it resolved). The same id from the same person with the same
  digest is `200`; any changed fact, or another person, is
  `operation_event_reused` (409) and the first event stands.
- **The Extension relies on that for delivery.** Its worker keeps each event
  in a durable outbox (`extension/event-outbox.js`) before the first POST and,
  after no answer, a 5xx, 408 or 429, re-sends the SAME id and the SAME body —
  never a rebuilt one, so `extension_version` and `client_occurred_at` stay
  what they were; only `client_sent_at` is new per attempt. Every other
  status is final for that body and it is dropped. A LEVANT sync the worker would send
  while its own `correlation_id`'s event is still queued is held back client
  side (`operation_event_pending`, never sent to the server).

**A live sync records what nobody explained.** After a write, a
`فعال ↔ إيقاف مؤقت` change is `external_service_state_observed` and a
`65 ↔ 130` change is `external_plan_change_observed`: source `provider_sync`,
result `observed`, NO performer, the syncing person as observer. The plan
change is read from the money the sync writes, so it is not recorded on a
price-linked account or with the fixed-plan mode armed. Armed (or with the
dynamic catalogue on) the sync records the line's product reading instead, and a
changed product is audited as `account.provider_plan_identity_read` (previous
and new product); live, a re-bind is audited as well. With the mode off and the
catalogue off, a price-linked line's plan change leaves no durable record — only
the panel's `commercial_plan` comparison while it is open. That gap is known and
closes when the mode is armed (OPERATIONS, «Fixed-plan read-signature rollout»). Not recorded
when a correlated operation by the same person, on the same account, in the
last day produces this change (a pause a stop, a reactivation a resume, a
Standby reactivation also its plan change; an operation that matched no
account explains nothing), or when a SCHEDULED effect lands: a pause with
`is_immediate` false and an `effective_at`, from a day before that date to 45
days after, while it is still the account's latest state operation (a later
`service_pause_cancelled` or reactivation supersedes it); a scheduled plan
change the same way, for the product it named — a rule that is DORMANT today:
the Extension sends `effective_at` only for a pause, because no scheduled plan
change's effective timestamp has ever been captured, so a scheduled
normal-plan change that lands later is recorded as an external observation.
No client may guess one. An immediate operation never explains a later
change. Order is OPERATION time (`occurred_at`), never arrival, and only an
event whose time is `client`-trusted may explain anything; a scheduled effect
needs PROVEN order — no other effective state operation later than it or less
than 4 minutes (two clocks' allowed skew) before it — and whatever cannot be
ordered is recorded. A first value, a move out of a LEVANT decision, and
anything in shadow mode are never recorded.

**A live sync also keeps what it READ: `service_stop_observed`.** A live clean
sync that reads the line «إيقاف مؤقت» records it — source `provider_sync`,
result `observed`, no performer, the syncing person as observer, `new_value`
«إيقاف مؤقت» and no `previous_value` — whether or not LEVANT's column moved,
once per stop: not while the account's latest service-state event already says
the line was seen stopped (this reading, or an observed stop), and again after
any state operation or observed return. It is a READING, not a change: the
page row carries `provider_reading: true` and `external_change: false`, and it
is never presented as made outside LEVANT. Clients may not report it
(`validation_error`, like the external kinds). It exists because a scheduled
pause's stop is explained and a stop LEVANT already held is no change, so
otherwise nothing kept that Starlink really had the line stopped — the evidence
a reactivation payment needs. Since 0.22.0 it also says which flag it saw,
`details.stop_cause`: `paused` or `inactive` (ended) — and so does an
observed stop (`external_service_state_observed` to «إيقاف مؤقت»), which is
the only event of a stop LEVANT's column moved for. `suspended` was written
only by #146's server before the fail-safe (a suspension writes no stop now);
such a stop is still read: a line last seen stopped that way and now read
`paused` or `inactive` was stopped by somebody since, and a new reading is
recorded. A suspension reading in between is news too: the next stop read
after it is recorded. Both kinds of stop also keep `details.read_at`, the
snapshot's `observed_at` — when the browser says it read the line (the event's
time stays LEVANT's receipt). And while a suspension stands (no return since
it), the first FRESH read of a stop somebody made received more than the
ordering tolerance after it is news when the stop kept since cannot clear it —
one read too close to the suspension, or read late: otherwise every later read
of that stop was dropped as the same stop, and the genuine stop was lost
(review of #147).

**And a suspension: `service_billing_suspension_observed`** (2026-11-14) **or
`service_suspension_unconfirmed_observed`** (2026-11-15). A live clean sync
that reads a billing hold, or a suspension it cannot confirm (above), records
it the same way — a reading, no performer, the syncing person as observer, no
values — with `details.suspension_evidence` (`billing_category`,
`other_category`, `no_category`, `read_failed`, `not_reported`,
`flag_unreadable`) and `details.suspension_categories` (`2,3`, or absent).
Once per suspension: a billing reading is not written while the account's
latest state event is already one; an unconfirmed reading is not written
while it is either (the gap after a billing hold, category lifted and the line
still suspended, is the same hold). A billing reading after an unconfirmed one
is: the reason is known now. It is the only record of the suspension, since
the status is not written.

**The page reads it** (session, `starlink-operations.audit.view`, else
`permission_denied` 403):

```
GET .../events?from=&to=&account_number=&serial=&user_id=&operation=&result=&source=&page=&per_page=
-> { items: [{id, occurred_at, occurred_at_source: client|server|received, received_at, client_occurred_at,
              operation, source, result, account_number, account_name,
              serial_number, service_line_id, acc_number,
              external_change, provider_reading,
              performed_by: {id,name}|null, observed_by: {id,name}|null,
              previous_value, new_value, values_hidden, product_id, error_code,
              extension_version, correlation_id, details: {...}}],
     meta: {page, per_page, total, last_page}, operations: [...], sources: [...], results: [...] }
GET .../actors -> { actors: [{id, name}] }
```

Newest first by OPERATION time, `per_page` at most 100. `occurred_at` is when
it happened (a trusted client time, LEVANT's own for an observation, or —
`received` — only the arrival); `received_at` is when LEVANT got it, so a
delayed delivery shows as a gap between the two. `from` / `to` filter on
`occurred_at` and take a date (the whole day) or a date and minute, in the
application timezone; `account_number` is
exact (`271` is never `M271`); `serial` is exact and case-insensitive;
`user_id` matches the performer OR the observer. An unknown operation, result
or source is a 422, never ignored. Rows are bounded by the reader's WEBSITE
scope — an unrestricted reader also sees events no account matched — and a
plan observation's 65 / 130 is `null` with `values_hidden: true` for a reader
without `starlink-accounts.sensitive-fields.view`.

**A reactivation may leave the supplier a payment.** No response changes, but
two writes here can create a reactivation payment follow-up (see
`docs/project/WORKFLOWS.md` § 10): a `service_reactivate` reported with `extension_action`, `success` and
`details.verification: verified` (asked again on a replay — idempotent on the
event), and a LIVE clean provider sync that proves a reactivation landed — the
same person's correlated operation read active, or an observed «إيقاف مؤقت» →
«فعال». `verification_unknown`, `starlink_ui` and `failure` never do on their
own. An observed return owes only from a PROVEN stop: a scheduled pause or a
cancellation of one since the line last came back withholds it unless a live
sync READ the line stopped after it (`service_stop_observed` or an observed
stop — never a pause whose date merely passed; `ReactivationStopEvidence`,
WORKFLOWS § 10); the observation is recorded either way. A suspension reading
since the last return withholds it too, and only a stop somebody made, read
after it (`stop_cause: paused` or `inactive` — an ended line; never
`suspended`, never a stop with no cause — on a stop reading or an observed
stop, later than the reading by more than the ordering tolerance, and read
FRESH: `read_at` at most 120 s before LEVANT received it and 30 s after, the
«تغيير الباقة» proof's window — a read retried minutes late, or made before
the suspension and delivered after it, orders nothing), clears it —
the return after a suspension is most likely Starlink lifting it, which owes
nothing until a policy says so (`intake.reactivation_payment.not_created`,
`reason: billing_suspension` or `suspension_unconfirmed`, whichever is the
latest standing). The supplier answers on Telegram
(`rpf:p:<token>`), never through an API route.

## رمز التحقق — `POST /api/starlink/latest-code`

يبحث في بريد الشركة عن أحدث رمز تحقق من Starlink للحساب المُحلّ من `alias_or_email`
(مع فرض `canAccessAccount` في الخدمة، لا الوسيط وحده)، ويردّ `200` بحقل `status`
الخاص به (`found` / `not_found` / `empty` / …) و`code` عند النجاح. كل طلب يُقيَّد في
`code_request_logs`.

حقل اختياري واحد يغيّر المسح: **`fresh_within_seconds`** (عدد صحيح، 1..900). عند
إرساله لا يُرجَع إلا رمز **وصل خلال** هذا العدد من الثواني قبل الطلب؛ رسالة بلا تاريخ
وصول لا يُوثَق بها داخل النافذة فتُتخطّى (القاعدة نفسها في
`PasswordResetMailService`). النافذة **مدّة** لا طابعًا زمنيًا: ساعة المتصفح ليست ساعة
الخادم، لكن الزمن المنقضي واحد على الاثنين. قيمة مشوّهة تُرفض `422` ولا تُفتح معها
علبة البريد — نافذة يُسقطها الخادم صمتًا تُعيد الرمز القديم الذي وُجدت النافذة لمنعه.

يُردّد الردّ `fresh_within_seconds` التي **طبّقها الخادم** (أو `null` حين لا نافذة)،
فيميّز العميل جوابًا مُرشَّحًا بالحداثة من جواب خادمٍ أقدم لم يقرأ الحقل. مساعدة تسجيل
الدخول في الإضافة تقيس النافذة من لحظة ضغط «Sign In» ولا تُدخِل رمزًا إلا على هذا
الصدى المطابق تمامًا؛ زر «احصل على الرمز» لا يرسل الحقل وسلوكه كما كان. المرجع:
`LatestCodeRequest`، `MailCodeService::fetchLatest()`، و[extension/README.md](../../extension/README.md).

## Reset-link reasons — `POST /api/starlink/fetch-reset-link`

This endpoint answers `200` with its own `status` field (`found` / `not_found` /
`empty` / `auth_error` / `service_error`) plus a `reason` naming the precise
outcome. Clients branch on `status`; `reason` is for diagnosis and is what lands
in `code_request_logs.status`.

On success it also carries `route` — which trusted link shape was accepted,
`direct_reset` or `notification_wrapper` (`ResetLinkRoute`). Two shapes because
Starlink sends both: a direct `…/auth/set-password?code=…`, and a first-party
wrapper `…/api/notifications/<opaque>` whose state is in the path and which has
no `code` to require. Each route carries its own evidence rule — one widened
path list could not express both. The direct URL wins when an email offers both;
selection is by route, never by position in the message. Path prefixes are
env-overridable (`PASSWORD_RESET_LINK_PATH_DIRECT` / `_WRAPPER`); the evidence
each route demands is not.

The wrapper is returned as-is and never resolved server-side: it may be
one-time, a GET could consume it, and LEVANT has no reason to see the final
token.

`reset_link_found`, `reset_email_not_found`, `reset_email_body_unreadable`,
`reset_link_not_found`, `reset_link_invalid`, `reset_link_host_not_allowed`,
`reset_link_path_not_allowed`, `reset_request_timeout`. All are ≤ 32 characters,
the width of the archive column — `ResetLinkApiTest` asserts it.

Every one of these used to arrive as a single `not_found`, which is why a
long-lived defect in the flow was indistinguishable from a working system that
was still waiting. `reset_request_timeout` is now reserved for the case that
genuinely is one: the retries were spent and no matching email was ever seen.

The reset token never appears in the reason, the logs, or the audit row. When no
allowed link is found, refused URLs are logged redacted to host plus the first
two path segments — never a query string, and never a third segment, because
that is where redirect services put their tokens.

## Hermes agent intake bridge — reads, claim, escalate, convert and complete

The Hermes operational-operator integration: the automated operator reads its
work queue and acts on it through the same services and scoping as a human
operator. Reads are Phase 1 (`…read`); the writes are Phase 2 (`…operate`) —
claim first, then escalation to the supplier. The two abilities are separate and
both `,strict`.

```
GET  /api/starlink/intake/requests                              ability module.starlink.intake.read    (strict)
GET  /api/starlink/intake/requests/{id}                         ability module.starlink.intake.read    (strict)
POST /api/starlink/intake/requests/{id}/claim                   ability module.starlink.intake.operate (strict)
POST /api/starlink/intake/requests/{id}/supplier-handoff        ability module.starlink.intake.operate (strict)
POST /api/starlink/intake/requests/{id}/supplier-handoff/withdraw ability module.starlink.intake.operate (strict)
POST /api/starlink/intake/requests/{id}/convert                 ability module.starlink.intake.operate (strict)
POST /api/starlink/intake/requests/{id}/complete                ability module.starlink.intake.operate (strict)
```

- **Auth is two gates.** The bearer ability `module.starlink.intake.read` is the
  device gate (`,strict`, a real token only — no cookie-session TransientToken,
  and no `2fa.fresh` because an agent has no interactive session, exactly as the
  operations writes work). The authorisation is the operator identity behind the
  token: `OperatorHierarchyScopeResolver::operatorFor()` must resolve an active
  `IntakeOperator`, or the call is `403 permission_denied` (the same code the
  web assigned view returns for "not an active Operator"). **The ability is not
  the authorisation** — a token holder who is not an operator reads nothing.
- **Scope.** `GET requests` returns the operator's own requests plus the unowned
  ones it may claim — `RequestCenterService::assignedWorkQuery()`, the one
  definition the web Request Center's assigned view also uses. For the automated
  operator the held classifications are the whole estate, via the operator's
  `operates_all_classifications` flag (resolved live; no pivot). Optional
  `type`/`status`/`reference`/`from`/`to`/`page` filters; 25 per page.
- **One request.** `GET requests/{id}` resolves through the SAME
  `assignedWorkQuery()` as the list (`->whereKey($id)`), so it is no wider than
  the list: own or claimable, and operator work (never a New Activation). It does
  NOT call `IntakeAuthorizationService::operatorCanManage`, which carries an
  `is_admin` shortcut this read must not inherit. A missing id, another
  operator's request, an out-of-scope one and a New Activation all answer
  `404 request_not_found`, so an id cannot be probed.
- **Projection** is `RequestCenterProjector::forOperator` — the same operator
  view the web and bot render; privacy is the server projection, not the client.
- **`meta`** carries `autonomous_enabled` (the `hermes_autonomous_enabled`
  settings flag; default false, gates the not-yet-built autonomous worker, never
  these reads) and `operator_scope` (`all_classifications` or
  `assigned_classifications`).
- **Reads only on the read ability.** The read routes above never mutate; the
  write actions are behind the separate `module.starlink.intake.operate` ability
  below.

### `POST /intake/requests/{id}/claim` — the agent claims a request (Phase 2)

The first write increment of the Hermes agent. Behind
`module.starlink.intake.operate` (`,strict`) — a SEPARATE ability from the read
one, so a diagnosis/read token can never claim. Authenticated by the ability,
authorised by the operator identity behind the token (`operatorFor()`, else
`403 permission_denied`), and delegated whole to `RequestClaimService` — the
same service the web «📌 حجز الطلب» and the bot use. That service takes the row
lock, decides first-claim-wins on the live Classification
(`operatorCanManage`, which honours the org-wide flag), writes the
`intake.request.claimed` audit row and settles the other operators' offer cards,
so the agent and the humans race fairly for one request.

Unlike the web claim route, this one carries no `2fa.fresh:15` (an agent has no
interactive session). The compensating controls are: a SEPARATE, dormant write
ability minted only by the audited provisioning command; a non-interactive,
non-admin service identity (the agent operate surface **refuses an admin user**
with `403 permission_denied`, so the `operatorCanManage` `is_admin` shortcut is
never reached here); and the org-wide flag widening only work scope.

- **Success** (`claimed` or `already_yours`): `200` with `request` —
  `RequestCenterProjector::forOperator` plus the claimant's row capabilities.
  `already_yours` makes a repeat claim idempotent.
- **`409 request_already_claimed`**: another operator won the race; nothing
  changed.
- **`409 request_not_claimable`**: the request is no longer an operator's to
  take (finished, awaiting/refused by its Supervisor, with the supplier, or held
  by an activation).
- **`404 request_not_found`**: a missing id, one outside the operator's scope, or
  a revoked Classification — the same answer, so a missing and a foreign id
  cannot be told apart. (A disabled user's token is refused earlier, at the
  strict gate, with `401 account_disabled`.) Note the `409`s above do disclose
  that an in-scope id exists in a coarse state — as the web claim does within
  its classifications; for the org-wide identity "in scope" is the estate.
- No provider/Starlink write happens on a claim; it only records ownership.

### `POST /intake/requests/{id}/supplier-handoff` — the agent escalates to the supplier (Phase 2)

The second write increment. Same operate ability and the same two gates as
claim (ability + operator identity, admin refused with `403 permission_denied`,
no `2fa.fresh:15`). Delegated whole to `SupplierHandoffService::create` — the
same service the web «إحالة للمورد» and the Operator bot use — which takes the
request's row lock and decides, on the live state, that this is the request's
OWN operator (`SupplierHandoffEligibility::ownedBy` = owner match plus
`operatorCanManage`), the request pending and actionable — the
Supervisor-approval gate lives inside `SupplierHandoffEligibility::stateRefusal`
→ `IntakeSubmission::isOperatorActionable()` — at the revision the agent read,
not already with the supplier, and with no completion outcome staged. It writes
the `intake.supplier_handoff.created` audit row (**`channel = agent`**, so an
automated escalation is never logged as an interactive web one) and sends the
supplier's card after commit.

Body: `{reason: payment_due, revision}`. The agent surface takes
**`payment_due` only — no free text**. The web route also allows
`reason = other` with up to 500 chars of `reason_text`, but an agent authoring a
free-text reason would copy LLM-chosen words — derived from customer text it can
read estate-wide — into the supplier's Telegram group, which the channel rule
makes unrecallable; a human operator is accountable for that field and the agent
is not (DECISIONS.md, 2026-11-01). `revision` is the request's `command_revision`
the agent read (the stale-action guard).

- **Success**: `201` with `request` — `RequestCenterProjector::forOperator` plus
  the operator's row capabilities (now `can_hand_off_to_supplier = false`,
  `can_withdraw_supplier_handoff = true`).
- **`404 request_not_found`**: missing, not this operator's (owned by another
  operator or unowned), or out of scope — one answer, so an id cannot be probed.
  The agent must CLAIM a request (own it) before it may escalate.
- **`409 state_conflict`**: not pending, already with the supplier, not a
  handoffable type (`new_activation`/`plan_change`/`technical_account_addition`),
  held by an activation, awaiting its Supervisor, or an outcome already staged.
- **`409 stale_action`**: the request moved since the agent read it (`revision`
  mismatch) — refused rather than escalated on a stale view.
- **`409 supplier_destination_missing`**: the supplier group/topic is not
  configured, so the card has nowhere to go.
- **`422 validation_error`**: any `reason` other than `payment_due` (a free-text
  `other` is refused on this surface before it is built, not sanitised after).
- No provider/Starlink write happens on an escalation, and the request is NOT
  completed at escalation: it is routed to the supplier, who acts and answers.
  (The supplier's own «✅» later finishes the request through the completion
  boundary — an owner ruling, not agent-controlled.) Only the request's **own**
  operator may withdraw the handoff; see the withdraw route below.
- **Retry.** Escalation is not idempotent: a replay after a lost `201` lands on
  `409 state_conflict` (`already_with_supplier`). An unknown outcome is not a
  failure — the agent re-reads `GET /intake/requests/{id}` and checks
  `can_withdraw_supplier_handoff` before retrying, rather than concluding the
  escalation failed.

### `POST /intake/requests/{id}/supplier-handoff/withdraw` — the agent withdraws its handoff (Phase 2)

The reverse of escalate, so the agent can undo a handoff it filed rather than
wait on the supplier. Same operate ability and gates; delegated whole to
`SupplierHandoffService::withdraw`, which re-checks the same ownership under the
request's row lock and refuses a `handoff_id` already decided or replaced. Body:
`{handoff_id, revision}` — the `handoff_id` the agent read from the request.
Audited `intake.supplier_handoff.withdrawn` with `channel = agent`.

- **Success**: `200` with `request` — the request is actionable again.
- **`404 request_not_found`**: not this operator's handoff — one answer.
- **`409 state_conflict` / `stale_action`**: the handoff was already decided or
  replaced, or the revision moved.
- **Caveat.** Withdrawal runs through the owner check, so a handoff of a request
  whose **ownership was released** (the operator was deactivated — the kill
  switch — or unassigned) can no longer be withdrawn by anyone; the supplier
  still resolves it with «✅»/«❌». See OPERATIONS.md § 2.

### `POST /intake/requests/{id}/convert` — the agent proposes a type conversion (Phase 2)

Same operate ability and gates. Delegated whole to
`RequestConversionService::convert` — the same service the Operator bot's «تحويل
الطلب» uses — which, under the request's row lock, re-checks it is the request's
own operator, pending, actionable, at the revision the agent read, then records
the proposal and raises the Classification Supervisor's approval card. **Every
conversion waits for that Supervisor** (`ConversionResult`'s contract): this
surface never puts a type change into effect on the agent's word alone.

Body: `{target, reason, revision}`. `target` is one of the **non-plan-change**
commands — `stopped_device_reactivation`, `device_stop`,
`device_temporary_stop`, `fault`. A `plan_change` target is **refused `422`**:
it needs a catalog package and a matched preview (the gated plan-selection
decision), off the agent surface until the autonomous path is authorised
(DECISIONS, 2026-11-01). `reason` (3..1000 chars) is the owner-directed
justification the Supervisor reads; `revision` is the stale-action guard.

- **Success**: `201` with `request` — the request now at the proposed type with
  `approval_status = pending`, awaiting the Supervisor.
- **`404 request_not_found`**: not this operator's, out of scope, or missing —
  one answer, no probing.
- **`409 stale_action`**: the revision moved since the agent read it.
- **`409 state_conflict`**: not pending, not a convertible source, already in the
  target state, awaiting the Supervisor or the supplier, held by an activation,
  an outcome already staged.
- **`422 validation_error`**: a target outside the allowed set (including
  `plan_change`) or a reason outside 3..1000.
- No Starlink write and no completion — a conversion only re-files the request's
  type for the Supervisor to approve.
- **Retry.** A replay after a lost `201` lands on `409 stale_action` (the
  revision moved by one). An unknown outcome is not a failure — the agent
  re-reads `GET /intake/requests/{id}` and checks `command_revision` and the
  pending conversion before retrying, rather than concluding the request moved.

### `POST /intake/requests/{id}/complete` — the agent finalises a request (Phase 2)

Same operate ability and gates. This is the one agent action that does MORE than
the web operator: the web «تم» completes a plan change as a MANUAL one on the
operator's word, but the agent may mark a request `done` ONLY on verified
execution evidence — never on its own assertion (owner rule). The commit itself
is delegated whole to `RequestCompletionService::complete` (row lock,
idempotency, `operatorMayWork`, the Supervisor-approval gate, the account effect,
the Data-Entry item and the customer notice — all reused).

Body: `{outcome: done|not_done, revision}`.

- **`not_done`** (any type): allowed — records that the operation did NOT happen
  (no account write, no false "success"). `200` with the request.
- **`done` + `plan_change`**: allowed ONLY when a `IntakePlanChangeExecution`
  with `state = verified` exists for the submission at its **current revision**
  (the output of the extension's execute → report → `confirmFromLiveSync` flow).
  The completion then idempotently returns the Data-Entry item the verification
  already queued (unique on `(submission_id, operation)` — no duplicate). `200`.
- **`done` + `plan_change` with no verified execution**:
  `409 completion_evidence_required` — nothing changed. Execute and verify first.
- **`done` + any other lifecycle type** (stop / reactivation / temporary stop /
  fault): `409 completion_evidence_unavailable` — their provider-sync evidence
  model is a later increment.
- **`404 request_not_found`**: not this operator's, out of scope, or missing —
  one answer, so an id cannot be probed.
- **`409 stale_action`**: the revision moved since the agent read it.
- **`409 state_conflict`**: the account named does not exist, or the request is
  no longer finalisable under the lock (already finished, awaiting the Supervisor).
- **`422 validation_error`**: a bad `outcome`, or the request's plan data is
  incomplete for the completion.
- No Starlink write happens here — the write was the (separate) execution the
  evidence proves; completion records the outcome and moves LEVANT's state.
- **Retry.** A replay after a lost `200` lands on `409 state_conflict` (the
  request is no longer pending). An unknown outcome is not a failure — the agent
  re-reads `GET /intake/requests/{id}` and sees it already `done`, rather than
  concluding it failed.

- **Ships dormant.** Pairing never mints the operate ability; it is issued only
  by the audited `intake:hermes-operator` provisioning command (OPERATIONS.md
  § 2), run by hand as an owner go-live step. The remaining write (`execute`, the
  Starlink write itself, driven by the extension + the Hermes worker) follows on
  the separate `module.starlink.operations` ability, not this one.

### Unpinned account evidence (extension 0.21.2)

An explicit URL ACC remains authoritative and is never replaced by the selected line. Without it, the collector sends `account.provider_account_reference` only when the selected live line reports a valid ACC and the authenticated account-contact response independently contains exactly one account row with that exact ACC. Missing, failed, malformed, different or multiple account rows do not establish identity. This is not row selection by the line's ACC. The server still requires account/line/LEVANT ACC equality plus service-line and subscription identifiers before fixed-plan binding; no server guard is weakened.

### Frozen selling price in the extension (0.21.3)

The permission-gated full `financial` account-context block adds `plan_sell_price` with the same read-only frozen amount/currency projection as the account API. Legacy `value_amount` is retained for compatibility, never used as the new display's fallback. No price is added to operational identity or report relay. The panel labels this «سعر الباقة في LEVANT», or «غير محدد» when unavailable; absence of financial permission stays hidden. A successful applied/unchanged fixed binding suppresses only the obsolete legacy `plan_unknown` warning; held/unknown/shadow states retain their warning.

### Billing replacement audit (local replacement integration)

Live from extension 0.24.0 (2026-11-20) through the one billing flow
(`extension/ops/billing-replacement.js`), on «مزامنة LEVANT», «حساب الفوترة»
and «تنفيذ الكل». No server contract changed: the flow uses reserve, the
read-only verify below, commit/release and this event as already specified.

`billing_contact_replace` is a distinct extension-action operation, not a delete
mislabelled as creation and not a Starlink page observation. `details` requires
four boolean facts: `replacement_create_accepted`, `replacement_delete_accepted`,
`replacement_readback_verified`, and `replacement_recovered`. `success` is valid
only for true/true/true/false respectively. A recovered or lost-response operation
is `verification_unknown` even if its eventual state is verified: readback does
not attribute creation/deletion to this attempt. Definite refusal may be failure.
Previous/new display values identify the old/new billing mailboxes; no raw
provider response, credential, or token is accepted. These facts participate in
replay fingerprints and the admin details drawer. Existing authentication,
operation authorization, event ownership and log visibility remain unchanged.

### Read-only allocation verification (`POST /api/starlink/billing-account/verify`)

This is a comparison against an existing server-selected assignment or personal
reservation. It never calls reserve, settles a lapsed hold, creates a lock row,
allocates capacity, changes billing data, or emits a mutation audit event. It
uses the same strict operations token ability, person permission and
`BillingTargetResolver` as reserve. Website scope is not widened.

Request: reserve's `alias_evidence`, optional device identifiers and
`account_reference_id`, and `billing_day`, plus `expected_billing_email`,
`expected_outcome` (`reserved` or `already_assigned`), and `reservation_id`
(required ULID for `reserved`, prohibited for `already_assigned`). The expected
email is compared, not accepted as a choice. `billing_account`/`billing_email`
remain forbidden client selection fields.

Success 200: `{verified:true,outcome,billing_email,reservation_id,
reservation_state,expires_at}`. For `already_assigned`, the last three values
are null. No account number/id, financial details, capacity or other person's
reservation is returned. A mismatch is 409 `allocation_verification_failed`
without the actual target. An absent, other-person or other-account handle is
the same 404 `reservation_not_found`. Identity, permission and validation
refusals retain the existing operations contracts.

Assigned verification requires the canonical stored target to belong to the
reported day's family, match the expected domain/address, and have no
unsettled active-slot reservation, even a lapsed one. Reserved verification
checks owner, account, day, email, status, slot, TTL, prior assignment baseline
and competing holds. A committed handle may verify after TTL only when its
recorded target remains the current assignment; this permits read-only
recovery after commit succeeded but the browser lost the reply.

**This response is a point-in-time observation, not a provider-write receipt
or a lease.** The client must recheck before every provider write and before
final commit. Database or provider state can change after any response. No
external atomicity or ongoing authority is claimed.

### Scheduled service-end evidence

`service_line.subscription.end_date` is optional raw provider evidence from `endDate`, normalized to a timezone-bearing UTC timestamp. Explicit `null` reports no scheduled end; missing, malformed, or failed service-line reads are not cancellation evidence. `can_resume_service` optionally preserves `canResumeService` as boolean/null. Neither field proves that a scheduled end is specifically a pause. Both survive account-context and provider-sync serialization; only present fields participate in the snapshot digest, keeping old-client fingerprints unchanged. Consumers must enforce trusted service-line identity, read success and observation ordering before updating local schedules.

### Service-end schedule result (extension 0.23.3)

A clean, authorized LIVE sync can return optional `service_end_schedule`:

```json
{"state":"scheduled","kind":"provider_service_end","effective_at":"2026-12-12T00:00:00+00:00","observed_at":"2026-11-18T12:00:00+00:00","confirmed_at":null}
```

States are `scheduled`, `due_unverified`, `cancelled`, and `fulfilled`. All dates
are UTC; `confirmed_at` is populated only from actual paused/inactive provider
evidence, never merely from reaching `effective_at`. The neutral kind is not a
claim that `end_date` identifies a pause rather than another service end.

The field is omitted for shadow, access/conflict/refusal paths, stale or missing
schedule evidence, initial null tombstones without a prior schedule, and replayed
results. A fulfilled history cleared after reactivation does not emit a cancellation
result. Omission never cancels previously stored state. Replay deliberately does
not repeat old timing as a fresh read. Schedule persistence is distinct from the
legacy `applied`/`changed_fields` account-field result, so callers use this explicit
metadata rather than inferring schedule persistence from `applied`.
