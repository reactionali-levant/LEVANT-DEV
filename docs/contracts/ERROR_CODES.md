# Error codes

Every machine-readable `code` the API answers with, its HTTP status, and what
it means. One registry for every surface: a code means the same thing wherever
it is answered, and the domain documents use these codes rather than
redefining them. The envelope that carries a code, and how it is worded for a
person, are in
[`.claude/rules/api-contract.md`](../../.claude/rules/api-contract.md); which
document holds each endpoint is [README.md](README.md).

## Standard codes

| Code | HTTP | Meaning |
|---|---|---|
| `unauthenticated` | 401 | Missing or invalid auth |
| `account_disabled` | 401 | Admin disabled the user mid-session; session killed. Also a bearer token whose owner is disabled, on every `token.ability` route (`RequireTokenAbility`) — a Sender or Supervisor deactivated on their own page keeps their tokens, and they authorise nothing |
| `not_admin` | 403 | RBAC failure |
| `2fa_fresh_required` | 403 | Sensitive action needs fresh 2FA |
| `forbidden_account` | 403 | User can't access this Starlink account |
| `forbidden` | 403 | Generic permission failure |
| `validation_error` | 422 | Body shape valid, content invalid |
| `cannot_self` | 422 | Action refused on the actor's own account |
| `must_disable_first` | 422 | User must be disabled before delete |
| `user_delete_blocked` | 409 | Work is still waiting on the person: `activation_failure_question` (an open «❌» question addressed to them), `activation_in_progress` (a running attempt they hold or claimed), `owned_open_requests` (open requests their Operator owns), `plan_change_in_progress` (a «تغيير الباقة» Starlink write granted to them whose result only they may report), `supplier_handoff_open` / `supplier_task_open` (one they opened that still waits), or `identity_not_manageable` (an Intake identity whose lifecycle or Telegram key the administrator does not hold). Body carries `blockers[] {type,count}` and an Arabic `message`. History never refuses (2026-10-15): finish or move the live work, then retry. Nothing changed |
| `telegram_id_taken` | 422 | Chat ID already linked to another user. 422 on every page that links a chat — the Users page, the Sender and Supervisor pages and the lookup admin (those three answered 409 until 2026-10-10) |
| `invalid_telegram_id` | 422 | Bad shape |
| `state_conflict` | 409 | Operation invalid in current state — including a «تغيير الباقة» result of `verified` for a data-block execution, which only a sync of its blocks may verify |
| `stale_action` | 409 | The action was drawn for an earlier `command_revision` of the request — an Operator converted it since. Nothing changed; reload and act on the request as it now is |
| `request_already_claimed` | 409 | «📌 حجز الطلب»: another Operator claimed the request first (2026-10-22). Nothing changed; the request leaves the caller's list |
| `request_not_claimable` | 409 | «📌 حجز الطلب» on a request of the caller's Classification that is no longer an Operator's to take — finished, awaiting or refused by its Supervisor, with the supplier, or held by an activation. Nothing changed |
| `completion_evidence_required` | 409 | Hermes agent `complete` with `done` on a plan change that has no VERIFIED execution for its current revision. The agent may never mark a request done on its own assertion; execute and verify first. Nothing changed |
| `completion_evidence_unavailable` | 409 | Hermes agent `complete` with `done` on any command other than `plan_change` — their verified-execution evidence model is not built yet. Only a verified plan change is agent-completable today; `not_done` is always allowed. Nothing changed |
| `request_not_found` | 404 | Request Center / Hermes agent: a request the caller may not see or act on — a missing id, one outside their scope, another operator's, or not operator work (e.g. a New Activation). "Does not exist" and "not yours" answer alike, so an id cannot be probed |
| `supplier_destination_missing` | 409 | «إحالة للمورد» or «طلبات المورد» with no valid supplier group (`activation_group_chat_id` / topic) configured. Nothing was created; a handed-off request is still the Operator's |
| `supplier_task_exists` | 409 | «طلبات المورد»: a task of the same type for the same account is already waiting on the supplier. Nothing was created |
| `supplier_task_not_found` | 404 | «سحب الطلب» named no task this Operator may act on — unknown, malformed or another Classification's, one answer for all |
| `rate_limited` | 429 | Throttled |
| `extension_not_found` | 404 | Catalog row missing or disabled |
| `email_belongs_to_existing_account` | 409 | The address already belongs to an account that finished onboarding. An invitation may not take it over; extend that person's access instead |
| `pending_invite_exists` | 409 | A materially different invitation is already pending for this address. Cancel it or pass `replace_pending` |
| `intake_sender_exists` | 422 | Telegram id already in the intake allow-list |
| `intake_sender_not_found` | 404 | Intake sender row missing |
| `intake_operator_exists` | 422 | User is already an intake operator |
| `intake_operator_user_unlinked` | 409 | Creating an Operator for a user with no `users.telegram_chat_id`: the row copies the user's chat, and there is none. Nothing was written; link the user's Telegram on the Users page first |
| `intake_operator_telegram_taken` | 422 | Retired 2026-10-17 — no Operator endpoint takes a `telegram_id`. A chat another identity answers to is `intake_chat_in_use` |
| `intake_operator_not_found` | 404 | Intake operator row missing |
| `classification_not_found` (operator sync) | 404 | A classification named in an operator's assignment set does not exist or is not active. One answer for both, and the whole set is refused rather than partially applied |
| `intake_party_not_found` | 404 | Intake party (جهة) row missing |
| `intake_submission_not_found` | 404 | Intake submission row missing |
| `invalid_status` | 422 | Submission status not one of pending/done/not_done |
| `internal_error` | 500 | Unexpected (no detail leaked) |
| `not_found` | 404 | An unknown route, or a route-bound record that does not exist. Generic: a controller's own `*_not_found` code is unchanged |
| `method_not_allowed` | 405 | The route exists for another HTTP verb |
| `csrf_token_mismatch` | 419 | The page's CSRF token expired; refresh the page |
| `permission_denied` | 403 | A service refused the actor: the unified-account permission check, or the Request Center / Hermes agent when the caller is not an active Operator (or is an admin on the agent operate surface, which serves only the non-admin service identity) |
| `account_outside_scope` | 403 | Account is outside the actor's hierarchy grants |
| `hierarchy_outside_scope` | 403 | Requested classification/entity/place is outside the actor's grants — including a destination each of whose levels the actor may pick but whose resulting row they could not see (a sibling Place of the one Place they hold), or a detach (three `null`s) by anyone who does not see the whole estate |
| `distribution_place_required` | 422 | A create or move left the Place empty, but the actor sees the chosen Entity only through one of its Places, so an account filed at the Entity as a whole would be invisible to them. Choose one of their Places. Unrestricted, classification- and entity-scoped actors may leave it empty |
| `export_too_large` | 422 | The account export's result is larger than its format's row limit (`export_limits` on `GET /api/accounts/starlink-accounts/filters`). Refused before anything is written; narrow the filter, or use CSV, whose limit is higher |
| `hierarchy_incomplete` | 422 | A submitted hierarchy that is not a coherent unit — a create or move without a Classification and an Entity (the Place is optional since 2026-11), or an update naming only some of the three keys. On update the three keys are all-present or all-absent; **absent preserves what the row carries** and is how an unrelated edit leaves a historically incomplete hierarchy alone, while three explicit `null`s are a deliberate detach |
| `account_identifier_conflict` | 422 | A serial, KIT, UT or ACC the request writes belongs to a **different** account. An account re-sending its own unchanged identifier is never a conflict. Same code on the manual account endpoints, Smart Import and the Excel sync |
| `entity_outside_classification` | 422 | `entity_id` does not belong to `classification_id` |
| `place_outside_entity` | 422 | `distribution_place_id` does not belong to `entity_id` |
| `classification_not_found` | 404 | Classification missing or inactive |
| `entity_not_found` | 404 | Entity missing or inactive |
| `distribution_place_not_found` | 404 | Distribution place missing or inactive |
| `account_number_taken` | 422 | `account_number` already exists (it is the immutable business key) |
| `invalid_account_number` | 422 | Fails the device-typed grammar (`^\d+$` / `^M\d+$`) |
| `invalid_device_type` | 422 | Not `standard` or `mini` |
| `invalid_row_color` | 422 | Not `#RRGGBB` |
| `service_status_not_approved` | 422 | Not one of the approved service statuses (`ServiceStatus::canonical()`); a known alias is accepted and stored canonically |
| `account_not_found` | 404 | A bulk account edit named an id that does not exist or is outside the actor's scope — one answer for both, so an id cannot be probed. The whole request is refused; nothing changed. The Excel row sync reports the same code per row |
| `bulk_rows_refused` | 422 | A bulk account edit refused whole because some selected rows cannot take the change. `rows[] {account_id, account_number, code}` names each one, `code` being the reason its own one-row edit gives (`service_status_blocked_serial_present`, `service_status_blocked_activated`, `service_status_blocked_active_job`, `relocation_blocked_reserved`, `relocation_blocked_active_job`, `notes_too_long` for an appended note that would pass the one-row ceiling of 5,000 characters, `notes_changed_since_preview` for an append's rows written since its preview, `billing_account_reservation_holding` for a row the allocator is giving a mailbox, and the one-row plan change's `account_plan_configuration_owned`, `account_plan_change_busy`, `account_plan_change_stale`). Nothing changed; the selection can be narrowed, or previewed again, and sent again |
| `bulk_preview_invalid` | 422 | A bulk notes append's or plan's `preview_token` is not one the server issued for this person, this selection and this text or plan, or is older than a day (`AccountBulkNotesBasis`, `AccountBulkPlanBasis`). Nothing changed; preview again |
| `invalid_due_date` | 422 | A bulk due date that is not an existing `YYYY-MM-DD` date (`2026-02-30` is refused, never rolled over). Nothing changed |
| `notes_text_required` | 422 | A bulk notes change in mode `append` or `replace` with no text (blank counts as none). A clear is its own mode; nothing is read as one |
| `invalid_name` | 422 | Master-data name empty or too long after normalisation |
| `duplicate_name` | 422 | Master-data name already exists under the same parent |
| `target_not_found` | 404 | Pending-mapping target missing or inactive |
| `invalid_level` | 422 | Hierarchy level not classification/entity/distribution_place |
| `reference_not_found` | 404 | Scope-grant target row missing |
| `assignment_not_found` | 404 | Requested Sender–Entity grant does not exist |
| `active_sender_requires_entity` | 409 | Complete assignment sync would leave an active Sender with no Entity grant |
| `entities_must_share_classification` | 422 | A Sender Entity set spans more than one Classification |
| `sender_delete_blocked` | 409 | Sender has protected submission or code-request history; Disable instead |
| `supervisor_delete_blocked` | 409 | Supervisor has protected approval, submission, or code-request history; Disable instead |
| `activation_data_entry_task_not_found` | 404 | Data-entry work item missing (already pruned, or a stale page) |
| `activation_data_entry_task_superseded` | 409 | «مكتمل» on a data-entry item a newer Starlink reading superseded (a stop's line read active, a reactivation's read suspended). Nothing was marked done; the row is in the history with its `superseded` block |
| `activation_in_progress` | *(provider write)* | A provider write named a column a RUNNING activation job writes back (identity, status, name). The whole write is refused with nothing applied; also a per-row reason on the Excel row sync |
| `provider_status_unrecognised` | *(provider block)* | A provider status word on neither `ProviderServiceState` list. Refused rather than stored or guessed — a provider write carries `فعال` or `إيقاف مؤقت` only |
| `account_not_matched` | 404 | No single exact account-number match; unknown/type mismatch share the safe response. On the operations routes: the device evidence, or the company login, names no account anywhere in the estate (the operations routes are not account-scoped — see *Device identity on the operations routes* in [STARLINK_OPERATIONS_PROVIDER_SYNC.md](STARLINK_OPERATIONS_PROVIDER_SYNC.md)). On a Request Center lifecycle or Plan Change completion (`POST /api/platform/requests/{id}/assigned` with `done`), and manual Plan Change completion through admin: the request's number names no account, so nothing was written and its previous status is retained — `not_done` remains available |
| `identity_conflict` | 409 | Two identifiers off ONE terminal named different accounts. Resolution is estate-wide, so neither account is named; the ordered fallback covers a MISSING identifier, never a contradicted one |
| `row_limit_exceeded` | 422 | The file has more account rows than one import may carry |
| `smart_import_apply_row_limit_exceeded` | 422 | Same, checked again before an apply. Retrying unchanged never succeeds — the file has to be split |
| `preview_expired` | 409 | Short-lived Excel Preview token expired |
| `invalid_import_file` | 422 | Import upload rejected on extension, size or zip signature, before any parser ran |
| `workbook_structure_invalid` | 422 | The file is not the account workbook: no accounts sheet (`sheet_missing` — it is «الصفحة الرئيسية», or the older «عام»), two of them both holding the account table (`two_account_sheets`), or the nineteen contract headers do not match in order (eighteen until `رمز الأمين` was inserted at column B). Carries an `errors` block naming the columns |
| `import_not_found` | 404 | Import missing, **or** belonging to another user — one answer for both, so a response cannot confirm a reference exists |
| `import_expired` | 409 | The reviewed plan is past its window and can no longer be applied |
| `import_state_conflict` | 409 | The action does not apply in the batch's current state |
| `import_in_progress` | 409 | The batch is already queued or being applied |
| `import_hash_mismatch` | 409 | The stored upload changed since the preview described it |
| `import_file_missing` | 409 | The stored upload is gone |
| `import_has_no_applicable_rows` | 422 | Nothing in the file could be written |
| `import_actor_limit_reached` | 429 | This operator already has an import running |
| `import_system_limit_reached` | 429 | Too many imports running at once |
| `excel_sync_no_rows` | 422 | Workbook sync called with an empty batch |
| `excel_sync_row_limit_exceeded` | 422 | One workbook sync call carried more rows than the per-call ceiling |
| `hierarchy_not_found` | *(row)* | A workbook row named a classification/entity/place that does not exist. The row-sync boundary never creates master data — see *Reference data from the workbook* in [ACCOUNTS_IMPORTS_MASTER_DATA.md](ACCOUNTS_IMPORTS_MASTER_DATA.md) |
| `invalid_serial_number` | 422 | Activation identifier is outside the supported serial shapes; valid M1FV serials derive Mini, while unknown M-prefixes remain invalid |
| `serial_not_eligible` | 422 | The serial's own account is in a status that forbids activation. A requester's response (filing, committing their own package) carries `refusal.service_status` only — never `refusal.notes`: an account's internal notes never reach a requester (`SerialResolution::forRequester()`). A Supervisor's approval of somebody else's request also carries `refusal.notes` |
| `serial_foreign` | 422 | The serial belongs to another hierarchy; no status, notes or names are disclosed |
| `serial_duplicate` | 422 | More than one account carries the normalized serial — data-integrity stop, admins alerted |
| `serial_in_flight` | 422 | An activation attempt for this serial is already active |
| `server_selects_billing_account` | 422 | The caller sent `billing_account` (or another mailbox hint) to the allocator. The server picks the mailbox; the parameter is refused rather than ignored |
| `destination_not_client_selectable` | 422 | The caller sent `chat_id` / `thread_id` / `bot_token` to the operations report relay. The destination is server configuration |
| `ops_report_too_long` | 422 | The report exceeds the relay's length ceiling. Refused, never truncated |
| `ops_report_not_configured` | 502 | No ops-report bot token or chat id is configured on this server |
| `ops_report_delivery_failed` | 502 | Telegram refused or was unreachable |
| `alias_missing` | 422 | A billing reservation carried `alias_evidence` with no `ahmadsyria<N>` / `ahmadsham<N>` company login in it. Never downgraded to the device lookup |
| `alias_ambiguous` | 409 | A billing reservation's logins name more than one operational number (`271` and `M271`). Nothing is chosen |
| `device_registered_elsewhere` | 409 | A billing reservation's device identifiers are held — anywhere in the estate — by an account other than the one the login names, or disagree among themselves. No mailbox is reserved and no other account is named |
| `provider_sync_disabled` | 409 | `PROVIDER_SYNC_MODE` is `off` (or anything but `shadow`/`live`). Nothing was read or recorded |
| `provider_sync_operation_reused` | 409 | The `client_operation_id` already belongs to a different snapshot or a different person. Nothing changed; a new sync needs a new id |
| `provider_sync_in_progress` | 409 | The same operation is being processed right now. Retry shortly with the SAME id and the same snapshot |
| `operation_event_reused` | 409 | A Starlink operation event id already recorded for another person or another operation. Nothing was written; a new event needs a new id |
| `provider_sync_snapshot_unsupported` | 422 | `snapshot_version` is not the one this server reads. Body carries `supported_version`; the payload is never read under another contract |
| `reservation_not_found` | 404 | No billing reservation with that public id that this caller may act on. Also the answer for somebody else's reservation |
| `reservation_expired` | 409 | The billing reservation lapsed before it was committed |
| `reservation_not_active` | 409 | The billing reservation was already released or committed |
| `reservation_account_mismatch` | 409 | The reservation is bound to a different account |
| `billing_account_conflict` | 409 | The account's mailbox changed from the reservation's baseline (including a clear), or a held reservation belongs to a different live billing day or baseline; an already-committed matching target remains idempotent |
| `billing_family_exhausted` | 409 | Every mailbox for that billing day is at or past the ceiling |
| `invalid_billing_day` | 422 | Not an integer 1–31 |
| `invalid_billing_account` | 422 | Fails the `bg.<day>[.<NN>]` grammar (`BillingAccountKey`) |
| `billing_account_not_assigned` | 403 | The provider-billing capture named a mailbox this person holds no `provider_billing_capturers` row for. Also the answer for a person with no assignment at all, and for an address that does not parse |
| `provider_billing_duplicate_exists` | 409 | A current entry already exists for this ACC and billing month. A network retry never reaches this (it carries the same `submission_uuid` and is absorbed); a deliberate second entry passes `acknowledge_duplicate` |
| `invalid_provider_account_number` | 422 | The captured ACC is empty or outside the ledger's safe charset |
| `invalid_billing_due_date` | 422 | The invoice due date is not a real calendar day, or falls outside the 18-months-back / 3-months-forward window |
| `invalid_billing_month` | 422 | A ledger read was given something that is not `YYYY-MM` |
| `invalid_export_dates` | 422 | The provider-billing export was given a `paid_on_dates[]` entry that is not a real `YYYY-MM-DD` day, is outside the month being exported, is not sent as a list, or exceeds one month's worth. Refused rather than dropped — see *Exporting only some payment days* in [PROVIDER_BILLING.md](PROVIDER_BILLING.md) |
| `provider_billing_entry_not_found` | 404 | No ledger entry with that public id **that this caller may act on**. Also the answer for another supplier's row and for one already deleted — the three are collapsed so an id cannot confirm a payment exists |
| `invalid_amount_usd` | 422 | The amount is not whole positive dollars in integer syntax. `115.00` is refused with `115.5` — see *The supplier amount is whole dollars* in [PROVIDER_BILLING.md](PROVIDER_BILLING.md) |
| `evidence_date_outside_billing_day` | 403 | The invoice date does not belong to the billing family of the mailbox the caller resolved. A `bg.18` supplier may not open an evidence set dated the 6th |
| `unsupported_invoice_image_type` | 422 | The uploaded bytes are not JPEG, PNG or WEBP. Decided by content (`finfo` plus `getimagesize`), never by filename or declared type |
| `invoice_image_too_large` | 422 | One file is past the per-file ceiling |
| `invoice_image_unreadable` | 422 | The upload did not arrive intact |
| `invoice_evidence_daily_limit_reached` | 422 | The billing DATE already holds the maximum number of images. Counted per day, not per request |
| `invoice_evidence_not_found` | 404 | No available image with that public id. Also the answer for a withdrawn one, and for a malformed id |
| `invoice_evidence_empty` | 404 | The requested billing date has no images to archive |
| `invalid_evidence_date` | 422 | Not a real calendar date in `YYYY-MM-DD` |
| `manual_correction_stands` | 409 | A later provider observation may not overwrite a cycle a human corrected by hand. The difference is still computed and shown; only the automatic apply refuses |
| `cycle_unresolved` | 422 | The submitted provider evidence does not prove a current cycle, so there is nothing to apply. The row stays in review |
| `settlement_conflict` | 409 | A full correction would move a payment onto or off a day LEVANT has already declared paid to the supplier. Refused rather than repaired: the operator reverts the settlement, corrects, and settles again |
| `role_not_found` | 404 | No platform role with that key |
| `role_version_conflict` | 409 | The role changed since the editor read it. Body carries `current_version`; nothing was written — reload and repeat |
| `invalid_role_key` | 422 | A custom role key is not `^[a-z][a-z0-9_]{2,31}$`. Keys never change after creation |
| `role_key_taken` | 409 | Another role already uses that key |
| `invalid_role_name` / `duplicate_role_name` | 422 / 409 | Role name empty, too long, or already used by another role |
| `system_role_protected` | 409 | A shipped role cannot be deactivated or deleted |
| `role_in_use` | 409 | The role is held by users or named by pending invitations. Body carries `users` and `pending_invites`; reassign first |
| `role_inactive` | 422 | A deactivated role cannot be newly assigned (invite, role change, invitation acceptance). Its existing members keep it |
| `explicit_only_not_role_assignable` | 422 | The permission set names an EXPLICIT_ONLY key («فردي فقط»). Body carries `permission`; nothing was written |
| `explicit_only_has_no_deny` | 422 | A person-level DENY on an EXPLICIT_ONLY key — such a key is held by name or not held |
| `billing_role_restricted` | 422 | A key outside `BILLING_ALLOWED` for the `billing` role or a billing user |
| `scope_is_not_a_permission` | 422 | `starlink-accounts.view.all` sent as a permission. It is a role's default account scope, edited as `account_scope_default` |
| `unknown_permission` | 422 | A key outside the closed catalog |
| `invalid_override_state` | 422 | Not `inherit`, `allow` or `deny` |
| `invalid_scope_mode` | 422 | Not `inherit`, `all` or `restricted` |
| `assignment_role_scope` | 409 (scope routes, master-data users tab) / 422 (role default) | A generic scope write named a sender or classification supervisor — a scope mode, a grant at any level, or a revoke of any of their rows — or their role was given a default of `all`. Those rows are their intake assignment, owned by the Sender / Supervisor management flows |
| `package_required` | 422 | A New Activation was approved without the package its approval chooses — or, with the activation workflow on, through the generic path that would skip the serial decision table and the stock. Nothing changed; send `package` |
| `package_not_accepted` | 422 | A package was sent to approve a request whose approval has none to choose — or one that contradicts the request: `100gb`/`unlimited` on a New Activation filed with a commercial selection (it is approved as `commercial` only, so its frozen plan, price or quote is never dropped), or `commercial` on one without. Also the Sender's own commit (`POST …/my-requests/{id}/package`). Nothing changed |
| `plan_forbidden` | 403 | The commercial-plan administration (`/api/accounts/commercial-plans*`, `/api/accounts/provider-products/*/classification`): the caller does not hold `starlink-plans.manage`, an EXPLICIT_ONLY permission no role confers. Checked by each plan service before anything is read or written; the denial is audited. Nothing changed |
| `plan_key_taken`, `plan_archived`, `price_overlap`, `price_open_conflict`, `mapping_duplicate`, `mapping_ambiguous` | 409 | The plan administration's state refuses the write: the key belongs to another plan; the plan is archived; a price version would overlap another or a second open one would be created; the product is already mapped to this plan in that direction, or already resolves to ANOTHER plan for an overlapping direction. Nothing changed |
| `plan_key_invalid`, `plan_name_required`, `price_currency_required`, `price_sell_invalid`, `price_sell_negative`, `price_cost_invalid`, `price_cost_negative`, `price_supplier_invalid`, `price_supplier_negative`, `price_tax_invalid`, `price_tax_negative`, `price_tax_rate_invalid`, `price_billing_cycle_invalid`, `mapping_region_required`, `mapping_region_mismatch`, `mapping_direction_invalid` | 422 | A plan, price version or provider mapping the administration refuses, named by the field: a bad key or missing Arabic name; a price without a currency, a sell, cost, supplier-baseline or tax amount that is not a decimal or is negative, a bad tax rate or billing cycle; a mapping with no region, a region other than the product row's own, or an unknown direction. Nothing changed |
| `server_selects_package` | 422 | A web `plan_change` request carried `package`, `problem` or `stop_reason`. The server derives the change from the account (`PlanChangeIntentResolver`); a client describing it is refused, never ignored. Nothing was filed |
| `server_selects_device_type` | 422 | A web `new_activation` request carried `device_type`. The device type is the serial's (`SerialNumber::deviceType()`, owner 2026-10-14); a client naming one is refused, never ignored. Nothing was filed |
| `invalid_book_number` | 422 | A `new_activation` request's «رقم الكتاب» is not a reference (`BookNumber`: at most 64 characters of letters, digits, spaces and `- / . _ ( ) # : , +`, the Arabic comma and the long dashes, holding at least one letter or digit), or its state and value disagree (`not_asked` or `none` with a value, `provided` without one). Nothing was filed |
| `book_number_required` | 422 | A web `new_activation` request left «رقم الكتاب» unanswered (`book_number_status` absent or `not_asked`) where the destination's Classification asks it. A blank is never read as «لا يوجد كتاب»; send `none` or `provided`. Nothing was filed |
| `book_number_not_accepted` | 422 | A web `new_activation` request answered «رقم الكتاب» where the destination's Classification does not ask it. Nothing was filed |
| `technical_account_details_invalid` | 422 | «إضافة حساب تقني» filed without a valid `technical_email` and `technical_number` (`TechnicalAccountDetails`) by a caller that skipped the bot's questions and the web form's validation. Nothing was filed |
| `plan_change_package_unknown` | 422 | «تغيير الباقة» on an account whose current package LEVANT cannot name: `financial_value_amount` neither 65 nor 130, or absent with no known `package`; in dynamic mode, no unambiguous current commercial identity (including an unknown latest provider read), or a change to or from a data-block plan while `PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` is off. Nothing was filed, and no target is guessed |
| `plan_change_intent_changed` | 422 | The plan change the caller reviewed (legacy pair or commercial IDs) is not the one the account means now. Nothing was filed — never the opposite change; start again |
| `plan_change_not_claimable` | 409 | The Extension's «تغيير الباقة» claim: the request is not (or no longer) an open, Operator-actionable `plan_change` filed against the account the page's evidence names, at the revision and legacy pair or commercial IDs the employee confirmed, with valid fresh eligibility and approved mapping, with no outcome staged — or the person may not see it where account-context would show it — or either plan sells by data blocks, or the selection is a data-block configuration, while `PLANS_DATA_BLOCK_WRITES_ENABLED` is off (audited reason `configurable_execution_unproven`); with it on, a data-block claim LEVANT does not grant is audited by its own reason (`data_block_account_not_allowed`, `data_block_transition_unsupported`, `data_pool_present`, `data_pool_unread`, `data_pool_changed`, `current_configuration_changed`, `data_block_change_pending`, `data_block_execution_open`, `block_product_unmapped`, `block_quantity_unsupported`, `configuration_has_no_block`, `block_product_region_mismatch`, `block_product_family_mismatch`, `block_product_family_unknown`, … — STARLINK_OPERATIONS_PROVIDER_SYNC.md). One answer for every reason, so a reference cannot be probed for. Nothing was granted; send nothing to Starlink |
| `plan_change_execution_exists` | 409 | Another execution already holds the request. Body carries `hold`: `in_progress` (granted, within its lease), `unresolved` (a write may have landed and nothing proved it — never released), `scheduled` (accepted but not applied), or `verified`. Nothing was granted; send nothing to Starlink |
| `plan_change_automation_disabled` | 409 | The master automated-plan-change kill-switch (`PLANS_AUTOMATED_PLAN_CHANGE_ENABLED`) is off. Refused at the TOP of the claim, before either path and above every per-feature flag, so NO grant of any kind — legacy or dynamic, immediate or next-cycle, fixed plan or data block — is minted. A distinct code (not `plan_change_not_claimable`) so the panel says "complete by hand", not "try again". Independent of the catalog flag: requests are still filed, approved and completed by hand; only the automated write is withheld. A grant issued before the switch was turned off still records its real outcome through the result/sync path. Nothing was granted; send nothing to Starlink |
| `provider_product_not_trusted` | 422 | The «تغيير الباقة» claim named a current or target product that is not an id the server knows (`ProviderPlanValue`'s map) as the confirmed package — recognised from Starlink's words only, or no plan at all. Decided from the two ids alone, before any request is read, so it says nothing about one; body carries `product: current\|target`. Nothing was granted; send nothing to Starlink |
| `plan_change_execution_not_found` | 404 | No execution with that id claimed by this person. Also the answer for somebody else's and for a malformed outcome |
| `commercial_plan_unavailable` | 422 | The commercial choice of a `new_activation` or `plan_change` is not on offer now: missing, unpublished, unpriced, a timing not enabled, configuration keys while the catalog flag is off, or a data-block `commercial_pricing_token` that is not the price the configuration carries now (forged, or the price moved since it was shown). Nothing was filed and no quote written; fetch the offers and choose again. Also the account edit form's plan change (`PUT …/starlink-accounts/{id}/commercial-plan`, and its preview): the target is not an active fixed plan with a current USD price. Nothing changed |
| `account_plan_change_stale` | 409 | The account edit form's plan change: the account's plan fields are not the ones the warning was drawn from, or the target plan's current price is not the one confirmed. Nothing changed; review the warning again. A bulk plan change answers it whole (409) when the price moved since its preview, and names a row whose plan fields moved inside `bulk_rows_refused` |
| `account_plan_change_busy` | 409 | The account edit form's plan change: a pending plan-change request, a plan-change execution still in flight (granted, scheduled for the next cycle, or of unknown outcome — a verified one is finished and does not hold it), an activation in progress or a reservation holds the account. Nothing changed; finish that flow first |
| `account_plan_unchanged`, `account_plan_configuration_owned` | 422 | The account edit form's plan change: the account is already on that plan; or a data-block plan or quote prices it, which this form never changes. Nothing changed |
| `plan_configuration_kind_immutable` | 409 | A plan's `configuration_kind` (`fixed` / `data_blocks`) is set at creation and never changes. Nothing changed |
| `plan_configuration_kind_invalid`, `plan_pricing_method_invalid`, `plan_min_total_blocks_invalid`, `plan_data_blocks_allowance_invalid`, `plan_block_fields_not_applicable` | 422 | A plan's data-block fields do not fit its kind: an unknown kind, a data-block plan without `fixed`/`component` pricing, a bad minimum (below 1 included), a data-block plan given its own allowance or unlimited flag, or a fixed plan given block fields. Nothing changed |
| `configuration_duplicate`, `block_rule_in_use` | 409 | The combination already has a configuration row; a block size still carried by a configuration cannot be removed (narrow its limits instead). Nothing changed |
| `configuration_plan_not_configurable`, `configuration_rules_incomplete`, `configuration_block_size_unknown`, `configuration_quantity_below_minimum`, `configuration_quantity_above_maximum`, `configuration_total_below_minimum`, `block_quantities_invalid`, `block_size_invalid`, `block_quantity_limits_invalid`, `block_product_not_data_block`, `block_product_size_mismatch`, `block_product_region_mismatch`, `block_product_family_mismatch`, `block_product_family_unknown`, `block_product_base_unmapped`, `block_price_size_unknown`, `configuration_publication_invalid`, `configuration_sort_order_invalid` | 422 | A data-block rule, configuration, publication or block price the administrator's own rules refuse — named by the rule. The `block_product_*` four are a block that does not belong with the plan's bases (another region, another Priority family, a family no read showed, or no base mapped); a base mapped beside blocks it does not fit answers the same words. The same `configuration_*` words are the admin preview's `unavailable_reason`, beside `configuration_unpriced`, `configuration_pricing_method_missing`, `configuration_price_currency_mismatch` and `configuration_price_overflow`, which are never answered as an error. Nothing changed |
| `configuration_catalog_disabled` | 422 | A new data-block configuration cannot be created, and no configuration is offered or selectable, while the dynamic catalog is hidden (`accounts.dynamic_plans_enabled` off — the default). Existing configurations, quotes and their display are untouched; flipping the flag re-enables both. Nothing changed |
| `plan_data_blocks_disabled` | 422 | A new commercial plan of kind `data_blocks` cannot be created while the dynamic catalog is hidden (`accounts.dynamic_plans_enabled` off — the default). The UI hides the control; this is the backend gate that refuses the same creation on the API. Fixed plans are unaffected, existing data-block plans and the requests filed against them are untouched, and flipping the flag restores creation. Nothing changed |
| `invoice_population_incomplete` | 422 | The month-end invoice export (`POST /api/accounts/provider-billing/invoices`, whole-month) was refused AS A WHOLE because a non-free row could not be priced. Body carries `rejections[] {entryId, accountNumber, reason}`; `reason` is one of `no_commercial_plan_resolved` (no resolvable fixed plan), `missing_supplier_baseline` (no supplier baseline in force), `sell_price_not_usd` (no agreed USD sell), `negative_supplier_amount`, `configuration_account_no_fixed_supplier_price`, `amount_exceeds_safe_bound` (an amount past the ~$1M safe integer bound — a data error), `plan_history_unknown` (a closed month the plan history does not reach — no history row for the account, or a month before its first recorded change; history is evidence only from when it was recorded, so the month is never billed on the current plan or the last recorded state), or `plan_history_out_of_step` (a closed month whose plan the plan history cannot vouch for: the account was changed without its history recording it — never billed on either plan; a person repairs it). The two history reasons arise only for a closed month, which the generate action does not issue. Nothing was written and no price was guessed — fix the named accounts (enter the supplier baseline, or resolve the plan) and re-export. Free accounts are exempt; a genuine zero supplier payment on a non-free account still requires valid baseline and sell |
| `invoice_period_policy_conflict` | 422 | A generate (`POST /api/accounts/provider-billing/invoices`) asked to bill a month under a period policy that conflicts with one already issued for it: a whole-month (`m`) export when a half-month (`a`/`b`) batch exists, or a half when a whole-month batch exists. Billing it the other way would re-bill the overlapping days, so it is refused; the already-issued invoices stay downloadable unchanged. Nothing was written |
| `mapping_product_not_subscription`, `mapping_product_not_data_block_base`, `provider_product_classification_invalid`, `provider_product_classification_protected` | 422 | A provider product mapped to a plan it cannot be the subscription of — a fixed plan takes only an approved subscription product, a data-block plan only an approved `data_block_base` — or a classification the product cannot take: an invalid type/allowance pair, or a product whose identity the server already holds (the fixed-plan write list, or a Priority product a real read showed). Nothing changed |
| `intake_identity_linked` | 409 | A generic role change or invitation role would leave an ACTIVE Intake Sender or Supervisor row describing somebody who no longer holds its role. Nothing was written; retire the identity on its own page first. A change that changes nothing is never refused. Since 2026-10-16 a Telegram link, relink or unlink is never refused for it: the rows follow the user's chat |
| `intake_chat_in_use` | 409 | Linking a user's Telegram (Users page, Sender and Supervisor pages, lookup admin), creating an Operator on the chat its user holds, or putting a Supervisor on a chat from the Classification page, would give one chat to two identities: another person's Intake identity, or a compatibility identity with no user, already answers to it. Nothing was written; never taken over |
| `telegram_conflict` | 409 | An Intake row would go on the rota beside a user whose chat is not the row's — a row that drifted before the rows followed their user (2026-10-16): reactivating a linked Sender, Supervisor or Operator. Nothing was written; relink the user's chat on the Users page, which moves the rows |
| `supervisor_requires_user` | 422 | A Classification Supervisor added without a Platform User (the deprecated party endpoint's typed name and chat). Nothing was written; add the person by `user_id` |
| `device_already_in_requested_state` | 422 | A temporary stop for a device already «إيقاف مؤقت», or a reactivation for one already «فعال». Body carries `refusal {service_status}`. Decided inside the filing transaction against the account as it stands; `device_stop` is never refused for it. Nothing was filed |
| `invalid_announcement_text` | 422 | An announcement's text is empty or longer than 4,000 characters. Nothing was saved or sent |
| `invalid_audience` | 422 | An announcement audience the server cannot read: no recipient type and nobody named, an unknown type, an empty Classification list, a malformed id, or more than 200 named people. Refused whole, never narrowed |
| `audience_outside_scope` | 403 | An announcement audience names a Classification outside the sender's account scope, or — for a limited scope — a person holding no Intake identity inside it. Nothing was saved or sent |
| `audience_empty` | 422 | Nobody at all is in the announcement's audience now. No run was started |
| `run_in_progress` | 409 | A send of this announcement is still running — it attempted a delivery within the last 15 minutes. No second run was started; send again when it finishes. A run quiet longer than that is closed by the next send instead |
| `last_permission_manager` | 409 | Disabling this person would leave nobody active holding `platform.permissions.manage` |
| `user_disabled` | 409 | A permission override on a disabled user |

Add a new code only when no existing one fits. Document it here, in this file, and the endpoint that answers it in its domain document ([README.md](README.md)).

- `allocation_verification_failed` (409, `/api/starlink/billing-account/verify`):
  the expected server-selected target/outcome/day or personal reservation no
  longer satisfies verification. Covers changed assignments, unresolved holds,
  invalid/lapsed/released reservations and conflicts. Does not disclose the
  current target, settle state or allocate replacement capacity. Read again or
  review the existing operation; do not replay provider writes from this error.
